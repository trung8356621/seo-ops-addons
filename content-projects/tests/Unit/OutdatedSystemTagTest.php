<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\AddContentProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\AddIdeaCandidatesCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers\AddContentProjectItemsHandler;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Handlers\AddIdeaCandidatesHandler;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\IdeaCandidates\IdeaCandidateQueryService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\OutdatedKeywordDetector;
use Omnichannel\Addons\ContentProjects\Services\Foundation\OutdatedKeywordService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;
use Tests\TestCase;

final class OutdatedSystemTagTest extends TestCase
{
    private const SITE = 701;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Config::set('database.core_connection', config('database.default'));
        $this->bootSchemas();

        $this->app->instance(KeywordUiInventoryQuery::class, new class
        {
            public function baseQuery(?int $siteId, ?array $languages = null): \Illuminate\Database\Eloquent\Builder
            {
                return Keyword::query()->where('keywords.inventory_site_id', $siteId);
            }

            public function keywordIds(?int $siteId, ?array $languages = null): array
            {
                return Keyword::query()->where('keywords.inventory_site_id', $siteId)->pluck('id')->map(static fn ($v): int => (int) $v)->all();
            }
        });

        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-outdated@test.local',
            'password' => Hash::make('pw'),
            'role' => User::ROLE_OWNER,
        ]);
        DB::connection(config('database.default'))->table('sites')->where('id', self::SITE)->update(['user_id' => $this->owner->id]);
        DB::connection('omi_seo_ai')->table('sites')->where('id', self::SITE)->update(['user_id' => $this->owner->id]);
    }

    public function test_semantic_outdated_detector_distinguishes_temporal_specs_history_and_models(): void
    {
        $detector = new OutdatedKeywordDetector();
        $ctx = ['current_year' => 2026];

        // 1. Expired temporal trend -> OUTDATED (regression fixture: balo hot 2017)
        $hot2017 = $detector->detect('balo hot 2017', $ctx);
        self::assertNotNull($hot2017);
        self::assertSame('OUTDATED', $hot2017['tag']);
        self::assertSame(2017, $hot2017['year']);
        self::assertContains('hot', $hot2017['matched_markers']);

        $trend2018 = $detector->detect('xu hướng balo 2018', $ctx);
        self::assertNotNull($trend2018);
        self::assertSame('OUTDATED', $trend2018['tag']);
        self::assertSame(2018, $trend2018['year']);

        // 2. Technical spec containing digits -> NOT OUTDATED
        self::assertNull($detector->detect('balo 17 inch', $ctx));
        self::assertNull($detector->detect('balo laptop 2017 inch', $ctx));

        // 3. Historical context -> NOT OUTDATED
        self::assertNull($detector->detect('lịch sử balo năm 2017', $ctx));

        // 4. Recent/model/proper noun without expiration evidence -> NOT OUTDATED
        self::assertNull($detector->detect('balo mẫu 2025', $ctx));
        self::assertNull($detector->detect('balo model 2018', $ctx));
        self::assertNull($detector->detect('tiêu chuẩn ISO 2015 balo', $ctx));
    }

    public function test_outdated_system_tag_blocks_growth_ideas_planning_articles_and_restores_on_remove(): void
    {
        $outdatedKw = $this->createKeyword('balo hot 2017');
        $normalKw = $this->createKeyword('balo laptop chống sốc');
        $historicalArticleId = $this->createArticle('Bài viết cũ balo hot 2017', 'published');

        $detector = new OutdatedKeywordDetector();
        $detection = $detector->detect('balo hot 2017', ['current_year' => 2026]);
        self::assertNotNull($detection);

        /** @var OutdatedKeywordService $outdatedSvc */
        $outdatedSvc = app(OutdatedKeywordService::class);
        $applied = $outdatedSvc->applyTag(self::SITE, $outdatedKw, $detection, (int) $this->owner->id);
        self::assertTrue($applied['applied']);
        self::assertContains('OUTDATED', $applied['system_tags']);

        // Idempotent: applying again does not duplicate OUTDATED.
        $applied2 = $outdatedSvc->applyTag(self::SITE, $outdatedKw, $detection, (int) $this->owner->id);
        self::assertSame(['OUTDATED'], $applied2['system_tags']);

        // 1. Excluded from Growth Scope (and stats reflect outdated system tag)
        /** @var GrowthScopeService $growth */
        $growth = app(GrowthScopeService::class);
        self::assertContains($outdatedKw, $growth->outdatedKeywordIds(self::SITE));
        self::assertContains($outdatedKw, $growth->excludedKeywordIds(self::SITE));
        self::assertNotContains($normalKw, $growth->excludedKeywordIds(self::SITE));
        $stats = $growth->stats(self::SITE);
        self::assertSame(1, $stats['system_tags']['outdated']);
        self::assertSame(1, $stats['growth']['keywords']);

        // Historical published article is untouched.
        $art = DB::connection('omi_seo_ai')->table('articles')->where('id', $historicalArticleId)->first();
        self::assertSame('published', $art->status);
        self::assertNull($art->deleted_at);

        // 2. Excluded from Idea candidates & blocked on manual Idea creation
        /** @var IdeaCandidateQueryService $ideaQuery */
        $ideaQuery = app(IdeaCandidateQueryService::class);
        $ideaIds = array_map(static fn ($c): int => (int) $c->keywordId, $ideaQuery->resolveVocabularyCandidates(self::SITE, [$outdatedKw, $normalKw]));
        self::assertNotContains($outdatedKw, $ideaIds);
        self::assertContains($normalKw, $ideaIds);

        $project = SeoProject::query()->create([
            'site_id' => self::SITE,
            'user_id' => $this->owner->id,
            'name' => 'Draft Project',
            'status' => SeoProject::STATUS_DRAFT,
            'kind' => SeoProject::KIND_MONTHLY,
            'total_tasks' => 0,
        ]);
        $this->actingAs($this->owner);
        $actor = ActorContext::user((int) $this->owner->id, self::SITE);
        /** @var AddIdeaCandidatesHandler $ideaHandler */
        $ideaHandler = app(AddIdeaCandidatesHandler::class);
        $ideaRes = $ideaHandler->handle(new AddIdeaCandidatesCommand(
            projectRef: (string) $project->id,
            action: 'create',
            keywordIds: [$outdatedKw],
            articleIds: [],
            siteId: self::SITE,
        ), $actor);
        self::assertFalse($ideaRes->success);
        self::assertStringContainsString('OUTDATED', $ideaRes->message);

        // 3. Excluded from Content Planning & blocked on manual explicit plan
        /** @var ContentPlanCandidateService $planCand */
        $planCand = app(ContentPlanCandidateService::class);
        self::assertFalse($planCand->isEligible(self::SITE, null, 'all', 'keyword', $outdatedKw));
        self::assertSame('outdated_keyword', $planCand->ineligibilityReason(self::SITE, null, 'keyword', $outdatedKw));

        /** @var ContentPlanService $planSvc */
        $planSvc = app(ContentPlanService::class);
        $planRes = $planSvc->create(self::SITE, [
            'candidates' => [['ref' => 'keyword:'.$outdatedKw, 'treatment' => 'new']],
        ], (int) $this->owner->id);
        self::assertSame(409, $planRes['status']);
        self::assertSame('outdated_keyword', $planRes['body']['rejected'][0]['reason'] ?? null);

        // 4. Blocked on manual new article creation from Keyword
        /** @var AddContentProjectItemsHandler $itemHandler */
        $itemHandler = app(AddContentProjectItemsHandler::class);
        $itemRes = $itemHandler->handle(new AddContentProjectItemsCommand(
            projectRef: (string) $project->id,
            items: [['type' => SeoProjectTask::TYPE_CREATE, 'keyword' => 'balo hot 2017', 'title' => 'Balo hot 2017']],
        ), $actor);
        self::assertFalse($itemRes->success);
        self::assertStringContainsString('OUTDATED', $itemRes->message);

        // 5. Remove OUTDATED -> Keyword returns to Growth, Ideas, Content Planning, and Article creation
        $removed = $outdatedSvc->removeTag(self::SITE, $outdatedKw, (int) $this->owner->id);
        $growth->forget(self::SITE);
        self::assertTrue($removed['removed']);
        self::assertNotContains($outdatedKw, $growth->outdatedKeywordIds(self::SITE));
        self::assertNotContains($outdatedKw, $growth->excludedKeywordIds(self::SITE));
        $ideaIdsAfter = array_map(static fn ($c): int => (int) $c->keywordId, $ideaQuery->resolveVocabularyCandidates(self::SITE, [$outdatedKw, $normalKw]));
        self::assertContains($outdatedKw, $ideaIdsAfter);
        self::assertTrue($planCand->isEligible(self::SITE, null, 'all', 'keyword', $outdatedKw));
    }

    private function createKeyword(string $phrase): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('keywords')->insertGetId([
            'site_id' => self::SITE,
            'inventory_site_id' => self::SITE,
            'phrase' => $phrase,
            'type' => Keyword::TYPE_SUGGEST,
            'source' => 'ai_generated',
            'review_status' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('omi_seo_ai')->table('keyword_meta')->insert([
            'keyword_id' => $id,
            'meta_key' => 'site.'.self::SITE.'.source',
            'meta_value' => 'test',
        ]);

        return $id;
    }

    private function createArticle(string $title, string $status): int
    {
        return (int) DB::connection('omi_seo_ai')->table('articles')->insertGetId([
            'site_id' => self::SITE,
            'title' => $title,
            'status' => $status,
            'language' => 'vi',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function bootSchemas(): void
    {
        $conn = 'omi_seo_ai';
        $core = config('database.default');
        config(["database.connections.{$conn}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge($conn);

        if (! Schema::connection($core)->hasTable('users')) {
            Schema::connection($core)->create('users', function (Blueprint $t): void {
                $t->id();
                $t->string('name');
                $t->string('email')->unique();
                $t->string('password');
                $t->string('role')->default('staff');
                $t->unsignedBigInteger('parent_id')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::connection($core)->hasTable('sites')) {
            Schema::connection($core)->create('sites', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('domain')->nullable();
                $t->string('primary_language')->default('vi');
                $t->timestamp('deleted_at')->nullable();
                $t->timestamps();
            });
            DB::connection($core)->table('sites')->insert(['id' => self::SITE, 'user_id' => 1, 'domain' => 'outdated.test', 'primary_language' => 'vi']);
        }
        Schema::connection($conn)->create('sites', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('domain')->nullable();
            $t->string('primary_language')->default('vi');
            $t->timestamps();
        });
        DB::connection($conn)->table('sites')->insert(['id' => self::SITE, 'user_id' => 1, 'domain' => 'outdated.test', 'primary_language' => 'vi']);
        Schema::connection($conn)->create('keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('inventory_site_id')->nullable();
            $t->string('phrase');
            $t->string('type')->nullable();
            $t->string('source')->nullable();
            $t->string('review_status')->nullable();
            $t->string('language')->default('vi');
            $t->timestamps();
        });
        Schema::connection($conn)->create('keyword_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('keyword_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('title');
            $t->string('status')->default('published');
            $t->string('language')->default('vi');
            $t->timestamp('deleted_at')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_topics', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('name');
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_topic_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('topic_id');
            $t->unsignedBigInteger('keyword_id');
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_content_quarantines', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('object_type');
            $t->unsignedBigInteger('object_id');
            $t->string('source')->nullable();
            $t->text('reason')->nullable();
            $t->unsignedBigInteger('quarantined_by')->nullable();
            $t->timestamp('quarantined_at')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_object_assessments', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('object_type');
            $t->unsignedBigInteger('object_id');
            $t->string('field');
            $t->text('value');
            $t->string('data_language')->nullable();
            $t->string('source');
            $t->string('plan_ref')->nullable();
            $t->string('group_key')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('superseded_at')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('user_id');
            $t->string('name');
            $t->string('status')->default('draft');
            $t->string('kind')->default('monthly');
            $t->string('month')->nullable();
            $t->integer('total_tasks')->default(0);
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('type')->default('create');
            $t->string('keyword')->nullable();
            $t->string('title')->nullable();
            $t->string('status')->default('pending');
            $t->unsignedBigInteger('article_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_content_plans', function (Blueprint $t): void {
            $t->id();
            $t->string('plan_ref');
            $t->unsignedBigInteger('site_id');
            $t->string('language')->nullable();
            $t->string('status');
            $t->string('source')->nullable();
            $t->integer('requested_count')->default(0);
            $t->integer('rewrite_percent')->default(0);
            $t->string('article_scope')->nullable();
            $t->string('title')->nullable();
            $t->json('skill_versions')->nullable();
            $t->json('meta')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_content_plan_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('plan_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('object_type');
            $t->unsignedBigInteger('object_id');
            $t->string('state')->default('reserved');
            $t->string('reservation_key')->nullable();
            $t->timestamps();
        });
        Schema::connection($conn)->create('seo_link_maps', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('source_article_id');
            $t->unsignedBigInteger('target_article_id')->nullable();
            $t->unsignedBigInteger('keyword_id');
            $t->string('anchor_text')->nullable();
            $t->string('target_external_url')->nullable();
            $t->string('link_type')->nullable();
            $t->timestamps();
        });
    }
}
