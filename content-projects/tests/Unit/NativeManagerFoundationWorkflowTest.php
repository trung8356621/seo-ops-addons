<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Api\ExternalAgent\ExternalAgentConnectionManager;
use App\Api\ExternalAgent\ExternalAgentScopeCatalog;
use App\Core\Permissions\SeoRoleAssignment;
use App\Http\Middleware\EnsureApplicationInstalled;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Services\ArticleWritingInputFormatter;
use Omnichannel\Addons\Content\Enums\ArticleWritingSourceType;
use Omnichannel\Addons\Content\Support\ArticleWritingInput;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentQuarantineService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\InternalLinkPoolService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationReviewModel;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftResolver;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Tests\TestCase;

/**
 * Native Manager V0.6 — Keyword Foundation (Coverage Ledger, decisions, idempotent apply, unlock gate), Growth scope
 * (quarantine-derived isolation at query level) and Master Strategy revisions. Harness copied from the V0.4 test:
 * Native Manager V0.4 — Plan V2 backend: bindings + retrieval ledger, system hydration (published_at, Index
 * Health, impact), registry apply (website-scoped exclusion, topic membership, enrichment), explicit-candidate
 * Content Plan (no substitution) and Quick Fix batches. Harness copied from the V0.3 workflow test.
 * In-memory sqlite only (hand-built schema + the real V0.3/V0.4 migrations); no real storage, no provider calls.
 */
final class NativeManagerFoundationWorkflowTest extends TestCase
{
    private const SITE = 501;

    private const OTHER_SITE = 502;

    private const FOREIGN_SITE = 601;

    private User $owner;

    private User $manager;

    private User $planner;

    /** @var array<int, string|null> */
    private array $ranks = [];

    public function test_case_study_is_a_decidable_system_tag_not_a_quality_or_quarantine_tag(): void
    {
        $proposal = ['decision' => 'keep', 'case_study' => ['tag' => 'CASE_STUDY', 'source' => 'semantic_group', 'group_ref' => 'cg:7', 'review_state' => 'proposed']];
        self::assertContains('case_study', FoundationReviewModel::categories('evaluated', 'keep', $proposal));
        self::assertFalse(FoundationReviewModel::isOpenProposal('evaluated', 'keep', $proposal), 'Case Study is auto-approved and never blocks Owner Review Queue');
        self::assertTrue(FoundationReviewModel::isDecidable('proposed', 'keep', $proposal, true));
        self::assertContains('system_tags', PlanV2AssessmentService::FIELDS);
        self::assertArrayNotHasKey('quality_tags', $proposal);
    }

    public function test_official_structure_carries_the_topical_map_with_share_and_user_tags(): void
    {
        $s = \Illuminate\Support\Facades\Schema::connection('omi_seo_ai');
        if (! $s->hasTable('seo_topic_tags')) {
            $s->create('seo_topic_tags', function (Blueprint $t): void { $t->id(); $t->unsignedBigInteger('site_id'); $t->string('name'); $t->string('slug')->nullable(); $t->timestamps(); });
        }
        if (! $s->hasTable('seo_site_keywords')) {
            $s->create('seo_site_keywords', function (Blueprint $t): void { $t->id(); $t->unsignedBigInteger('site_id'); $t->unsignedBigInteger('keyword_id'); $t->timestamps(); });
        }
        if (! $s->hasTable('seo_topic_keyword_dna')) {
            $s->create('seo_topic_keyword_dna', function (Blueprint $t): void { $t->id(); $t->unsignedBigInteger('site_id'); $t->unsignedBigInteger('topic_id'); $t->unsignedBigInteger('keyword_id'); $t->string('facet')->nullable(); $t->string('value')->nullable(); $t->timestamps(); });
        }
        if (! $s->hasTable('seo_topic_tag_assignments')) {
            $s->create('seo_topic_tag_assignments', function (Blueprint $t): void { $t->id(); $t->unsignedBigInteger('topic_id'); $t->unsignedBigInteger('tag_id'); $t->timestamps(); });
        }
        $db = DB::connection('omi_seo_ai');
        $topic = fn (int $site, string $name): int => (int) $db->table('seo_topics')->insertGetId(['site_id' => $site, 'name' => $name, 'source' => 'manual', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $tagged = $topic(self::SITE, 'Balo quà tặng');
        $plain = $topic(self::SITE, 'Balo laptop');
        $topic(self::OTHER_SITE, 'Topic website khác');
        $tag = (int) $db->table('seo_topic_tags')->insertGetId(['site_id' => self::SITE, 'name' => 'B2B', 'slug' => 'b2b', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_topic_tag_assignments')->insert(['topic_id' => $tagged, 'tag_id' => $tag, 'created_at' => now(), 'updated_at' => now()]);

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $map = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json('topical_map');
        self::assertIsArray($map);
        $byId = array_column($map['topics'], null, 'id');
        self::assertSame('B2B', $byId[$tagged]['tags'][0]['name']);
        self::assertSame([], $byId[$plain]['tags']);
        self::assertArrayHasKey('mcp', $byId[$tagged]);
        self::assertSame([['id' => $tag, 'name' => 'B2B', 'topic_count' => 1]], $map['tag_facets']);
        self::assertNotContains('Topic website khác', array_column($map['topics'], 'name'));
    }

    public function test_manager_review_keyword_edit_is_single_row_scoped_preserves_identity_and_invalidates_old_audit(): void
    {
        $keywordId = $this->keyword('Tư Vấn Kích Thước');
        $duplicateId = $this->keyword('Từ khóa đã có');
        $articleId = $this->article('Balo Laptop Mẫu', meta: ['content_type' => 'product']);
        $this->keywordMeta($keywordId, 'site.'.self::SITE.'.main_article_id', (string) $articleId);
        $this->keywordMeta($keywordId, 'site.'.self::SITE.'.target_url', 'https://shop.test/balo-laptop/');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertOk()->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$keywordId, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_meaning'],
            ['ref' => 'keyword:'.$duplicateId, 'decision' => 'keep'],
        ]])->assertOk();
        $ledgerId = (int) DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $keywordId)->value('id');

        $this->api($key)->postJson($this->url('foundation', 'keyword-edit'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'ledger_id' => $ledgerId, 'phrase' => 'Từ khóa đã có',
        ])->assertStatus(422)->assertJsonPath('error.code', 'keyword_phrase_duplicate');
        $this->api($key)->postJson($this->url('foundation', 'keyword-edit'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'ledger_id' => $ledgerId, 'phrase' => 'Tư Vấn Kích Thước Balo Laptop',
        ])->assertOk()->assertJsonPath('keyword_id', $keywordId)->assertJsonPath('state', 'stale')->assertJsonPath('needs_resurvey', true);

        self::assertSame('Tư Vấn Kích Thước Balo Laptop', Keyword::query()->findOrFail($keywordId)->phrase);
        self::assertSame((string) $articleId, DB::connection('omi_seo_ai')->table('keyword_meta')->where('keyword_id', $keywordId)->where('meta_key', 'site.'.self::SITE.'.main_article_id')->value('meta_value'));
        self::assertSame('https://shop.test/balo-laptop/', DB::connection('omi_seo_ai')->table('keyword_meta')->where('keyword_id', $keywordId)->where('meta_key', 'site.'.self::SITE.'.target_url')->value('meta_value'));
        $row = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('id', $ledgerId)->first();
        self::assertSame(['stale', null, null, 'phrase_changed_since_survey'], [$row->state, $row->proposal, $row->result, $row->error]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureApplicationInstalled::class);
        \Illuminate\Support\Facades\Config::set('database.core_connection', config('database.default'));
        $this->bootCoreSchema();
        $this->bootSeoSchema();

        $ranks = &$this->ranks;
        $this->app->instance(SeoRoleAssignment::class, new class($ranks) extends SeoRoleAssignment
        {
            /** @param array<int, string|null> $ranks */
            public function __construct(private array &$ranks) {}

            public function resolveShortRank(User $user): ?string
            {
                return $this->ranks[(int) $user->id] ?? null;
            }
        });
        // PHPUnit never boots DB-gated addon business providers; bind the provider exactly as ContentProjectsServiceProvider does.
        $this->app->bind(\App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider::class, \Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider::class);
        $this->app->forgetInstance(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus::class);
        $this->app->singleton(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus::class, function ($app) {
            $bus = new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus(
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectIdempotencyStore::class),
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessAuditor::class),
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectOperationLogger::class),
            );
            $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBusRegistrar::class)->register($bus);

            return $bus;
        });
        // Keyword inventory itself is covered by search-intelligence tests; here every keyword row is the inventory.
        $this->app->instance(\Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class, $this->dictionaryInventoryStub(static fn (): \Illuminate\Database\Eloquent\Builder => Keyword::query()->where('keywords.inventory_site_id', self::SITE)));

        $this->owner = $this->user('Owner', User::ROLE_OWNER);
        $this->manager = $this->user('Manager', User::ROLE_STAFF, (int) $this->owner->id);
        $this->planner = $this->user('Planner', User::ROLE_STAFF, (int) $this->owner->id);
        $this->ranks[(int) $this->manager->id] = User::SEO_ROLE_MANAGER;
        $this->ranks[(int) $this->planner->id] = User::SEO_ROLE_PLANNER;
        $foreignOwner = $this->user('Foreign', User::ROLE_OWNER);
        DB::table('sites')->insert([
            ['id' => self::SITE, 'user_id' => $this->owner->id, 'domain' => 'shop.test', 'status' => 'active', 'ssl' => 1],
            ['id' => self::OTHER_SITE, 'user_id' => $this->owner->id, 'domain' => 'blog.test', 'status' => 'active', 'ssl' => 1],
            ['id' => self::FOREIGN_SITE, 'user_id' => $foreignOwner->id, 'domain' => 'foreign.test', 'status' => 'active', 'ssl' => 1],
        ]);
    }

    // ---------------------------------------------------------------- WP1 Coverage Ledger

    public function test_survey_hands_out_the_whole_inventory_never_skips_and_resume_is_idempotent(): void
    {
        $ids = [];
        foreach (['balo laptop', 'balo du lịch', 'túi xách nữ', 'vali kéo', 'ví da', 'mua balo ở đâu', 'xyz rác'] as $p) {
            $ids[] = $this->keyword($p);
        }
        $this->keyword('site khác', site: self::OTHER_SITE);
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])
            ->assertStatus(423);
        $this->confirmOrientations($key);
        $st = $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertOk();
        $run = (string) $st->json('run_ref');
        self::assertStringStartsWith('fnd_', $run);
        $st->assertJsonPath('unlocked', false)->assertJsonPath('coverage.inventory_total', 7);

        // Interrupted batch (no proposal): the same keywords are handed out again — never skipped.
        $b1 = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 3])->assertOk()->json('items');
        $again = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 3])->json('items');
        self::assertSame(array_column($b1, 'ref'), array_column($again, 'ref'));

        // A keyword never handed out cannot be placed.
        $unread = 'keyword:'.$ids[6];
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [['ref' => $unread, 'decision' => 'quarantine']]])
            ->assertJsonPath('results.0.reason', 'not_retrieved_in_run');

        $seen = [];
        for ($guard = 0; $guard < 10; $guard++) {
            $batch = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 3])->json();
            if ($batch['items'] === []) {
                break;
            }
            $items = [];
            foreach ($batch['items'] as $it) {
                $seen[] = $it['ref'];
                $items[] = ['ref' => $it['ref'], 'decision' => $it['phrase'] === 'xyz rác' ? 'quarantine' : 'keep', 'reason' => 'test', 'semantic_tags' => $it['phrase'] === 'xyz rác' ? [] : ['balo']];
            }
            $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items])->assertOk();
        }
        sort($seen);
        $expected = array_map(static fn (int $id): string => 'keyword:'.$id, $ids);
        sort($expected);
        self::assertSame($expected, $seen, 'every inventory keyword evaluated exactly once, other website never included');
        $cov = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->json('coverage');
        self::assertSame([7, 7, 0], [$cov['inventory_total'], $cov['evaluated'], $cov['pending']]);

        // Resume (start without restart) keeps the same run and ledger.
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertJsonPath('run_ref', $run);
        self::assertSame(7, DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->count());
        // Review summary by category.
        $rev = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'quarantine']))->assertOk();
        self::assertSame(1, $rev->json('total'));
    }

    // ---------------------------------------------------------------- WP3 + Unlock gate

    public function test_gate_blocks_growth_until_verified_then_quarantine_isolates_growth_scope_immediately(): void
    {
        $junk = $this->keyword('quần áo trẻ em giá rẻ');
        $good = $this->keyword('balo laptop');
        $other = $this->keyword('túi chống sốc');
        $focusArticle = $this->article('Quần áo trẻ em', meta: ['wp_permalink' => 'https://shop.test/quan-ao/']);
        $this->keywordMeta($junk, 'site.'.self::SITE.'.main_article_id', (string) $focusArticle);
        $metaFocus = $this->article('Bài focus meta', meta: ['seo_focus_keyword' => 'Quần áo trẻ em giá rẻ']);
        $anchorOnly = $this->article('Balo laptop tốt nhất');
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert(['source_article_id' => $anchorOnly, 'target_article_id' => $focusArticle, 'keyword_id' => $junk, 'anchor_text' => 'quần áo trẻ em', 'link_type' => 'internal', 'status' => 'active']);
        $this->article('Bài khác');
        $key = $this->desktopKey($this->manager);

        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $this->api($key)->getJson($this->url('foundation', 'scope', ['site_id' => self::SITE]))->assertOk(); // overview/stats stay readable

        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $items = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->json('items');
        self::assertCount(3, $items);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$junk, 'decision' => 'quarantine', 'reason' => 'Ngoài ngành'],
            ['ref' => 'keyword:'.$good, 'decision' => 'keep', 'semantic_tags' => ['balo', 'laptop']],
            ['ref' => 'keyword:'.$other, 'decision' => 'keep'],
        ]])->assertJsonPath('counts.proposed', 1)->assertJsonPath('counts.evaluated', 2);
        self::assertSame(1, $this->reviewQuarantineIndividually($key, $run));
        // KF V5.2 Review Safety: Giữ nguyên (evaluated, no proposal) is view-only — approving it changes nothing.
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$good], 'approve' => true])
            ->assertJsonPath('changed', 0)->assertJsonPath('skipped', 1);

        // Two-stage: Step 1 already activated Strategy — apply runs verify and unlocks Growth when checks pass.
        $a = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $a->assertJsonPath('verification.ok', true)->assertJsonPath('verification.checks.strategy_active', true)->assertJsonPath('status.unlocked', true);
        self::assertSame(SeoContentQuarantine::SOURCE_FOUNDATION, SeoContentQuarantine::query()->where('object_id', $junk)->where('object_type', 'keyword')->value('source'));
        $scope = $this->api($key)->getJson($this->url('foundation', 'scope', ['site_id' => self::SITE]))->json();
        self::assertSame(['keywords' => 3, 'articles' => 4], $scope['admin'], 'administrative totals unchanged');
        self::assertSame(['keywords' => 2, 'articles' => 2], $scope['growth'], 'quarantined keyword + both focus articles left growth; anchor-only article stays');
        self::assertSame(1, $scope['quarantine']['anchor_links_backlog']);
        $rem = $this->api($key)->getJson($this->url('foundation', 'remediation', ['site_id' => self::SITE]))->json();
        self::assertEqualsCanonicalizing(['article:'.$focusArticle, 'article:'.$metaFocus], array_column($rem['articles']['items'], 'ref'));
        $rem['anchor_links']['items'][0]['source_in_growth'] === true || self::fail('anchor-only source article must stay in growth');

        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $v->assertJsonPath('ok', true);
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', true)->assertJsonPath('state', 'ready');
        $b = $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertOk()->json('bindings');
        self::assertSame([2, 2], [$b['keywords.all']['total'], $b['articles.all']['total']], 'Agent populations = growth scope');
        $refs = array_column(app(ContentPlanCandidateService::class)->newCandidates(self::SITE, null, 50), 'ref');
        self::assertNotContains('keyword:'.$junk, $refs);
        $rewrite = array_column(app(ContentPlanCandidateService::class)->rewriteCandidates(self::SITE, null, 'all', 50), 'ref');
        self::assertNotContains('article:'.$metaFocus, $rewrite, 'focus keyword quarantined ⇒ not a growth rewrite candidate');

        // Restore from Quarantine brings it back to growth at once.
        app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$junk]);
        self::assertSame(3, $this->api($key)->getJson($this->url('foundation', 'scope', ['site_id' => self::SITE]))->json('growth.keywords'));
    }

    public function test_apply_is_idempotent_detects_drift_and_retry_requeues(): void
    {
        $a = $this->keyword('balo cũ');
        $b = $this->keyword('balo mới');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'quarantine'], ['ref' => 'keyword:'.$b, 'decision' => 'quarantine']]]);
        self::assertSame(2, $this->reviewQuarantineIndividually($key, $run));
        DB::connection('omi_seo_ai')->table('keywords')->where('id', $b)->update(['phrase' => 'balo mới 2027']); // changed during the audit

        $r = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertSame(1, $r['counts']['applied']);
        self::assertSame(1, $r['counts']['stale']);
        self::assertSame(0, $r['counts']['failed']);
        self::assertFalse(SeoContentQuarantine::query()->where('object_id', $b)->exists(), 'drifted keyword never applied');
        $again = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertSame(0, $again['counts']['applied'], 'idempotent');
        self::assertSame(0, $again['counts']['stale']);
        self::assertSame(0, $again['counts']['failed']);
        self::assertSame(1, SeoContentQuarantine::query()->where('object_type', 'keyword')->count());
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', false);

        $this->api($key)->postJson($this->url('foundation', 'retry'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('stale_resurvey', 1);
        $next = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->json('items');
        self::assertSame(['keyword:'.$b], array_column($next, 'ref'), 'stale keyword is surveyed again with its new phrase');
        // Wrong run is refused.
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => 'fnd_other'])->assertStatus(409);
    }

    public function test_reopen_review_restores_manager_review_keeps_survey_and_history(): void
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_keyword_quality_tags')) {
            (require __DIR__.'/../../../search-intelligence/database/migrations/2026_10_15_120000_create_seo_keyword_quality_tables.php')->up();
        }
        $restored = $this->keyword('Nhận tư vấn ngay', 10); // site meta ⇒ keyword belongs to the website for Keyword Quality
        $stillQuarantined = $this->keyword('Andy Warhol');
        $rejected = $this->keyword('balo laptop');
        $key = $this->desktopKey($this->manager);
        // Another website with its own approved strategy must stay untouched.
        $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::OTHER_SITE, 'body' => ['business_profile' => 'Blog', 'directions' => [['name' => 'Blog', 'goal' => 'Traffic']]]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::OTHER_SITE, 'version' => 1])->assertOk();

        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$restored, 'decision' => 'quarantine', 'reason' => 'CTA', 'quality_tags' => ['CTA_ANCHOR']],
            ['ref' => 'keyword:'.$stillQuarantined, 'decision' => 'quarantine', 'reason' => 'Tên người'],
            ['ref' => 'keyword:'.$rejected, 'decision' => 'keep', 'semantic_tags' => ['balo'], 'topic_ref' => 'topic:'.$this->topic('Balo', []), 'reason' => 'Topic'],
        ]])->assertJsonPath('counts.proposed', 2)->assertJsonPath('counts.auto_approved', 1); // the Topic proposal is ordinary; the Manager refuses it below
        self::assertSame(2, $this->reviewQuarantineIndividually($key, $run));
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$rejected], 'approve' => false])->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('counts.applied', 2)->assertJsonPath('status.unlocked', true);
        self::assertSame(1, DB::connection('omi_seo_ai')->table('seo_keyword_quality_tags')->where('keyword_id', $restored)->count());
        app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$restored]); // acceptance restored one, the other stays quarantined

        $r = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->reopenReview(self::SITE, 'acceptance cleanup');

        self::assertSame(['reopened' => 2, 'kept_applied' => 1], $r['ledger'], 'rejected + applied-but-restored reopened; live quarantine kept');
        self::assertSame(['withdrawn' => [1], 'draft_version' => 2], $r['strategy']);
        self::assertSame(2, $r['withdrawn_assessments'], 'decision + quality_tags assessments of the restored keyword');
        self::assertSame(1, $r['removed_quality_tags']);
        self::assertGreaterThan(0, $r['removed_suppressions']);
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_keyword_quality_tags')->where('keyword_id', $restored)->count());
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', false)->assertJsonPath('state', 'review');
        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $ledger = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->pluck('state', 'keyword_id')->all();
        self::assertSame(['proposed', 'applied', 'proposed'], [$ledger[$restored], $ledger[$stillQuarantined], $ledger[$rejected]]);
        $row = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $restored)->first();
        $hist = json_decode((string) $row->result, true)['decision_history'];
        self::assertSame('applied', end($hist)['state']);
        self::assertNotNull(json_decode((string) $row->proposal, true), 'proposal reused (no provider call)');
        self::assertNull($row->decided_at);
        self::assertSame(3, $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run]))->json('coverage.inventory_total'));
        // Strategy: approved revision withdrawn (kept), new unapproved draft; no active strategy.
        $s = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json();
        self::assertNull($s['active']);
        self::assertSame(2, $s['draft']['version']);
        self::assertSame('withdrawn', DB::connection('omi_seo_ai')->table('seo_master_strategies')->where('site_id', self::SITE)->where('version', 1)->value('status'));
        self::assertNotNull(json_decode((string) DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->value('apply_report'), true)['reopen_history'][0]['previous']['unlocked_at']);
        self::assertSame('active', DB::connection('omi_seo_ai')->table('seo_master_strategies')->where('site_id', self::OTHER_SITE)->value('status'), 'other website untouched');
        // Idempotent: a second reopen changes nothing in the ledger and creates no second draft.
        $again = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->reopenReview(self::SITE, 'again');
        self::assertSame(['reopened' => 0, 'kept_applied' => 1], $again['ledger']);
        self::assertSame(['withdrawn' => [], 'draft_version' => null], $again['strategy']);
    }

    // ---------------------------------------------------------------- WP2 / WP6 Master Strategy

    public function test_master_strategy_revisions_directions_ratio_and_website_isolation(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => ['business_profile' => '', 'directions' => []]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::SITE, 'version' => 1])->assertStatus(422)->assertJsonPath('error.code', 'strategy_incomplete');
        $d = $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => [
            'business_profile' => 'Xưởng may Hợp Phát', 'goals' => 'GEO + traffic',
            'directions' => [['name' => 'Kỹ thuật & sản xuất', 'goal' => 'GEO'], ['name' => 'Thời trang', 'goal' => 'Traffic'], ['name' => 'thời trang', 'goal' => 'dup']],
        ]])->assertOk()->json('draft');
        self::assertSame(1, $d['version']);
        self::assertCount(2, $d['body']['directions'], 'duplicate direction name dropped');
        self::assertNull($d['new_article_ratio'], 'ratio not configured by default');
        $act = $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::SITE, 'version' => 1])->assertOk()->json('active');
        $fashion = $act['body']['directions'][1]['id'];

        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'THỜI TRANG']])->assertStatus(422)->assertJsonPath('error.code', 'direction_duplicate');
        $v2 = $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Case Study B2B', 'goal' => 'Uy tín', 'origin' => 'generated'],
            'provenance' => ['source' => 'generate_direction', 'research' => [['source' => 'https://example.test/trend', 'at' => '2026-12-08']]]])->assertOk()->json('active');
        self::assertSame(2, $v2['version']);
        self::assertSame($fashion, $v2['body']['directions'][1]['id'], 'direction ids stable across revisions');
        $v3 = $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'pause', 'direction' => ['id' => $fashion]])->json('active');
        self::assertSame('paused', $v3['body']['directions'][1]['status']);
        $v4 = $this->api($key)->postJson($this->url('foundation', 'ratio'), ['site_id' => self::SITE, 'new_article_ratio' => 70])->json('active');
        self::assertSame([4, 70], [$v4['version'], $v4['new_article_ratio']]);

        $s = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json();
        self::assertSame([4, 3, 2, 1], array_column($s['history'], 'version'));
        self::assertSame(['active', 'superseded', 'superseded', 'superseded'], array_column($s['history'], 'status'), 'exactly one active revision');
        $ctx = $this->api($key)->getJson($this->url('foundation', 'agent-context', ['site_id' => self::SITE, 'direction_id' => $fashion]))->json('strategy');
        self::assertSame([4, 'paused'], [$ctx['strategy_version'], $ctx['selected_direction_status']]);
        self::assertCount(2, $ctx['directions'], 'only active directions in the compact context');

        // Another website has no strategy; a foreign website is refused.
        self::assertNull($this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::OTHER_SITE]))->json('active'));
        $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::FOREIGN_SITE]))->assertStatus(403);
    }


    public function test_master_strategy_topic_registry_survives_repeated_generate_and_confirm(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $db = DB::connection('omi_seo_ai');
        $ideas = ['Idea 1', 'Idea 2'];
        $active = fn (): array => $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active');
        $byName = static fn (array $s): array => array_column($s['body']['directions'], null, 'name');
        $v1 = $active();
        $product = $byName($v1)['Sản phẩm']['id'];
        $b2b = $byName($v1)['B2B']['id'];
        // Owner pauses one topic; a Keyword Audit run is pinned to the confirmed version (Keyword Foundation reference).
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'pause', 'direction' => ['id' => $b2b]])->assertOk();
        $row = $db->table('seo_site_foundations')->where('site_id', self::SITE)->first();
        $db->table('seo_site_foundations')->where('site_id', self::SITE)->update(['run_ref' => 'fnd_pinned_run', 'audit_strategy_version' => (int) $row->strategy_confirmed_version]);
        $confirmedVersion = (int) $row->strategy_confirmed_version;

        // Generate again (Agent proposal round 2): an existing topic by id with changed text, an existing one by name, two new.
        $round2 = [
            ['id' => $product, 'name' => 'Sản phẩm', 'goal' => 'REWRITTEN', 'content_ideas' => $ideas],
            ['name' => '  b2b ', 'goal' => 'dup by name', 'content_ideas' => $ideas],
            ['name' => 'Case Study', 'goal' => 'Uy tín', 'content_ideas' => $ideas],
            ['name' => 'Quy trình may', 'goal' => 'GEO', 'content_ideas' => $ideas],
        ];
        $saved = $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $round2])->assertOk();
        $saved->assertJsonPath('strategy_init.state', 'confirmed')->assertJsonPath('strategy_init.can_start_keyword_audit', true);
        self::assertSame('fnd_pinned_run', $db->table('seo_site_foundations')->where('site_id', self::SITE)->value('run_ref'), 'saving a proposal never detaches the Keyword Audit run');
        self::assertCount(2, $saved->json('strategy_init.draft.directions'), 'the confirmed orientation snapshot is not overwritten by a proposal');

        // Expansion waits for Keyword Foundation Apply + Verify (Prepare V2 rule); the registry is untouched meanwhile.
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');
        $this->markVerified();
        $r = $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])->assertOk();
        $r->assertJsonPath('strategy_init.state', 'confirmed')->assertJsonPath('topics.mode', 'additions');
        self::assertSame(['Case Study', 'Quy trình may'], array_column($r->json('topics.added'), 'name'));
        self::assertEqualsCanonicalizing([$product, $b2b], array_column($r->json('topics.already_in_registry'), 'id'));
        $v2 = $active();
        $dirs = $byName($v2);
        self::assertCount(4, $dirs);
        self::assertSame([$product, 'Traffic', 'active'], [$dirs['Sản phẩm']['id'], $dirs['Sản phẩm']['goal'], $dirs['Sản phẩm']['status']], 'existing topic kept unchanged, never replaced');
        self::assertSame([$b2b, 'paused'], [$dirs['B2B']['id'], $dirs['B2B']['status']], 'Owner pause is kept; nothing re-activated or re-created');
        self::assertSame(['active', 'active'], [$dirs['Case Study']['status'], $dirs['Quy trình may']['status']]);
        $fnd = $db->table('seo_site_foundations')->where('site_id', self::SITE)->first();
        self::assertSame(['fnd_pinned_run', $confirmedVersion, $confirmedVersion], [$fnd->run_ref, (int) $fnd->strategy_confirmed_version, (int) $fnd->audit_strategy_version], 'Keyword Foundation pin untouched');
        self::assertNotContains('strategy_revision_mismatch', (array) $r->json('reasons'));
        self::assertNull(json_decode((string) $fnd->orientation_draft, true)['proposed_additions'] ?? null, 'proposal consumed');
        // Planning reference: the agent context still resolves a topic id from before the additions.
        $ctx = $this->api($key)->getJson($this->url('foundation', 'agent-context', ['site_id' => self::SITE, 'direction_id' => $product]))->json('strategy');
        self::assertSame([(int) $v2['version'], 'active'], [$ctx['strategy_version'], $ctx['selected_direction_status']]);

        // Confirming the same set again (Desktop override payload) adds nothing and creates no revision.
        $again = $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $round2])->assertOk();
        self::assertSame([], $again->json('topics.added'));
        self::assertSame($v2['version'], $active()['version']);

        // Round 3: one more new topic; all earlier ids survive.
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => [['name' => 'Vải không dệt', 'goal' => 'Mở rộng', 'content_ideas' => $ideas]]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])->assertOk();
        $v3 = $active();
        foreach ($v2['body']['directions'] as $d) {
            self::assertSame($d, $byName($v3)[$d['name']], 'topic '.$d['name'].' byte-identical across revisions');
        }
        self::assertCount(5, $v3['body']['directions']);

        // A new topic still needs sample ideas; an over-limit batch is refused instead of truncating approved topics.
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => [['name' => 'Không ý tưởng', 'goal' => 'x']]])
            ->assertStatus(422);
        self::assertSame($v3['version'], $active()['version']);
        $batch = static fn (int $from, int $to): array => array_map(static fn (int $i): array => ['name' => 'Chủ đề '.$i, 'goal' => 'g', 'content_ideas' => $ideas], range($from, $to));
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $batch(1, 20)])->assertOk();
        $v4 = $active();
        self::assertCount(25, $v4['body']['directions']);
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $batch(21, 26)])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_topic_limit');
        self::assertSame($v4['version'], $active()['version']);
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề 99']])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề 98']])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề 97']])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề 96']])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề 95']])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề 94']])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_topic_limit');
        self::assertCount(30, $active()['body']['directions']);
    }

    public function test_first_orientation_confirm_keeps_topics_of_an_existing_strategy(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => [
            'business_profile' => 'Xưởng may', 'goals' => 'GEO',
            'directions' => [['name' => 'Legacy topic', 'goal' => 'Giữ'], ['name' => 'Sản phẩm', 'goal' => 'Bản cũ']],
        ]])->assertOk();
        $legacy = $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::SITE, 'version' => 1])->assertOk()->json('active');
        $ids = array_column($legacy['body']['directions'], 'id', 'name');

        $this->confirmOrientations($key);
        $dirs = array_column($this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active.body.directions'), null, 'name');
        self::assertCount(3, $dirs, 'Legacy topic + Sản phẩm (same name, kept) + B2B (new)');
        self::assertSame([$ids['Legacy topic'], 'active'], [$dirs['Legacy topic']['id'], $dirs['Legacy topic']['status']], 'not paused automatically');
        self::assertSame([$ids['Sản phẩm'], 'Bản cũ'], [$dirs['Sản phẩm']['id'], $dirs['Sản phẩm']['goal']], 'same-name topic keeps its id and content');
        self::assertSame('initialization', $dirs['B2B']['origin']);
    }

    private function topic(string $name, array $keywordIds, bool $locked = false): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('seo_topics')->insertGetId(['site_id' => self::SITE, 'name' => $name, 'source' => 'manual', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($keywordIds as $kw) {
            DB::connection('omi_seo_ai')->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $id, 'keyword_id' => $kw, 'source' => 'manual', 'is_locked' => $locked, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    // ---------------------------------------------------------------- helpers

    private function api(string $key): self
    {
        return $this->withHeader('Authorization', 'Bearer '.$key);
    }

    /** @param array<string, mixed> $query */
    private function url(string $workflow, string $action, array $query = []): string
    {
        return '/api/v1/external-agent/manager/workflows/'.$workflow.'/'.$action.($query !== [] ? '?'.http_build_query($query) : '');
    }

    /** @param list<int> $excluded */
    private function desktopKey(User $user, array $excluded = []): string
    {
        return app(ExternalAgentConnectionManager::class)->createDesktopManager('Desk '.uniqid(), (int) $user->id, excludedSiteIds: $excluded)['raw_key'];
    }

    /** @param array<string, string> $meta */
    private function article(string $title, int $site = self::SITE, string $status = 'published', string $language = 'vi', array $meta = [], string $body = '<p>body</p>'): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('articles')->insertGetId([
            'site_id' => $site, 'title' => $title, 'slug' => \Illuminate\Support\Str::slug($title), 'body' => $body, 'status' => $status,
            'language' => $language, 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($meta as $k => $v) {
            DB::connection('omi_seo_ai')->table('article_meta')->insert(['article_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
        }

        return $id;
    }

    private function keyword(string $phrase, ?int $volume = null, int $site = self::SITE): int
    {
        $id = (int) DB::connection('omi_seo_ai')->table('keywords')->insertGetId(['phrase' => $phrase, 'type' => 'keyword', 'inventory_site_id' => $site, 'created_at' => now(), 'updated_at' => now()]);
        if ($volume !== null) {
            $this->keywordMeta($id, 'site.'.$site.'.search_volume', (string) $volume);
        }

        return $id;
    }

    private function keywordMeta(int $keywordId, string $key, string $value): void
    {
        DB::connection('omi_seo_ai')->table('keyword_meta')->insert(['keyword_id' => $keywordId, 'meta_key' => $key, 'meta_value' => $value]);
    }

    private function linkMap(int $sourceId, ?int $targetId, ?string $url): void
    {
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert(['source_article_id' => $sourceId, 'target_article_id' => $targetId, 'target_external_url' => $url, 'link_type' => 'internal', 'status' => 'active']);
    }

    private function project(string $status, bool $archived = false): SeoProject
    {
        $p = new SeoProject;
        $p->forceFill(['user_id' => $this->owner->id, 'name' => 'P '.$status, 'status' => $status, 'month' => '2026-11-01', 'archived_at' => $archived ? now() : null, 'kind' => $archived ? SeoProject::KIND_ARCHIVE : null])->save();

        return $p;
    }

    private function task(SeoProject $project, ?int $articleId, string $status, ?string $keyword = null): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            'project_id' => $project->id, 'site_id' => self::SITE, 'article_id' => $articleId, 'type' => $articleId ? 'rewrite' : 'create',
            'status' => $status, 'keyword' => $keyword, 'source_key' => uniqid('t', true), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $name, string $role, ?int $parentId = null): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => strtolower($name).'-'.uniqid('', true).'@example.test',
            'password' => Hash::make('password'),
            'role' => $role,
            'status' => User::STATUS_NORMAL,
            'parent_id' => $parentId,
        ]);
    }

    private function runMigration(): void
    {
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_07_100000_create_native_manager_content_planning_tables.php')->up();
    }

    private function bootCoreSchema(): void
    {
        foreach (['external_agent_connections', 'sites', 'users'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role')->default(User::ROLE_OWNER);
            $table->string('status')->default(User::STATUS_NORMAL);
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->text('settings')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::dropIfExists('user_meta');
        Schema::create('user_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('subscription_id')->nullable();
            $table->string('domain');
            $table->string('status')->default('active');
            $table->boolean('ssl')->default(true);
            $table->boolean('h1_is_anchor')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::dropIfExists('site_meta');
        Schema::create('site_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });
        Schema::dropIfExists('industry_context_profiles');
        Schema::create('industry_context_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('key')->index();
            $table->unsignedBigInteger('account_owner_id')->nullable()->index();
            $table->string('name');
            $table->string('type', 16)->default('core');
            $table->string('schema_version', 16)->default('1.0');
            $table->json('context_json');
            $table->unsignedBigInteger('source_core_id')->nullable();
            $table->char('source_core_hash', 64)->nullable();
            $table->boolean('is_active')->default(false)->index();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
        Schema::create('external_agent_connections', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('account_owner_id')->nullable();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->string('name', 120);
            $table->string('key_prefix', 64)->nullable();
            $table->string('key_hash', 128)->nullable();
            $table->json('scopes')->nullable();
            $table->string('status', 32)->default('active');
            $table->timestamp('key_revoked_at')->nullable();
            $table->timestamp('last_connected_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        (require base_path('database/migrations/2026_12_06_100000_add_manager_scope_to_external_agent_connections.php'))->up();
    }

    private function bootSeoSchema(): void
    {
        $s = Schema::connection('omi_seo_ai');
        foreach (['seo_internal_link_requirements', 'seo_content_plan_items', 'seo_content_plans', 'seo_content_quarantines', 'seo_content_project_suggestion_decisions',
            'seo_content_project_item_origins', 'seo_content_project_planner_runs', 'seo_project_archive_items', 'seo_project_archives', 'seo_project_run_items', 'seo_project_tasks', 'seo_projects', 'seo_link_maps', 'keyword_meta', 'keywords',
            'seo_article_profiles', 'article_meta', 'articles'] as $t) {
            $s->dropIfExists($t);
        }
        $s->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->longText('body')->nullable();
            $t->string('status', 32)->nullable();
            $t->string('language', 16)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $s->create('seo_article_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->decimal('seo_score', 5, 2)->nullable();
            $t->integer('internal_link_count')->nullable();
            $t->timestamps();
        });
        $s->create('keywords', function (Blueprint $t): void {
            $t->id();
            $t->string('phrase');
            $t->string('type', 32)->nullable();
            $t->unsignedBigInteger('inventory_site_id')->nullable(); // test-only inventory marker (see stub)
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('keyword_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('keyword_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $s->create('seo_link_maps', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->unsignedBigInteger('target_article_id')->nullable();
            $t->string('target_external_url', 2000)->nullable();
            $t->unsignedBigInteger('keyword_id')->nullable();
            $t->string('anchor_text', 500)->nullable();
            $t->string('link_type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->timestamps();
        });
        $s->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status', 32)->nullable();
            $t->string('kind', 32)->nullable();
            $t->text('description')->nullable();
            $t->date('month')->nullable();
            $t->integer('total_tasks')->default(0);
            $t->unsignedBigInteger('source_draft_project_id')->nullable();
            $t->text('meta')->nullable();
            $t->text('settings')->nullable();
            $t->boolean('auto_generate')->default(false);
            $t->timestamp('archived_at')->nullable();
            $t->unsignedBigInteger('archived_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('source_key', 191)->nullable()->unique();
            $t->string('type', 32)->nullable();
            $t->string('post_type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->string('source_content', 500)->nullable();
            $t->string('keyword', 500)->nullable();
            $t->string('title', 500)->nullable();
            $t->text('description')->nullable();
            $t->text('secondary_description')->nullable();
            $t->string('rewrite_mode', 32)->nullable();
            $t->text('rewrite_notes')->nullable();
            $t->string('loai_san_pham', 500)->nullable();
            $t->integer('sort_order')->nullable();
            $t->date('target_date')->nullable();
            $t->date('planning_month')->nullable();
            $t->timestamp('planning_reviewed_at')->nullable();
            $t->unsignedBigInteger('planning_reviewed_by')->nullable();
            $t->unsignedBigInteger('archived_from_project_id')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->text('meta')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $s->create('seo_content_project_item_origins', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('planner_run_id')->nullable();
            $t->unsignedBigInteger('project_task_id');
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_article_id')->nullable();
            $t->text('source_finding_ids')->nullable();
            $t->text('reason_codes')->nullable();
            $t->string('source_fingerprint', 64)->nullable();
            $t->timestamp('created_at')->nullable();
        });
        $s->create('seo_content_project_planner_runs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('source_type', 64);
            $t->unsignedInteger('requested_quantity')->default(0);
            $t->text('configuration_snapshot')->nullable();
            $t->text('result_summary')->nullable();
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->string('execution_ref', 191)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        foreach (['2026_07_13_100000_create_seo_project_archives_tables.php', '2026_07_24_140000_extend_seo_project_archives_for_project_unit.php'] as $m) {
            (require dirname(__DIR__, 2).'/database/migrations/'.$m)->up();
        }
        $s->create('seo_project_run_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('task_id');
        });
        $s->create('seo_content_project_suggestion_decisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('source_type', 64);
            $t->string('decision', 32);
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('source_fingerprint', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        $this->runMigration();
        $this->bootPlanV2Schema();
    }

    private function bootPlanV2Schema(): void
    {
        $s = Schema::connection('omi_seo_ai');
        foreach (['seo_quick_fix_items', 'seo_quick_fix_runs', 'seo_object_assessments', 'seo_topics', 'seo_topic_keywords', 'seo_keyword_groups', 'seo_keyword_group_keywords',
            'publishing_article_states', 'seo_article_index_health', 'seo_faqs'] as $t) {
            $s->dropIfExists($t);
        }
        $s->table('keywords', function (Blueprint $t): void {
            $t->string('source', 32)->nullable();
            $t->string('review_status', 32)->nullable();
        });
        $s->create('seo_topics', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('name');
            $t->string('source', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->boolean('is_locked')->default(false);
            $t->boolean('mcp_excluded')->default(false);
            $t->unsignedBigInteger('keyword_group_id')->nullable();
            $t->timestamps();
        });
        $s->create('seo_topic_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('topic_id');
            $t->unsignedBigInteger('keyword_id');
            $t->string('source', 32)->nullable();
            $t->boolean('is_seed')->default(false);
            $t->boolean('is_locked')->default(false);
            $t->decimal('confidence', 5, 2)->nullable();
            $t->timestamps();
        });
        $s->create('seo_keyword_groups', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->string('name');
            $t->string('source', 32)->nullable();
            $t->unsignedBigInteger('representative_keyword_id')->nullable();
            $t->boolean('is_locked')->default(false);
            $t->timestamps();
        });
        $s->create('seo_keyword_group_keywords', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('group_id');
            $t->unsignedBigInteger('keyword_id');
            $t->string('source', 32)->nullable();
            $t->string('language', 16)->nullable();
            $t->timestamps();
        });
        $s->create('publishing_article_states', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('platform', 32)->nullable();
            $t->string('publication_status', 32)->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
        });
        $s->create('seo_article_index_health', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('site_id');
            $t->string('current_status', 32)->nullable();
            $t->timestamp('last_checked_at')->nullable();
            $t->timestamp('last_indexed_at')->nullable();
            $t->timestamps();
        });
        $s->create('seo_faqs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->text('question')->nullable();
            $t->timestamps();
        });
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_08_100000_create_native_manager_plan_v2_tables.php')->up();
        foreach (['seo_master_strategies', 'seo_foundation_ledger', 'seo_site_foundations'] as $t) {
            $s->dropIfExists($t);
        }
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_100000_create_native_manager_foundation_tables.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_08_200000_foundation_rc2_methodology.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_080000_foundation_two_stage.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_120000_foundation_industry_step0.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_14_090000_foundation_group_site_directions.php')->up();
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_14_120000_foundation_group_direction_criteria.php')->up();
        Schema::connection('omi_seo_ai')->dropIfExists('seo_industry_skill_catalogs');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_09_180000_industry_skill_catalog.php')->up();
        Schema::connection('omi_seo_ai')->dropIfExists('seo_website_direction_versions');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_20_090100_create_website_direction_versions.php')->up();
        Schema::connection('omi_seo_ai')->dropIfExists('seo_task_keyword_claims');
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_26_100000_wave3_prepare_planning_guards.php')->up();
    }

    /** Step 0: bind + 4 branches + semantic Catalog active + Manager confirm before Strategy orientations. */
    private function confirmIndustry(string $apiKey, int $siteId = self::SITE, string $industryKey = 'bags'): void
    {
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $ownerId = (int) $this->owner->id;
        $mgr = app(\App\IndustryContext\IndustryContextProfileManager::class);
        if (! \App\Models\IndustryContextProfile::query()->where('key', $industryKey)->where('account_owner_id', $ownerId)->where('type', 'core')->where('is_active', true)->exists()) {
            $mgr->createInitial($industryKey, 'Bags Industry', $context, null, $ownerId);
        }
        $this->ensureAuxiliaryActive($industryKey, $ownerId);
        $this->ensureSemanticCatalogActive($industryKey, $ownerId);
        $this->api($apiKey)->postJson($this->url('industry', 'bind-site'), [
            'site_id' => $siteId,
            'key' => $industryKey,
        ])->assertOk();
        $this->api($apiKey)->postJson($this->url('industry', 'confirm-site'), [
            'site_id' => $siteId,
        ])->assertOk()->assertJsonPath('ready', true)->assertJsonPath('step0_ready', true);
    }

    private function ensureSemanticCatalogActive(string $industryKey, int $ownerId, int $actorId = 1): void
    {
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class);
        if ($svc->active($industryKey, $ownerId) !== null && $svc->isSemanticCatalog($svc->active($industryKey, $ownerId))) {
            return;
        }
        $draft = $svc->saveDraft($industryKey, $ownerId, [
            'schema_version' => \Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic',
            'nodes' => [[
                'id' => 'node_fixture',
                'name' => 'Fixture territory',
                'description' => 'Semantic fixture for Step 0',
                'topics' => [],
                'provenance' => ['sources' => ['core'], 'classification' => ['core']],
            ]],
        ], $actorId, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $svc->activate($industryKey, (int) $draft['catalog_revision'], $ownerId, $actorId);
    }

    private function ensureAuxiliaryActive(string $industryKey, int $ownerId): void
    {
        $mgr = app(\App\IndustryContext\IndustryContextProfileManager::class);
        $discovery = [
            'schema_version' => '1.0',
            'items' => [[
                'id' => 'd1',
                'topic' => 'Fixture discovery',
                'keywords' => ['balo'],
                'attention_reason' => 'fixture',
                'bridge' => ['refs' => ['identity.context_name']],
            ]],
        ];
        $breakout = [
            'schema_version' => '1.0',
            'items' => [[
                'id' => 'b1',
                'topic' => 'Fixture breakout',
                'attention_angle' => 'fixture',
                'possible_bridges' => [['refs' => ['offerings.product_families']]],
                'keywords' => ['balo'],
            ]],
        ];
        $match = \App\IndustryContext\IndustryAuxiliarySchema::template('match');
        $match['taxonomy']['products'] = [['canonical' => 'balo', 'aliases' => ['backpack'], 'match_mode' => 'phrase']];
        foreach ([
            'discovery' => $discovery,
            'breakout' => $breakout,
            'match' => $match,
        ] as $type => $payload) {
            if ($mgr->active($industryKey, $type, $ownerId) !== null) {
                continue;
            }
            $rev = $mgr->createAuxiliaryRevision($industryKey, $type, $payload, null, $ownerId);
            $mgr->activate($rev);
        }
    }

    /** Step 2 gate: confirm Website Direction (overall + 5 criteria) for all sites in the industry cluster. */
    private function confirmClusterWebsiteDirections(string $key, string $industryKey = 'bags'): void
    {
        $context = $this->api($key)->getJson($this->url('industry', 'direction-context', ['key' => $industryKey]))->assertOk();
        $sites = (array) ($context->json('sites') ?? []);
        $items = [];
        foreach ($sites as $s) {
            $sid = (int) ($s['site_id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $items[] = [
                'site_id' => $sid,
                'direction' => "Định hướng tổng thể cho site {$sid} trong cụm {$industryKey}.",
                'criteria' => [
                    ['id' => 'core', 'direction' => "Chủ lực site {$sid}.", 'weight' => 35],
                    ['id' => 'geo', 'direction' => "GEO site {$sid}.", 'weight' => 25],
                    ['id' => 'traffic', 'direction' => "Traffic site {$sid}.", 'weight' => 15],
                    ['id' => 'engagement', 'direction' => "Tương tác site {$sid}.", 'weight' => 15],
                    ['id' => 'expansion', 'direction' => "Mở rộng site {$sid}.", 'weight' => 10],
                ],
            ];
        }
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), [
            'key' => $industryKey,
            'items' => $items,
        ])->assertOk();
    }

    /** Step 1 gate: confirm orientations (activates Master Strategy) before Keyword Audit start. */
    /** Keyword Foundation applied and verified for the website (what the verify step writes). */
    private function markVerified(int $siteId = self::SITE): void
    {
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', $siteId)->update(['unlocked_at' => now(), 'verified_at' => now(), 'state' => 'ready']);
    }

    public function test_strategy_expansion_waits_for_keyword_foundation_apply_and_verify_on_every_path(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $db = DB::connection('omi_seo_ai');
        $before = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk()->json('active');
        $ids = array_column($before['body']['directions'], 'id');
        $versions = $db->table('seo_master_strategies')->where('site_id', self::SITE)->count();

        // 1. + Thêm chủ đề (direction add)
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề mới']])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');
        // 2. Đề xuất bổ sung → xác nhận (orientation-confirm on a confirmed registry)
        $ideas = ['1', '2', '3', '4', '5'];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => [['name' => 'Chủ đề bổ sung', 'goal' => 'GEO', 'content_ideas' => $ideas]]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');
        // 3. A saved draft revision that adds topics cannot be activated either.
        $body = $before['body'];
        $body['directions'][] = ['name' => 'Chủ đề qua bản nháp', 'goal' => 'Traffic'];
        $draft = $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => $body])->assertOk()->json('draft');
        $this->api($key)->postJson($this->url('foundation', 'strategy-activate'), ['site_id' => self::SITE, 'version' => $draft['version']])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');
        // Nothing changed in the registry; editing an existing topic is not an expansion.
        $after = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active');
        self::assertSame($ids, array_column($after['body']['directions'], 'id'));
        self::assertSame($before['version'], $after['version']);
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'pause', 'direction' => ['id' => $ids[0]]])->assertOk();
        self::assertSame($versions + 2, $db->table('seo_master_strategies')->where('site_id', self::SITE)->count(), 'one draft saved, one pause revision; no expansion');

        // After Apply + Verify the same paths add topics only, keeping approved topic ids.
        $this->markVerified();
        $added = $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề mới']])->assertOk()->json('active');
        self::assertSame($ids, array_slice(array_column($added['body']['directions'], 'id'), 0, count($ids)));
        self::assertSame('Chủ đề mới', end($added['body']['directions'])['name']);
    }

    /** 2026-12-31: a keyword survey left drafts that only said "Topic mới đề xuất: 0 nhóm." and asked the Manager to approve them. */
    public function test_a_draft_exists_only_when_there_is_something_to_approve(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $db = DB::connection('omi_seo_ai');
        $rows = fn (): int => $db->table('seo_master_strategies')->where('site_id', self::SITE)->count();
        $read = fn (): array => $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk()->json();
        $save = fn (array $body, array $more = []) => $this->api($key)->postJson($this->url('foundation', 'strategy-save'), ['site_id' => self::SITE, 'body' => $body] + $more)->assertOk();
        $close = fn (int $version, int $site = self::SITE) => $this->api($key)->postJson($this->url('foundation', 'strategy-close-draft'), ['site_id' => $site, 'version' => $version]);
        $active = $read()['active'];
        $survey = ['foundation_summary' => 'Topic mới đề xuất: 0 nhóm.'] + $active['body'];
        $source = ['provenance' => ['source' => 'agent_post_audit_twostage']];

        $save($survey, $source)->assertJsonPath('unchanged', true)->assertJsonPath('draft', null);
        self::assertSame(1, $rows(), 'a summary alone creates no revision');
        // Saving a topic as it is (or pausing nothing) is no new revision either.
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'update', 'direction' => ['id' => $active['body']['directions'][0]['id']]])->assertOk()->assertJsonPath('active.version', $active['version']);
        self::assertSame(1, $rows());

        // A real change still waits for the Manager, and a survey never replaces it.
        $body = $active['body'];
        $body['directions'][0]['goal'] = 'Mục tiêu mới';
        $draft = $save($body)->assertJsonPath('unchanged', false)->json('draft');
        self::assertTrue($draft['has_changes']);
        $save($survey, $source)->assertJsonPath('unchanged', true);
        self::assertSame('Mục tiêu mới', $read()['draft']['body']['directions'][0]['goal']);
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('strategy.draft_has_changes', true);
        $close($draft['version'])->assertStatus(422)->assertJsonPath('error.code', 'strategy_draft_has_changes');

        // The Manager takes the change back: nothing to approve, and only then the draft can be closed.
        self::assertFalse($save($active['body'])->json('draft.has_changes'));
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('strategy.draft_has_changes', false);
        $close($active['version'])->assertStatus(422)->assertJsonPath('error.code', 'strategy_not_draft');
        $close($draft['version'], self::FOREIGN_SITE)->assertStatus(403);
        $close($draft['version'])->assertOk()->assertJsonPath('closed.status', 'withdrawn');
        $after = $read();
        self::assertNull($after['draft']);
        self::assertSame($active['version'], $after['active']['version']);
        self::assertSame($active['body'], $after['active']['body']);
    }

    /** FlaUI P1 (2026-12-21): the expansion condition is a business rule, not the advisory/enforce Growth gate. */
    public function test_strategy_expansion_needs_verify_even_with_foundation_gate_off(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        config(['seo-ops.foundation_gate' => false]);
        $status = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk();
        // Gate permission and business completion are reported apart.
        $status->assertJsonPath('gate', false)->assertJsonPath('unlocked', true)
            ->assertJsonPath('keyword_foundation_verified', false)
            ->assertJsonPath('strategy_expansion.allowed', false)
            ->assertJsonPath('strategy_expansion.registry_confirmed', true)
            ->assertJsonPath('strategy_expansion.reasons', ['keyword_foundation_not_verified']);
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề mới']])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => [['name' => 'Chủ đề bổ sung', 'goal' => 'GEO', 'content_ideas' => ['1', '2', '3', '4', '5']]]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');
        // A leftover unlocked_at without a Verify marker is not a verification either.
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->update(['unlocked_at' => now(), 'verified_at' => null]);
        config(['seo-ops.foundation_gate' => true]);
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề mới']])
            ->assertStatus(422)->assertJsonPath('error.code', 'strategy_expansion_locked');

        // Verified: allowed with the gate on and off.
        $this->markVerified();
        config(['seo-ops.foundation_gate' => false]);
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk()
            ->assertJsonPath('keyword_foundation_verified', true)->assertJsonPath('strategy_expansion.allowed', true);
        $this->api($key)->postJson($this->url('foundation', 'direction'), ['site_id' => self::SITE, 'op' => 'add', 'direction' => ['name' => 'Chủ đề mới']])->assertOk();
    }

    private function confirmOrientations(string $key, int $siteId = self::SITE): void
    {
        $this->confirmIndustry($key, $siteId);
        $this->confirmClusterWebsiteDirections($key, 'bags');
        $ideas = ['Idea 1', 'Idea 2', 'Idea 3', 'Idea 4', 'Idea 5'];
        $directions = [
            ['name' => 'Sản phẩm', 'goal' => 'Traffic', 'objective' => 'Traffic', 'audience' => 'B2C', 'content_scope' => 'SP', 'reason' => 'core', 'content_ideas' => $ideas, 'selected' => true],
            ['name' => 'B2B', 'goal' => 'Conversion', 'objective' => 'Conversion', 'audience' => 'Doanh nghiệp', 'content_scope' => 'Sỉ', 'reason' => 'fit', 'content_ideas' => $ideas, 'selected' => true],
        ];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => $siteId,
            'directions' => $directions,
        ])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), [
            'site_id' => $siteId,
            'directions' => $directions,
        ])->assertOk()->assertJsonPath('strategy_init.state', 'confirmed')->assertJsonPath('strategy_init.can_start_keyword_audit', true);
    }

    public function test_missing_or_filler_content_ideas_are_reported_and_stored_as_sent(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE);
        $this->confirmClusterWebsiteDirections($key, 'bags');
        $full = ['Cách chọn balo', 'Bảng size balo', 'Vệ sinh balo', 'Balo cho bé lớp 1', 'So sánh vải dù và polyester'];
        $padded = ['Quy trình đặt sỉ', 'Ý tưởng bổ sung cho hướng B2B', 'Ý tưởng bổ sung cho hướng B2B', 'quy trình  đặt sỉ', 'B2B'];
        $directions = [
            ['name' => 'Sản phẩm', 'goal' => 'Traffic', 'content_ideas' => $full],
            ['name' => 'B2B', 'goal' => 'Conversion', 'content_ideas' => $padded],
            ['name' => 'Trống', 'goal' => 'GEO', 'content_ideas' => []],
            ['name' => 'Không chọn', 'goal' => 'GEO', 'content_ideas' => [], 'selected' => false],
        ];
        $init = $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $directions])->assertOk()->json('strategy_init');
        self::assertSame([$full, $padded, [], []], array_column($init['draft']['directions'], 'content_ideas'), 'stored as sent, nothing added or removed');
        self::assertSame([['B2B', 1, ['ideas_missing', 'ideas_filler'], 4], ['Trống', 0, ['ideas_missing'], 0]], array_map(static fn (array $w): array => [$w['direction'], $w['usable'], $w['codes'], count($w['filler'])], $init['idea_warnings']));
        self::assertStringContainsString('1/5', $init['idea_warnings'][0]['message']);
        self::assertArrayNotHasKey('idea_warnings', $init['draft'], 'computed on read, never stored');

        // A warning only: a padded topic can still be confirmed; one without any idea is refused as before.
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $directions])->assertStatus(422);
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => array_slice($directions, 0, 2)])->assertOk();
        $before = DB::connection('omi_seo_ai')->table('seo_master_strategies')->where('site_id', self::SITE)->orderBy('id')->get()->toJson();
        $active = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk()->json('active');
        self::assertSame($padded, $active['body']['directions'][1]['content_ideas']);
        self::assertSame(['B2B'], array_column($active['idea_warnings'], 'direction'));
        self::assertSame($active['body']['directions'][1]['id'], $active['idea_warnings'][0]['direction_id']);
        self::assertSame($before, DB::connection('omi_seo_ai')->table('seo_master_strategies')->where('site_id', self::SITE)->orderBy('id')->get()->toJson(), 'reading a strategy changes no stored data');
    }

    public function test_filler_ideas_are_told_from_real_ones(): void
    {
        $filler = ['Ý tưởng bổ sung cho hướng Balo học sinh', 'Ý TƯỞNG BỔ SUNG CHO HƯỚNG', 'Ý tưởng 3', 'Idea 2', '...', 'TBD'];
        $real = ['Ý tưởng quà tặng 20/11', 'Ý tưởng phối đồ với balo', '10 mẫu balo quà tặng', 'Hướng dẫn bổ sung ngăn laptop'];
        $w = \Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService::ideaWarnings([['name' => 'X', 'content_ideas' => array_merge($filler, $real)]]);
        self::assertSame([4, $filler], [$w[0]['usable'], $w[0]['filler']]);
    }

    public function test_rc2_focus_only_keyword_without_link_maps_is_in_foundation_batch(): void
    {
        $this->app->instance(
            \Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class,
            $this->dictionaryInventoryStub(static fn (): \Illuminate\Database\Eloquent\Builder => Keyword::query()
                ->where('keywords.inventory_site_id', self::SITE)
                ->whereHas('linkMaps', static fn ($q) => $q->whereNotNull('source_article_id'))),
        );
        $linked = $this->keyword('balo có link');
        $source = $this->article('Nguồn link');
        DB::connection('omi_seo_ai')->table('seo_link_maps')->insert(['source_article_id' => $source, 'keyword_id' => $linked, 'link_type' => 'internal', 'status' => 'active']);
        $focusOnly = $this->keyword('focus không link');
        $focusArticle = $this->article('Trang focus');
        $this->keywordMeta($focusOnly, 'site.'.self::SITE.'.main_article_id', (string) $focusArticle);

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $refs = array_column($this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 10])->json('items'), 'ref');
        self::assertContains('keyword:'.$focusOnly, $refs);
        self::assertContains('keyword:'.$linked, $refs);
    }

    public function test_rc2_tag_only_keep_is_evaluated_and_does_not_block_verify_decisions(): void
    {
        $kw = $this->keyword('balo tag only');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep', 'semantic_tags' => ['balo']],
        ]])->assertJsonPath('results.0.state', 'evaluated');
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertTrue($v['checks']['decisions_made']);
    }

    public function test_rc2_directions_only_do_not_create_actionable_proposed_blocker(): void
    {
        $kw = $this->keyword('kw hướng');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $dir = (string) $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active.body.directions.0.id');
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep', 'directions' => [$dir]],
        ]])->assertJsonPath('results.0.state', 'evaluated');
        self::assertSame(0, app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->status(self::SITE)['coverage']['by_state']['proposed'] ?? 0);
    }

    public function test_k19_agent_new_topic_is_not_decidable_and_creates_no_topic(): void
    {
        $this->app->instance(\Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicManualCreateService::class, new class
        {
            public function create(int $siteId, string $phrase): array
            {
                $name = \Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicNaming::canonicalName($phrase);
                $existing = DB::connection('omi_seo_ai')->table('seo_topics')->where('site_id', $siteId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
                if ($existing) {
                    return ['ok' => true, 'topic_id' => (int) $existing, 'topic_name' => $name, 'reused' => true, 'reconcile' => null, 'error' => null];
                }
                $id = (int) DB::connection('omi_seo_ai')->table('seo_topics')->insertGetId([
                    'site_id' => $siteId, 'name' => $name, 'source' => 'manual', 'status' => 'active', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return ['ok' => true, 'topic_id' => $id, 'topic_name' => $name, 'reused' => false, 'reconcile' => null, 'error' => null];
            }
        });
        $kw = $this->keyword('từ khóa chủ đề mới');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep', 'new_topic' => 'Balo du lịch'],
        ]])->assertJsonPath('results.0.state', 'proposed');
        // K19 + KF V5.2 Manager Review: New Topic is manual only — an Agent new_topic is not a decidable proposal and does
        // not block the verify gate; no Topic is created from it.
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'new_topic', 'approve' => true])
            ->assertStatus(422)->assertJsonPath('error.code', 'review_category_not_decidable');
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$kw], 'approve' => true])->assertJsonPath('changed', 0);
        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->json();
        self::assertTrue($v['checks']['decisions_made']);
        $topicName = \Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicNaming::canonicalName('Balo du lịch');
        self::assertNull(DB::connection('omi_seo_ai')->table('seo_topics')->where('site_id', self::SITE)->where('name', $topicName)->value('id'));
    }

    public function test_step0_blocks_orientation_until_industry_confirmed(): void
    {
        $key = $this->desktopKey($this->manager);
        $ideas = ['Idea 1', 'Idea 2', 'Idea 3', 'Idea 4', 'Idea 5'];
        $directions = [
            ['name' => 'Sản phẩm', 'goal' => 'Traffic', 'objective' => 'Traffic', 'audience' => 'B2C', 'content_scope' => 'SP', 'reason' => 'core', 'content_ideas' => $ideas, 'selected' => true],
        ];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => self::SITE,
            'directions' => $directions,
        ])->assertStatus(423)->assertJsonPath('error.code', 'industry_step_zero_required');

        $this->confirmIndustry($key);
        $st = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($st->json('industry_init.ready'));
        self::assertTrue($st->json('industry_init.step0_ready'));
        self::assertTrue($st->json('industry_init.catalog_ready'));
        self::assertFalse($st->json('industry_init.cluster_direction_ready'));
        self::assertFalse($st->json('strategy_init.can_start_orientations'));
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => self::SITE,
            'directions' => $directions,
        ])->assertStatus(423)->assertJsonPath('error.code', 'website_direction_cluster_required');

        $this->confirmClusterWebsiteDirections($key, 'bags');
        $st2 = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($st2->json('industry_init.cluster_direction_ready'));
        self::assertTrue($st2->json('strategy_init.can_start_orientations'));
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), [
            'site_id' => self::SITE,
            'directions' => $directions,
        ])->assertOk();
    }

    public function test_group_directions_are_group_scoped_confirmed_and_exposed_to_strategy_only_for_the_site(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE, 'bags');
        $this->confirmIndustry($key, self::OTHER_SITE, 'bags');

        $context = $this->api($key)->getJson($this->url('industry', 'direction-context', ['key' => 'bags']))->assertOk();
        self::assertSame([self::SITE, self::OTHER_SITE], collect($context->json('sites'))->pluck('site_id')->sort()->values()->all());

        $items = [
            ['site_id' => self::SITE, 'direction' => 'Phát triển thương hiệu và năng lực tổng thể của hệ sinh thái balo.'],
            ['site_id' => self::OTHER_SITE, 'direction' => 'Tập trung nhu cầu balo chuyên biệt của khách hàng phụ trợ.'],
        ];
        $this->api($key)->postJson($this->url('industry', 'direction-draft-save'), ['key' => 'bags', 'items' => $items])->assertOk();
        self::assertNull($this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->json('confirmed_group_direction'));
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $items])->assertOk();
        self::assertSame($items[0]['direction'], $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->json('confirmed_group_direction'));
        self::assertSame($items[1]['direction'], $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::OTHER_SITE]))->json('confirmed_group_direction'));

        $before = DB::connection('omi_seo_ai')->table('seo_master_strategies')->count();
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $items])->assertOk();
        self::assertSame($before, DB::connection('omi_seo_ai')->table('seo_master_strategies')->count(), 'direction confirmation never regenerates Master Strategy');

        // Report-first summary: counts + statuses + confirmed directions, no revision bodies or site context.
        $summary = $this->api($key)->getJson($this->url('industry', 'summary', ['key' => 'bags']))->assertOk();
        self::assertTrue($summary->json('available'));
        self::assertSame('bags', $summary->json('key'));
        self::assertTrue($summary->json('completeness.complete'));
        self::assertTrue($summary->json('skill_catalog.semantic_ready'));
        self::assertGreaterThan(0, $summary->json('skill_catalog.node_count'));
        self::assertSame($summary->json('skill_catalog.node_count'), count($summary->json('skill_catalog.nodes')));
        self::assertIsArray($summary->json('branches.discovery.stats'));
        self::assertArrayNotHasKey('revisions', $summary->json('branches.core'));
        self::assertSame([self::SITE, self::OTHER_SITE], collect($summary->json('sites'))->pluck('site_id')->sort()->values()->all());
        $bySite = collect($summary->json('sites'))->keyBy('site_id');
        self::assertSame($items[0]['direction'], $bySite[self::SITE]['direction']);
        self::assertNotNull($bySite[self::SITE]['direction_confirmed_at']);
        self::assertTrue($bySite[self::SITE]['step0_ready']);
        self::assertSame('bags', $this->api($key)->getJson($this->url('industry', 'summary'))->assertOk()->json('key'), 'key defaults to the bound Industry');
        self::assertNull($bySite[self::SITE]['criteria'], 'legacy 1-sentence rows do not fabricate 5 criteria weights');
    }

    public function test_website_direction_versions_keep_history_and_never_recreate_approved_topics(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE, 'bags');
        $this->confirmIndustry($key, self::OTHER_SITE, 'bags');
        $criteria = [
            ['id' => 'core', 'direction' => 'Sản phẩm chủ lực balo may theo yêu cầu.', 'weight' => 35],
            ['id' => 'geo', 'direction' => 'Chuyên môn sản xuất toàn ngành để AI trích dẫn.', 'weight' => 25],
            ['id' => 'traffic', 'direction' => 'Mở rộng truy cập tự nhiên nhóm doanh nghiệp.', 'weight' => 15],
            ['id' => 'engagement', 'direction' => 'Hướng dẫn chọn chất liệu và quy trình đặt may.', 'weight' => 15],
            ['id' => 'expansion', 'direction' => 'Phát triển dòng balo thông minh và phụ kiện.', 'weight' => 10],
        ];
        $v1 = [
            ['site_id' => self::SITE, 'direction' => 'Định hướng v1 cho website chính.', 'criteria' => $criteria, 'period_priorities' => ['Ưu tiên quý: balo doanh nghiệp', ' '], 'depends_on_gaps' => ['pricing/unknown']],
            ['site_id' => self::OTHER_SITE, 'direction' => 'Định hướng v1 cho website phụ.', 'criteria' => $criteria],
        ];
        $confirm = $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $v1])->assertOk();
        $bySite = collect($confirm->json('confirmed'))->keyBy('site_id');
        self::assertSame(1, $bySite[self::SITE]['version']);
        self::assertTrue($bySite[self::SITE]['version_created']);
        self::assertSame(['Ưu tiên quý: balo doanh nghiệp'], $bySite[self::SITE]['period_priorities']);
        self::assertSame([], $bySite[self::SITE]['depends_on_gaps'], 'gap ids are only accepted from the snapshot the direction is confirmed on');

        // Approved topics on top of direction v1.
        $dirs = [
            ['name' => 'Balo doanh nghiệp', 'goal' => 'B2B', 'content_ideas' => ['1', '2', '3', '4', '5'], 'depends_on_gaps' => ['products_pricing/oem-price', 'not a gap id']],
            ['name' => 'Balo học sinh', 'goal' => 'Retail', 'content_ideas' => ['1', '2', '3', '4', '5']],
        ];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $dirs])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $dirs])->assertOk();
        $before = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk();
        $topicIds = collect($before->json('active.body.directions'))->pluck('id')->all();
        $strategyRows = DB::connection('omi_seo_ai')->table('seo_master_strategies')->count();

        // Same content again: no new version.
        $again = $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $v1])->assertOk();
        self::assertFalse(collect($again->json('confirmed'))->keyBy('site_id')[self::SITE]['version_created']);
        self::assertSame(1, DB::connection('omi_seo_ai')->table('seo_website_direction_versions')->where('site_id', self::SITE)->count());

        // A changed direction: v2 in effect, v1 superseded and still readable.
        $v2 = [['site_id' => self::SITE, 'direction' => 'Định hướng v2: tập trung gia công OEM.', 'criteria' => $criteria, 'change_note' => 'Owner đổi trọng tâm'], $v1[1]];
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $v2])->assertOk();
        $history = $this->api($key)->getJson($this->url('industry', 'direction-history', ['key' => 'bags', 'site_id' => self::SITE]))->assertOk()->json('versions');
        self::assertSame([2, 1], array_column($history, 'version'));
        self::assertSame(['active', 'superseded'], array_column($history, 'status'));
        self::assertSame('Định hướng v1 cho website chính.', $history[1]['direction']);
        self::assertSame(['Ưu tiên quý: balo doanh nghiệp'], $history[1]['period_priorities']);
        self::assertSame('Owner đổi trọng tâm', $history[0]['change_note']);
        self::assertSame('Định hướng v2: tập trung gia công OEM.', $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->json('confirmed_group_direction'));
        $summary = collect($this->api($key)->getJson($this->url('industry', 'summary', ['key' => 'bags']))->assertOk()->json('sites'))->keyBy('site_id');
        self::assertSame(2, $summary[self::SITE]['direction_lifecycle']['active']['version']);
        self::assertSame('none', $summary[self::SITE]['direction_lifecycle']['review']['state'], 'no approved research: nothing to review');

        // The direction change neither regenerates the strategy nor touches its approved topics.
        self::assertSame($strategyRows, DB::connection('omi_seo_ai')->table('seo_master_strategies')->count());
        $after = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk();
        self::assertSame($topicIds, collect($after->json('active.body.directions'))->pluck('id')->all());
        self::assertSame($before->json('active.body.directions'), $after->json('active.body.directions'));

        // A topic that relies on an evidence gap stays flagged (O1: decisions depending on missing evidence are visible).
        self::assertSame(['products_pricing/oem-price'], $after->json('active.body.directions.0.depends_on_gaps'));
        self::assertArrayNotHasKey('depends_on_gaps', $after->json('active.body.directions.1'));

        // New research/direction proposes additions: existing topics are listed as already in the registry, never replaced.
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => [
            ['name' => 'Balo học sinh', 'goal' => 'Retail mới', 'content_ideas' => ['1', '2', '3', '4', '5']],
            ['name' => 'Balo du lịch', 'goal' => 'Travel', 'content_ideas' => ['1', '2', '3', '4', '5']],
        ]])->assertOk();
        $status = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk();
        self::assertSame(['Balo du lịch'], array_column($status->json('strategy_init.proposed_additions.new'), 'name'));
        self::assertSame(['Balo học sinh'], array_column($status->json('strategy_init.proposed_additions.already_in_registry'), 'name'));
        self::assertSame(['total' => 2, 'active' => 2, 'paused' => 0, 'proposed_pending' => 1], array_intersect_key($status->json('strategy.topics_summary'), array_flip(['total', 'active', 'paused', 'proposed_pending'])));
        self::assertSame('confirmed', $status->json('strategy_init.state'), 'a proposal never reopens the confirmed registry');
        $this->markVerified();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])->assertOk();
        $added = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk()->json('active.body.directions');
        self::assertSame($topicIds, array_slice(array_column($added, 'id'), 0, 2), 'approved topic ids unchanged');
        self::assertSame('Retail', $added[1]['goal'], 'approved topic content unchanged');
        self::assertSame(['Balo doanh nghiệp', 'Balo học sinh', 'Balo du lịch'], array_column($added, 'name'));
        self::assertSame(0, $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->json('strategy.topics_summary.proposed_pending'));

        // Keep needs approved research to keep the direction on.
        self::assertGreaterThanOrEqual(400, $this->api($key)->postJson($this->url('industry', 'direction-keep'), ['key' => 'bags', 'site_ids' => [self::SITE]])->status());
        self::assertSame(2, DB::connection('omi_seo_ai')->table('seo_website_direction_versions')->where('site_id', self::SITE)->count());
    }

    public function test_strategy_gap_refs_follow_current_research_and_proposed_additions_can_be_dismissed(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE, 'bags');
        $this->confirmIndustry($key, self::OTHER_SITE, 'bags');
        $criteria = [
            ['id' => 'core', 'direction' => 'Sản phẩm chủ lực balo may theo yêu cầu.', 'weight' => 35],
            ['id' => 'geo', 'direction' => 'Chuyên môn sản xuất toàn ngành để AI trích dẫn.', 'weight' => 25],
            ['id' => 'traffic', 'direction' => 'Mở rộng truy cập tự nhiên nhóm doanh nghiệp.', 'weight' => 15],
            ['id' => 'engagement', 'direction' => 'Hướng dẫn chọn chất liệu và quy trình đặt may.', 'weight' => 15],
            ['id' => 'expansion', 'direction' => 'Phát triển dòng balo thông minh và phụ kiện.', 'weight' => 10],
        ];
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => [
            ['site_id' => self::SITE, 'direction' => 'Định hướng cho website chính.', 'criteria' => $criteria],
            ['site_id' => self::OTHER_SITE, 'direction' => 'Định hướng cho website phụ.', 'criteria' => $criteria],
        ]])->assertOk();

        // Current approved research of the cluster has exactly one evidence gap.
        $gaps = ['products_pricing/oem-price'];
        $this->app->instance(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchGapRefs::class, new class($gaps) extends \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchGapRefs
        {
            /** @param list<string> $gaps */
            public function __construct(public array &$gaps) {}

            public function forSite(int $siteId): ?array
            {
                return $this->gaps;
            }
        });

        $dirs = [
            ['name' => 'Balo doanh nghiệp', 'goal' => 'B2B', 'content_ideas' => ['1', '2', '3', '4', '5'], 'depends_on_gaps' => ['products_pricing/oem-price', 'market_demand/closed-gap']],
            ['name' => 'Balo học sinh', 'goal' => 'Retail', 'content_ideas' => ['1', '2', '3', '4', '5']],
        ];
        $saved = $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $dirs])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE])->assertOk();
        $topics = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk()->json('active.body.directions');
        self::assertSame(['products_pricing/oem-price'], $topics[0]['depends_on_gaps'], 'only gaps of the current snapshot are kept');
        $ids = array_column($topics, 'id');

        // A proposal naming a gap the current research does not have: dropped and reported, never silently kept.
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => [
            ['name' => 'Balo du lịch', 'goal' => 'Travel', 'content_ideas' => ['1', '2', '3', '4', '5'], 'depends_on_gaps' => ['market_demand/closed-gap'], 'focus' => 'Đào sâu Topic: Balo', 'keywords_hint' => ['balo du lịch 40l', '', 'balo du lịch 40l']],
        ]])->assertOk();
        $status = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk();
        self::assertSame([['topic' => 'Balo du lịch', 'ref' => 'market_demand/closed-gap', 'reason' => 'not_a_gap_of_current_snapshot']], $status->json('strategy_init.proposed_additions.gap_refs_rejected'));
        self::assertSame([], $status->json('strategy_init.proposed_additions.new.0.depends_on_gaps'));
        self::assertSame(1, $status->json('strategy.topics_summary.proposed_pending'));
        self::assertSame(['Đào sâu Topic: Balo', ['balo du lịch 40l']], [$status->json('strategy_init.proposed_additions.new.0.focus'), $status->json('strategy_init.proposed_additions.new.0.keywords_hint')], 'Planning needs the search phrases of a proposed topic');

        // Dismiss: the proposal goes, the registry (ids, content, count) stays; dismissing again is a no-op.
        $before = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active');
        $strategyRows = DB::connection('omi_seo_ai')->table('seo_master_strategies')->count();
        $dismissed = $this->api($key)->postJson($this->url('foundation', 'orientation-dismiss-additions'), ['site_id' => self::SITE, 'note' => 'Chưa cần'])->assertOk();
        self::assertNull($dismissed->json('strategy_init.proposed_additions'));
        self::assertSame(0, $dismissed->json('strategy.topics_summary.proposed_pending'));
        self::assertSame('confirmed', $dismissed->json('strategy_init.state'));
        $this->api($key)->postJson($this->url('foundation', 'orientation-dismiss-additions'), ['site_id' => self::SITE])->assertOk();
        self::assertSame($before, $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active'));
        self::assertSame($strategyRows, DB::connection('omi_seo_ai')->table('seo_master_strategies')->count());
        $draft = json_decode((string) DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->value('orientation_draft'), true);
        self::assertSame(['Balo du lịch'], $draft['dismissed_additions'][0]['topics']);
        self::assertSame('Chưa cần', $draft['dismissed_additions'][0]['note']);
        // Confirming with nothing pending adds nothing.
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE]);
        self::assertSame($ids, array_column($this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->json('active.body.directions'), 'id'));

        // No approved research: every gap reference is reported as such.
        $gaps = [];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => [
            ['name' => 'Balo leo núi', 'goal' => 'Outdoor', 'content_ideas' => ['1', '2', '3', '4', '5'], 'depends_on_gaps' => ['products_pricing/oem-price']],
        ]])->assertOk();
        self::assertSame('no_approved_research', $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->json('strategy_init.proposed_additions.gap_refs_rejected.0.reason'));
    }

    public function test_existing_confirmed_directions_are_backfilled_as_version_one(): void
    {
        $db = DB::connection('omi_seo_ai');
        Schema::connection('omi_seo_ai')->dropIfExists('seo_website_direction_versions');
        $db->table('seo_site_foundations')->insert(['site_id' => self::SITE, 'state' => 'not_started', 'group_direction' => 'Định hướng cũ đã xác nhận.', 'group_direction_confirmed_at' => '2026-12-10 08:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_site_foundations')->insert(['site_id' => self::OTHER_SITE, 'state' => 'not_started', 'group_direction_draft' => 'Chỉ là bản nháp.', 'created_at' => now(), 'updated_at' => now()]);
        $m = require dirname(__DIR__, 2).'/database/migrations/2026_12_20_090100_create_website_direction_versions.php';
        $m->up();
        $m->up();
        $rows = $db->table('seo_website_direction_versions')->get();
        self::assertCount(1, $rows, 'drafts are not versions; the backfill is idempotent');
        self::assertSame(['backfill', 'active', 1, 'Định hướng cũ đã xác nhận.', '2026-12-10 08:00:00'], [$rows[0]->origin, $rows[0]->status, (int) $rows[0]->version, $rows[0]->direction, (string) $rows[0]->confirmed_at]);
        self::assertSame('Định hướng cũ đã xác nhận.', $db->table('seo_site_foundations')->where('site_id', self::SITE)->value('group_direction'), 'the cache row is untouched');
    }

    public function test_website_strategy_criteria_validation_persistence_and_legacy_compatibility(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE, 'bags');
        $this->confirmIndustry($key, self::OTHER_SITE, 'bags');

        $criteriaSite1 = [
            ['id' => 'core', 'direction' => 'Sản phẩm chủ lực balo may theo yêu cầu.', 'weight' => 35],
            ['id' => 'geo', 'direction' => 'Chuyên môn sản xuất toàn ngành để AI trích dẫn.', 'weight' => 25],
            ['id' => 'traffic', 'direction' => 'Mở rộng truy cập tự nhiên nhóm doanh nghiệp.', 'weight' => 15],
            ['id' => 'engagement', 'direction' => 'Hướng dẫn chọn chất liệu và quy trình đặt may.', 'weight' => 15],
            ['id' => 'expansion', 'direction' => 'Phát triển dòng balo thông minh và phụ kiện.', 'weight' => 10],
        ];
        $criteriaSite2 = [
            ['id' => 'core', 'direction' => 'Gia công balo B2B số lượng lớn.', 'weight' => 40],
            ['id' => 'geo', 'direction' => 'Thông số kỹ thuật xưởng may cho AI.', 'weight' => 20],
            ['id' => 'traffic', 'direction' => 'Từ khóa xưởng may balo theo tỉnh thành.', 'weight' => 20],
            ['id' => 'engagement', 'direction' => 'So sánh báo giá và thời gian sản xuất.', 'weight' => 10],
            ['id' => 'expansion', 'direction' => 'Mở rộng sang túi chuyên dụng sự kiện.', 'weight' => 10],
        ];

        // Reject sum != 100
        $badSum = $criteriaSite1;
        $badSum[0]['weight'] = 30;
        $this->api($key)->postJson($this->url('industry', 'direction-draft-save'), [
            'key' => 'bags',
            'items' => [
                ['site_id' => self::SITE, 'direction' => 'Site 1 overall', 'criteria' => $badSum],
                ['site_id' => self::OTHER_SITE, 'direction' => 'Site 2 overall', 'criteria' => $criteriaSite2],
            ],
        ])->assertStatus(422);

        // Reject invalid criterion id
        $badId = $criteriaSite1;
        $badId[0]['id'] = 'unknown_id';
        $this->api($key)->postJson($this->url('industry', 'direction-draft-save'), [
            'key' => 'bags',
            'items' => [
                ['site_id' => self::SITE, 'direction' => 'Site 1 overall', 'criteria' => $badId],
                ['site_id' => self::OTHER_SITE, 'direction' => 'Site 2 overall', 'criteria' => $criteriaSite2],
            ],
        ])->assertStatus(422);

        // Save drafts & confirm
        $items = [
            ['site_id' => self::SITE, 'direction' => 'Site 1 overall', 'criteria' => $criteriaSite1],
            ['site_id' => self::OTHER_SITE, 'direction' => 'Site 2 overall', 'criteria' => $criteriaSite2],
        ];
        $this->api($key)->postJson($this->url('industry', 'direction-draft-save'), ['key' => 'bags', 'items' => $items])->assertOk();
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $items])->assertOk();

        $summary = $this->api($key)->getJson($this->url('industry', 'summary', ['key' => 'bags']))->assertOk();
        $bySite = collect($summary->json('sites'))->keyBy('site_id');
        self::assertSame($criteriaSite1, $bySite[self::SITE]['criteria']);
        self::assertSame($criteriaSite2, $bySite[self::OTHER_SITE]['criteria']);

        $payload1 = $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->assertOk();
        self::assertSame('Site 1 overall', $payload1->json('confirmed_group_direction'));
        self::assertSame('Site 1 overall', $payload1->json('confirmed_website_strategy.direction'));
        self::assertSame($criteriaSite1, $payload1->json('confirmed_website_strategy.criteria'));

        // supports_product: true / false / null (legacy) preserved across orientation-save, orientation-confirm, direction add/update
        $dirs = [
            ['name' => 'Gia công OEM', 'goal' => 'B2B', 'supports_product' => false, 'content_ideas' => ['1', '2', '3', '4', '5']],
            ['name' => 'Balo học đường', 'goal' => 'Retail', 'supports_product' => true, 'content_ideas' => ['1', '2', '3', '4', '5']],
            ['name' => 'Legacy không đặt', 'goal' => 'Old', 'content_ideas' => ['1', '2', '3', '4', '5']],
        ];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $dirs])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $dirs])->assertOk();
        $strategyResp = $this->api($key)->getJson($this->url('foundation', 'strategy', ['site_id' => self::SITE]))->assertOk();
        $active = $strategyResp->json('active.body.directions');
        self::assertSame(false, $active[0]['supports_product']);
        self::assertSame(true, $active[1]['supports_product']);
        self::assertNull($active[2]['supports_product']);
        self::assertSame('Site 1 overall', $strategyResp->json('active.provenance.website_strategy_snapshot.direction'));
        self::assertSame($criteriaSite1, $strategyResp->json('active.provenance.website_strategy_snapshot.criteria'));
        self::assertCount(2, $strategyResp->json('active.provenance.website_strategy_snapshot.cluster_sites'));
    }

    public function test_cluster_direction_gate_group_context_isolation_and_draft_exclusion(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE, 'bags');
        $this->confirmIndustry($key, self::OTHER_SITE, 'bags');

        // Unrelated cluster site (shoes) must not block bags cluster or leak into bags group context.
        $shoesSiteId = 99;
        DB::table('sites')->insert([
            'id' => $shoesSiteId,
            'user_id' => $this->manager->id,
            'domain' => 'shoes.example.com',
            'status' => 'active',
            'ssl' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('site_meta')->insert([
            'site_id' => $shoesSiteId,
            'meta_key' => 'seo_industry_context_key',
            'meta_value' => 'shoes',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->insert([
            'site_id' => $shoesSiteId,
            'state' => 'not_started',
            'group_direction_draft' => 'Draft giày dép không liên quan',
            'group_direction' => 'Confirmed giày dép cụm khác',
            'group_direction_confirmed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $criteriaSite1 = [
            ['id' => 'core', 'direction' => 'Balo giá sỉ', 'weight' => 35],
            ['id' => 'geo', 'direction' => 'Quy trình may giá rẻ', 'weight' => 25],
            ['id' => 'traffic', 'direction' => 'Từ khóa xưởng may giá sỉ', 'weight' => 20],
            ['id' => 'engagement', 'direction' => 'Bảng giá sỉ', 'weight' => 10],
            ['id' => 'expansion', 'direction' => 'Túi rút sự kiện', 'weight' => 10],
        ];
        $criteriaSite2 = [
            ['id' => 'core', 'direction' => 'Gia công OEM/ODM', 'weight' => 40],
            ['id' => 'geo', 'direction' => 'Tiêu chuẩn xuất khẩu', 'weight' => 20],
            ['id' => 'traffic', 'direction' => 'Nhà máy sản xuất balo', 'weight' => 20],
            ['id' => 'engagement', 'direction' => 'Case study OEM', 'weight' => 10],
            ['id' => 'expansion', 'direction' => 'Balo công nghệ', 'weight' => 10],
        ];

        // 1. Draft saved for both sites -> still blocked, payloadForSite must NOT expose drafts.
        $items = [
            ['site_id' => self::SITE, 'direction' => 'Site 1 giá sỉ', 'criteria' => $criteriaSite1],
            ['site_id' => self::OTHER_SITE, 'direction' => 'Site 2 OEM', 'criteria' => $criteriaSite2],
        ];
        $this->api($key)->postJson($this->url('industry', 'direction-draft-save'), ['key' => 'bags', 'items' => $items])->assertOk();
        $summaryDraft = $this->api($key)->getJson($this->url('industry', 'summary', ['key' => 'bags']))->assertOk();
        self::assertFalse($summaryDraft->json('cluster_direction.ready'));
        self::assertSame('draft', $summaryDraft->json('sites.0.direction_status'));
        self::assertSame('draft', $summaryDraft->json('sites.0.criteria_status'));
        self::assertNull($this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->json('confirmed_website_strategy'));

        $dirs = [['name' => 'Balo giá sỉ B2B', 'goal' => 'Sỉ', 'objective' => 'Traffic', 'content_ideas' => ['1', '2', '3', '4', '5']]];
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $dirs])
            ->assertStatus(423)->assertJsonPath('error.code', 'website_direction_cluster_required');
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $dirs])
            ->assertStatus(423)->assertJsonPath('error.code', 'website_direction_cluster_required');

        // 2. Only site 1 confirmed (site 2 still draft) -> cluster still blocked for BOTH sites.
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->update([
            'group_direction' => 'Site 1 giá sỉ',
            'group_direction_confirmed_at' => now(),
            'group_direction_criteria' => json_encode($criteriaSite1, JSON_UNESCAPED_UNICODE),
        ]);
        $this->api($key)->postJson($this->url('foundation', 'orientation-save'), ['site_id' => self::SITE, 'directions' => $dirs])
            ->assertStatus(423)->assertJsonPath('error.code', 'website_direction_cluster_required');

        // 3. Confirm full bags cluster (even though shoes site is unrelated) -> allowed!
        $this->api($key)->postJson($this->url('industry', 'direction-confirm'), ['key' => 'bags', 'items' => $items])->assertOk();
        $summaryReady = $this->api($key)->getJson($this->url('industry', 'summary', ['key' => 'bags']))->assertOk();
        self::assertTrue($summaryReady->json('cluster_direction.ready'));
        self::assertSame('confirmed', $summaryReady->json('sites.0.direction_status'));
        self::assertSame('confirmed', $summaryReady->json('sites.0.criteria_status'));

        // Confirm Master Strategy on site 1, then verify site 2 payload sees site 1 direction + existing_strategic_topics, never shoes.
        $this->api($key)->postJson($this->url('foundation', 'orientation-confirm'), ['site_id' => self::SITE, 'directions' => $dirs])->assertOk();
        $payload2 = $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::OTHER_SITE]))->assertOk();
        self::assertSame('Site 2 OEM', $payload2->json('confirmed_website_strategy.direction'));
        self::assertSame($criteriaSite2, $payload2->json('confirmed_website_strategy.criteria'));
        $clusterDirs = collect($payload2->json('cluster_website_directions'));
        self::assertSame([self::SITE, self::OTHER_SITE], $clusterDirs->pluck('site_id')->sort()->values()->all());
        self::assertNull($clusterDirs->firstWhere('site_id', $shoesSiteId));
        $site1InCluster = $clusterDirs->firstWhere('site_id', self::SITE);
        self::assertSame('Site 1 giá sỉ', $site1InCluster['direction']);
        self::assertSame('Balo giá sỉ B2B', $site1InCluster['existing_strategic_topics'][0]['name']);
    }

    public function test_auto_group_proposal_does_not_bind_until_confirm_and_supports_multi_site_reuse(): void
    {
        $key = $this->desktopKey($this->manager);
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        app(\App\IndustryContext\IndustryContextProfileManager::class)->createInitial('bags', 'Bags Industry', $context, null, (int) $this->owner->id);

        $saved = $this->api($key)->postJson($this->url('industry', 'group-proposal-save'), [
            'proposal' => [
                'groups' => [[
                    'name' => 'Bags',
                    'key' => 'bags',
                    'key_action' => 'reuse',
                    'site_ids' => [self::SITE, self::OTHER_SITE],
                    'reasons' => ['Same product family'],
                    'differences' => ['Different brands'],
                ]],
            ],
        ])->assertOk();
        self::assertFalse($saved->json('bound'));
        self::assertSame('', (string) (\App\Models\Site::query()->find(self::SITE)?->getMeta('seo_industry_context_key') ?? ''));

        $confirmed = $this->api($key)->postJson($this->url('industry', 'group-proposal-confirm'), [
            'proposal_id' => (int) $saved->json('proposal_id'),
        ])->assertOk();
        self::assertCount(2, $confirmed->json('bound'));
        self::assertSame('bags', (string) \App\Models\Site::query()->find(self::SITE)->getMeta('seo_industry_context_key'));
        self::assertSame('bags', (string) \App\Models\Site::query()->find(self::OTHER_SITE)->getMeta('seo_industry_context_key'));
        self::assertFalse($this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->json('ready'));

        // Core alone is not enough for Step 0 confirm.
        $this->api($key)->postJson($this->url('industry', 'confirm-site'), ['site_id' => self::SITE])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'industry_incomplete');

        $this->ensureAuxiliaryActive('bags', (int) $this->owner->id);
        $preCatalog = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($preCatalog->json('knowledge_complete'));
        self::assertTrue($preCatalog->json('can_generate_catalog'));
        self::assertFalse($preCatalog->json('catalog_ready'));
        self::assertFalse($preCatalog->json('can_confirm_site'));
        self::assertFalse($preCatalog->json('step0_ready'));
        // Confirm site hard-requires semantic Catalog — no circular Step0 gate for Generate Catalog.
        $this->api($key)->postJson($this->url('industry', 'confirm-site'), ['site_id' => self::SITE])
            ->assertStatus(423)
            ->assertJsonPath('error.code', 'skill_catalog_semantic_required');

        $this->ensureSemanticCatalogActive('bags', (int) $this->owner->id, (int) $this->manager->id);
        $withCatalog = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($withCatalog->json('catalog_ready'));
        self::assertTrue($withCatalog->json('can_confirm_site'));
        self::assertFalse($withCatalog->json('step0_ready'));

        $this->api($key)->postJson($this->url('industry', 'confirm-site'), ['site_id' => self::SITE])
            ->assertOk()
            ->assertJsonPath('ready', true)
            ->assertJsonPath('step0_ready', true)
            ->assertJsonPath('cluster_direction_ready', false)
            ->assertJsonPath('can_start_strategy', false);
        $status = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($status->json('completeness.complete'));
        self::assertTrue($status->json('step0_ready'));
        $payload = $this->api($key)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($payload->json('available'));
        self::assertSame('bags', $payload->json('industry_context_key'));
        self::assertIsArray($payload->json('core'));

        $ov = $this->api($key)->getJson($this->url('industry', 'overview'))->assertOk();
        self::assertGreaterThanOrEqual(1, (int) $ov->json('bound_count'));
        self::assertArrayHasKey('step0_ready_count', $ov->json());
        self::assertArrayHasKey('bound_unconfirmed_count', $ov->json());
        // OTHER_SITE is bound but not Manager-confirmed → not Step 0 ready.
        $other = $this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::OTHER_SITE]))->assertOk();
        self::assertFalse($other->json('ready'));
        self::assertFalse($other->json('step0_ready'));
        self::assertTrue($other->json('catalog_ready'));
        self::assertTrue($other->json('can_confirm_site'));
    }

    public function test_industry_persist_rejects_invalid_native_payload_and_prepare_seed_keeps_core_groups(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'invalid-core',
            'name' => 'Invalid',
            'context' => ['schema_version' => '1.0', 'identity' => []],
            'activate' => false,
        ])->assertStatus(422);

        $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'discovery',
            'key' => 'no-core-yet',
            'name' => 'No Core',
            'context' => ['schema_version' => '1.0', 'items' => []],
            'activate' => false,
        ])->assertStatus(422);

        $validCore = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $validCore['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $validCore[$field] = ['fixture' => null];
        }
        $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'seed-bags',
            'name' => 'Seed Bags',
            'context' => $validCore,
            'activate' => true,
        ])->assertOk();

        $seed = $this->api($key)->getJson($this->url('industry', 'prepare-seed', [
            'key' => 'seed-bags',
            'name' => 'Seed Bags',
            'site_ids' => [self::SITE],
        ]))->assertOk();
        self::assertSame('seed-bags', $seed->json('key'));
        self::assertFalse((bool) $seed->json('invented'));
        self::assertNotSame('', (string) $seed->json('notes'));

        $ws = $this->api($key)->getJson($this->url('industry', 'workspace', ['key' => 'seed-bags']))->assertOk();
        self::assertSame(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, $ws->json('core_groups'));
        self::assertCount(15, $ws->json('core_groups'));
        self::assertFalse($ws->json('ready_for_step0_confirm'));
        self::assertSame('active', $ws->json('branches.core.status'));
        self::assertSame('not_generated', $ws->json('branches.discovery.status'));
    }

    public function test_confirmed_pending_create_allows_workspace_bootstrap_without_profile(): void
    {
        $key = $this->desktopKey($this->manager);
        $saved = $this->api($key)->postJson($this->url('industry', 'group-proposal-save'), [
            'proposal' => [
                'groups' => [[
                    'name' => 'Sản xuất Balo',
                    'key' => 'b2b-bag-backpack-manufacturing',
                    'key_action' => 'create',
                    'site_ids' => [self::SITE, self::OTHER_SITE],
                    'scope_notes' => 'OEM bags',
                    'reasons' => ['same industry'],
                ]],
            ],
        ])->assertOk();
        $this->api($key)->postJson($this->url('industry', 'group-proposal-confirm'), [
            'proposal_id' => (int) $saved->json('proposal_id'),
        ])->assertOk()->assertJsonPath('pending_create.0.key', 'b2b-bag-backpack-manufacturing');

        $ws = $this->api($key)->getJson($this->url('industry', 'workspace', [
            'key' => 'b2b-bag-backpack-manufacturing',
        ]))->assertOk();
        self::assertSame('Sản xuất Balo', $ws->json('name'));
        self::assertTrue((bool) $ws->json('pending_create'));
        self::assertFalse((bool) $ws->json('exists'));
        self::assertSame('not_generated', $ws->json('branches.core.status'));
        self::assertNotSame('', (string) $ws->json('generation_seed.notes'));

        $seed = $this->api($key)->getJson($this->url('industry', 'prepare-seed', [
            'key' => 'b2b-bag-backpack-manufacturing',
            'name' => 'Sản xuất Balo',
            'site_ids' => [self::SITE, self::OTHER_SITE],
        ]))->assertOk();
        self::assertSame('b2b-bag-backpack-manufacturing', $seed->json('key'));
        self::assertSame('Sản xuất Balo', $seed->json('name'));
    }

    public function test_industry_persist_and_activate_keeps_revision_lifecycle(): void
    {
        $key = $this->desktopKey($this->manager);
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $draftFirst = $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'textile-draft',
            'name' => 'Textile Draft',
            'context' => $context,
            'activate' => false,
        ])->assertOk();
        self::assertFalse((bool) $draftFirst->json('is_active'), 'First Core persist with activate=false must stay draft');

        $created = $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'textile',
            'name' => 'Textile',
            'context' => $context,
            'activate' => true,
        ])->assertOk();
        self::assertTrue($created->json('is_active'));
        self::assertSame((int) $this->owner->id, (int) $created->json('account_owner_id'));
        $revId = (int) $created->json('revision_id');

        $context['identity'] = ['fixture' => 'updated'];
        $rev2 = $this->api($key)->postJson($this->url('industry', 'persist'), [
            'type' => 'core',
            'key' => 'textile',
            'name' => 'Textile',
            'context' => $context,
            'activate' => false,
        ])->assertOk();
        self::assertFalse($rev2->json('is_active'));
        $this->api($key)->postJson($this->url('industry', 'activate'), [
            'revision_id' => (int) $rev2->json('revision_id'),
        ])->assertOk()->assertJsonPath('is_active', true);
        self::assertFalse((bool) \App\Models\IndustryContextProfile::query()->find($revId)?->is_active);
    }

    public function test_confirm_industry_setup_confirms_all_member_sites_after_catalog(): void
    {
        $key = $this->desktopKey($this->manager);
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $ownerId = (int) $this->owner->id;
        app(\App\IndustryContext\IndustryContextProfileManager::class)->createInitial('setup-bags', 'Setup Bags', $context, null, $ownerId);
        $this->ensureAuxiliaryActive('setup-bags', $ownerId);
        $this->api($key)->postJson($this->url('industry', 'bind-site'), ['site_id' => self::SITE, 'key' => 'setup-bags'])->assertOk();
        $this->api($key)->postJson($this->url('industry', 'bind-site'), ['site_id' => self::OTHER_SITE, 'key' => 'setup-bags'])->assertOk();

        $this->api($key)->postJson($this->url('industry', 'confirm-setup'), ['key' => 'setup-bags'])
            ->assertStatus(423);

        $this->ensureSemanticCatalogActive('setup-bags', $ownerId, (int) $this->manager->id);
        $out = $this->api($key)->postJson($this->url('industry', 'confirm-setup'), ['key' => 'setup-bags'])->assertOk();
        self::assertSame(2, (int) $out->json('confirmed_count') + (int) $out->json('already_ready_count'));
        self::assertSame(0, (int) $out->json('failed_count'));
        self::assertTrue((bool) $out->json('group_complete'));
        self::assertSame(2, (int) $out->json('membership_count'));
        self::assertSame(2, (int) $out->json('step0_ready_count'));
        self::assertIsArray($out->json('sites'));
        self::assertTrue($this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::SITE]))->json('step0_ready'));
        self::assertTrue($this->api($key)->getJson($this->url('industry', 'site-status', ['site_id' => self::OTHER_SITE]))->json('step0_ready'));

        // Idempotent second call.
        $again = $this->api($key)->postJson($this->url('industry', 'confirm-setup'), ['key' => 'setup-bags'])->assertOk();
        self::assertGreaterThanOrEqual(2, (int) $again->json('already_ready_count'));
        self::assertSame(0, (int) $again->json('failed_count'));
        self::assertTrue((bool) $again->json('group_complete'));
    }

    public function test_skill_catalog_compile_prompt_accepts_post_and_requires_branches(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->api($key)->postJson($this->url('industry', 'skill-catalog-compile-prompt'), [
            'key' => 'no-branches-yet',
        ])->assertStatus(422);

        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $ownerId = (int) $this->owner->id;
        app(\App\IndustryContext\IndustryContextProfileManager::class)->createInitial('compile-bags', 'Compile Bags', $context, null, $ownerId);
        $this->ensureAuxiliaryActive('compile-bags', $ownerId);

        $compiled = $this->api($key)->postJson($this->url('industry', 'skill-catalog-compile-prompt'), [
            'key' => 'compile-bags',
            'language' => 'vi',
        ])->assertOk();
        self::assertSame('semantic', $compiled->json('synthesis_mode'));
        self::assertStringContainsString('industry.skill_catalog.semantic', (string) $compiled->json('prompt'));
        // GET must stay method-not-allowed (Desktop uses POST).
        $this->api($key)->getJson($this->url('industry', 'skill-catalog-compile-prompt', ['key' => 'compile-bags']))
            ->assertStatus(405);
    }

    public function test_industry_catalog_is_isolated_between_two_owners_with_same_key(): void
    {
        $context = array_fill_keys(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, []);
        $context['schema_version'] = '1.0';
        foreach (array_diff(\App\IndustryContext\IndustryContextSchema::TOP_LEVEL_KEYS, ['schema_version', 'audiences', 'demand_drivers']) as $field) {
            $context[$field] = ['fixture' => null];
        }
        $foreignOwner = User::query()->where('name', 'Foreign')->first() ?? $this->user('Foreign2', User::ROLE_OWNER);
        $foreignManager = $this->user('ForeignMgr', User::ROLE_STAFF, (int) $foreignOwner->id);
        $this->ranks[(int) $foreignManager->id] = User::SEO_ROLE_MANAGER;

        $mgr = app(\App\IndustryContext\IndustryContextProfileManager::class);
        $profileA = $mgr->createInitial('shared-bags', 'Owner A Bags', $context + ['identity' => ['owner' => 'A']], null, (int) $this->owner->id);
        $profileB = $mgr->createInitial('shared-bags', 'Owner B Bags', $context + ['identity' => ['owner' => 'B']], null, (int) $foreignOwner->id);
        self::assertNotSame($profileA->id, $profileB->id);

        $keyA = $this->desktopKey($this->manager);
        $ovA = $this->api($keyA)->getJson($this->url('industry', 'overview'))->assertOk();
        $rowA = collect($ovA->json('industries') ?? [])->firstWhere('key', 'shared-bags');
        self::assertNotNull($rowA);
        self::assertSame('Owner A Bags', $rowA['name'] ?? null);
        self::assertSame((int) $profileA->id, (int) ($rowA['core_revision_id'] ?? 0));

        $wsA = $this->api($keyA)->getJson($this->url('industry', 'workspace', ['key' => 'shared-bags']))->assertOk();
        self::assertSame('Owner A Bags', $wsA->json('name'));
        self::assertSame((int) $this->owner->id, (int) $wsA->json('account_owner_id'));

        $keyB = $this->desktopKey($foreignManager);
        $ovB = $this->api($keyB)->getJson($this->url('industry', 'overview'))->assertOk();
        $namesB = collect($ovB->json('industries') ?? [])->pluck('name')->all();
        self::assertContains('Owner B Bags', $namesB);
        self::assertNotContains('Owner A Bags', $namesB);

        $wsB = $this->api($keyB)->getJson($this->url('industry', 'workspace', ['key' => 'shared-bags']))->assertOk();
        self::assertSame('Owner B Bags', $wsB->json('name'));
        self::assertSame((int) $foreignOwner->id, (int) $wsB->json('account_owner_id'));

        // Owner B cannot activate Owner A's revision id.
        $this->api($keyB)->postJson($this->url('industry', 'activate'), [
            'revision_id' => (int) $profileA->id,
        ])->assertStatus(403);

        // Payload for Owner A site must never return Owner B context.
        \App\Models\Site::query()->find(self::SITE)?->metas()->updateOrCreate(
            ['meta_key' => 'seo_industry_context_key'],
            ['meta_value' => 'shared-bags'],
        );
        $payload = $this->api($keyA)->getJson($this->url('industry', 'payload', ['site_id' => self::SITE]))->assertOk();
        self::assertTrue($payload->json('available'));
        self::assertSame('Owner A Bags', $payload->json('name'));
        self::assertSame((int) $profileA->id, (int) $payload->json('core_revision_id'));
    }

    public function test_dictionary_keyword_ui_inventory_query_file_unchanged_smoke(): void
    {
        $src = (string) (new \ReflectionClass(\Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery::class))->getFileName();
        self::assertStringContainsString('KeywordUiInventoryQuery.php', $src);
        self::assertStringContainsString('applyMinimumKeywordWordCount', file_get_contents($src) ?: '');
        self::assertStringNotContainsString('FoundationInventoryQuery', file_get_contents($src) ?: '');
    }

    /** @param  callable(): \Illuminate\Database\Eloquent\Builder  $base */
    private function dictionaryInventoryStub(callable $base): object
    {
        return new class($base)
        {
            /** @param callable(): \Illuminate\Database\Eloquent\Builder $base */
            public function __construct(private $base) {}

            public function baseQuery(?int $siteId, ?array $languageVariants = null): \Illuminate\Database\Eloquent\Builder
            {
                return ($this->base)()->where('keywords.inventory_site_id', $siteId);
            }

            public function keywordIds(?int $siteId, ?array $languageVariants = null): array
            {
                if ($siteId === null || $siteId <= 0) {
                    return [];
                }

                return $this->baseQuery($siteId, $languageVariants)->pluck('keywords.id')->map(static fn ($id): int => (int) $id)->all();
            }

            public function count(?int $siteId, ?array $languageVariants = null): int
            {
                if ($siteId === null || $siteId <= 0) {
                    return 0;
                }

                return (int) $this->baseQuery($siteId, $languageVariants)->count();
            }
        };
    }

    // ---------------------------------------------------------------- KF Architecture Revision P0 (B-KF-11/13/14)

    public function test_kf_p0_synthesis_reads_stored_opportunity_and_other_is_not_expansion(): void
    {
        $withIdea = $this->keyword('balo chống nước đi mưa');
        $other = $this->keyword('dịch vụ in logo');
        $explicit = $this->keyword('balo cho drone');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$withIdea, 'decision' => 'keep', 'industry_zone' => 'core',
                'opportunity' => ['topic' => 'Balo chống nước', 'idea' => 'Cách chọn balo chống nước', 'direction_name' => 'Kỹ thuật']],
            ['ref' => 'keyword:'.$other, 'decision' => 'keep', 'industry_zone' => 'other'],
            ['ref' => 'keyword:'.$explicit, 'decision' => 'keep', 'industry_zone' => 'other', 'expansion_candidate' => true],
        ]])->assertOk();
        $proposals = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->get(['keyword_id', 'proposal']) as $r) {
            $proposals[(int) $r->keyword_id] = json_decode((string) $r->proposal, true);
        }
        self::assertSame('other', $proposals[$other]['skill_mapping']['classification']);
        self::assertArrayNotHasKey('expansion_candidate', $proposals[$other]['skill_mapping'], 'B-KF-13: Other is a residual, not an Expansion Opportunity');
        self::assertTrue($proposals[$explicit]['skill_mapping']['expansion_candidate'], 'explicit Agent flag is kept');

        $report = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->synthesize(self::SITE, $run);
        self::assertSame([['topic' => 'Balo chống nước', 'ideas' => [['idea' => 'Cách chọn balo chống nước', 'direction_hint' => 'Kỹ thuật', 'keyword_ref' => 'keyword:'.$withIdea]]]], $report['growth_opportunities'], 'B-KF-11: opportunity stored by propose() reaches Synthesis');
    }

    public function test_kf_p0_quarantined_keywords_leave_the_audit_workload_but_run_ledger_is_stable(): void
    {
        $a = $this->keyword('balo laptop');
        $b = $this->keyword('balo du lịch');
        $q = $this->keyword('xyz rác đã cách ly');
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$q], 'user', $this->manager->id);
        app(ContentQuarantineService::class)->quarantine(self::OTHER_SITE, 'keyword', [$a], 'other site only', $this->manager->id);
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $st = $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertOk();
        $run = (string) $st->json('run_ref');
        $st->assertJsonPath('coverage.inventory_total', 2)->assertJsonPath('coverage.inventory_all', 3)->assertJsonPath('coverage.quarantined_excluded', 1);
        self::assertSame(2, (int) DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->value('inventory_total'));

        $export = $this->api($key)->getJson($this->url('foundation', 'inventory-export', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json();
        self::assertSame(['keyword:'.$a, 'keyword:'.$b], array_column($export['items'], 'ref'), 'quarantine on another website does not leak');
        self::assertSame([2, 3], [$export['inventory_total'], $export['inventory_all']]);
        $this->api($key)->postJson($this->url('foundation', 'retrieve'), ['site_id' => self::SITE, 'run_ref' => $run, 'keyword_ids' => [$q]])->assertJsonPath('retrieved', 0);
        $batch = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->json('items');
        self::assertNotContains('keyword:'.$q, array_column($batch, 'ref'));

        // A keyword quarantined while the run already holds it stays in this run's Coverage (no shift mid-run).
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$b], 'user mid-run', $this->manager->id);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'keep'], ['ref' => 'keyword:'.$b, 'decision' => 'keep'],
        ]])->assertOk();
        $cov = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->coverage(self::SITE, $run);
        self::assertSame([2, 2, 0], [$cov['inventory_total'], $cov['evaluated'], $cov['pending']]);
    }

    // ---------------------------------------------------------------- KF Architecture Revision P1 (Quarantine Protection)

    public function test_kf_p1_user_restore_protects_keyword_from_agent_quarantine_and_audit(): void
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_keyword_quality_tags')) {
            (require __DIR__.'/../../../search-intelligence/database/migrations/2026_10_15_120000_create_seo_keyword_quality_tables.php')->up();
        }
        $a = $this->keyword('nhận báo giá ngay', 10);
        $noMap = $this->keyword('balo đi phượt');
        $late = $this->keyword('túi tote canvas');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $acc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationAcceptanceService::class);
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class);

        // Run 1: Agent proposes quarantine, user approves, apply quarantines.
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'quarantine', 'reason' => 'CTA', 'user_protected' => true],
            ['ref' => 'keyword:'.$noMap, 'decision' => 'keep'], ['ref' => 'keyword:'.$late, 'decision' => 'keep'],
        ]])->assertOk();
        self::assertSame([], $acc->protectedIds(self::SITE, [$a]), 'the Agent cannot set protection through any input');
        $this->reviewQuarantineIndividually($key, $run);
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('verification.ok', true);
        self::assertTrue(SeoContentQuarantine::query()->where('object_type', 'keyword')->where('object_id', $a)->exists());
        self::assertSame([$a => true, $noMap => true, $late => true], $acc->acceptedIds(self::SITE, [$a, $noMap, $late]), 'verified snapshot accepted, quarantine included');

        // User restores: protected, accepted marker kept ⇒ not Pending.
        $r = app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$a], $this->manager->id);
        self::assertSame(['restored' => 1, 'protected' => 1], $r);
        self::assertSame([$a => true], $acc->protectedIds(self::SITE, [$a]));
        self::assertSame([], $acc->protectedIds(self::OTHER_SITE, [$a]), 'protection is per website');
        self::assertArrayHasKey($a, $acc->acceptedIds(self::SITE, [$a]));

        // Foundation (Agent-derived) quarantine path skips it; Full Audit re-run cannot propose it again.
        self::assertSame(['quarantined' => 0], app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$a], 'agent', null, SeoContentQuarantine::SOURCE_FOUNDATION));
        $run2 = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'restart' => true])->json('run_ref');
        $items = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run2])->json('items');
        $byRef = array_column($items, null, 'ref');
        self::assertTrue($byRef['keyword:'.$a]['user_protected']);
        self::assertArrayNotHasKey('pending', $byRef['keyword:'.$a], 'restored keyword is not Pending');
        $res = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run2, 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'quarantine', 'reason' => 'CTA again', 'quality_tags' => ['CTA_ANCHOR']],
            ['ref' => 'keyword:'.$noMap, 'decision' => 'quarantine', 'reason' => 'off'],
        ]])->json('results');
        self::assertSame(['ref' => 'keyword:'.$a, 'state' => 'evaluated', 'note' => 'user_protected'], $res[0]);
        $p = json_decode((string) DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run2)->where('keyword_id', $a)->value('proposal'), true);
        self::assertSame(['keep', 'user_protected', ['CTA_ANCHOR']], [$p['decision'], $p['quarantine_blocked'], $p['quality_tags']]);

        // A proposal made before the restore is still blocked at apply (user decision wins).
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$noMap], 'user', $this->manager->id, SeoContentQuarantine::SOURCE_CONTENT_PLAN);
        app(ContentQuarantineService::class)->restore(self::SITE, 'keyword', [$noMap], $this->manager->id);
        $this->reviewQuarantineIndividually($key, $run2);
        $ap = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run2]);
        self::assertSame(200, $ap->status(), (string) $ap->getContent());
        self::assertFalse(SeoContentQuarantine::query()->where('object_type', 'keyword')->whereIn('object_id', [$a, $noMap])->exists());
        $result = json_decode((string) DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run2)->where('keyword_id', $noMap)->value('result'), true);
        self::assertSame('blocked_user_protected', $result['quarantine']);

        // A later user quarantine replaces the restore decision.
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$a], 'user again', $this->manager->id, SeoContentQuarantine::SOURCE_CONTENT_PLAN);
        self::assertSame([], $acc->protectedIds(self::SITE, [$a]));
        self::assertSame(0, (int) DB::connection('omi_seo_ai')->table('keyword_meta')->where('keyword_id', $a)->where('meta_key', 'like', 'site.%')->where('meta_key', 'not like', '%search_volume')->count(), 'markers never use site.* membership keys (only the volume meta)');
    }

    // ---------------------------------------------------------------- KF Architecture Revision P2 (Pending + audit scope)

    public function test_kf_p2_snapshot_is_stable_pending_is_isolated_until_merge(): void
    {
        $k1 = $this->keyword('balo laptop');
        $k2 = $this->keyword('balo du lịch');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $acc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationAcceptanceService::class);
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class);

        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'scope' => 'pending'])->assertStatus(409);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $late = $this->keyword('balo chống trộm'); // arrives after the snapshot
        $items = $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->json('items');
        self::assertEqualsCanonicalizing(['keyword:'.$k1, 'keyword:'.$k2], array_column($items, 'ref'));
        self::assertNotContains('keyword:'.$late, array_column($items, 'ref'), 'a keyword after the snapshot waits for the next run');
        self::assertSame(['full', 2, 0], [$svc->coverage(self::SITE, $run)['audit_sets']['mode'], $svc->coverage(self::SITE, $run)['audit_sets']['official'], $svc->coverage(self::SITE, $run)['audit_sets']['pending']], 'no baseline yet: nothing is Pending');
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$k1, 'decision' => 'keep'], ['ref' => 'keyword:'.$k2, 'decision' => 'keep'],
        ]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('verification.ok', true)->assertJsonPath('verification.accepted_marked', 2);
        self::assertSame([], $acc->acceptedIds(self::SITE, [$late]));
        self::assertSame([], $acc->acceptedIds(self::OTHER_SITE, [$k1, $k2]), 'markers are per website');

        // Statistics of an accepted keyword change: it does not become Pending.
        $this->keywordMeta($k1, 'site.'.self::SITE.'.search_volume', '900');
        $k3 = $this->keyword('balo chống nước');

        // Pending Audit: only keywords without the accepted marker; official set untouched.
        $st = $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'scope' => 'pending'])->assertOk();
        $prun = (string) $st->json('run_ref');
        self::assertNotSame($run, $prun);
        $st->assertJsonPath('coverage.inventory_total', 2)->assertJsonPath('coverage.audit_sets.mode', 'pending')->assertJsonPath('coverage.audit_sets.pending', 2)->assertJsonPath('unlocked', true);
        $export = $this->api($key)->getJson($this->url('foundation', 'inventory-export', ['site_id' => self::SITE, 'run_ref' => $prun]))->json('items');
        self::assertSame(['keyword:'.$late, 'keyword:'.$k3], array_column($export, 'ref'));
        self::assertTrue($export[0]['pending']);
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $prun]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $prun, 'items' => [
            ['ref' => 'keyword:'.$late, 'decision' => 'keep', 'opportunity' => ['topic' => 'Balo an toàn', 'idea' => 'Balo chống trộm cho dân văn phòng']],
            ['ref' => 'keyword:'.$k3, 'decision' => 'quarantine', 'reason' => 'test'],
        ]])->assertOk();
        self::assertSame([], $svc->synthesize(self::SITE, $prun)['growth_opportunities'], 'Pending does not reach Synthesis before merge');

        $m = $svc->mergePending(self::SITE, $prun, $this->manager->id);
        self::assertSame([1, 1], [$m['merged'], $m['waiting']], 'evaluated row merges; undecided quarantine proposal waits');
        self::assertSame(0, $svc->mergePending(self::SITE, $prun, $this->manager->id)['merged'], 'merge is idempotent');
        self::assertSame('Balo an toàn', $svc->synthesize(self::SITE, $prun)['growth_opportunities'][0]['topic']);
        self::assertArrayHasKey($k1, $acc->acceptedIds(self::SITE, [$k1]));
        self::assertSame($run, DB::connection('omi_seo_ai')->table('keyword_meta')->where('keyword_id', $k1)->where('meta_key', 'kf.'.self::SITE.'.accepted')->value('meta_value'), 'official marker untouched by the Pending run');
    }

    // ---------------------------------------------------------------- KF Architecture Revision P3 (Canonical Tags)

    public function test_kf_p3_canonical_tags_dedup_review_isolation_and_topic_protection(): void
    {
        $tags = $this->bootRangeTags();
        foreach ([self::SITE, self::OTHER_SITE] as $sid) {
            \App\Models\Site::query()->find($sid)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        }
        \App\Models\Site::query()->find(self::FOREIGN_SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $owner = (int) $this->owner->id;
        $this->activateCatalog('bags', $owner, 1, ['t_mat' => 'Chất liệu', 't_use' => 'Công dụng']);
        $topic = $this->topic('Balo chống nước', []);
        $foreignTopic = (int) DB::connection('omi_seo_ai')->table('seo_topics')->insertGetId(['site_id' => self::FOREIGN_SITE, 'name' => 'X', 'source' => 'manual', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        config(['semantic.enabled' => true, 'semantic.url' => 'http://semantic.test']);
        \Illuminate\Support\Facades\Http::fake(['semantic.test/v1/concept-matches/analyses' => \Illuminate\Support\Facades\Http::response(['entities' => [
            ['ref' => 'tag:3', 'concepts' => [['key' => 'tag:1', 'positive_max' => 0.93], ['key' => 'tag:2', 'positive_max' => 0.40]]],
        ]])]);

        $first = $tags->saveGenerated('bags', $owner, [
            ['label' => 'Vải chống nước', 'topics' => ['catalog:t_mat', 'site:'.self::SITE.':topic:'.$topic], 'merged' => ['vải kháng nước']],
            ['label' => 'Ngăn laptop', 'topics' => ['catalog:t_use']],
        ], 'gen_1');
        self::assertSame([2, 0, 0, 3], [$first['created'], $first['reused_exact'], $first['review'], $first['relations']]);
        \Illuminate\Support\Facades\Http::assertNothingSent(); // QĐ-2: in-session dedup is the Agent's; Semantic only compares new vs existing

        // Exact duplicate after normalization in the same scope ⇒ same Tag, all relations kept; near-duplicate ⇒ Review, not merged.
        $second = $tags->saveGenerated('bags', $owner, [
            ['label' => '  vải CHỐNG-nước ', 'topics' => ['catalog:t_use']],
            ['label' => 'Vải chống thấm nước', 'topics' => ['catalog:t_mat']],
            ['label' => 'Tag ngoài phạm vi', 'topics' => ['catalog:not_in_catalog', 'site:'.self::FOREIGN_SITE.':topic:'.$foreignTopic]],
        ], 'gen_2');
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        self::assertSame([1, 1, 1], [$second['created'], $second['reused_exact'], $second['review']]);
        self::assertSame('no_valid_topic', end($second['rejected'])['reason'], 'foreign website and unknown Catalog Topic are refused');
        $db = DB::connection('omi_seo_ai');
        self::assertSame(3, $db->table('seo_range_tags')->count());
        self::assertSame(['catalog:t_mat', 'catalog:t_use', 'site:'.self::SITE.':topic:'.$topic], $db->table('seo_range_tag_topics')->where('tag_id', 1)->orderBy('topic_key')->pluck('topic_key')->all());
        $review = $db->table('seo_range_tags')->where('id', 3)->first();
        self::assertSame('review', $review->state);
        self::assertSame(1, json_decode((string) $review->review_note, true)['near_duplicates'][0]['tag_id']);
        self::assertNotContains(3, array_column($tags->tagIndexForSite(self::SITE), 'id'), 'Review Tags are not offered to Mapping');
        self::assertArrayNotHasKey('ideas', $tags->tagIndexForSite(self::SITE)[0]);

        // Per-website Keyword mapping; Skill Node is traced through the active catalog, not stored.
        $kw = $this->keyword('balo vải chống nước');
        self::assertSame(['mapped' => 1, 'refused' => [999]], $tags->mapKeyword(self::SITE, $kw, [1, 999]));
        self::assertSame([['node_id' => 'node_1', 'catalog_topic_id' => 't_mat', 'tag_id' => 1], ['node_id' => 'node_1', 'catalog_topic_id' => 't_use', 'tag_id' => 1]],
            collect($tags->skillNodesForKeyword(self::SITE, $kw))->sortBy('catalog_topic_id')->values()->all());
        self::assertSame([], $tags->skillNodesForKeyword(self::OTHER_SITE, $kw), 'mapping is site-isolated');

        // QĐ-6: Topics with Tags are protected; adding Topics stays allowed.
        self::assertSame([$topic => true], \Omnichannel\Addons\SearchIntelligence\Support\Topic\TopicTagProtectionGate::protectedIds(self::SITE, [$topic, $topic + 100]));
        self::assertSame('topic_has_tags', app(\Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicDissolveService::class)->dissolve(self::SITE, $topic)['error'] ?? null);
        try {
            $this->activateCatalog('bags', $owner, 2, ['t_use' => 'Công dụng']);
            self::fail('a revision that drops a tagged Catalog Topic must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('CATALOG_TOPIC_HAS_TAGS', $e->getMessage());
        }
        $this->activateCatalog('bags', $owner, 3, ['t_mat' => 'Chất liệu vải', 't_use' => 'Công dụng', 't_new' => 'Kiểu dáng']); // rename display + add Topic: allowed

        // P4: v5 tag_ids are stored on the proposal and written to the per-website mapping only at Apply; doubt maps nothing.
        $this->confirmOrientations($key = $this->desktopKey($this->manager));
        $k2 = $this->keyword('balo vải bố');
        $k3 = $this->keyword('balo gì đó');
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run]);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$kw, 'decision' => 'keep'],
            ['ref' => 'keyword:'.$k2, 'decision' => 'keep', 'tag_ids' => [1, 1, 2]],
            ['ref' => 'keyword:'.$k3, 'decision' => 'keep', 'tag_ids' => [1], 'doubt' => true, 'doubt_reason' => 'multiple_nodes'],
        ]])->assertOk();
        self::assertSame(0, $db->table('seo_keyword_range_tags')->where('keyword_id', $k2)->count(), 'nothing mapped before Apply');
        // Survey Stability: k2's Tags point to one Website Topic ⇒ system Topic proposal. Rejecting it rejects the Topic
        // only; the Tag mapping is still written at Apply.
        self::assertSame('canonical_tag', json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $k2)->value('proposal'), true)['topic_source'] ?? null);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$k2], 'approve' => false])->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        self::assertSame([1, 2], $db->table('seo_keyword_range_tags')->where('site_id', self::SITE)->where('keyword_id', $k2)->orderBy('tag_id')->pluck('tag_id')->map(fn ($v) => (int) $v)->all());
        self::assertSame(0, $db->table('seo_keyword_range_tags')->where('keyword_id', $k3)->count());
        self::assertSame(['reason' => 'multiple_nodes'], json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $k3)->value('proposal'), true)['doubt']);

        // User resolves Review by merging: relations move, the review Tag disappears.
        $tags->resolveReview(self::SITE, 3, 'merge', 1, $this->manager->id);
        self::assertFalse($db->table('seo_range_tags')->where('id', 3)->exists());
        self::assertSame(1, $db->table('seo_range_tag_topics')->where('tag_id', 1)->where('topic_key', 'catalog:t_mat')->count());
    }

    private function bootRangeTags(): \Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService
    {
        foreach (['seo_keyword_range_tags', 'seo_range_tag_topics', 'seo_range_tags'] as $t) {
            Schema::connection('omi_seo_ai')->dropIfExists($t);
        }
        (require dirname(__DIR__, 2).'/database/migrations/2026_12_11_120000_create_kf_range_tag_tables.php')->up();
        if (! $this->app->bound(\Omnichannel\Addons\SearchFoundation\Contracts\TopicTagProtection::class)) {
            // Same binding as ContentProjectsServiceProvider (addon providers are not booted by this harness).
            $this->app->bind(\Omnichannel\Addons\SearchFoundation\Contracts\TopicTagProtection::class, \Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class);
        }

        return app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class);
    }

    /** @param  array<string, string>  $topics  catalog topic id => name (one node) */
    private function activateCatalog(string $key, int $owner, int $revision, array $topics): void
    {
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class);
        $payload = ['schema_version' => \Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema::VERSION, 'synthesis_mode' => 'semantic', 'nodes' => [[
            'id' => 'node_1', 'name' => 'Balo', 'topics' => array_map(static fn ($id, $name) => ['id' => $id, 'name' => $name, 'ideas' => [['id' => 'i_'.$id, 'name' => 'Ý tưởng '.$name]]], array_keys($topics), $topics),
        ]]];
        $draft = $svc->saveDraft($key, $owner, $payload, $this->owner->id, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $svc->activate($key, (int) ($draft['catalog_revision'] ?? $revision), $owner, $this->owner->id);
    }

    // ---------------------------------------------------------------- KF Architecture Revision P4 (grouping + intent guard)

    public function test_kf_p4_semantic_groups_of_workload_keep_every_keyword_and_split_by_intent(): void
    {
        $a = $this->keyword('giá balo laptop');
        $b = $this->keyword('mua balo laptop');
        $c = $this->keyword('cách chọn balo laptop');
        $d = $this->keyword('balo du lịch');
        $q = $this->keyword('nhận báo giá ngay');
        app(ContentQuarantineService::class)->quarantine(self::SITE, 'keyword', [$q], 'user', $this->manager->id, SeoContentQuarantine::SOURCE_CONTENT_PLAN);
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        config(['semantic.enabled' => true, 'semantic.url' => 'http://semantic.test']);
        \Illuminate\Support\Facades\Http::fake(['semantic.test/v1/keyword-groups/analyses' => \Illuminate\Support\Facades\Http::response(['status' => 'completed', 'groups' => [
            ['group_ref' => 'g-laptop', 'representative_ref' => (string) $a, 'members' => [['ref' => (string) $a], ['ref' => (string) $b], ['ref' => (string) $c]], 'cohesion' => 0.9],
        ]])]);

        $resp = $this->api($key)->postJson($this->url('foundation', 'semantic-groups'), ['site_id' => self::SITE, 'run_ref' => $run]);
        self::assertSame(200, $resp->status(), (string) $resp->getContent());
        $out = $resp->json();
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => ! str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'nhận báo giá'));
        self::assertSame(4, $out['keywords'], 'workload = inventory minus quarantine');
        self::assertSame([['keyword:'.$a, 'keyword:'.$b]], array_column($out['groups'], 'members'), 'informational member split off by the Intent Guard');
        self::assertSame('transactional', $out['groups'][0]['intent']);
        self::assertSame(1, $out['intent_splits']);
        self::assertSame(3, $out['decision_units'], '1 group + 2 singletons; every keyword id kept');
        self::assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('state', '!=', 'queued')->count(), 'grouping writes nothing');
    }

    public function test_kf_k18_deferred_sync_lands_on_snapshot_run_idempotently_and_keeps_v5_fields(): void
    {
        $a = $this->keyword('balo laptop');
        $b = $this->keyword('balo du lịch');
        $late = $this->keyword('balo chống trộm');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $late)->delete(); // simulate: arrived after snapshot
        $sync = fn () => $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'keep', 'tag_ids' => [7]],
            ['ref' => 'keyword:'.$b, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_meaning'],
            ['ref' => 'keyword:'.$late, 'decision' => 'keep'],
        ], 'meta' => ['auto_retrieve' => true, 'batch_no' => 1, 'idempotency_key' => 'b1']])->assertOk();
        $first = $sync()->json('results');
        self::assertSame(['evaluated', 'evaluated', 'rejected'], array_column($first, 'state'), 'Desktop sync (auto_retrieve) lands on queued snapshot rows; keyword outside the snapshot refused');
        $sync(); // retry after a lost acknowledgement: same rows, no duplicates
        $db = DB::connection('omi_seo_ai');
        self::assertSame(2, $db->table('seo_foundation_ledger')->where('run_ref', $run)->count());
        $p = fn (int $id) => json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $id)->value('proposal'), true);
        self::assertSame([7], $p($a)['range_tag_ids']);
        self::assertSame(['reason' => 'unclear_meaning'], $p($b)['doubt']);
        self::assertArrayNotHasKey('range_tag_ids', $p($b));
        self::assertSame(0, (int) $db->table('keyword_meta')->where('meta_key', 'like', 'kf.%')->count(), 'sync is not apply/verify');
    }

    // ---------------------------------------------------------------- K19 (Other = Topic relation, Semantic Scan of Other)

    public function test_kf_b1_b2_generate_tags_workflow_save_dedup_review_guard_incremental_scan_and_isolation(): void
    {
        $tags = $this->bootRangeTags();
        foreach ([self::SITE, self::OTHER_SITE, self::FOREIGN_SITE] as $sid) {
            \App\Models\Site::query()->find($sid)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        }
        $owner = (int) $this->owner->id;
        $this->activateCatalog('bags', $owner, 1, ['t_mat' => 'Chất liệu', 't_use' => 'Công dụng']);
        $db = DB::connection('omi_seo_ai');
        $topicA = $this->topic('Balo chống nước', []);
        $otherSiteTopic = (int) $db->table('seo_topics')->insertGetId(['site_id' => self::OTHER_SITE, 'name' => 'Blog', 'source' => 'manual', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $tagId = static fn (string $label): int => (int) $db->table('seo_range_tags')->where('label', $label)->value('id');

        // Before Generate Tags: not ready, and a NEW v5.1 run is refused before the current run is touched (B2).
        $st = $this->api($key)->getJson($this->url('foundation', 'tags-status', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertSame([false, 'generate_tags', 2, 1, 0], [$st['ready'], $st['next_step'], $st['untagged_catalog_topics'], $st['untagged_website_topics'], $st['active_tags']]);
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'survey_prompt' => 'kf-survey.v5.1'])
            ->assertStatus(409)->assertJsonPath('error.code', 'kf_tags_not_ready');
        self::assertNull($db->table('seo_site_foundations')->where('site_id', self::SITE)->value('run_ref'), 'no run created or replaced');

        // Plan = Topic data only (full: nothing tagged yet), then Save. Another website's Topic is refused in this action.
        $plan = $this->api($key)->getJson($this->url('foundation', 'tags-plan', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertSame(['full', ['t_mat', 't_use'], ['topic:'.$topicA]], [$plan['mode'], array_column($plan['catalog_topics'], 'id'), array_column($plan['website_topics'], 'id')]);
        self::assertArrayNotHasKey('ideas', $plan['catalog_topics'][0]);
        $lines = [
            ['label' => 'Vải chống nước', 'topics' => ['catalog:t_mat', 'site:'.self::SITE.':topic:'.$topicA], 'merged' => ['vải kháng nước']],
            ['label' => 'Ngăn laptop', 'topics' => ['catalog:t_use']],
            ['label' => 'Lấn website khác', 'topics' => ['site:'.self::OTHER_SITE.':topic:'.$otherSiteTopic]],
        ];
        $save = $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => $lines, 'request_ref' => 'gen-1'])->assertOk()->json();
        self::assertSame([2, 0, 0], [$save['created'], $save['reused_exact'], $save['review']]);
        self::assertSame(['topic_out_of_scope', 'no_valid_topic'], array_column($save['rejected'], 'reason'));
        self::assertTrue($save['status']['ready']);
        self::assertFalse($db->table('seo_range_tag_topics')->where('site_id', self::OTHER_SITE)->exists());

        // Retry of the same session (network retry): no new Tag, no new relation, no new scan.
        $counts = [$db->table('seo_range_tags')->count(), $db->table('seo_range_tag_topics')->count()];
        $retry = $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => $lines, 'request_ref' => 'gen-1'])->assertOk()->json();
        self::assertSame([0, 2, 0, []], [$retry['created'], $retry['reused_exact'], $retry['relations'], $retry['semantic_scan']]);
        self::assertSame($counts, [$db->table('seo_range_tags')->count(), $db->table('seo_range_tag_topics')->count()]);

        // Cross-account / cross-site: the foreign website is outside the connection; at service level its scope owns nothing.
        $this->api($key)->getJson($this->url('foundation', 'tags-review', ['site_id' => self::FOREIGN_SITE]))->assertStatus(403);
        $this->api($key)->postJson($this->url('foundation', 'tags-resolve'), ['site_id' => self::FOREIGN_SITE, 'tag_id' => 1, 'action' => 'keep'])->assertStatus(403);
        try {
            $tags->resolveReview(self::FOREIGN_SITE, $tagId('Ngăn laptop'), 'keep', null, $this->manager->id);
            self::fail('a Tag of another account must not be resolvable');
        } catch (\RuntimeException $e) {
            self::assertStringStartsWith('RANGE_TAG_NOT_FOUND', $e->getMessage());
        }
        self::assertSame(0, $tags->saveGeneratedForSite(self::FOREIGN_SITE, [['label' => 'Vải chống nước', 'topics' => ['catalog:t_mat']]])['relations'], 'foreign account cannot attach to this catalog');
        self::assertSame(2, $db->table('seo_range_tags')->where('account_owner_id', $owner)->count());

        // Near-duplicate (Semantic old-vs-new) ⇒ Review, never merged automatically; Review blocks a new v5.1 run.
        config(['semantic.enabled' => true, 'semantic.url' => 'http://semantic.test']);
        \Illuminate\Support\Facades\Http::fake(['semantic.test/v1/concept-matches/analyses' => fn ($req) => \Illuminate\Support\Facades\Http::response(['entities' => [
            ['ref' => $req['entities'][0]['ref'], 'concepts' => [['key' => 'tag:'.$tagId('Vải chống nước'), 'positive_max' => 0.93]]],
        ]])]);
        $near = $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => [['label' => 'Vải chống thấm nước', 'topics' => ['catalog:t_mat']]]])->assertOk()->json();
        config(['semantic.enabled' => false]);
        self::assertSame([1, 1, 'review_tags'], [$near['created'], $near['review'], $near['status']['next_step']]);
        $review = $this->api($key)->getJson($this->url('foundation', 'tags-review', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertSame(['Vải chống thấm nước'], array_column($review['tags'], 'label'), 'only the case that needs a decision');
        self::assertSame($tagId('Vải chống nước'), $review['tags'][0]['near_duplicates'][0]['tag_id']);
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'survey_prompt' => 'kf-survey.v5.1'])->assertStatus(409);
        $reviewId = $review['tags'][0]['id'];
        $this->api($key)->postJson($this->url('foundation', 'tags-resolve'), ['site_id' => self::SITE, 'tag_id' => $reviewId, 'action' => 'merge', 'into_tag_id' => $tagId('Vải chống nước')])
            ->assertOk()->assertJsonPath('status.ready', true);
        $this->api($key)->postJson($this->url('foundation', 'tags-resolve'), ['site_id' => self::SITE, 'tag_id' => $reviewId, 'action' => 'merge', 'into_tag_id' => $tagId('Vải chống nước')])
            ->assertStatus(404); // retry after merge: nothing to resolve, nothing duplicated
        self::assertSame(1, $db->table('seo_range_tag_topics')->where('tag_id', $tagId('Vải chống nước'))->where('topic_key', 'catalog:t_mat')->count());

        // Ready ⇒ v5.1 run starts; a v5.1 Keyword maps Tags at Apply and stays Other (no Topic).
        $kOther = $this->keyword('balo có ngăn laptop');
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'survey_prompt' => 'kf-survey.v5.1'])->assertOk()->json('run_ref');
        self::assertNotSame('', $run);
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'meta' => ['survey_prompt' => 'kf-survey.v5.1'], 'items' => [
            ['ref' => 'keyword:'.$kOther, 'decision' => 'keep', 'tag_ids' => [$tagId('Ngăn laptop')]],
        ]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        self::assertSame([$kOther], app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationTopicScopeService::class)->otherKeywordIds(self::SITE));

        // User adds a Topic ⇒ incremental plan (only that Topic) ⇒ Save ⇒ Semantic Scan of Other once, no Provider.
        $topicC = $this->topic('Balo laptop', []);
        $inc = $this->api($key)->getJson($this->url('foundation', 'tags-plan', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertSame(['incremental', [], ['topic:'.$topicC], 'generate_tags'], [$inc['mode'], $inc['catalog_topics'], array_column($inc['website_topics'], 'id'), $inc['status']['next_step']]);
        $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'restart' => true, 'survey_prompt' => 'kf-survey.v5.1'])->assertStatus(409);
        self::assertSame($run, $db->table('seo_site_foundations')->where('site_id', self::SITE)->value('run_ref'), 'refused restart keeps the current run');
        $incLines = [['reuse' => $tagId('Ngăn laptop'), 'topics' => ['site:'.self::SITE.':topic:'.$topicC]]];
        $scan = $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => $incLines])->assertOk()->json('semantic_scan');
        self::assertSame(['ok', 1, 1, 0], [$scan[0]['status'], $scan[0]['other_scanned'], $scan[0]['moved'], $scan[0]['provider_calls']]);
        self::assertSame($topicC, (int) $db->table('seo_topic_keywords')->where('site_id', self::SITE)->where('keyword_id', $kOther)->value('topic_id'));
        self::assertSame([], $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => $incLines])->assertOk()->json('semantic_scan'), 'scan runs once per new Topic');

        // Historical runs are never gated: a start without the v5 prompt resumes the current run.
        self::assertSame($run, (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->assertOk()->json('run_ref'));
    }

    public function test_kf_k19_other_is_the_topic_relation_and_semantic_scan_moves_only_exact_unique_tag_matches(): void
    {
        $tags = $this->bootRangeTags();
        \App\Models\Site::query()->find(self::SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $owner = (int) $this->owner->id;
        $this->activateCatalog('bags', $owner, 1, ['t_mat' => 'Chất liệu']);
        $db = DB::connection('omi_seo_ai');
        $inTopic = $this->keyword('balo vải dù laptop');
        $o1 = $this->keyword('balo vải dù');
        $o2 = $this->keyword('các loại chất liệu vải');
        $o3 = $this->keyword('túi tote');
        $o4 = $this->keyword('balo chống nước');
        $qk = $this->keyword('click vào đây');
        $late = $this->keyword('vải dù là gì');
        $existing = $this->topic('Balo laptop', [$inTopic]);
        $tags->saveGenerated('bags', $owner, [
            ['label' => 'Vải dù', 'topics' => ['catalog:t_mat']],
            ['label' => 'Chất liệu vải', 'topics' => ['catalog:t_mat', 'site:'.self::SITE.':topic:'.$existing]],
        ]);

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$inTopic, 'decision' => 'keep', 'tag_ids' => [1]],
            ['ref' => 'keyword:'.$o1, 'decision' => 'keep', 'tag_ids' => [1], 'industry_zone' => 'outside'],
            ['ref' => 'keyword:'.$o2, 'decision' => 'keep', 'tag_ids' => [2], 'confidence' => 0.3], // stays in Manager Review
            ['ref' => 'keyword:'.$o3, 'decision' => 'keep'],
            ['ref' => 'keyword:'.$o4, 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1'],
            ['ref' => 'keyword:'.$qk, 'decision' => 'quarantine', 'reason' => 'CTA'],
        ]])->assertOk(); // $late: retrieved, never evaluated
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();

        $scope = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationTopicScopeService::class);
        $sum = $scope->summary(self::SITE, $run);
        self::assertSame(['in_topic' => 1, 'other' => 4, 'quarantine_proposed' => 1, 'quarantined' => 0], $sum['counts'], 'Other from the Topic relation: Skill matched / zone outside do not decide it; unevaluated and quarantine are not Other');
        self::assertSame(5, $sum['denominator']);
        self::assertEqualsCanonicalizing([$o1, $o2, $o3, $o4], $scope->otherKeywordIds(self::SITE));
        self::assertNotContains($late, $scope->otherKeywordIds(self::SITE));
        self::assertSame(0, $db->table('seo_topics')->where('site_id', self::SITE)->whereRaw('LOWER(name) IN (?, ?)', ['other', 'khác'])->count(), 'no physical Other Topic');
        $metrics = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryAlignmentMetricsService::class)->forSite(self::SITE, 'bags', $owner);
        self::assertSame(4, $metrics['topic_scope']['counts']['other']);
        self::assertSame('skill_mapping', $metrics['classification']['scope']);

        // User adds a Topic, then Generate Tags for it (reusing Canonical Tags) → Semantic Scan of Other, no Provider.
        $new = $this->topic('Vải dù', []);
        $dry = $scope->scanOtherForTopic(self::SITE, $new, $this->manager->id, true);
        self::assertSame('no_active_tags', $dry['status'], 'no Tag yet: nothing to compare');
        // Faked up front (first matching stub wins); Semantic stays disabled until the candidate check below.
        \Illuminate\Support\Facades\Http::fake(['semantic.test/v1/concept-matches/analyses' => \Illuminate\Support\Facades\Http::response(['entities' => [
            ['ref' => 'keyword:'.$o4, 'concepts' => [['key' => 'tag:1', 'positive_max' => 0.91]]],
        ]])]);
        $gen = $tags->saveGenerated('bags', $owner, [
            ['reuse' => 1, 'topics' => ['site:'.self::SITE.':topic:'.$new]],
            ['reuse' => 2, 'topics' => ['site:'.self::SITE.':topic:'.$new]],
            ['label' => 'Vải dù chống thấm', 'topics' => ['site:'.self::SITE.':topic:'.$new]],
        ], null, $this->manager->id);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $scan = $gen['semantic_scan'][0];
        // Survey Stability: o2's Tag pointed to $existing alone at Survey ⇒ it carries a system Topic proposal (in review),
        // which Semantic Scan leaves to the Manager.
        self::assertSame(['ok', 3, 1, 1, 0, 1], [$scan['status'], $scan['other_scanned'], $scan['matched'], $scan['moved'], $scan['provider_calls'], $scan['in_review']]);
        self::assertSame([], $scan['ambiguous']);
        self::assertSame($new, (int) $db->table('seo_topic_keywords')->where('site_id', self::SITE)->where('keyword_id', $o1)->value('topic_id'));
        self::assertSame($existing, (int) $db->table('seo_topic_keywords')->where('site_id', self::SITE)->where('keyword_id', $inTopic)->value('topic_id'), 'a Keyword with a Topic is never moved');
        self::assertFalse($db->table('seo_topic_keywords')->whereIn('keyword_id', [$o2, $o3, $o4])->exists(), 'no match / ambiguous ⇒ stays Other');
        self::assertSame(['in_topic' => 2, 'other' => 3], array_intersect_key($scope->summary(self::SITE, $run)['counts'], ['in_topic' => 0, 'other' => 0]));

        // Idempotent: a second scan moves nothing; only the newly tagged Topic is scanned on later Generate Tags.
        self::assertSame(0, $scope->scanOtherForTopic(self::SITE, $new, $this->manager->id)['moved']);
        self::assertSame([], $tags->saveGenerated('bags', $owner, [['reuse' => 1, 'topics' => ['site:'.self::SITE.':topic:'.$new]]])['semantic_scan']);

        // Semantic similarity alone is a review candidate only — it never moves a Keyword.
        config(['semantic.enabled' => true, 'semantic.url' => 'http://semantic.test']);
        $cand =$scope->scanOtherForTopic(self::SITE, $new, $this->manager->id);
        self::assertSame([['ref' => 'keyword:'.$o4, 'tag_id' => 1, 'score' => 0.91]], $cand['candidates']);
        self::assertSame(0, $cand['moved']);
        self::assertFalse($db->table('seo_topic_keywords')->where('keyword_id', $o4)->exists());
    }

    public function test_kf_survey_stability_canonical_tag_topic_proposal_only_when_unique_and_never_overwrites(): void
    {
        $tags = $this->bootRangeTags();
        \App\Models\Site::query()->find(self::SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $owner = (int) $this->owner->id;
        $this->activateCatalog('bags', $owner, 1, ['t_mat' => 'Chất liệu']);
        $db = DB::connection('omi_seo_ai');
        $has = $this->keyword('balo laptop 15 inch');
        $t1 = $this->topic('Balo laptop', [$has]);
        $t2 = $this->topic('Vải dù', []);
        $k = [];
        foreach (['unique', 'ambiguous', 'catalog_only', 'with_catalog', 'doubt', 'agent_topic', 'given_meanwhile', 'bad_agent_ref'] as $n) {
            $k[$n] = $this->keyword('kw '.$n);
        }
        $tags->saveGenerated('bags', $owner, [
            ['label' => 'Balo laptop', 'topics' => ['site:'.self::SITE.':topic:'.$t1]],
            ['label' => 'Vải', 'topics' => ['site:'.self::SITE.':topic:'.$t1, 'site:'.self::SITE.':topic:'.$t2]],
            ['label' => 'Chất liệu', 'topics' => ['catalog:t_mat']],
        ]);
        $id = fn (string $label): int => (int) $db->table('seo_range_tags')->where('label', $label)->value('id');
        [$a, $b, $c] = [$id('Balo laptop'), $id('Vải'), $id('Chất liệu')];

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $res = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$has, 'decision' => 'keep', 'tag_ids' => [$a]],
            ['ref' => 'keyword:'.$k['unique'], 'decision' => 'keep', 'tag_ids' => [$a], 'confidence' => 0.3],
            ['ref' => 'keyword:'.$k['ambiguous'], 'decision' => 'keep', 'tag_ids' => [$b]],
            ['ref' => 'keyword:'.$k['catalog_only'], 'decision' => 'keep', 'tag_ids' => [$c]],
            ['ref' => 'keyword:'.$k['with_catalog'], 'decision' => 'keep', 'tag_ids' => [$a, $c], 'confidence' => 0.3],
            ['ref' => 'keyword:'.$k['doubt'], 'decision' => 'keep', 'tag_ids' => [$a], 'doubt' => true],
            ['ref' => 'keyword:'.$k['agent_topic'], 'decision' => 'keep', 'tag_ids' => [$a], 'topic_ref' => 'topic:'.$t2, 'reason' => 'agent', 'confidence' => 0.3],
            ['ref' => 'keyword:'.$k['given_meanwhile'], 'decision' => 'keep', 'tag_ids' => [$a], 'confidence' => 0.3],
            ['ref' => 'keyword:'.$k['bad_agent_ref'], 'decision' => 'keep', 'tag_ids' => [$a], 'topic_ref' => 'catalog:t_mat', 'confidence' => 0.3],
        ]])->assertOk();
        self::assertSame(4, $res->json('counts.topic_from_tags'));
        $prop = fn (int $kid): array => json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $kid)->value('proposal'), true) ?: [];
        foreach (['unique', 'with_catalog', 'given_meanwhile', 'bad_agent_ref'] as $n) {
            self::assertSame(['topic:'.$t1, 'canonical_tag', [$a]], [$prop($k[$n])['topic_ref'] ?? null, $prop($k[$n])['topic_source'] ?? null, $prop($k[$n])['topic_tag_ids'] ?? null], $n);
        }
        foreach (['ambiguous', 'catalog_only', 'doubt'] as $n) {
            self::assertArrayNotHasKey('topic_ref', $prop($k[$n]), $n.': not clear ⇒ stays Other, no forced mapping');
        }
        self::assertArrayNotHasKey('topic_ref', $prop($has), 'a Keyword with a Topic gets no system proposal');
        self::assertSame(['topic:'.$t2, null], [$prop($k['agent_topic'])['topic_ref'], $prop($k['agent_topic'])['topic_source'] ?? null], 'the Agent proposal is kept as is');

        // A Topic given meanwhile (user / Semantic Scan) is never overwritten by the approved system proposal.
        $db->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $t2, 'keyword_id' => $k['given_meanwhile'], 'source' => 'manual', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);
        $refs = array_map(static fn (int $v): string => 'keyword:'.$v, [$k['unique'], $k['with_catalog'], $k['given_meanwhile']]);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => $refs, 'approve' => true])->assertJsonPath('changed', 3);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'refs' => ['keyword:'.$k['agent_topic']], 'approve' => false])->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $topicOf = fn (int $kid): ?int => ($v = $db->table('seo_topic_keywords')->where('site_id', self::SITE)->where('keyword_id', $kid)->value('topic_id')) === null ? null : (int) $v;
        self::assertSame([$t1, $t1, $t2], [$topicOf($k['unique']), $topicOf($k['with_catalog']), $topicOf($k['given_meanwhile'])]);
        $ledger = $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $k['given_meanwhile'])->first();
        self::assertSame('applied', (string) $ledger->state);
        self::assertSame('keyword_has_topic', json_decode((string) $ledger->result, true)['topic']['reason'] ?? null);
        self::assertNull($topicOf($k['ambiguous']));

        // Tag mapping is separate from the Topic review: a Topic proposal still waiting (bad_agent_ref, system) or
        // rejected (agent_topic) never holds back valid Tags; Nghi vấn maps nothing; no Topic is written for them.
        $tagsOf = fn (int $kid): array => $db->table('seo_keyword_range_tags')->where('site_id', self::SITE)->where('keyword_id', $kid)->orderBy('tag_id')->pluck('tag_id')->map(static fn ($v): int => (int) $v)->all();
        self::assertSame('proposed', (string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $k['bad_agent_ref'])->value('state'));
        self::assertSame([[$a], [$a], [$b], [], [$a]], [$tagsOf($k['bad_agent_ref']), $tagsOf($k['agent_topic']), $tagsOf($k['ambiguous']), $tagsOf($k['doubt']), $tagsOf($k['unique'])]);
        self::assertSame([null, null], [$topicOf($k['bad_agent_ref']), $topicOf($k['agent_topic'])]);
    }

    // ---------------------------------------------------------------- KF V5.2 Manager Review (real run snapshot)

    /**
     * Regression from the real KF V5.2 run of site 2 (1168 Keywords; phrases/Topic names anonymized, Agent output,
     * Tags and Skill mapping unchanged). Before the fix the JSON-substring predicate put all 1135 keep rows into
     * "Chuyển Topic" and a bulk approve/reject changed Giữ nguyên rows.
     */
    public function test_kf_v52_manager_review_real_run_tabs_bulk_scope_doubt_and_skill_map(): void
    {
        $fx = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/kf-v52-manager-review-run.json'), true);
        $db = DB::connection('omi_seo_ai');
        $this->bootRangeTags();
        \App\Models\Site::query()->find(self::SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $owner = (int) $this->owner->id;
        $catalogs = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class);
        $draft = $catalogs->saveDraft('bags', $owner, ['schema_version' => \Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema::VERSION,
            'synthesis_mode' => 'semantic', 'nodes' => $fx['catalog']['nodes']], $this->owner->id, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $catalogs->activate('bags', (int) $draft['catalog_revision'], $owner, $this->owner->id);

        // Website Topics (synthetic names), Keywords with their current Topic, Canonical Tags with the run's ids/relations.
        $topicMap = [];
        $topicOf = function (?string $ref) use (&$topicMap): ?string {
            if ($ref === null) {
                return null;
            }
            $topicMap[$ref] ??= $this->topic('Balo chủ đề '.substr($ref, 6), []);

            return 'topic:'.$topicMap[$ref];
        };
        $back = [];
        // The fixture has no texts. A Keyword gets the name of the Topic the Agent proposed (itself or through one Tag), so
        // that the semantic check has the same evidence a real supported proposal has.
        $tagTopics = array_column($fx['tags'], 'website_topics', 'id');
        $named = [];
        foreach ($fx['items'] as $it) {
            $via = array_values(array_unique(array_merge([], ...array_map(static fn ($id): array => $tagTopics[$id] ?? [], (array) ($it['tag_ids'] ?? $it['range_tag_ids'] ?? [])))));
            $ref = $it['topic_ref'] ?? (count($via) === 1 ? $via[0] : null);
            $named[$it['ref']] = $ref !== null && ($it['decision'] ?? 'keep') === 'keep' ? 'balo chủ đề '.substr($ref, 6).' ' : '';
        }
        foreach ($fx['inventory'] as $row) {
            $kid = $this->keyword(($named[$row['ref']] ?? '').'kw '.substr($row['ref'], 8));
            $back['keyword:'.$kid] = $row['ref'];
            if (($t = $topicOf($row['topic_ref'])) !== null) {
                $db->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => (int) substr($t, 6), 'keyword_id' => $kid, 'source' => 'manual', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        $tagNode = [];
        $topicToNode = [];
        foreach ($fx['catalog']['nodes'] as $n) {
            foreach ($n['topics'] as $t) {
                $topicToNode[$t['id']] = $n['id'];
            }
        }
        foreach ($fx['tags'] as $t) {
            $norm = \Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::normalize($t['label']);
            $db->table('seo_range_tags')->insert(['id' => $t['id'], 'industry_context_key' => 'bags', 'account_owner_id' => $owner, 'label' => $norm['label'], 'label_key' => $norm['key'], 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            foreach ($t['catalog_topics'] as $ct) {
                $db->table('seo_range_tag_topics')->insert(['tag_id' => $t['id'], 'topic_key' => 'catalog:'.$ct, 'topic_kind' => 'catalog', 'catalog_topic_id' => $ct, 'created_at' => now(), 'updated_at' => now()]);
                $tagNode[$t['id']] ??= $topicToNode[$ct] ?? null;
            }
            foreach ($t['website_topics'] as $wt) {
                $tid = (int) substr((string) $topicOf($wt), 6);
                $db->table('seo_range_tag_topics')->insert(['tag_id' => $t['id'], 'topic_key' => 'site:'.self::SITE.':topic:'.$tid, 'topic_kind' => 'website', 'site_id' => self::SITE, 'topic_id' => $tid, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        // Replay the real Agent output through the production propose() path (no Provider).
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $byRef = array_column($fx['items'], null, 'ref');
        for ($i = 0; $i < 20; $i++) {
            $got = (array) $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run, 'size' => 200])->json('items');
            if ($got === []) {
                break;
            }
            $items = [];
            foreach ($got as $g) {
                $it = $byRef[$back[$g['ref']]];
                $it['ref'] = $g['ref'];
                if (isset($it['topic_ref'])) {
                    $it['topic_ref'] = $topicOf($it['topic_ref']);
                }
                if (isset($it['skill_mapping']['evidence']['keyword_ref'])) {
                    $it['skill_mapping']['evidence']['keyword_ref'] = $g['ref'];
                }
                $items[] = $it;
            }
            $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items])->assertOk();
        }
        $ledger = fn () => $db->table('seo_foundation_ledger')->where('run_ref', $run);
        self::assertSame(1168, $ledger()->whereIn('state', ['evaluated', 'proposed', 'approved'])->count());
        self::assertSame(1135, $ledger()->where('proposal', 'like', '%"topic_ref"%')->where('decision', 'keep')->count(), 'the old substring predicate matched every keep row');
        $withTopicKey = $ledger()->get(['proposal'])->filter(static fn ($r) => array_key_exists('topic_ref', json_decode((string) $r->proposal, true) ?: []))->count();

        // P0/P1 tabs: counts from structured fields (187 high-confidence proposals auto-approved by >= 50% rule).
        $review = fn (array $q) => $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run] + $q))->assertOk()->json();
        $r = $review(['category' => 'topic', 'per_page' => 200]);
        $s = $r['summary'];
        $total = static fn (array $c): int => array_sum($c);
        self::assertSame($withTopicKey, $r['total']);
        self::assertSame([1168, 33, 11], [$total($s['all']), $total($s['quarantine']), $total($s['doubt'])]);
        self::assertSame(187, ($s['quarantine']['approved'] ?? 0) + ($s['topic']['approved'] ?? 0), '33 Cách ly + Chuyển Topic = 187 auto-approved of the real run');
        self::assertSame(187, $total($s['quarantine']) + $total($s['topic']));
        self::assertSame(['evaluated'], array_keys($s['unchanged']), 'Giữ nguyên = evaluated rows without a proposal');
        $plainKeep = $ledger()->get(['decision', 'proposal'])->filter(static function ($r): bool {
            $pp = json_decode((string) $r->proposal, true) ?: [];

            return $r->decision !== 'quarantine' && ! isset($pp['topic_ref']) && ! isset($pp['doubt']);
        })->count();
        self::assertSame($plainKeep, $total($s['unchanged']));
        self::assertSame(0, count(array_filter($r['items'], static fn ($i) => $i['state'] === 'evaluated')), 'no Giữ nguyên row in Chuyển Topic');
        $topicProposed = (int) ($s['topic']['approved'] ?? 0);

        // P0 bulk scope: tab Chuyển Topic changes only its proposals; Giữ nguyên rows stay untouched.
        $evaluated = fn () => $ledger()->where('state', 'evaluated')->orderBy('id')->pluck('id')->all();
        $before = $evaluated();
        $decide = fn (array $body) => $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run] + $body);
        $decide(['category' => 'topic', 'approve' => true])->assertOk()->assertJsonPath('changed', 0);
        $decide(['category' => 'topic', 'approve' => false])->assertOk()->assertJsonPath('changed', $topicProposed);
        $decide(['category' => 'topic', 'approve' => true])->assertOk()->assertJsonPath('changed', $topicProposed);
        self::assertSame($before, $evaluated());
        self::assertSame(0, $ledger()->where('state', 'evaluated')->whereNotNull('decided_at')->count());
        foreach (['all', 'unchanged', 'doubt', 'keep', 'new_topic', 'tags'] as $cat) {
            $decide(['category' => $cat, 'approve' => true])->assertStatus(422)->assertJsonPath('error.code', 'review_category_not_decidable');
        }
        // Explicit ids mixing Cách ly + Giữ nguyên inside the Cách ly tab: only Cách ly changes.
        $q = array_column($review(['category' => 'quarantine', 'per_page' => 200])['items'], 'ledger_id');
        $mixed = array_merge($q, array_slice($before, 0, 5));
        $decide(['ledger_ids' => $mixed, 'category' => 'quarantine', 'approve' => true])->assertStatus(422)->assertJsonPath('error.code', 'quarantine_review_single_only');
        self::assertSame(0, $this->reviewQuarantineIndividually($key, $run), 'all 33 high-confidence quarantine rows already auto-approved');
        $decide(['ledger_ids' => array_slice($before, 0, 5), 'approve' => false])->assertOk()->assertJsonPath('changed', 0);
        self::assertSame($before, $evaluated());
        // Another run's / site's ids are never changed.
        $decide(['ledger_ids' => [999999], 'approve' => true])->assertJsonPath('changed', 0);

        // P1 Nghi vấn: manual handling, never blocks the workflow.
        $doubts = $review(['category' => 'doubt'])['items'];
        self::assertCount(11, $doubts);
        self::assertNotEmpty($doubts[0]['proposal']['doubt']['reason']);
        $plain = array_values(array_filter($doubts, static fn ($i) => $i['state'] === 'evaluated'));
        [$d1, $d2, $d3, $d4] = array_slice($plain, 0, 4);
        $tag = (int) array_key_first(array_filter($tagNode));
        $node = $tagNode[$tag];
        $otherNode = current(array_filter(array_column($fx['catalog']['nodes'], 'id'), static fn ($id) => $id !== $node));
        $resolve = fn (array $body) => $this->api($key)->postJson($this->url('foundation', 'doubt-resolve'), ['site_id' => self::SITE, 'run_ref' => $run] + $body);
        $resolve(['ledger_ids' => [$d1['ledger_id']], 'action' => 'assign', 'skill_node_id' => $otherNode, 'tag_ids' => [$tag]])->assertStatus(422)->assertJsonPath('error.code', 'doubt_tag_node_mismatch');
        $resolve(['ledger_ids' => [$d1['ledger_id']], 'action' => 'assign', 'skill_node_id' => 'not-a-node'])->assertStatus(422)->assertJsonPath('error.code', 'doubt_node_unknown');
        $resolve(['ledger_ids' => [$d1['ledger_id'], $before[0]], 'action' => 'assign', 'skill_node_id' => $node, 'tag_ids' => [$tag]])
            ->assertStatus(422)->assertJsonPath('error.code', 'doubt_review_single_only');
        $resolve(['ledger_ids' => [$d1['ledger_id']], 'action' => 'assign', 'skill_node_id' => $node, 'tag_ids' => [$tag]])->assertOk()->assertJsonPath('changed', 1);
        $resolve(['ledger_ids' => [$d2['ledger_id']], 'action' => 'quarantine'])->assertOk()->assertJsonPath('changed', 1);
        $resolve(['ledger_ids' => [$d3['ledger_id']], 'action' => 'keep'])->assertOk()->assertJsonPath('changed', 1);
        $resolve(['ledger_ids' => [$d4['ledger_id']], 'action' => 'assign', 'tag_ids' => [$tag]])->assertOk();
        $resolve(['ledger_ids' => [$d4['ledger_id']], 'action' => 'reopen'])->assertOk();
        $p = fn (int $id): array => json_decode((string) $db->table('seo_foundation_ledger')->where('id', $id)->value('proposal'), true) ?: [];
        self::assertSame([[$tag], 'assign', 'evaluated'], [$p($d1['ledger_id'])['range_tag_ids'], $p($d1['ledger_id'])['doubt']['resolution']['action'], (string) $db->table('seo_foundation_ledger')->where('id', $d1['ledger_id'])->value('state')]);
        self::assertSame(['quarantine', 'approved'], [(string) $db->table('seo_foundation_ledger')->where('id', $d2['ledger_id'])->value('decision'), (string) $db->table('seo_foundation_ledger')->where('id', $d2['ledger_id'])->value('state')]);
        self::assertArrayNotHasKey('resolution', $p($d4['ledger_id'])['doubt']);
        self::assertArrayNotHasKey('range_tag_ids', $p($d4['ledger_id']));
        $before = array_values(array_diff($before, [$d2['ledger_id']])); // d2 (a Nghi vấn row) became an approved Cách ly by the Owner
        self::assertSame($before, $evaluated(), 'd1/d3/d4 stay evaluated; no Giữ nguyên row changed');
        self::assertSame(8, count(array_filter($review(['category' => 'doubt', 'doubt_state' => 'open'])['items'])));
        self::assertFalse($this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->json('checks.decisions_made'), 'open Nghi vấn must block decisions_made');

        // P1 Skill Map: Node → Catalog Topic → Tag → Keyword with names; Survey Preview ≠ official.
        $st = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json();
        self::assertTrue($st['available']);
        self::assertSame('preview', $st['mode']);
        self::assertCount(9, $st['nodes']);
        self::assertSame(36, array_sum(array_map(static fn ($n) => count($n['catalog_topics']), $st['nodes'])));
        foreach ($st['nodes'] as $n) {
            self::assertNotSame($n['node_id'], $n['name']);
            self::assertLessThanOrEqual($n['coverage']['denominator'], $n['coverage']['numerator']);
            self::assertSame(count($n['catalog_topics']), $n['coverage']['denominator']);
        }
        self::assertSame(34, $st['excluded']['quarantine'], '33 Cách ly + 1 Nghi vấn chuyển Cách ly');
        self::assertSame(8, $st['buckets']['doubt_open']['keywords']);
        $d1Ref = 'keyword:'.(int) $db->table('seo_foundation_ledger')->where('id', $d1['ledger_id'])->value('keyword_id');
        $tagRefs = [];
        foreach ($st['nodes'] as $n) {
            foreach ($n['catalog_topics'] as $ct) {
                foreach ($ct['tags'] as $tg) {
                    self::assertNotSame('', $tg['label']);
                    if ($tg['tag_id'] === $tag && $n['node_id'] === $node) {
                        $tagRefs = array_merge($tagRefs, array_column($tg['items'], 'ref'));
                    }
                }
            }
        }
        self::assertContains($d1Ref, $tagRefs, 'resolved Nghi vấn shows under its assigned Tag');
        $off = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        self::assertSame([false, 'no_applied_mapping'], [$off['available'], $off['reason']]);
        $m = $this->api($key)->getJson($this->url('foundation', 'metrics', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertTrue($m['skill_coverage']['preview']['available']);
        self::assertFalse($m['node_coverage']['available'], 'no official Coverage before Apply — not 0%');
        self::assertSame([null], array_values(array_unique(array_column($m['node_coverage']['nodes'], 'coverage'))));

        // Apply (test DB only): Giữ nguyên rows stay evaluated, their Tags become official; Coverage then comes from Apply.
        for ($i = 0; $i < 10; $i++) {
            if ((int) $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json('remaining') === 0) {
                break;
            }
        }
        self::assertSame($before, $evaluated());
        $off = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        self::assertTrue($off['available']);
        self::assertGreaterThan(0, $off['data_quality']['keywords_reaching_catalog_topic']);
        $m = $this->api($key)->getJson($this->url('foundation', 'metrics', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertTrue($m['node_coverage']['available']);
        self::assertTrue($m['industry_coverage']['available']);
        self::assertGreaterThan(0, $m['industry_coverage']['numerator']);
        self::assertSame(36, $m['skill_coverage']['official']['denominator']);
        // KF V6 compatibility: a V5.2 run gets its official Skill Node at Apply, never a Catalog Topic (it had none);
        // the Tag path still places its Keywords and Verify accepts the run.
        $official = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSkillMappingService::class)->current(self::SITE);
        self::assertNotEmpty($official);
        self::assertSame([null], array_values(array_unique(array_map(static fn ($v) => $v['catalog_topic_id'] ?? null, $official))));
        self::assertGreaterThan(0, count(array_filter($official, static fn ($v) => $v['skill_node_id'] !== null)));
        self::assertSame(0, $off['data_quality']['keywords_with_audit_catalog_topic']);
        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertTrue($v['checks']['skill_mapping_recorded']);
        self::assertSame(0, $v['skill_mapping']['with_catalog_topic']);
    }

    // ---------------------------------------------------------------- kf-survey.v6 Semantic-assisted Group Audit

    /** Catalog with one Node, Tags for every Topic, a v6 run. @return array{key: string, run: string, topic: int, tag: callable} */
    private function bootV6Run(array $phrases): array
    {
        $this->bootRangeTags();
        \App\Models\Site::query()->find(self::SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $this->activateCatalog('bags', (int) $this->owner->id, 1, ['t_mat' => 'Chất liệu', 't_use' => 'Công dụng']);
        $db = DB::connection('omi_seo_ai');
        $topic = $this->topic('Balo mầm non', []);
        $ids = [];
        foreach ($phrases as $p) {
            $ids[$p] = $this->keyword($p);
        }
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => [
            ['label' => 'May balo mầm non', 'topics' => ['catalog:t_use', 'site:'.self::SITE.':topic:'.$topic]],
            ['label' => 'Vải nylon', 'topics' => ['catalog:t_mat']],
        ]])->assertOk();
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'survey_prompt' => 'kf-survey.v6'])->assertOk()->json('run_ref');

        return ['key' => $key, 'run' => $run, 'topic' => $topic, 'ids' => $ids, 'tag' => static fn (string $label): int => (int) $db->table('seo_range_tags')->where('label', $label)->value('id')];
    }

    public function test_kf_v6_candidate_groups_endpoint_keeps_v1_contract_and_proposes_only(): void
    {
        $r = $this->bootV6Run(['may balo mầm non', 'Xưởng may balo mầm non', 'balo mầm non hình thú', 'báo giá balo mầm non', 'đánh giá năng lực xưởng may balo', 'vải nylon là gì']);
        $ids = $r['ids'];
        config(['semantic.enabled' => true, 'semantic.url' => 'http://semantic.test']);
        $conceptDown = false;
        \Illuminate\Support\Facades\Http::fake([
            'semantic.test/v1/keyword-groups/analyses' => \Illuminate\Support\Facades\Http::response(['status' => 'completed', 'groups' => [
                ['group_ref' => 'g-1', 'members' => [['ref' => (string) $ids['đánh giá năng lực xưởng may balo']], ['ref' => (string) $ids['báo giá balo mầm non']]]],
            ]]),
            'semantic.test/v1/concept-matches/analyses' => function ($req) use (&$conceptDown, $r) { return $conceptDown ? \Illuminate\Support\Facades\Http::response([], 503) : \Illuminate\Support\Facades\Http::response(['entities' => array_map(
                fn ($e) => ['ref' => $e['ref'], 'concepts' => [['key' => 'tag:'.($r['tag'])('May balo mầm non'), 'positive_max' => 0.9], ['key' => 'ct:t_use', 'positive_max' => 0.7], ['key' => 'ct:t_mat', 'positive_max' => 0.2]]],
                $req['entities'])]); },
        ]);
        $v2 = $this->api($r['key'])->postJson($this->url('foundation', 'semantic-groups'), ['site_id' => self::SITE, 'run_ref' => $r['run'], 'policy' => 'kf.grouping.candidate.v2'])->assertOk()->json();
        self::assertSame(['kf.grouping.candidate.v2', 'ok', 6], [$v2['policy'], $v2['candidates_status'], $v2['keywords']]);
        $all = array_merge(array_merge([], ...array_column($v2['groups'], 'members')), array_keys($v2['singletons']));
        sort($all);
        $exp = array_map(static fn (int $id): string => 'keyword:'.$id, array_values($ids));
        sort($exp);
        self::assertSame($exp, $all, 'every workload Keyword exactly once');
        $g = $v2['groups'][0];
        self::assertSame(['keyword:'.$ids['may balo mầm non'], 'keyword:'.$ids['Xưởng may balo mầm non'], 'keyword:'.$ids['balo mầm non hình thú']], $g['members']);
        self::assertSame(['tag_anchor', 'general', 'node_1'], [$g['kind'], $g['intent'], $g['candidates']['nodes'][0]['id']]);
        self::assertSame('t_use', $g['candidates']['catalog_topics'][0]['id']);
        self::assertSame('topic:'.$r['topic'], $g['candidates']['website_topics'][0]['ref']);
        self::assertSame('informational', $v2['singletons']['keyword:'.$ids['đánh giá năng lực xưởng may balo']]['intent'], '"đánh giá" is not a price intent');
        self::assertArrayHasKey('keyword:'.$ids['báo giá balo mầm non'], $v2['singletons'], 'different intent: similarity alone never groups');
        \Illuminate\Support\Facades\Http::assertSent(fn ($req) => str_contains($req->url(), 'concept-matches') && str_contains(json_encode($req->data(), JSON_UNESCAPED_UNICODE), 'Công dụng'));
        // v1 (V5.2 runs) unchanged: no policy ⇒ the old shape and guard.
        $v1 = $this->api($r['key'])->postJson($this->url('foundation', 'semantic-groups'), ['site_id' => self::SITE, 'run_ref' => $r['run']])->assertOk()->json();
        self::assertSame('kf.grouping.hybrid+intent_guard.v1', $v1['policy']);
        self::assertSame([['keyword:'.$ids['báo giá balo mầm non'], 'keyword:'.$ids['đánh giá năng lực xưởng may balo']]], array_column($v1['groups'], 'members'), 'v1 still reads "đánh giá" as transactional');
        // Concept matching down: groups still form, candidates empty, nothing written anywhere.
        $conceptDown = true;
        $down = $this->api($r['key'])->postJson($this->url('foundation', 'semantic-groups'), ['site_id' => self::SITE, 'run_ref' => $r['run'], 'policy' => 'kf.grouping.candidate.v2'])->assertOk()->json();
        self::assertSame(['unavailable', 1], [$down['candidates_status'], $down['group_count']], 'Tag-anchored group still forms');
        self::assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $r['run'])->where('state', '!=', 'queued')->count(), 'Candidate Groups write nothing');
        self::assertSame(0, (int) DB::connection('omi_seo_ai')->table('seo_keyword_range_tags')->count());
    }

    public function test_kf_v6_propose_keeps_valid_catalog_topic_drops_foreign_and_skill_map_reads_it_directly(): void
    {
        $r = $this->bootV6Run(['may balo mầm non', 'Xưởng may balo mầm non', 'balo nylon đi học', 'balo lạ']);
        $ids = $r['ids'];
        $db = DB::connection('omi_seo_ai');
        $propose = fn (array $items) => $this->api($r['key'])->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $r['run'], 'items' => $items, 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true, 'batch_no' => 1]])->assertOk()->json();
        $out = $propose([
            ['ref' => 'keyword:'.$ids['may balo mầm non'], 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1', 'catalog_topic_id' => 't_use', 'tag_ids' => [($r['tag'])('May balo mầm non')], 'group_ref' => 'cg:0001', 'mapping_source' => 'group'],
            ['ref' => 'keyword:'.$ids['Xưởng may balo mầm non'], 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1', 'catalog_topic_id' => 'not-a-topic', 'group_ref' => 'cg:0001', 'mapping_source' => 'exception', 'exception_reason' => 'different_catalog_topic'],
            ['ref' => 'keyword:'.$ids['balo nylon đi học'], 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1', 'catalog_topic_id' => null, 'mapping_source' => 'single'],
            ['ref' => 'keyword:'.$ids['balo lạ'], 'decision' => 'keep', 'industry_zone' => 'other', 'catalog_topic_id' => 't_mat', 'group_ref' => 'DROP TABLE', 'mapping_source' => 'agent'],
        ]);
        self::assertSame(2, $out['counts']['catalog_topic_rejected'], 'unknown Topic and Topic without a Node are dropped, never moved');
        $p = fn (int $id): array => json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $r['run'])->where('keyword_id', $id)->value('proposal'), true);
        $a = $p($ids['may balo mầm non']);
        self::assertSame(['t_use', 'cg:0001', 'group'], [$a['skill_mapping']['catalog_topic_id'], $a['group_ref'], $a['mapping_source']]);
        $b = $p($ids['Xưởng may balo mầm non']);
        self::assertArrayNotHasKey('catalog_topic_id', $b['skill_mapping']);
        self::assertSame(['node_1', 'exception', 'different_catalog_topic'], [$b['skill_mapping']['skill_node_id'], $b['mapping_source'], $b['exception_reason']], 'Skill Node kept without a Catalog Topic');
        self::assertArrayNotHasKey('catalog_topic_id', $p($ids['balo nylon đi học'])['skill_mapping']);
        $d = $p($ids['balo lạ']);
        self::assertArrayNotHasKey('catalog_topic_id', $d['skill_mapping']);
        self::assertArrayNotHasKey('group_ref', $d);
        self::assertArrayNotHasKey('mapping_source', $d);

        $st = $this->api($r['key'])->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'run_ref' => $r['run']]))->assertOk()->json();
        self::assertTrue($st['available']);
        $topics = array_column($st['nodes'][0]['catalog_topics'], null, 'catalog_topic_id');
        self::assertSame([1, 1], [$topics['t_use']['keywords'], $topics['t_use']['audit_keywords']], 'direct Audit Catalog Topic and the Catalog Tag path name the same Keyword once');
        self::assertSame([0, 0], [$topics['t_mat']['keywords'], $topics['t_mat']['audit_keywords']], 'no Website Tag / guess fills Coverage');
        self::assertSame(1, $st['data_quality']['keywords_with_audit_catalog_topic']);
        self::assertSame([1, 2], [$st['nodes'][0]['coverage']['numerator'], $st['nodes'][0]['coverage']['denominator']]);
    }
    // ---------------------------------------------------------------- KF V6 offline end-to-end (Desktop fixture → official Skill Map)

    /**
     * Candidate Groups → Group Audit → Expand (Desktop half, shared fixture kf-v6-e2e-expanded-1168.json, sha256 pinned
     * on both sides) → Ledger → Review → Apply → Verify → Actual Skill Map, on the 1168 Keywords of the site-2 snapshot.
     * No Provider, no Semantic call. The Keywords carry no Canonical Tag: the official map stands on the Audit mapping alone.
     */
    public function test_kf_v6_e2e_1168_keywords_ledger_review_apply_verify_official_skill_map(): void
    {
        $raw = (string) file_get_contents(dirname(__DIR__).'/Fixtures/kf-v6-e2e-expanded-1168.json');
        self::assertSame('ba873abdec4cfa49a2073070eec3c24f670c3cf7c7136f6b7379073728dfc4c2', hash('sha256', $raw), 'same fixture as the Desktop half');
        $fx = json_decode($raw, true);
        $db = DB::connection('omi_seo_ai');
        // Keyword Quality schema (quarantine rows carry quality_tags): same migration as production.
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_keyword_quality_tags')) {
            (require __DIR__.'/../../../search-intelligence/database/migrations/2026_10_15_120000_create_seo_keyword_quality_tables.php')->up();
        }
        $this->bootRangeTags();
        \App\Models\Site::query()->find(self::SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class);
        $draft = $svc->saveDraft('bags', (int) $this->owner->id, ['schema_version' => \Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogSchema::VERSION, 'synthesis_mode' => 'semantic',
            'nodes' => array_map(static fn (array $n): array => ['id' => $n['id'], 'name' => $n['name'], 'topics' => array_map(static fn (array $t): array => ['id' => $t['id'], 'name' => $t['name'], 'ideas' => [['id' => 'i_'.$t['id'], 'name' => 'Ý tưởng '.$t['name']]]], $n['topics'])], $fx['catalog']['nodes'])],
            $this->owner->id, ['generator' => 'native_semantic', 'synthesis_mode' => 'semantic']);
        $svc->activate('bags', (int) $draft['catalog_revision'], (int) $this->owner->id, $this->owner->id);
        $topicNode = [];
        foreach ($fx['catalog']['nodes'] as $n) {
            foreach ($n['topics'] as $t) {
                $topicNode[$t['id']] = $n['id'];
            }
        }

        // Inventory: the 1168 snapshot Keywords (new ids, same order); 719 already in a Website Topic.
        $newId = [];
        $withTopic = [];
        foreach ($fx['keywords'] as $k) {
            $newId[$k['ref']] = $this->keyword('kf v6 '.$k['ref'], 10); // site meta ⇒ the Keyword belongs to the website (Keyword Quality)
            if ($k['topic'] !== null) {
                $withTopic[] = $newId[$k['ref']];
            }
        }
        $current = $this->topic('Website Topic hiện có', $withTopic);
        $proposed = $this->topic('Balo mầm non', []);
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        // Tags readiness (B2) only: one Tag per Topic. No Keyword is ever mapped to a Tag in this run.
        $lines = [['label' => 'Nhãn website hiện có', 'topics' => ['site:'.self::SITE.':topic:'.$current]], ['label' => 'Nhãn balo mầm non', 'topics' => ['site:'.self::SITE.':topic:'.$proposed]]];
        foreach (array_keys($topicNode) as $i => $ct) {
            $lines[] = ['label' => 'Nhãn catalog '.$i, 'topics' => ['catalog:'.$ct]];
        }
        $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'lines' => $lines])->assertOk();
        $start = $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'survey_prompt' => 'kf-survey.v6']);
        self::assertSame(200, $start->status(), (string) $start->getContent());
        $run = (string) $start->json('run_ref');
        self::assertSame(1168, (int) $db->table('seo_foundation_ledger')->where('run_ref', $run)->count(), 'snapshot = 1168 queued rows');

        // Sync: the Desktop records, batch by batch, exactly as the sync worker posts them.
        $items = array_map(function (array $it) use ($newId, $proposed): array {
            $it['ref'] = 'keyword:'.$newId[$it['ref']];
            if (($it['topic_ref'] ?? null) === 'topic:31') {
                $it['topic_ref'] = 'topic:'.$proposed;
            }
            unset($it['skill_mapping']['evidence']);

            return $it;
        }, $fx['items']);
        $rejected = 0;
        foreach (array_chunk($items, 50) as $i => $chunk) {
            $rejected += (int) ($this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $chunk, 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true, 'batch_no' => $i + 1]])->assertOk()->json('counts.catalog_topic_rejected') ?? 0);
        }
        self::assertSame(0, $rejected, 'every Audit Catalog Topic belongs to its Node');
        $ledger = $db->table('seo_foundation_ledger')->where('run_ref', $run)->get(['id', 'keyword_id', 'state', 'decision', 'proposal']);
        self::assertSame(1168, $ledger->count());
        self::assertSame(1168, $ledger->pluck('keyword_id')->unique()->count(), 'no duplicate record');
        self::assertSame(0, $ledger->where('state', 'queued')->count(), 'every Keyword evaluated');
        $prop = [];
        foreach ($ledger as $r) {
            $prop[(int) $r->keyword_id] = json_decode((string) $r->proposal, true) ?: [];
        }
        $src = ['group' => 0, 'exception' => 0, 'single' => 0];
        foreach ($prop as $p) {
            $src[$p['mapping_source']]++;
        }
        self::assertSame([$fx['summary']['group'], $fx['summary']['exception'], $fx['summary']['single']], [$src['group'], $src['exception'], $src['single']]);
        self::assertSame($fx['summary']['quarantine'], $ledger->where('decision', 'quarantine')->count());

        // Review: approve quarantine + Topic proposals; resolve Nghi vấn (assign / keep / quarantine).
        $this->reviewQuarantineIndividually($key, $run);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'approve' => true])->assertOk();
        $doubts = $ledger->filter(fn ($r) => is_array($prop[(int) $r->keyword_id]['doubt'] ?? null))->values();
        self::assertSame($fx['summary']['doubt'], $doubts->count());
        $firstNode = $fx['catalog']['nodes'][0]['id'];
        $assign = $doubts->slice(0, 20)->pluck('id')->all();
        $keep = $doubts->slice(20, 10)->pluck('id')->all();
        $quar = $doubts->slice(30)->pluck('id')->all();
        $resolve = function (array $ids, string $action, ?string $node = null) use ($run): void {
            foreach ($ids as $id) {
                app(FoundationReviewModel::class)->resolveDoubt(self::SITE, $run, [(int) $id], $action, $node, [], (int) $this->manager->id);
            }
        };
        $resolve($assign, 'assign', $firstNode);
        $resolve($keep, 'keep');
        $resolve($quar, 'quarantine');

        // Preview (before Apply) already shows the direct V6 Catalog Topic mapping.
        $preview = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json();
        self::assertTrue($preview['available']);
        self::assertSame($fx['summary']['matched_with_catalog_topic'], $preview['data_quality']['keywords_with_audit_catalog_topic'], 'every Audit Catalog Topic placed directly, no Tag needed');

        // Apply (chunked) → Verify.
        $official0 = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        self::assertFalse($official0['available'], 'nothing official before Apply');
        for ($i = 0; $i < 30; $i++) {
            $a = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
            if ((int) $a['remaining'] === 0) {
                break;
            }
        }
        self::assertSame(0, (int) $a['remaining']);
        self::assertTrue($a['verification']['ok'], json_encode($a['verification']['checks'] ?? null));
        self::assertTrue($a['verification']['checks']['skill_mapping_recorded']);
        $sm = $a['counts']['skill_mapping'];

        // Expected official mapping, computed independently from the fixture + Review decisions.
        $doubtNode = [];
        foreach ($assign as $lid) {
            $doubtNode[(int) $ledger->firstWhere('id', $lid)->keyword_id] = $firstNode;
        }
        $keptDoubt = array_fill_keys(array_map(fn ($lid) => (int) $ledger->firstWhere('id', $lid)->keyword_id, $keep), true);
        $quarDoubt = array_fill_keys(array_map(fn ($lid) => (int) $ledger->firstWhere('id', $lid)->keyword_id, $quar), true);
        $expected = [];
        foreach ($prop as $kid => $p) {
            if (($ledger->firstWhere('keyword_id', $kid)->decision) === 'quarantine' || isset($quarDoubt[$kid])) {
                continue;
            }
            $m = $p['skill_mapping'];
            if (isset($doubtNode[$kid])) {
                $expected[$kid] = ['node' => $doubtNode[$kid], 'ct' => null];
            } elseif (isset($keptDoubt[$kid])) {
                $expected[$kid] = ['node' => null, 'ct' => null];
            } else {
                $expected[$kid] = ['node' => $m['skill_node_id'] ?? null, 'ct' => $m['catalog_topic_id'] ?? null];
            }
        }
        $officialRows = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSkillMappingService::class)->current(self::SITE);
        self::assertSame(count($expected), count($officialRows), 'one official Skill Mapping per kept Keyword, none for quarantine');
        foreach ($expected as $kid => $e) {
            self::assertSame([$e['node'], $e['ct']], [$officialRows[$kid]['skill_node_id'] ?? null, $officialRows[$kid]['catalog_topic_id'] ?? null], 'keyword '.$kid);
            if ($e['ct'] !== null) {
                self::assertSame($topicNode[$e['ct']], $e['node'], 'Catalog Topic inside its Node');
            }
        }
        $withCt = count(array_filter($expected, static fn ($e) => $e['ct'] !== null));
        $unspecified = count(array_filter($expected, static fn ($e) => $e['node'] !== null && $e['ct'] === null));
        self::assertSame([$withCt, $unspecified], [$sm['with_catalog_topic'], $sm['catalog_topic_unspecified']]);
        self::assertSame($fx['summary']['matched_with_catalog_topic'], $withCt, 'quarantine / doubt rows never carried a Catalog Topic');

        // Actual Skill Map (official): reads the applied mapping only — no Keyword ↔ Tag relation exists, no Idea used.
        self::assertSame(0, (int) $db->table('seo_keyword_range_tags')->count());
        $official = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        self::assertTrue($official['available']);
        self::assertSame('applied_skill_mapping+applied_tags', $official['data_quality']['mapping_source']);
        self::assertSame($withCt, $official['data_quality']['keywords_with_audit_catalog_topic']);
        self::assertSame($unspecified, $official['data_quality']['keywords_catalog_topic_unspecified']);
        $perTopic = [];
        foreach ($expected as $e) {
            if ($e['ct'] !== null) {
                $perTopic[$e['ct']] = ($perTopic[$e['ct']] ?? 0) + 1;
            }
        }
        $emptyTopics = 0;
        foreach ($official['nodes'] as $n) {
            $nodeUnspecified = count(array_filter($expected, static fn ($e) => $e['node'] === $n['node_id'] && $e['ct'] === null));
            self::assertSame($nodeUnspecified, $n['catalog_topic_unspecified']['keywords'], 'Catalog Topic chưa xác định — '.$n['node_id']);
            $covered = 0;
            foreach ($n['catalog_topics'] as $ct) {
                $want = $perTopic[$ct['catalog_topic_id']] ?? 0;
                self::assertSame([$want, $want, $want > 0], [$ct['keywords'], $ct['audit_keywords'], $ct['has_keywords']], $ct['catalog_topic_id']);
                self::assertSame($want, $ct['direct']['keywords']);
                $covered += $want > 0 ? 1 : 0;
                $emptyTopics += $want === 0 ? 1 : 0;
            }
            self::assertSame($covered, $n['coverage']['numerator']);
        }
        self::assertSame($emptyTopics, $official['data_quality']['active_catalog_topics_without_keyword'], 'Catalog Topic chưa có Keyword ≠ Catalog Topic chưa xác định');
        $otherExpected = count(array_filter($prop, static fn ($p) => ($p['skill_mapping']['classification'] ?? null) === 'other'));
        self::assertSame($otherExpected, $official['buckets']['other']['keywords']);

        // Quality Tags of the quarantine proposals became official with the quarantine (nothing dropped from the fixture).
        $withQuality = array_values(array_filter($items, static fn ($it) => ($it['decision'] ?? 'keep') === 'quarantine' && ! empty($it['quality_tags'])));
        self::assertNotEmpty($withQuality);
        foreach ($withQuality as $it) {
            $kid = (int) substr($it['ref'], 8);
            $codes = $db->table('seo_keyword_quality_tags')->where('site_id', self::SITE)->where('keyword_id', $kid)->pluck('code')->all();
            self::assertEqualsCanonicalizing($it['quality_tags'], $codes, $it['ref']);
        }
        self::assertSame(count($withQuality), (int) $db->table('seo_keyword_quality_tags')->where('site_id', self::SITE)->distinct()->count('keyword_id'), 'no Quality Tag on any other Keyword');

        // Integrity at the end of the workflow: every snapshot Keyword accounted for exactly once.
        $quarantined = (int) $db->table('seo_content_quarantines')->where('site_id', self::SITE)->where('object_type', 'keyword')->whereIn('object_id', array_values($newId))->count();
        self::assertSame(1168, count($officialRows) + $quarantined);
        self::assertSame(0, (int) $db->table('seo_foundation_ledger')->where('run_ref', $run)->whereIn('state', ['queued', 'approved', 'failed', 'stale'])->count());
        self::assertSame(count($withTopic), (int) $db->table('seo_topic_keywords')->where('topic_id', $current)->count(), 'existing Website Topics untouched (K19)');

        // Idempotent re-Apply; Verify detects a tampered official Catalog Topic.
        $again = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json('counts.skill_mapping');
        self::assertSame([0, count($expected)], [$again['written'], $again['unchanged']]);
        $victim = array_key_first(array_filter($expected, static fn ($e) => $e['ct'] !== null));
        $wrong = array_values(array_filter(array_keys($topicNode), fn ($t) => $topicNode[$t] !== $expected[$victim]['node']))[0];
        $db->table('seo_object_assessments')->where('object_id', $victim)->where('field', 'skill_mapping')->whereNull('superseded_at')
            ->update(['value' => json_encode(['classification' => 'matched', 'skill_node_id' => $expected[$victim]['node'], 'catalog_topic_id' => $wrong, 'industry_zone' => 'core'])]);
        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($v['checks']['skill_mapping_recorded']);
        self::assertSame([1, 1], [$v['skill_mapping']['mismatch'], $v['skill_mapping']['catalog_topic_not_in_node']]);
    }
    // ---------------------------------------------------------------- KF V6 mapping withdrawal + Merge Pending

    /**
     * Changed decisions withdraw only the mappings the workflow wrote: a Nghi vấn reopened / re-decided, Reopen Review,
     * and a later run that no longer confirms an earlier run's mapping. A manual Skill Mapping of the Manager and a Tag
     * relation of another source are never touched.
     */
    public function test_kf_v6_changed_decisions_withdraw_workflow_mappings_and_keep_manual_ones(): void
    {
        $r = $this->bootV6Run(['balo a', 'balo b', 'balo c', 'balo d']);
        [$a, $b, $c, $d] = array_values($r['ids']);
        $may = ($r['tag'])('May balo mầm non');
        $nylon = ($r['tag'])('Vải nylon');
        $db = DB::connection('omi_seo_ai');
        $key = $r['key'];
        $run = $r['run'];
        $sm = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSkillMappingService::class);
        $keep = static fn (int $id, string $ct, array $tags = []): array => ['ref' => 'keyword:'.$id, 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1', 'catalog_topic_id' => $ct] + ($tags ? ['tag_ids' => $tags] : []);
        $doubt = static fn (int $id): array => ['ref' => 'keyword:'.$id, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'multiple_nodes'];
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true, 'batch_no' => 1], 'items' => [
            $keep($a, 't_use', [$may]), $doubt($b), $keep($c, 't_mat'), $keep($d, 't_use', [$may]),
        ]])->assertOk();
        // Manager's own mappings, written before Apply: manual Skill Mapping (c) and a Tag relation of another source (c).
        $manual = ['classification' => 'matched', 'skill_node_id' => 'node_1', 'catalog_topic_id' => 't_use', 'industry_zone' => 'core'];
        $db->table('seo_object_assessments')->insert(['site_id' => self::SITE, 'object_type' => 'keyword', 'object_id' => $c, 'field' => 'skill_mapping', 'value' => json_encode($manual),
            'source' => 'manual', 'plan_ref' => null, 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_keyword_range_tags')->insert(['site_id' => self::SITE, 'keyword_id' => $c, 'tag_id' => $nylon, 'source' => 'review', 'run_ref' => $run, 'created_at' => now(), 'updated_at' => now()]);
        $ledgerId = fn (int $kid): int => (int) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $kid)->value('id');
        $resolve = fn (string $action, array $extra = []) => $this->api($key)->postJson($this->url('foundation', 'doubt-resolve'), ['site_id' => self::SITE, 'run_ref' => $run, 'ledger_ids' => [$ledgerId($b)], 'action' => $action] + $extra)->assertOk()->json();
        $resolve('assign', ['skill_node_id' => 'node_1', 'tag_ids' => [$nylon]]);
        // System Topic proposals (Canonical Tag → Website Topic) are rejected: the Tag/Skill decision stays independent.
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'approve' => false])->assertOk();
        $tagsOf = fn (int $kid): array => $db->table('seo_keyword_range_tags')->where('keyword_id', $kid)->orderBy('tag_id')->get(['tag_id', 'source'])->map(fn ($x) => $x->tag_id.':'.$x->source)->all();

        $apply = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertTrue($apply['verification']['ok'], json_encode($apply['verification']['checks']));
        self::assertSame(1, $apply['counts']['skill_mapping']['kept_manual']);
        $off = $sm->current(self::SITE);
        self::assertSame(['node_1', null], [$off[$b]['skill_node_id'], $off[$b]['catalog_topic_id']], 'resolved Nghi vấn: Node, no Catalog Topic');
        self::assertSame($manual, $off[$c], 'manual mapping wins');
        self::assertSame([$nylon.':audit'], $tagsOf($b));

        // 1) The Manager reopens the Nghi vấn: the mapping written from the old decision is withdrawn at once.
        $out = $resolve('reopen');
        self::assertSame(['skill_mapping_withdrawn' => 1, 'tag_mappings_withdrawn' => 1], $out['mappings_withdrawn']);
        $off = $sm->current(self::SITE);
        self::assertArrayNotHasKey($b, $off);
        self::assertSame([], $tagsOf($b));
        self::assertSame(['t_use', $manual, 't_use'], [$off[$a]['catalog_topic_id'], $off[$c], $off[$d]['catalog_topic_id']], 'other Keywords untouched');
        self::assertSame([$nylon.':review'], $tagsOf($c), 'Tag relation of another source kept');
        $official = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        $cts = array_column($official['nodes'][0]['catalog_topics'], null, 'catalog_topic_id');
        self::assertSame([3, 1, 3], [$cts['t_use']['keywords'], $cts['t_mat']['keywords'], $official['nodes'][0]['keywords']], 'a, d (Audit) and c (manual) on t_use, c also on t_mat via its review-source Tag; b gone');
        $v = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertTrue($v['checks']['skill_mapping_recorded'], 'open Nghi vấn expects no mapping');

        // 2) Re-decided as Cách ly: nothing official for b after Apply.
        $resolve('quarantine');
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        self::assertArrayNotHasKey($b, $sm->current(self::SITE));
        self::assertSame([], $tagsOf($b));

        // 3) Reopen Review: workflow mappings the run no longer supports are withdrawn; supported + manual ones kept.
        $db->table('seo_object_assessments')->insert(['site_id' => self::SITE, 'object_type' => 'keyword', 'object_id' => $b, 'field' => 'skill_mapping', 'value' => json_encode($manual + ['x' => 1]),
            'source' => 'native_manager_plan', 'plan_ref' => 'foundation:'.$run, 'created_at' => now(), 'updated_at' => now()]); // stale value left by an earlier decision
        $db->table('seo_keyword_range_tags')->insert(['site_id' => self::SITE, 'keyword_id' => $b, 'tag_id' => $may, 'source' => 'audit', 'run_ref' => $run, 'created_at' => now(), 'updated_at' => now()]);
        $re = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->reopenReview(self::SITE, 'kiểm tra', $this->manager->id, false);
        self::assertSame(['skill_mapping_withdrawn' => 1, 'tag_mappings_withdrawn' => 1], $re['mappings_withdrawn']);
        $off = $sm->current(self::SITE);
        self::assertEqualsCanonicalizing([$a, $c, $d], array_keys($off));
        self::assertSame($manual, $off[$c]);
        self::assertSame([$may.':audit'], $tagsOf($a));

        // 4) A later run that no longer confirms d (open Nghi vấn) withdraws run 1's mapping of d at its Apply.
        $run2 = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'restart' => true, 'survey_prompt' => 'kf-survey.v6'])->assertOk()->json('run_ref');
        self::assertNotSame($run, $run2);
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run2, 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true, 'batch_no' => 1], 'items' => [
            $keep($a, 't_use', [$may]), $keep($c, 't_mat'), $doubt($d),
        ]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run2, 'category' => 'topic', 'approve' => false])->assertOk();
        $a2 = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run2])->assertOk()->json();
        self::assertSame(['skill_mapping_withdrawn' => 1, 'tag_mappings_withdrawn' => 1], $a2['counts']['mappings_withdrawn']);
        $off = $sm->current(self::SITE);
        self::assertEqualsCanonicalizing([$a, $c], array_keys($off));
        self::assertSame('t_use', $off[$a]['catalog_topic_id'], 'a confirmed again: kept (unchanged, no rewrite)');
        self::assertSame($manual, $off[$c], 'manual mapping survives a new run');
        self::assertSame([], $tagsOf($d));
        self::assertSame([$may.':audit'], $tagsOf($a));
        self::assertSame([$nylon.':review'], $tagsOf($c));
    }

    private function reviewQuarantineIndividually(string $key, string $runRef, bool $approve = true): int
    {
        $items = $this->api($key)->getJson($this->url('foundation', 'review', [
            'site_id' => self::SITE, 'run_ref' => $runRef, 'category' => 'quarantine', 'per_page' => 200,
        ]))->assertOk()->json('items');
        $changed = 0;
        foreach ($items as $item) {
            $out = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->decide(
                self::SITE, $runRef, ['ledger_ids' => [(int) $item['ledger_id']], 'category' => 'quarantine', 'approve' => $approve], (int) $this->manager->id,
            );
            $changed += (int) $out['changed'];
        }

        return $changed;
    }

    /** Merge Pending: a Pending Keyword gets its official Skill Mapping only when merged; idempotent; undecided rows wait. */
    public function test_kf_v6_merge_pending_writes_skill_mapping_only_for_merged_keywords(): void
    {
        $r = $this->bootV6Run(['balo cũ 1', 'balo cũ 2']);
        [$k1, $k2] = array_values($r['ids']);
        $key = $r['key'];
        $keep = static fn (int $id, ?string $ct): array => ['ref' => 'keyword:'.$id, 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1', 'catalog_topic_id' => $ct];
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $r['run'], 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true, 'batch_no' => 1], 'items' => [$keep($k1, 't_use'), $keep($k2, null)]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $r['run']])->assertJsonPath('verification.ok', true)->assertJsonPath('verification.accepted_marked', 2);
        $sm = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSkillMappingService::class);
        self::assertSame([$k1, $k2], array_keys($sm->current(self::SITE)));

        $late = $this->keyword('balo mới');
        $waiting = $this->keyword('balo chờ duyệt');
        $prun = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'scope' => 'pending', 'survey_prompt' => 'kf-survey.v6'])->assertOk()->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $prun, 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true, 'batch_no' => 1], 'items' => [
            $keep($late, 't_mat'), ['ref' => 'keyword:'.$waiting, 'decision' => 'quarantine', 'reason' => 'test'],
        ]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $prun])->assertOk();
        self::assertArrayNotHasKey($late, $sm->current(self::SITE), 'Pending stays out of the official mapping until merged');
        $official = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        self::assertSame(0, array_column($official['nodes'][0]['catalog_topics'], null, 'catalog_topic_id')['t_mat']['keywords']);

        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class);
        $m = $svc->mergePending(self::SITE, $prun, $this->manager->id);
        self::assertSame([1, 1], [$m['merged'], $m['waiting']]);
        self::assertSame([1, 1], [$m['skill_mapping']['written'], $m['skill_mapping']['with_catalog_topic']]);
        $off = $sm->current(self::SITE);
        self::assertSame(['node_1', 't_mat'], [$off[$late]['skill_node_id'], $off[$late]['catalog_topic_id']]);
        self::assertArrayNotHasKey($waiting, $off, 'undecided quarantine proposal waits, no mapping');
        self::assertSame(['t_use', null], [$off[$k1]['catalog_topic_id'], $off[$k2]['catalog_topic_id']], 'official set untouched by the Pending run');
        $again = $svc->mergePending(self::SITE, $prun, $this->manager->id);
        self::assertSame([0, null], [$again['merged'], $again['skill_mapping']], 'merge is idempotent');
        self::assertSame(1, (int) DB::connection('omi_seo_ai')->table('seo_object_assessments')->where('object_id', $late)->where('field', 'skill_mapping')->count(), 'no duplicate record');
        $official = $this->api($key)->getJson($this->url('foundation', 'review-structure', ['site_id' => self::SITE, 'mode' => 'official']))->assertOk()->json();
        self::assertSame(1, array_column($official['nodes'][0]['catalog_topics'], null, 'catalog_topic_id')['t_mat']['keywords'], 'merged Keyword now on the official map');
    }

    public function test_kf_02_resolve_review_batch_validates_merge_target_scope_and_already_resolved(): void
    {
        $tags = $this->bootRangeTags();
        \App\Models\Site::query()->find(self::SITE)->metas()->updateOrCreate(['meta_key' => 'seo_industry_context_key'], ['meta_value' => 'bags']);
        $owner = (int) $this->owner->id;
        $this->activateCatalog('bags', $owner, 1, ['t_mat' => 'Chất liệu', 't_use' => 'Công dụng']);
        $key = $this->desktopKey($this->manager);
        $db = DB::connection('omi_seo_ai');

        $tags->saveGenerated('bags', $owner, [
            ['label' => 'May balo anh ngữ', 'topics' => ['catalog:t_mat']],
            ['label' => 'Túi vải không dệt', 'topics' => ['catalog:t_use']],
        ]);
        $activeA = (int) $db->table('seo_range_tags')->where('label', 'May balo anh ngữ')->value('id');
        $activeB = (int) $db->table('seo_range_tags')->where('label', 'Túi vải không dệt')->value('id');

        $revMergeId = (int) $db->table('seo_range_tags')->insertGetId([
            'industry_context_key' => 'bags',
            'account_owner_id' => $owner,
            'label' => 'May balo anh văn',
            'label_key' => 'may balo anh van',
            'state' => 'review',
            'review_note' => json_encode(['near_duplicates' => [['tag_id' => $activeA, 'label' => 'May balo anh ngữ', 'score' => 0.94]]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $revKeepId = (int) $db->table('seo_range_tags')->insertGetId([
            'industry_context_key' => 'bags',
            'account_owner_id' => $owner,
            'label' => 'Túi xách nhựa dẻo',
            'label_key' => 'tui xach nhua deo',
            'state' => 'review',
            'review_note' => json_encode(['near_duplicates' => [['tag_id' => $activeB, 'label' => 'Túi vải không dệt', 'score' => 0.88]]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $db->table('seo_range_tag_topics')->insert([
            ['tag_id' => $revMergeId, 'topic_key' => 'catalog:t_mat', 'topic_kind' => 'catalog', 'site_id' => null, 'source' => 'generated', 'created_at' => now(), 'updated_at' => now()],
            ['tag_id' => $revKeepId, 'topic_key' => 'catalog:t_use', 'topic_kind' => 'catalog', 'site_id' => null, 'source' => 'generated', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Foreign tag outside this website/owner scope
        $foreignId = (int) $db->table('seo_range_tags')->insertGetId([
            'industry_context_key' => 'other_industry',
            'account_owner_id' => $owner + 999,
            'label' => 'Foreign review tag',
            'label_key' => 'foreign review tag',
            'state' => 'review',
            'review_note' => json_encode(['near_duplicates' => []]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1) Invalid merge target ($activeB is NOT in revMergeId's near_duplicates) + foreign tag + already-active tag
        $resInvalid = $this->api($key)->postJson($this->url('foundation', 'tags-resolve-batch'), [
            'site_id' => self::SITE,
            'decisions' => [
                ['tag_id' => $revMergeId, 'decision' => 'merge', 'into_tag_id' => $activeB],
                ['tag_id' => $foreignId, 'decision' => 'keep'],
                ['tag_id' => $activeA, 'decision' => 'keep'],
            ],
        ])->assertOk()->json();
        self::assertSame(0, $resInvalid['kept']);
        self::assertSame(0, $resInvalid['merged']);
        self::assertCount(3, $resInvalid['failed']);
        self::assertSame('invalid_merge_target', $resInvalid['failed'][0]['reason']);
        self::assertSame('not_in_review_or_out_of_scope', $resInvalid['failed'][1]['reason']);
        self::assertSame('not_in_review_or_out_of_scope', $resInvalid['failed'][2]['reason']);

        // 2) Valid batch: merge $revMergeId into $activeA, keep $revKeepId
        $resValid = $this->api($key)->postJson($this->url('foundation', 'tags-resolve-batch'), [
            'site_id' => self::SITE,
            'decisions' => [
                ['tag_id' => $revMergeId, 'decision' => 'merge', 'into_tag_id' => $activeA],
                ['tag_id' => $revKeepId, 'decision' => 'keep'],
            ],
        ])->assertOk()->json();
        self::assertSame(1, $resValid['merged']);
        self::assertSame(1, $resValid['kept']);
        self::assertCount(0, $resValid['failed']);

        // 3) Re-submitting already-resolved decisions refuses them without touching active Tags
        $resReplay = $this->api($key)->postJson($this->url('foundation', 'tags-resolve-batch'), [
            'site_id' => self::SITE,
            'decisions' => [
                ['tag_id' => $revMergeId, 'decision' => 'merge', 'into_tag_id' => $activeA],
                ['tag_id' => $revKeepId, 'decision' => 'keep'],
            ],
        ])->assertOk()->json();
        self::assertSame(0, $resReplay['merged']);
        self::assertSame(0, $resReplay['kept']);
        self::assertCount(2, $resReplay['failed']);
    }

    public function test_kf_backend_gate_integrity_blocks_unlock_until_review_apply_verify_complete(): void
    {
        $keepKw = $this->keyword('balo du lịch');
        $quarantineKw = $this->keyword('mẫu balo ABCXYZ');
        $caseStudyKw = $this->keyword('mẫu balo sự kiện đặc biệt');
        $articleId = $this->article('Mẫu balo sự kiện đặc biệt', meta: ['wp_permalink' => 'https://shop.test/sp/su-kien']);
        $this->keywordMeta($caseStudyKw, 'site.'.self::SITE.'.main_article_id', (string) $articleId);
        $key = $this->desktopKey($this->manager);

        // Downstream growth endpoints reject with 423 foundation_required before ready, while overview/scope stay readable.
        $this->api($key)->postJson($this->url('content-plans', 'create'), ['site_id' => self::SITE, 'name' => 'Plan bypass'])->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $this->api($key)->postJson($this->url('plan-v2', 'apply'), ['site_id' => self::SITE, 'action' => 'keyword.assign_topic', 'items' => []])->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk()->assertJsonPath('unlocked', false);

        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), [
            'site_id' => self::SITE,
            'run_ref' => $run,
            'items' => [
                ['ref' => 'keyword:'.$keepKw, 'decision' => 'keep', 'group_ref' => 'cg:1'],
                ['ref' => 'keyword:'.$quarantineKw, 'decision' => 'quarantine', 'reason' => 'Ngoài chiến lược'],
                ['ref' => 'keyword:'.$caseStudyKw, 'decision' => 'keep', 'group_ref' => 'cg:2'],
            ],
        ])->assertOk();

        // 1) Survey 100% (remaining=0) with open quarantine proposal -> verify & apply bypasses cannot unlock.
        $v1 = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($v1['ok']);
        self::assertTrue($v1['checks']['survey_complete']);
        self::assertTrue($v1['checks']['decisions_made'], 'a Quarantine without certainty on an industry Keyword is Agent work, not Owner work');
        self::assertFalse($v1['checks']['agent_review_complete'], 'unfinished Agent work still blocks completion');
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('unlocked', false)->assertJsonPath('state', 'review')->assertJsonPath('owner_pending', 0)->assertJsonPath('agent_pending', 1);

        $a1 = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($a1['verification']['ok']);
        self::assertFalse($a1['status']['unlocked']);

        // 2) Approve quarantine, do NOT apply yet -> verify must still fail apply_complete.
        self::assertSame(1, $this->reviewQuarantineIndividually($key, $run));
        $v2 = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($v2['ok']);
        self::assertTrue($v2['checks']['decisions_made']);
        self::assertFalse($v2['checks']['apply_complete']);

        // 3) Case Study auto-approved by tags-scan on an evaluated row must still require apply() before verify() unlocks.
        DB::connection('omi_seo_ai')->table('article_meta')->insert([
            'article_id' => $articleId,
            'meta_key' => 'content_type',
            'meta_value' => 'product',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->api($key)->postJson($this->url('foundation', 'tags-scan'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()
            ->assertJsonPath('case_study.auto_approved', 1);
        $v3 = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($v3['ok']);
        self::assertTrue($v3['checks']['decisions_made'], 'Auto-approved case_study does not require Owner review');
        self::assertFalse($v3['checks']['apply_complete'], 'Unapplied auto-approved case_study must block verify until apply()');
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))
            ->assertJsonPath('unlocked', false);

        // Wrong site_id / wrong run_ref are rejected.
        $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => 999999, 'run_ref' => $run])->assertStatus(403);
        $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => 'fnd_wrong_run'])->assertStatus(409);

        // 4) Apply auto-approved case_study, verify -> unlocks ready and opens downstream modules simultaneously.
        $a2 = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertSame(1, $a2['counts']['case_study_tags']);
        self::assertTrue($a2['verification']['ok']);
        self::assertTrue($a2['status']['unlocked']);
        self::assertSame('ready', $a2['status']['state']);
        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertOk();
    }

    public function test_kf_expanded_case_study_scan_dedup_and_only_approved_applies(): void
    {
        $prodOnlyKw = $this->keyword('balo thời trang');
        $prodArt = $this->article('May Balo Thời Trang Cá Tính', meta: ['wp_post_type' => 'product', 'content_type' => 'product']);
        $this->keywordMeta($prodOnlyKw, 'site.'.self::SITE.'.main_article_id', (string) $prodArt);

        $entityOnlyKw = $this->keyword('May Balo Quảng Cáo BIDV'); // no article_meta product
        $bothKw = $this->keyword('May Balo quà tặng Honda Sông Trà');
        $bothArt = $this->article('May Balo Quà Tặng Honda Sông Trà', meta: ['wp_post_type' => 'product', 'content_type' => 'product']);
        $this->keywordMeta($bothKw, 'site.'.self::SITE.'.main_article_id', (string) $bothArt);

        $noiseKw = $this->keyword('khóa kéo YKK');

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'propose'), [
            'site_id' => self::SITE,
            'run_ref' => $run,
            'items' => [
                ['ref' => 'keyword:'.$prodOnlyKw, 'decision' => 'keep'],
                ['ref' => 'keyword:'.$entityOnlyKw, 'decision' => 'keep'],
                ['ref' => 'keyword:'.$bothKw, 'decision' => 'keep'],
                ['ref' => 'keyword:'.$noiseKw, 'decision' => 'keep'],
            ],
        ])->assertOk();

        // Rescan via tags-scan: all 3 candidates already auto-approved at propose(), preserved without duplicates
        $scan1 = $this->api($key)->postJson($this->url('foundation', 'tags-scan'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json('case_study');
        self::assertSame(3, $scan1['matched']);
        self::assertSame(3, $scan1['preserved']);
        self::assertSame(0, $scan1['auto_approved']);

        // bothKw stays auto-approved (idempotent approve -> changed 0), reject prodOnlyKw & entityOnlyKw -> only approved gets CASE_STUDY at apply()
        $ledgerIds = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')
            ->where('run_ref', $run)->pluck('id', 'keyword_id')->all();
        $this->api($key)->postJson($this->url('foundation', 'decide'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'category' => 'case_study',
            'ledger_ids' => [(int) $ledgerIds[$bothKw]], 'approve' => true,
        ])->assertOk()->assertJsonPath('changed', 0);
        $this->api($key)->postJson($this->url('foundation', 'decide'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'category' => 'case_study',
            'ledger_ids' => [(int) $ledgerIds[$prodOnlyKw], (int) $ledgerIds[$entityOnlyKw]], 'approve' => false,
        ])->assertOk()->assertJsonPath('changed', 2);

        // Second tags-scan preserves existing approved/rejected decisions
        $scan2 = $this->api($key)->postJson($this->url('foundation', 'tags-scan'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json('case_study');
        self::assertSame(3, $scan2['preserved']);
        self::assertSame(0, $scan2['proposed']);

        $apply = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertSame(1, $apply['counts']['case_study_tags']);
        self::assertTrue($apply['verification']['ok']);

        $assessments = DB::connection('omi_seo_ai')->table('seo_object_assessments')
            ->where('site_id', self::SITE)->where('field', 'system_tags')->whereNull('superseded_at')
            ->pluck('object_id')->all();
        self::assertSame([$bothKw], array_map('intval', $assessments));
    }

    public function test_manager_review_confidence_rule_auto_approves_gte_50_and_queues_lt_50_or_invalid(): void
    {
        $topicId = $this->topic('Balo Doanh Nghiệp', []);
        $k85 = $this->keyword('balo 85');
        $k70 = $this->keyword('thời tiết 70');
        $k50 = $this->keyword('balo 50');
        $k49 = $this->keyword('balo 49');
        $k0 = $this->keyword('thời tiết 0');
        $kNull = $this->keyword('balo null');
        $kLabel = $this->keyword('balo high label');
        $kInvalid = $this->keyword('thời tiết invalid conf');

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();

        $items = [
            ['ref' => 'keyword:'.$k85, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicId, 'confidence' => 0.85, 'reason' => '85%'],
            ['ref' => 'keyword:'.$k70, 'decision' => 'quarantine', 'confidence' => 70, 'reason' => '70%'],
            ['ref' => 'keyword:'.$k50, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicId, 'confidence' => 0.50, 'reason' => '50%'],
            ['ref' => 'keyword:'.$k49, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicId, 'confidence' => 0.49, 'reason' => '49%'],
            ['ref' => 'keyword:'.$k0, 'decision' => 'quarantine', 'confidence' => 0, 'reason' => '0%'],
            ['ref' => 'keyword:'.$kNull, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicId, 'confidence' => null, 'reason' => 'null'],
            ['ref' => 'keyword:'.$kLabel, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicId, 'confidence' => 'high', 'reason' => 'label'],
            ['ref' => 'keyword:'.$kInvalid, 'decision' => 'quarantine', 'confidence' => 150, 'reason' => 'invalid'],
        ];

        $res1 = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items])->assertOk()->json();
        self::assertSame(5, $res1['counts']['auto_approved']);

        // Retry propose() with same items must not overwrite or duplicate decisions.
        $res2 = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items])->assertOk()->json();
        self::assertSame(0, $res2['counts']['auto_approved']);

        $db = DB::connection('omi_seo_ai');
        $rows = $db->table('seo_foundation_ledger')->where('run_ref', $run)->get(['keyword_id', 'state', 'proposal'])->keyBy('keyword_id');
        foreach ([$k85, $k70, $k50, $kNull, $kLabel] as $autoId) {
            $p = json_decode((string) $rows[$autoId]->proposal, true);
            self::assertSame('approved', (string) $rows[$autoId]->state);
            self::assertSame('auto', $p['decision_source'] ?? null);
        }
        foreach ([$k49, $k0, $kInvalid] as $ownerId) {
            $p = json_decode((string) $rows[$ownerId]->proposal, true);
            self::assertSame('proposed', (string) $rows[$ownerId]->state);
            self::assertArrayNotHasKey('decision_source', $p);
        }
        self::assertNull(json_decode((string) $rows[$kLabel]->proposal, true)['confidence'] ?? null, 'string label high must not be converted to numeric probability');

        // Low certainty goes back to the Agent first: nothing for the Owner yet, and completion still waits for it.
        $status = $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertSame([0, 3], [$status['owner_pending'], $status['agent_pending']]);
        $open = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'queue_only' => true]))->assertOk()->json();
        self::assertSame([0, 1, 2], [$open['total'], $open['queues']['topic']['pending_agent'], $open['queues']['quarantine']['pending_agent']]);
        $low = array_values(array_filter($items, static fn (array $i): bool => in_array($i['ref'], ['keyword:'.$k49, 'keyword:'.$k0, 'keyword:'.$kInvalid], true)));
        $second = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run,
            'items' => array_map(static fn (array $i): array => $i + ['semantic_review' => ['basis' => 'Đã đối chiếu lại, vẫn chưa chắc chắn.']], $low)])->assertOk()->json();
        self::assertSame([0, 3], [$second['counts']['auto_approved'], $second['counts']['parked']], 'a second look without certainty is parked, not the Owner\'s work');
        self::assertSame([0, 0], array_values(array_intersect_key($this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk()->json(), ['owner_pending' => 0, 'agent_pending' => 0])));
        $third = $this->api($key)->postJson($this->url('foundation', 'auto-allow'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertSame([0, []], [$third['total'], $third['agent_items']], 'not asked again');
        // Reviewed under the policy before this one: stored as a proposal waiting for the Owner. The Owner can still decide it.
        foreach ([$k49, $k0, $kInvalid] as $i => $id) {
            $r = $this->ledgerRow($run, $id);
            $old = $r->p['parked']['proposed'];
            unset($r->p['parked']);
            $db->table('seo_foundation_ledger')->where('id', $r->id)->update(['state' => 'proposed', 'decision' => $old['decision'], 'proposal' => json_encode($old + $r->p),
                'result' => null]);
        }
        app(FoundationReviewModel::class)->forget();

        // Review Queue (queue_only=true) shows only the 3 Owner-review items (a Topic assignment without a number is ordinary).
        $queue = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'queue_only' => true]))->assertOk()->json();
        self::assertSame(3, $queue['total']);
        self::assertSame(['total' => 5, 'auto_approved' => 4, 'inherited' => 0, 'pending_owner' => 1, 'pending_agent' => 0, 'owner_approved' => 0, 'rejected' => 0, 'applied' => 0, 'failed' => 0, 'stale' => 0], $queue['queues']['topic']);
        self::assertSame(['total' => 3, 'auto_approved' => 1, 'inherited' => 0, 'pending_owner' => 2, 'pending_agent' => 0, 'owner_approved' => 0, 'rejected' => 0, 'applied' => 0, 'failed' => 0, 'stale' => 0], $queue['queues']['quarantine']);

        // Overview aggregate (FlaUI P1-3): status.owner_pending is the queue size, auto-approved never counted, with
        // the foundation gate on and off alike; one paged read of the queue gives the same number.
        $ownerPending = fn (): mixed => $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk()->json('owner_pending');
        self::assertSame($queue['total'], $ownerPending());
        $page = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'all', 'queue_only' => true, 'per_page' => 2, 'page' => 1]))->assertOk()->json();
        self::assertSame(3, $page['total']);
        self::assertCount(2, $page['items']);
        config(['seo-ops.foundation_gate' => false]);
        self::assertSame(3, $ownerPending(), 'gate off does not hide Owner work');
        config(['seo-ops.foundation_gate' => true]);

        // Owner approves k49 individually; double-submit is idempotent and does not duplicate history.
        $k49Ledger = (int) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $k49)->value('id');
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => $k49Ledger, 'approve' => true])->assertOk()->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => $k49Ledger, 'approve' => true])->assertOk()->assertJsonPath('changed', 0);
        $k49Row = $db->table('seo_foundation_ledger')->where('id', $k49Ledger)->first();
        self::assertSame('owner', json_decode((string) $k49Row->proposal, true)['decision_source'] ?? null);
        self::assertCount(1, json_decode((string) $k49Row->result, true)['decision_history']);
        self::assertSame(2, $ownerPending(), 'a decision leaves the queue and the aggregate at once');
        self::assertSame(2, $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'queue_only' => true]))->json('total'));
    }

    public function test_manager_review_case_study_auto_approves_all_confidences_and_owner_can_remove_tag(): void
    {
        $highKw = $this->keyword('May Balo quà tặng Honda Sông Trà');
        $highArt = $this->article('May Balo Quà Tặng Honda Sông Trà', meta: ['wp_post_type' => 'product', 'content_type' => 'product']);
        $this->keywordMeta($highKw, 'site.'.self::SITE.'.main_article_id', (string) $highArt);

        $medKw = $this->keyword('May Balo Quảng Cáo BIDV'); // named_entity_only -> medium
        $lowKw = $this->keyword('balo thời trang'); // product_only -> low
        $lowArt = $this->article('May Balo Thời Trang Cá Tính', meta: ['wp_post_type' => 'product', 'content_type' => 'product']);
        $this->keywordMeta($lowKw, 'site.'.self::SITE.'.main_article_id', (string) $lowArt);

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $propose = $this->api($key)->postJson($this->url('foundation', 'propose'), [
            'site_id' => self::SITE,
            'run_ref' => $run,
            'items' => [
                ['ref' => 'keyword:'.$highKw, 'decision' => 'keep'],
                ['ref' => 'keyword:'.$medKw, 'decision' => 'keep'],
                ['ref' => 'keyword:'.$lowKw, 'decision' => 'keep'],
            ],
        ])->assertOk()->json();
        self::assertSame(3, $propose['counts']['case_study_auto_approved']);

        // None appear in Owner Review Queue, and verify() before apply() is blocked on apply_complete only.
        $queue = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'queue_only' => true]))->assertOk()->json();
        self::assertSame(0, $queue['total']);
        self::assertSame(['total' => 3, 'auto_approved' => 3, 'inherited' => 0, 'pending_owner' => 0, 'pending_agent' => 0, 'owner_approved' => 0, 'rejected' => 0, 'applied' => 0, 'failed' => 0, 'stale' => 0], $queue['queues']['case_study']);

        $vBefore = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($vBefore['ok']);
        self::assertTrue($vBefore['checks']['decisions_made']);
        self::assertFalse($vBefore['checks']['apply_complete']);

        // Apply writes official CASE_STUDY system_tags, zero quarantines.
        $apply = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertSame(3, $apply['counts']['case_study_tags']);
        self::assertTrue($apply['verification']['ok']);
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_content_quarantines')->where('site_id', self::SITE)->count());

        $scope = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class);
        self::assertSame([$highKw, $medKw, $lowKw], $scope->caseStudyKeywordIds($scope->forget(self::SITE) ? self::SITE : self::SITE));

        // Owner removes CASE_STUDY from lowKw -> Keyword returns to normal flow immediately.
        $lowLedger = (int) DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $lowKw)->value('id');
        $this->api($key)->postJson($this->url('foundation', 'decide'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'category' => 'case_study', 'ledger_ids' => [$lowLedger], 'approve' => false,
        ])->assertOk()->assertJsonPath('changed', 1);
        self::assertSame([$highKw, $medKw], $scope->caseStudyKeywordIds(self::SITE));
    }

    public function test_manager_review_doubt_always_requires_owner_even_with_high_confidence(): void
    {
        $topicId = $this->topic('Balo Kỹ Thuật', []);
        $doubtKw = $this->keyword('balo đa năng');

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $propose = $this->api($key)->postJson($this->url('foundation', 'propose'), [
            'site_id' => self::SITE,
            'run_ref' => $run,
            'items' => [
                ['ref' => 'keyword:'.$doubtKw, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicId, 'confidence' => 0.95, 'doubt' => true, 'doubt_reason' => 'unclear_intent'],
            ],
        ])->assertOk()->json();
        self::assertSame(0, $propose['counts']['auto_approved']);

        $v1 = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertFalse($v1['ok']);
        self::assertFalse($v1['checks']['decisions_made']);

        $review = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'doubt', 'queue_only' => true]))->assertOk()->json();
        self::assertSame(1, $review['total']);
        self::assertSame($doubtKw, $review['items'][0]['keyword_id']);
        self::assertSame(0.95, $review['items'][0]['confidence']);
        self::assertNull($review['items'][0]['decision_source']);
        self::assertNotNull($review['next_case']);

        // Owner resolves doubt -> then decides remaining topic proposal -> apply + verify succeeds.
        $this->api($key)->postJson($this->url('foundation', 'doubt-resolve'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'ledger_ids' => [$review['items'][0]['ledger_id']], 'action' => 'keep',
        ])->assertOk()->assertJsonPath('changed', 1);
        $this->api($key)->postJson($this->url('foundation', 'decide'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => $review['items'][0]['ledger_id'], 'approve' => true,
        ])->assertOk()->assertJsonPath('changed', 1);
        $apply = $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertTrue($apply['verification']['ok']);
    }

    public function test_manager_review_quarantine_with_semantic_quality_error_flag_auto_approves_below_50_confidence(): void
    {
        $malformedKw = $this->keyword('### lỗi');
        $damagedCommercial = $this->keyword('balo ### lỗi');
        $genericAnchorKw = $this->keyword('xem thêm');
        $infoFlagKw = $this->keyword('balo văn phòng');
        $doubtFlagKw = $this->keyword('túi abc ???');

        $db = DB::connection('omi_seo_ai');
        if (\Illuminate\Support\Facades\Schema::connection('omi_seo_ai')->hasTable('seo_keyword_quality_tags')) {
            $db->table('seo_keyword_quality_tags')->insert([
                'site_id' => self::SITE,
                'keyword_id' => $malformedKw,
                'code' => 'MALFORMED_TEXT',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $db->table('keyword_meta')->insert([
                'keyword_id' => $malformedKw,
                'meta_key' => 'quality_flags',
                'meta_value' => json_encode(['MALFORMED_TEXT']),
            ]);
        }
        $db->table('keyword_meta')->insert([
            ['keyword_id' => $genericAnchorKw, 'meta_key' => 'quality_flags', 'meta_value' => json_encode(['GENERIC_ANCHOR'])],
            ['keyword_id' => $damagedCommercial, 'meta_key' => 'quality_flags', 'meta_value' => json_encode(['MALFORMED_TEXT'])],
            ['keyword_id' => $infoFlagKw, 'meta_key' => 'quality_flags', 'meta_value' => json_encode(['informational_note'])],
            ['keyword_id' => $doubtFlagKw, 'meta_key' => 'quality_flags', 'meta_value' => json_encode(['SENTENCE_LIKE'])],
        ]);

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();

        $propose = $this->api($key)->postJson($this->url('foundation', 'propose'), [
            'site_id' => self::SITE,
            'run_ref' => $run,
            'items' => [
                ['ref' => 'keyword:'.$malformedKw, 'decision' => 'quarantine', 'confidence' => 0.35, 'reason' => 'Ký tự lỗi'],
                ['ref' => 'keyword:'.$damagedCommercial, 'decision' => 'quarantine', 'confidence' => 0.95, 'reason' => 'Ký tự lỗi'],
                ['ref' => 'keyword:'.$genericAnchorKw, 'decision' => 'quarantine', 'confidence' => 0.20, 'reason' => 'Anchor chung'],
                ['ref' => 'keyword:'.$infoFlagKw, 'decision' => 'quarantine', 'confidence' => 0.30, 'reason' => 'Độ tin cậy thấp'],
                ['ref' => 'keyword:'.$doubtFlagKw, 'decision' => 'quarantine', 'confidence' => 0.25, 'doubt' => true, 'doubt_reason' => 'unclear_intent'],
            ],
        ])->assertOk()->json();

        self::assertSame(2, $propose['counts']['auto_approved']);

        $malformedRow = $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $malformedKw)->first();
        $genericRow = $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $genericAnchorKw)->first();
        $infoRow = $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $infoFlagKw)->first();
        $doubtRow = $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $doubtFlagKw)->first();

        self::assertSame('approved', $malformedRow->state);
        self::assertSame('auto', (json_decode((string) $malformedRow->proposal, true) ?: [])['decision_source'] ?? null);
        self::assertStringContainsString('Semantic Engine (MALFORMED_TEXT) và Keyword Audit đồng thuận', (string) ((json_decode((string) $malformedRow->proposal, true) ?: [])['reason'] ?? ''));

        // A damaged text is not a reason to remove a Keyword that names a product of the industry.
        self::assertTrue(FoundationReviewModel::isAwaitingAgent((string) $this->ledgerRow($run, $damagedCommercial)->state, $this->ledgerRow($run, $damagedCommercial)->p));

        self::assertSame('approved', $genericRow->state);
        self::assertSame('auto', (json_decode((string) $genericRow->proposal, true) ?: [])['decision_source'] ?? null);
        self::assertStringContainsString('Semantic Engine (GENERIC_ANCHOR) và Keyword Audit đồng thuận', (string) ((json_decode((string) $genericRow->proposal, true) ?: [])['reason'] ?? ''));

        // Informational flag not in KeywordQualityCode::all() stays pending Owner.
        self::assertSame('proposed', $infoRow->state);
        self::assertNull((json_decode((string) $infoRow->proposal, true) ?: [])['decision_source'] ?? null);

        // Doubt stays pending Owner even with Semantic error quality flag.
        self::assertSame('proposed', $doubtRow->state);
    }

    public function test_manager_review_brand_unconfirmed_and_case_study_prioritize_over_non_multi_node_doubt(): void
    {
        $brandOnlyKw = $this->keyword('mẫu túi riêng');
        $entityDoubtKw = $this->keyword('May Balo Quảng Cáo BIDV');
        $multiNodeKw = $this->keyword('balo đa năng XYZ');
        $unclearKw = $this->keyword('túi xách tiện lợi');

        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE])->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();

        $this->api($key)->postJson($this->url('foundation', 'propose'), [
            'site_id' => self::SITE,
            'run_ref' => $run,
            'items' => [
                ['ref' => 'keyword:'.$brandOnlyKw, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'brand_unconfirmed'],
                ['ref' => 'keyword:'.$entityDoubtKw, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_meaning'],
                ['ref' => 'keyword:'.$multiNodeKw, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'multiple_nodes'],
                ['ref' => 'keyword:'.$unclearKw, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_meaning'],
            ],
        ])->assertOk();

        $review = $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'all']))->assertOk()->json();
        self::assertSame(2, $review['queues']['doubt']['total']);
        self::assertSame([1, 1], [$review['queues']['doubt']['pending_owner'], $review['queues']['doubt']['pending_agent']], 'an unclear meaning goes back to the Agent first');
        self::assertSame(2, $review['queues']['case_study']['total']);
        self::assertSame(2, $review['queues']['case_study']['auto_approved']);

        $db = DB::connection('omi_seo_ai');
        foreach ([$brandOnlyKw, $entityDoubtKw] as $kwId) {
            $p = json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $kwId)->value('proposal'), true) ?: [];
            self::assertArrayNotHasKey('doubt', $p);
            self::assertSame('approved', $p['case_study']['review_state'] ?? null);
        }
        foreach ([$multiNodeKw, $unclearKw] as $kwId) {
            $p = json_decode((string) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $kwId)->value('proposal'), true) ?: [];
            self::assertIsArray($p['doubt'] ?? null);
        }

        // Owner converts unclearKw from Doubt to Case Study via doubt-resolve action='case_study', then can remove tag.
        $unclearLedger = (int) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $unclearKw)->value('id');
        $this->api($key)->postJson($this->url('foundation', 'doubt-resolve'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'ledger_ids' => [$unclearLedger], 'action' => 'case_study',
        ])->assertOk()->assertJsonPath('changed', 1);

        $afterRow = $db->table('seo_foundation_ledger')->where('id', $unclearLedger)->first();
        $afterP = json_decode((string) $afterRow->proposal, true) ?: [];
        $afterRes = json_decode((string) $afterRow->result, true) ?: [];
        self::assertArrayNotHasKey('doubt', $afterP);
        self::assertSame('owner', $afterP['decision_source'] ?? null);
        self::assertSame('approved', $afterP['case_study']['review_state'] ?? null);
        self::assertSame('owner', $afterP['case_study']['decision_source'] ?? null);
        self::assertSame('doubt.case_study', $afterRes['decision_history'][0]['action'] ?? null);

        $this->api($key)->postJson($this->url('foundation', 'decide'), [
            'site_id' => self::SITE, 'run_ref' => $run, 'category' => 'case_study', 'ledger_ids' => [$unclearLedger], 'approve' => false,
        ])->assertOk()->assertJsonPath('changed', 1);
        $removedP = json_decode((string) $db->table('seo_foundation_ledger')->where('id', $unclearLedger)->value('proposal'), true) ?: [];
        self::assertSame('rejected', $removedP['case_study']['review_state'] ?? null);
    }

    public function test_a_new_match_draft_separates_distinct_concepts_and_the_active_match_waits_for_the_owner(): void
    {
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::SITE, 'bags');
        $e = static fn (string $c, array $a): array => ['canonical' => $c, 'aliases' => $a, 'match_mode' => 'phrase'];
        $match = \App\IndustryContext\IndustryAuxiliarySchema::template('match');
        $match['taxonomy']['products'] = [$e('túi vải tái chế', ['túi vải rPET', 'túi vải tái sử dụng'])];
        // The stored active Match still has the error (written before this rule).
        $active = \App\Models\IndustryContextProfile::query()->where('key', 'bags')->where('type', 'match')->where('is_active', true)->firstOrFail();
        DB::connection($active->getConnectionName())->table($active->getTable())->where('id', $active->getKey())->update(['context_json' => json_encode($match, JSON_UNESCAPED_UNICODE)]);

        // The real generator with a plain prompt; no provider is ever called.
        $this->app->instance(\Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextGenerationService::class, new \Omnichannel\Addons\AiPrompt\Services\PromptOwnership\IndustryContextGenerationService(
            $this->createMock(\Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner::class), null,
            static fn () => new \Omnichannel\Addons\AiPrompt\Models\SeoPrompt(['markdown_content' => 'Create Match for {{context_name}}'])));
        $prompt = $this->api($key)->postJson($this->url('industry', 'compile-prompt'), ['type' => 'match', 'key' => 'bags', 'name' => 'Bags', 'notes' => 'Ghi chú của Owner'])->assertOk()->json('prompt');
        self::assertStringContainsString('"túi vải tái chế" ≠ "túi vải tái sử dụng"', $prompt);
        self::assertStringContainsString('Ghi chú của Owner', $prompt);

        // Even when the Agent repeats the error the draft is separated; nothing is activated or changed in the active one.
        $saved = $this->api($key)->postJson($this->url('industry', 'persist'), ['type' => 'match', 'key' => 'bags', 'name' => 'Bags', 'context' => $match, 'activate' => false])
            ->assertOk()->assertJsonPath('is_active', false)->assertJsonPath('taxonomy_changes.0.separated', ['túi vải tái sử dụng']);
        $draft = \App\Models\IndustryContextProfile::query()->findOrFail($saved->json('revision_id'));
        self::assertSame(['túi vải tái chế', 'túi vải tái sử dụng'], array_column($draft->context_json['taxonomy']['products'], 'canonical'));
        self::assertTrue((bool) $active->refresh()->is_active);
        self::assertSame($match['taxonomy']['products'], $active->context_json['taxonomy']['products']);
    }

    /** Real Prepare status of both websites (no stubbed gate): one finished website does not open the legacy plan route. */
    public function test_legacy_content_plan_create_and_publish_need_prepare_of_every_website_in_the_cluster(): void
    {
        $this->article('Bai mot');
        $key = $this->desktopKey($this->manager);
        $this->confirmIndustry($key, self::OTHER_SITE, 'bags');
        foreach ([self::SITE, self::OTHER_SITE] as $site) {
            $this->confirmOrientations($key, $site);
            $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => $site])->assertOk();
        }
        $db = DB::connection('omi_seo_ai');
        $plans = static fn (): array => [$db->table('seo_content_plans')->get()->toArray(), $db->table('seo_content_plan_items')->get()->toArray()];
        $create = ['site_id' => self::SITE, 'count' => 1, 'rewrite_percent' => 100];

        $this->markVerified(self::SITE);
        self::assertTrue(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->isUnlocked(self::SITE), 'this website alone is ready');
        $blocked = $this->api($key)->postJson($this->url('content-plans', 'create'), $create)->assertStatus(423)
            ->assertJsonPath('error.code', 'planning_prepare_required')->assertJsonPath('prepare.ready', false);
        self::assertSame([self::OTHER_SITE], $blocked->json('prepare.affected_site_ids'));
        self::assertEquals([[], []], $plans(), 'nothing written');

        $this->markVerified(self::OTHER_SITE);
        $ref = $this->api($key)->postJson($this->url('content-plans', 'create'), $create)->assertStatus(201)->json('plan.plan_ref');
        $before = $plans();

        // The other website falls back (reopened review): an existing plan can no longer be published.
        $db->table('seo_site_foundations')->where('site_id', self::OTHER_SITE)->update(['unlocked_at' => null, 'verified_at' => null, 'state' => 'review']);
        foreach (['publish' => ['plan_ref' => $ref, 'month' => '2027-01', 'writer_ids' => [(int) $this->planner->id]], 'create' => $create] as $action => $input) {
            $this->api($key)->postJson($this->url('content-plans', $action), $input)->assertStatus(423)->assertJsonPath('error.code', 'planning_prepare_required')->assertJsonPath('prepare.affected_site_ids', [self::OTHER_SITE]);
        }
        self::assertEquals($before, $plans(), 'the plan is unchanged');
    }

    // ---------------------------------------------------------------- Auto Allow policy (2026-12-22)

    /** @return array{0: string, 1: string} Desktop key and a surveyed run */
    private function auditRun(?string $key = null): array
    {
        $restart = $key !== null;
        if ($key === null) {
            $key = $this->desktopKey($this->manager);
            $this->confirmOrientations($key);
        }
        $run = (string) $this->api($key)->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE] + ($restart ? ['restart' => true] : []))->assertOk()->json('run_ref');
        $this->api($key)->postJson($this->url('foundation', 'batch'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();

        return [$key, $run];
    }

    /** @return object ledger row with decoded proposal (p) and result (r) */
    private function ledgerRow(string $run, int $keywordId): object
    {
        $row = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $keywordId)->first();
        $row->p = json_decode((string) $row->proposal, true) ?: [];
        $row->r = json_decode((string) $row->result, true) ?: [];

        return $row;
    }

    public function test_auto_allow_sends_only_real_conflicts_to_the_owner(): void
    {
        $topicA = $this->topic('Balo Laptop', []);
        $topicB = $this->topic('Balo Du Lịch', []);
        $locked = $this->keyword('balo khóa topic');
        DB::connection('omi_seo_ai')->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $topicA, 'keyword_id' => $locked, 'source' => 'manual', 'is_locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $clustered = $this->keyword('balo du lịch tự gom');
        DB::connection('omi_seo_ai')->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $topicA, 'keyword_id' => $clustered, 'source' => 'recluster', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);
        $target = $this->keyword('balo có bài đích');
        $this->keywordMeta($target, 'site.'.self::SITE.'.main_article_id', (string) $this->article('Bài đích'));
        $anchor = $this->keyword('xem thêm tại đây');
        [$key, $run] = $this->auditRun();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$locked, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicB, 'confidence' => 0.95],
            ['ref' => 'keyword:'.$clustered, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicB, 'confidence' => 0.95],
            ['ref' => 'keyword:'.$target, 'decision' => 'quarantine', 'confidence' => 0.95, 'reason' => 'test'],
            ['ref' => 'keyword:'.$anchor, 'decision' => 'quarantine', 'confidence' => 0.95, 'reason' => 'anchor'],
        ]])->assertOk()->assertJsonPath('counts.auto_approved', 2);
        self::assertSame(['proposed', 'approved', 'proposed', 'approved'], array_map(fn (int $k): string => (string) $this->ledgerRow($run, $k)->state, [$locked, $clustered, $target, $anchor]));

        $preview = $this->api($key)->getJson($this->url('foundation', 'auto-allow-preview', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json();
        self::assertSame([2, 0, 2, false], [$preview['total'], $preview['auto_allowed'], $preview['exceptions'], $preview['applied']]);
        self::assertEqualsCanonicalizing(['locked_topic' => 1, 'live_seo_target' => 1], $preview['by_reason']);
        self::assertArrayHasKey('live_seo_target', $preview['reason_labels']);
    }

    public function test_owner_decisions_are_inherited_by_the_next_run_and_only_for_the_same_proposal(): void
    {
        $topicA = $this->topic('Balo Laptop', []);
        $topicB = $this->topic('Balo Du Lịch', []);
        [$rejected, $moved, $quarantineNo, $doubt, $edited] = array_map(fn (string $p): int => $this->keyword($p), ['balo laptop một', 'balo laptop du lịch', 'balo ba', 'balo bốn', 'balo laptop năm']);
        $items = fn (int $secondTopic): array => [
            ['ref' => 'keyword:'.$rejected, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicA, 'confidence' => 0.9],
            ['ref' => 'keyword:'.$moved, 'decision' => 'keep', 'topic_ref' => 'topic:'.$secondTopic, 'confidence' => 0.9],
            ['ref' => 'keyword:'.$quarantineNo, 'decision' => 'quarantine', 'confidence' => 0.9, 'reason' => 'x'],
            ['ref' => 'keyword:'.$doubt, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_intent', 'confidence' => 0.3],
            ['ref' => 'keyword:'.$edited, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicA, 'confidence' => 0.9],
        ];
        [$key, $run] = $this->auditRun();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items($topicA)])->assertOk();
        foreach ([[$rejected, 'topic'], [$moved, 'topic'], [$quarantineNo, 'quarantine'], [$edited, 'topic']] as [$kid, $category]) {
            $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => $category, 'ledger_id' => (int) $this->ledgerRow($run, $kid)->id, 'approve' => false])->assertOk()->assertJsonPath('changed', 1);
        }
        $this->api($key)->postJson($this->url('foundation', 'doubt-resolve'), ['site_id' => self::SITE, 'run_ref' => $run, 'ledger_ids' => [(int) $this->ledgerRow($run, $doubt)->id], 'action' => 'keep'])->assertOk()->assertJsonPath('changed', 1);
        DB::connection('omi_seo_ai')->table('keywords')->where('id', $edited)->update(['phrase' => 'balo laptop năm ngăn']);
        $firstRun = DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->orderBy('id')->get()->toArray();

        // Run 2 and run 3: the decision survives every new run, not only the next one.
        $current = $run;
        foreach ([2, 3] as $n) {
            [, $current] = $this->auditRun($key);
            self::assertNotSame($run, $current);
            $res = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $current, 'items' => $items($topicB)])->assertOk()->json('counts');
            self::assertSame(2, $res['inherited'], 'run '.$n);
            foreach ([$rejected, $quarantineNo] as $kid) {
                $row = $this->ledgerRow($current, $kid);
                self::assertSame(['rejected', 'inherited', $run], [(string) $row->state, $row->p['decision_source'], $row->p['inherited_from']['run_ref']]);
            }
            self::assertSame(['approved', 'auto'], [(string) $this->ledgerRow($current, $moved)->state, $this->ledgerRow($current, $moved)->p['decision_source']], 'another Topic is another proposal');
            self::assertSame(['approved', 'auto'], [(string) $this->ledgerRow($current, $edited)->state, $this->ledgerRow($current, $edited)->p['decision_source']], 'the phrase changed: the old refusal was about another text');
            $settled = $this->ledgerRow($current, $doubt);
            self::assertSame(['evaluated', 'keep'], [(string) $settled->state, $settled->p['doubt']['resolution']['action']]);
            self::assertSame(0, $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $current, 'queue_only' => true]))->assertOk()->json('total'), 'nothing already decided is asked again');
        }
        self::assertEquals($firstRun, DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $run)->orderBy('id')->get()->toArray(), 'the earlier run is never changed');
    }

    public function test_auto_allow_evaluates_the_stored_backlog_only_on_request_and_keeps_history(): void
    {
        $topicA = $this->topic('Balo Laptop', []);
        [$plain, $low, $doubt, $reopened, $decided] = array_map(fn (string $p): int => $this->keyword($p), ['balo laptop một', 'balo laptop hai', 'balo laptop ba', 'balo laptop bốn', 'balo laptop năm']);
        [$key, $run] = $this->auditRun();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [
            ['ref' => 'keyword:'.$plain, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicA, 'confidence' => 0.8],
            ['ref' => 'keyword:'.$low, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicA, 'confidence' => 0.2],
            ['ref' => 'keyword:'.$doubt, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'multiple_nodes'],
            ['ref' => 'keyword:'.$reopened, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicA, 'confidence' => 0.8],
            ['ref' => 'keyword:'.$decided, 'decision' => 'keep', 'topic_ref' => 'topic:'.$topicA, 'confidence' => 0.8],
        ]])->assertOk();
        $db = DB::connection('omi_seo_ai');
        // Backlog as stored before the policy existed: proposed, no decision_source.
        foreach ([$plain, $reopened] as $kid) {
            $row = $this->ledgerRow($run, $kid);
            unset($row->p['decision_source']);
            $db->table('seo_foundation_ledger')->where('id', $row->id)->update(['state' => 'proposed', 'decided_at' => null, 'proposal' => json_encode($row->p),
                'result' => $kid === $reopened ? json_encode(['decision_history' => [['state' => 'approved', 'reopened_at' => '2026-12-01T00:00:00Z']]]) : null]);
        }
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => (int) $this->ledgerRow($run, $decided)->id, 'approve' => false])->assertOk();
        app(FoundationReviewModel::class)->forget();
        $snapshot = fn (): array => $db->table('seo_foundation_ledger')->where('run_ref', $run)->orderBy('id')->get()->toArray();
        $before = $snapshot();

        $expected = ['total' => 4, 'auto_allowed' => 1, 'inherited_approved' => 0, 'inherited_rejected' => 0, 'agent_review' => 1, 'exceptions' => 2];
        $preview = $this->api($key)->getJson($this->url('foundation', 'auto-allow-preview', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json();
        self::assertSame($expected, array_intersect_key($preview, $expected));
        self::assertEquals($before, $snapshot(), 'preview writes nothing');
        $this->api($key)->getJson($this->url('foundation', 'auto-allow', ['site_id' => self::SITE, 'run_ref' => $run]))->assertStatus(405);

        $applied = $this->api($key)->postJson($this->url('foundation', 'auto-allow'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertSame($expected, array_intersect_key($applied, $expected), 'apply does what the preview said');
        self::assertEqualsCanonicalizing(['doubt' => 1, 'reopened' => 1], $applied['by_reason']);
        self::assertSame(['low_confidence' => 1], $applied['agent_by_reason']);
        $row = $this->ledgerRow($run, $plain);
        self::assertSame(['approved', 'auto', null], [(string) $row->state, $row->p['decision_source'], $row->decided_by]);
        self::assertSame(['auto_allow', 'proposed', 'approved'], [$row->r['decision_history'][0]['action'], $row->r['decision_history'][0]['from_state'], $row->r['decision_history'][0]['to_state']]);
        self::assertSame('rejected', (string) $this->ledgerRow($run, $decided)->state, 'an Owner refusal is untouched');
        self::assertSame(0, $db->table('seo_topic_keywords')->where('site_id', self::SITE)->count(), 'approval is not Apply');

        $again = $this->api($key)->postJson($this->url('foundation', 'auto-allow'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json();
        self::assertSame([3, 0, 1, 2], [$again['total'], $again['auto_allowed'], $again['agent_review'], $again['exceptions']]);
        // An automatic approval can still be refused by the Owner.
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => (int) $row->id, 'approve' => false])->assertOk()->assertJsonPath('changed', 1);
    }

    public function test_agent_settles_what_the_semantic_check_sent_back_in_parts_and_only_real_doubt_reaches_the_owner(): void
    {
        $laptop = $this->topic('Balo Laptop', []);
        $travel = $this->topic('Balo Du Lịch', []);
        $gift = $this->topic('Balo Quà Tặng', []);
        [$right, $wrong, $plain, $unsure, $later, $joined, $twin] = array_map(fn (string $p): int => $this->keyword($p),
            ['balo laptop nam', 'balo kéo', 'balo vải bố', 'balo bí ẩn', 'balo mềm', 'balo quàtặng', 'balo quà tặng']);
        $db = DB::connection('omi_seo_ai');
        $db->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $gift, 'keyword_id' => $twin, 'source' => 'recluster', 'is_locked' => false, 'created_at' => now(), 'updated_at' => now()]);
        [$key, $run] = $this->auditRun();
        $keep = fn (int $id): array => ['ref' => 'keyword:'.$id, 'decision' => 'keep', 'topic_ref' => 'topic:'.$laptop, 'confidence' => 0.9, 'directions' => []];
        $propose = fn (array $items): array => $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => $items])->assertOk()->json('counts');
        $counts = $propose([$keep($right), $keep($wrong), $keep($plain), $keep($unsure), $keep($later), ['ref' => 'keyword:'.$joined, 'decision' => 'quarantine', 'confidence' => 0.95, 'reason' => 'Lỗi chữ']]);
        self::assertSame([1, 4, 1], [$counts['auto_approved'], $counts['agent_review'], $counts['corrected']]);

        // The damaged copy keeps its own text and follows the sound Keyword; what was proposed first stays readable.
        $fixed = $this->ledgerRow($run, $joined);
        self::assertSame(['approved', 'keep', 'topic:'.$gift, 'keyword:'.$twin, 'quarantine'], [(string) $fixed->state, (string) $fixed->decision, $fixed->p['topic_ref'], $fixed->p['canonical_ref'], $fixed->p['corrected_from']['decision']]);
        self::assertSame('balo quàtặng', $db->table('keywords')->where('id', $joined)->value('phrase'));

        $preview = fn (): array => $this->api($key)->getJson($this->url('foundation', 'auto-allow-preview', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json();
        $queue = fn (): int => (int) $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run, 'queue_only' => true]))->assertOk()->json('total');
        $first = $preview();
        self::assertSame([4, 0, 0, 0], [$first['agent_review'], $first['auto_allowed'], $first['exceptions'], $queue()]);
        $packet = array_column($first['agent_items'], null, 'ref')['keyword:'.$wrong];
        self::assertSame(['balo kéo', 'topic:'.$laptop, ['topic_not_supported']], [$packet['phrase'], $packet['topic_ref'], $packet['codes']]);
        self::assertArrayHasKey('topic_not_supported', $first['reason_labels']);

        // An answer without a reason is no answer. The rest is saved as it comes, so an interrupted run goes on from here.
        $because = static fn (string $t): array => ['semantic_review' => ['basis' => $t]];
        $propose([$keep($later) + $because('ok')]);
        $propose([['ref' => 'keyword:'.$wrong, 'decision' => 'keep', 'topic_ref' => 'topic:'.$travel, 'confidence' => 0.8] + $because('Balo kéo dùng khi đi du lịch.'),
            ['ref' => 'keyword:'.$plain, 'decision' => 'keep'] + $because('Nói về chất liệu, không thuộc Topic nào.')]);
        self::assertSame([['keyword:'.$unsure, 'keyword:'.$later], 0], [array_column($preview()['agent_items'], 'ref'), $queue()]);
        $moved = $this->ledgerRow($run, $wrong);
        self::assertSame(['approved', 'auto', 'topic:'.$travel, ['topic_not_supported']], [(string) $moved->state, $moved->p['decision_source'], $moved->p['topic_ref'], $moved->p['semantic_review']['codes']]);
        self::assertSame('evaluated', (string) $this->ledgerRow($run, $plain)->state);

        // The Agent read it and still cannot tell: parked with the reason. Not the Owner's work, and not asked twice.
        $answer = $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [['ref' => 'keyword:'.$unsure, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'semantic_unresolved'] + $because('Không rõ người tìm muốn sản phẩm nào.')]])->assertOk();
        self::assertSame(['evaluated', 'parked'], [$answer->json('results.0.state'), $answer->json('results.0.semantic')], 'Desktop counts it as parked, not as Owner work, by this field');
        $end = $preview();
        self::assertSame([1, 0, [], 0], [$end['agent_review'], $end['exceptions'], $end['by_reason'], $queue()]);
        $propose([$keep($unsure) + $because('Agent trả lời lại lần nữa, không được tính.')]);
        $parked = $this->ledgerRow($run, $unsure);
        self::assertSame(['evaluated', 'keep', 'semantic_unresolved'], [(string) $parked->state, (string) $parked->decision, $parked->p['parked']['code'] ?? null], 'one answer per Keyword and run');
        self::assertStringContainsString('Không rõ người tìm', $parked->p['reason']);
        self::assertSame([], array_intersect_key($parked->p, array_flip(['topic_ref', 'range_tag_ids', 'doubt'])));
        // The Owner may also decide an item the Agent has not reached yet; reopened later it comes back to the Owner.
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => (int) $this->ledgerRow($run, $later)->id, 'approve' => true])->assertOk()->assertJsonPath('changed', 1);
        self::assertSame(0, $preview()['agent_review']);
    }

    public function test_parked_keywords_never_block_apply_or_verify_and_are_asked_again_only_when_something_changed(): void
    {
        $db = DB::connection('omi_seo_ai');
        $laptop = $this->topic('Balo Laptop', []);
        [$sure, $entity, $locked] = array_map(fn (string $p): int => $this->keyword($p), ['balo laptop nam', 'Công ty May HP', 'balo dây kéo']);
        $db->table('seo_topic_keywords')->insert(['site_id' => self::SITE, 'topic_id' => $laptop, 'keyword_id' => $locked, 'source' => 'manual', 'is_locked' => true, 'created_at' => now(), 'updated_at' => now()]);
        $other = $this->topic('Balo Du Lịch', []);
        [$key, $run] = $this->auditRun();
        $propose = fn (string $r, array $items): array => $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $r, 'items' => $items])->assertOk()->json('counts');
        $survey = [['ref' => 'keyword:'.$sure, 'decision' => 'keep', 'topic_ref' => 'topic:'.$laptop, 'confidence' => 0.9],
            ['ref' => 'keyword:'.$entity, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'unclear_meaning'],
            ['ref' => 'keyword:'.$locked, 'decision' => 'keep', 'topic_ref' => 'topic:'.$other, 'confidence' => 0.9]];
        self::assertSame([1, 1], [($c = $propose($run, $survey))['auto_approved'], $c['agent_review']]);
        self::assertSame('locked_topic', ($pre = $this->api($key)->getJson($this->url('foundation', 'auto-allow-preview', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json())['exception_items'][0]['reason'], 'a hand-made Topic stays a real conflict');
        self::assertSame([['keyword:'.$entity], ['unclear_meaning']], [array_column($pre['agent_items'], 'ref'), array_keys($pre['agent_by_reason'])]);
        $status = fn (): array => $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertOk()->json();
        self::assertSame([1, 1], [$status()['owner_pending'], $status()['agent_pending']]);

        $propose($run, [['ref' => 'keyword:'.$entity, 'decision' => 'keep', 'doubt' => true, 'doubt_reason' => 'semantic_unresolved', 'semantic_review' => ['basis' => 'Tên riêng, không có trang nào nói rõ.']]]);
        self::assertSame([1, 0], [$status()['owner_pending'], $status()['agent_pending']]);
        self::assertSame(1, $this->api($key)->getJson($this->url('foundation', 'review', ['site_id' => self::SITE, 'run_ref' => $run]))->assertOk()->json('queues.parked.total'));
        $this->api($key)->postJson($this->url('foundation', 'decide'), ['site_id' => self::SITE, 'run_ref' => $run, 'category' => 'topic', 'ledger_id' => (int) $this->ledgerRow($run, $locked)->id, 'approve' => false])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk();
        $checks = $this->api($key)->postJson($this->url('foundation', 'verify'), ['site_id' => self::SITE, 'run_ref' => $run])->assertOk()->json('checks');
        self::assertSame([true, true, true, true, true], [$checks['survey_complete'], $checks['decisions_made'], $checks['agent_review_complete'], $checks['apply_complete'], $checks['skill_mapping_recorded']]);
        self::assertFalse($db->table('seo_topic_keywords')->where('keyword_id', $entity)->exists(), 'no Topic was written for it');
        self::assertFalse($db->table('seo_content_quarantines')->where('object_id', $entity)->exists());

        // A later run asks the same question: the parked answer is reused. A new Topic makes it a new question.
        $again = function () use ($db, $run, $entity): string {
            $ref = 'fnd_again_'.uniqid();
            $row = (array) $db->table('seo_foundation_ledger')->where('run_ref', $run)->where('keyword_id', $entity)->first();
            unset($row['id']);
            $db->table('seo_foundation_ledger')->insert(['run_ref' => $ref, 'state' => 'retrieved', 'decision' => null, 'proposal' => null, 'result' => null] + $row);
            $db->table('seo_site_foundations')->where('site_id', self::SITE)->update(['run_ref' => $ref]);

            return $ref;
        };
        $second = $propose($two = $again(), [$survey[1]]);
        self::assertSame([0, 1], [$second['agent_review'], $second['parked']]);
        $third = $propose($again(), [$survey[1]]);
        self::assertSame([0, 1], [$third['agent_review'], $third['parked']], 'and in every run after that');
        self::assertSame('Tên riêng, không có trang nào nói rõ.', $this->ledgerRow($two, $entity)->p['parked']['basis']);
        $this->topic('Công ty may', []);
        $new = $propose($again(), [$survey[1]]);
        self::assertSame([1, 0], [$new['agent_review'], $new['parked']]);
    }

    public function test_regenerated_tags_are_auto_allowed_and_a_merge_decision_is_never_asked_again(): void
    {
        $tags = $this->bootRangeTags();
        $db = DB::connection('omi_seo_ai');
        $key = $this->desktopKey($this->manager);
        $this->confirmOrientations($key);
        $this->activateCatalog('bags', (int) $this->owner->id, 1, ['t_mat' => 'Chất liệu', 't_use' => 'Công năng']);
        $save = fn (array $lines, string $mode = 'missing'): array => $this->api($key)->postJson($this->url('foundation', 'tags-save'), ['site_id' => self::SITE, 'mode' => $mode, 'lines' => $lines])->assertOk()->json();
        $tagId = static fn (string $label): int => (int) $db->table('seo_range_tags')->where('label', $label)->value('id');
        $semantic = function (?string $near) use ($tagId): void {
            config(['semantic.enabled' => $near !== null, 'semantic.url' => 'http://semantic.test']);
            \Illuminate\Support\Facades\Http::fake(['semantic.test/v1/concept-matches/analyses' => fn ($req) => \Illuminate\Support\Facades\Http::response(['entities' => array_map(
                static fn (array $e): array => ['ref' => $e['ref'], 'concepts' => $e['text'] === $near ? [['key' => 'tag:'.$tagId('Vải chống nước'), 'positive_max' => 0.93]] : []], $req['entities'])])]);
        };
        $save([['label' => 'Vải chống nước', 'topics' => ['catalog:t_mat']], ['label' => 'Ngăn laptop', 'topics' => ['catalog:t_use']]]);

        // Regenerate: an ordinary new Tag is active at once; only the near-duplicate waits.
        $semantic('Vải chống thấm nước');
        $lines = [['label' => 'Vải chống thấm nước', 'topics' => ['catalog:t_mat']], ['label' => 'Vải dù', 'topics' => ['catalog:t_mat']], ['label' => 'Ngăn laptop', 'topics' => ['catalog:t_use']]];
        $first = $save($lines, 'regenerate_review');
        self::assertSame([2, 1, 1, 1, 'done'], [$first['created'], $first['auto_allowed'], $first['review'], $first['reused_exact'], $first['near_duplicate_check']]);
        self::assertSame(['active', 'review'], [$db->table('seo_range_tags')->where('id', $tagId('Vải dù'))->value('state'), $db->table('seo_range_tags')->where('id', $tagId('Vải chống thấm nước'))->value('state')]);

        // The Owner refuses it as a separate Tag. Regenerating the same label again asks nothing and creates nothing.
        $tags->resolveReview(self::SITE, $tagId('Vải chống thấm nước'), 'merge', $tagId('Vải chống nước'), $this->manager->id);
        $again = $save($lines, 'regenerate_review');
        self::assertSame([0, 1, 0, 2, true], [$again['created'], $again['inherited_merges'], $again['review'], $again['reused_exact'], $again['status']['ready']]);
        self::assertSame(3, $db->table('seo_range_tags')->count());

        // A Tag queued by an earlier regenerate without any conflict is allowed when it comes back; a real conflict stays.
        $db->table('seo_range_tags')->where('id', $tagId('Vải dù'))->update(['state' => 'review', 'review_note' => json_encode(['regenerated' => true])]);
        $db->table('seo_range_tags')->where('id', $tagId('Ngăn laptop'))->update(['state' => 'review', 'review_note' => json_encode(['regenerated' => true, 'near_duplicates' => [['tag_id' => 1, 'label' => 'x', 'score' => 0.9]]])]);
        $save($lines, 'regenerate_review');
        self::assertSame(['active', 'review'], [$db->table('seo_range_tags')->where('id', $tagId('Vải dù'))->value('state'), $db->table('seo_range_tags')->where('id', $tagId('Ngăn laptop'))->value('state')]);

        $semantic(null);
        self::assertSame('unavailable', $save([['label' => 'Vải canvas', 'topics' => ['catalog:t_mat']]], 'regenerate_review')['near_duplicate_check'], 'a check that did not run is reported');
    }

    public function test_auto_allow_policy_table(): void
    {
        $policy = \Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationAutoAllowPolicy::class;
        $topic = ['topic_ref' => 'topic:1', 'confidence' => 0.9];
        self::assertNull($policy::exception('keep', $topic));
        self::assertNull($policy::exception('keep', ['topic_ref' => 'topic:1']));
        self::assertNull($policy::exception('quarantine', ['confidence' => 0.1], ['semantic_flags' => ['malformed']]));
        self::assertSame('low_confidence', $policy::exception('quarantine', []));
        self::assertSame('live_seo_target', $policy::exception('quarantine', ['confidence' => 0.99], ['live_target' => true, 'semantic_flags' => ['malformed']]), 'a live target wins over agreement');
        self::assertSame('doubt', $policy::exception('keep', $topic + ['doubt' => ['reason' => 'x']]));
        self::assertSame('legacy_new_topic', $policy::exception('keep', ['new_topic' => 'Mới', 'confidence' => 0.9]));
        $owner = ['state' => 'rejected', 'decision' => 'keep', 'proposal' => ['decision_source' => 'owner', 'topic_ref' => 'topic:1']];
        self::assertSame('rejected', $policy::inheritedState('keep', $topic, $owner));
        self::assertNull($policy::inheritedState('quarantine', [], $owner), 'refusing a Topic is not refusing a quarantine');
        self::assertNull($policy::inheritedState('keep', $topic, ['proposal' => ['decision_source' => 'auto', 'topic_ref' => 'topic:1']] + $owner), 'only Owner decisions are inherited');
    }

    // ---------------------------------------------------------------- Wave 3: one prompt per run, catalog nodes only, Full Reset

    public function test_a_run_keeps_its_survey_prompt_on_every_machine(): void
    {
        $r = $this->bootV6Run(['may balo mầm non', 'balo nylon đi học']);
        [$a, $b] = array_values($r['ids']);
        $propose = fn (int $kid, ?string $prompt) => $this->api($r['key'])->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $r['run'],
            'items' => [['ref' => 'keyword:'.$kid, 'decision' => 'keep', 'semantic_tags' => ['balo']]], 'meta' => ['auto_retrieve' => true] + ($prompt !== null ? ['survey_prompt' => $prompt] : [])]);
        $this->api($r['key'])->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('survey_prompt', 'kf-survey.v6');
        $propose($a, 'kf-survey.v6')->assertOk();
        self::assertSame('kf-survey.v6', $this->ledgerRow($r['run'], $a)->p['survey_prompt'], 'the record names the prompt that produced it');

        // Another machine resumes: the run answers with its own version, whatever that machine would use.
        $this->api($r['key'])->postJson($this->url('foundation', 'start'), ['site_id' => self::SITE, 'survey_prompt' => 'kf-survey.v5.2'])
            ->assertOk()->assertJsonPath('run_ref', $r['run'])->assertJsonPath('survey_prompt', 'kf-survey.v6');
        self::assertStringContainsString('KF_PROMPT_MISMATCH', (string) $propose($b, 'kf-survey.v5.2')->assertStatus(409)->getContent());
        self::assertStringContainsString('KF_PROMPT_MISMATCH', (string) $propose($b, null)->assertStatus(409)->getContent());
        self::assertNull(DB::connection('omi_seo_ai')->table('seo_foundation_ledger')->where('run_ref', $r['run'])->where('keyword_id', $b)->value('proposal'), 'a refused batch writes nothing');
        $propose($b, 'kf-survey.v6')->assertOk();
    }

    public function test_a_run_older_than_the_field_is_fixed_by_its_first_batch(): void
    {
        $r = $this->bootV6Run(['may balo mầm non']);
        DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->update(['survey_prompt' => null]);
        $propose = fn (string $prompt) => $this->api($r['key'])->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $r['run'],
            'items' => [['ref' => 'keyword:'.array_values($r['ids'])[0], 'decision' => 'keep', 'semantic_tags' => ['balo']]], 'meta' => ['auto_retrieve' => true, 'survey_prompt' => $prompt]]);
        $propose('kf-survey.v5.2')->assertOk();
        $this->api($r['key'])->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))->assertJsonPath('survey_prompt', 'kf-survey.v5.2');
        $propose('kf-survey.v6')->assertStatus(409);
    }

    public function test_only_skill_nodes_of_the_active_catalog_are_recorded(): void
    {
        $r = $this->bootV6Run(['may balo mầm non', 'balo nylon đi học']);
        [$a, $b] = array_values($r['ids']);
        $out = $this->api($r['key'])->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $r['run'], 'meta' => ['survey_prompt' => 'kf-survey.v6', 'auto_retrieve' => true], 'items' => [
            ['ref' => 'keyword:'.$a, 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_invented', 'catalog_topic_id' => 't_use'],
            ['ref' => 'keyword:'.$b, 'decision' => 'keep', 'industry_zone' => 'core', 'skill_node_id' => 'node_1', 'secondary_node_ids' => ['node_invented']],
        ]])->assertOk()->json();
        self::assertSame([1, 1], [$out['counts']['skill_node_rejected'], $out['counts']['catalog_topic_rejected']]);
        $bad = $this->ledgerRow($r['run'], $a)->p['skill_mapping'];
        self::assertSame(['unclassified', 'node_invented'], [$bad['classification'], $bad['rejected_skill_node_id']]);
        self::assertArrayNotHasKey('skill_node_id', $bad, 'never recorded, never moved to a near node');
        $good = $this->ledgerRow($r['run'], $b)->p['skill_mapping'];
        self::assertSame(['matched', 'node_1'], [$good['classification'], $good['skill_node_id']]);
        self::assertArrayNotHasKey('secondary_node_ids', $good);
    }

    public function test_full_reset_takes_back_the_confirmation_and_prepare_waits_for_a_new_one(): void
    {
        $kid = $this->keyword('balo laptop');
        [$key, $run] = $this->auditRun();
        $this->api($key)->postJson($this->url('foundation', 'propose'), ['site_id' => self::SITE, 'run_ref' => $run, 'items' => [['ref' => 'keyword:'.$kid, 'decision' => 'keep', 'semantic_tags' => ['balo']]]])->assertOk();
        $this->api($key)->postJson($this->url('foundation', 'apply'), ['site_id' => self::SITE, 'run_ref' => $run])->assertJsonPath('status.unlocked', true);
        $guard = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationStructureGuardService::class);
        self::assertTrue($guard->isConfirmed(self::SITE));
        self::assertFalse($guard->isConfirmed(self::OTHER_SITE));

        $guard->markStructureReset(self::SITE, (int) $this->manager->id);
        self::assertFalse($guard->isConfirmed(self::SITE));
        $this->api($key)->getJson($this->url('foundation', 'status', ['site_id' => self::SITE]))
            ->assertJsonPath('unlocked', false)->assertJsonPath('state', 'review')->assertJsonPath('keyword_foundation_verified', false)->assertJsonPath('run_ref', $run)->assertJsonPath('coverage.pending', 0);
        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertStatus(423)->assertJsonPath('error.code', 'foundation_required');
        $row = DB::connection('omi_seo_ai')->table('seo_site_foundations')->where('site_id', self::SITE)->first();
        $reset = json_decode((string) $row->apply_report, true)['structure_resets'][0];
        self::assertSame((int) $this->manager->id, $reset['by']);
        self::assertNotNull($reset['previous']['verified_at']);
        self::assertSame('applied_or_evaluated', in_array($this->ledgerRow($run, $kid)->state, ['applied', 'evaluated'], true) ? 'applied_or_evaluated' : 'lost', 'the survey and its decisions stay');

        // The same run is confirmed again without a new survey.
        self::assertTrue(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->verify(self::SITE, $run, (int) $this->manager->id)['ok']);
        self::assertTrue($guard->isConfirmed(self::SITE));
        $this->api($key)->getJson($this->url('plan-v2', 'context', ['site_id' => self::SITE]))->assertOk();
    }
}
