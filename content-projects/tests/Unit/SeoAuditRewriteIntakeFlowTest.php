<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExecutionInput;
use Omnichannel\Addons\ContentProjects\Jobs\GenerateSeoAuditRewriteBriefsJob;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectPlannerRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningDiscoveryPromptExecutor;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningPromptTransport;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Planner\ContentProjectPlannerRunService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefFeature;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefPlanningStage;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefState;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteIntakePersister;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use App\Models\Site;
use Tests\TestCase;

/**
 * SEO Audit Rewrite INTAKE flow (all entry points): selected article ids → canonical input →
 * AI (≤ 5 per batch) → validation → persist Draft. No Draft task exists before a valid AI result,
 * no legacy fallback on AI failure, persistence failures replay without a new AI call.
 */
final class SeoAuditRewriteIntakeFlowTest extends TestCase
{
    private const PROJECT_ID = 8001;

    private const SITE_ID = 8002;

    private const AUDIT_REASON = 'Rewrite: Cần ít nhất 2 thẻ H2, Thiếu liên kết ngoài.';

    protected function setUp(): void
    {
        parent::setUp();
        config([SeoAuditRewriteBriefFeature::CONFIG_KEY => true]);
        Bus::fake();

        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_content_project_planner_runs', 'seo_projects', 'seo_project_tasks', 'seo_content_project_item_origins', 'seo_project_run_items', 'articles', 'article_meta', 'seo_article_profiles'] as $t) {
            $seo->dropIfExists($t);
        }
        $seo->create('seo_content_project_planner_runs', function (Blueprint $t): void {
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
        $seo->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status', 32)->nullable();
            $t->date('month')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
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
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('seo_content_project_item_origins', function (Blueprint $t): void {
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
        $seo->create('seo_project_run_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('task_id');
        });
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->longText('body')->nullable();
            $t->string('language', 16)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $seo->create('seo_article_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->decimal('seo_score', 5, 2)->nullable();
            $t->timestamps();
        });

        $seo->dropIfExists('seo_content_archive_items');
        $seo->create('seo_content_archive_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id')->nullable();
        });

        $core = Schema::connection(config('database.core_connection'));
        $core->dropIfExists('sites');
        $core->create('sites', function (Blueprint $t): void {
            $t->id();
            $t->string('domain')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::connection(config('database.core_connection'))->table('sites')->insert(['id' => self::SITE_ID, 'domain' => 'example.test']);
        DB::connection('omi_seo_ai')->table('seo_projects')->insert([
            'id' => self::PROJECT_ID, 'user_id' => 1, 'site_id' => self::SITE_ID, 'name' => 'Draft', 'status' => 'draft', 'month' => '2026-12-01',
        ]);
    }

    public function test_tasks_are_created_only_from_valid_ai_results_in_batches_of_five(): void
    {
        $rows = [];
        for ($i = 1; $i <= 7; $i++) {
            $rows[] = $this->seedArticle($i);
        }
        $project = SeoProject::query()->findOrFail(self::PROJECT_ID);
        $site = Site::query()->findOrFail(self::SITE_ID);
        $stage = new SeoAuditRewriteBriefPlanningStage(new ContentProjectPlannerRunService);

        $plan = $stage->planIntake($project, $site, $rows, null, 1);
        self::assertSame(7, $plan['queued']);
        self::assertSame(2, $plan['batches']);
        Bus::assertDispatched(GenerateSeoAuditRewriteBriefsJob::class);
        self::assertSame(0, SeoProjectTask::query()->count(), 'No Draft item before a valid AI result.');
        $runId = (int) $plan['planner_run_id'];

        $state = new SeoAuditRewriteBriefState;
        $open = $state->openIntakeArticleIds(self::PROJECT_ID);
        sort($open);
        self::assertSame([101, 102, 103, 104, 105, 106, 107], $open, 'Queued articles are not offered again.');
        self::assertSame(0, $stage->planIntake($project, $site, $rows, $runId, 1)['queued'], 'Idempotent.');

        // rb-0 = 101..105 (105 omitted by AI), rb-1 = 106 (empty brief → invalid) + 107 (persistence fails once).
        $transport = $this->transport(omit: ['article:105'], emptyBrief: ['article:106']);
        $failPersistFor = [107 => 1];
        $service = $this->service($transport, $failPersistFor);

        $result = $service->executeRun($runId, 1);
        self::assertTrue($result['needs_retry']);
        self::assertCount(2, $transport->refsPerCall);
        self::assertCount(5, $transport->refsPerCall[0], 'Max 5 articles per request.');
        self::assertCount(2, $transport->refsPerCall[1]);

        $items = $this->itemsByArticle($runId);
        foreach ([101, 102, 103, 104] as $a) {
            self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $items[$a]['status']);
            self::assertGreaterThan(0, (int) $items[$a]['task_id']);
        }
        self::assertSame(SeoAuditRewriteBriefState::ITEM_FAILED, $items[105]['status']);
        self::assertSame(SeoAuditRewriteBriefState::STAGE_VALIDATION, $items[105]['failure_stage']);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_FAILED, $items[106]['status'], 'Missing Content Brief is never persisted.');
        self::assertSame(SeoAuditRewriteBriefState::ITEM_FAILED, $items[107]['status']);
        self::assertSame(SeoAuditRewriteBriefState::STAGE_PERSISTENCE, $items[107]['failure_stage']);
        self::assertSame(\RuntimeException::class, $items[107]['exception']);
        self::assertIsArray($items[107]['pending_candidate']);
        self::assertSame(4, SeoProjectTask::query()->count(), 'Failed AI items create no Draft (no legacy fallback).');
        self::assertSame(0, SeoProjectTask::query()->whereIn('article_id', [105, 106, 107])->count());

        $t101 = SeoProjectTask::query()->where('article_id', 101)->firstOrFail();
        self::assertSame('Tiêu đề mới 101', $t101->title);
        self::assertSame('keyword moi 101', $t101->keyword);
        self::assertSame('Content Brief mới cho bài 101.', $t101->secondary_description);
        self::assertSame(self::AUDIT_REASON, $t101->description, 'SEO Audit reason stored separately.');
        self::assertNotSame($t101->description, $t101->secondary_description);
        self::assertTrue($state->isApproved($t101), 'Gate resolves intake item through task_items.');
        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $state->statusForTask($t101));

        // Retry: 105 + 106 re-sent to AI; 107 replays stored output WITHOUT a new AI call.
        $transport->omit = [];
        $transport->emptyBrief = [];
        $retry = $service->executeRun($runId, 1);
        self::assertFalse($retry['needs_retry']);
        self::assertSame(SeoAuditRewriteBriefState::RUN_COMPLETED, $retry['status']);
        self::assertSame(['created' => 7, 'failed' => 0, 'skipped' => 0], $retry['notify']);
        self::assertCount(4, $transport->refsPerCall);
        self::assertSame(['article:105'], $transport->refsPerCall[2]);
        self::assertSame(['article:106'], $transport->refsPerCall[3]);
        self::assertSame(7, SeoProjectTask::query()->count());
        $items = $this->itemsByArticle($runId);
        self::assertArrayNotHasKey('pending_candidate', $items[107]);
        self::assertNull($items[107]['failure_stage']);
        self::assertSame([], $state->openIntakeArticleIds(self::PROJECT_ID));
    }

    public function test_provider_failure_creates_nothing_and_exhausts_without_fallback(): void
    {
        $rows = [$this->seedArticle(1), $this->seedArticle(2)];
        $plan = (new SeoAuditRewriteBriefPlanningStage(new ContentProjectPlannerRunService))
            ->planIntake(SeoProject::query()->findOrFail(self::PROJECT_ID), Site::query()->findOrFail(self::SITE_ID), $rows, null, 1);
        $transport = new class implements PlanningPromptTransport
        {
            public int $calls = 0;

            public function run(string $hookKey, string $version, array $legacyVariables, PromptHookExecutionInput $envelope): array
            {
                $this->calls++;
                throw new \RuntimeException('upstream 503');
            }
        };
        $service = $this->service($transport, []);
        $runId = (int) $plan['planner_run_id'];
        for ($i = 0; $i < SeoAuditRewriteBriefState::MAX_ATTEMPTS_PER_ITEM; $i++) {
            $last = $service->executeRun($runId, 1);
        }
        self::assertSame(SeoAuditRewriteBriefState::RUN_FAILED, $last['status']);
        self::assertSame(['created' => 0, 'failed' => 2, 'skipped' => 0], $last['notify']);
        self::assertSame(0, SeoProjectTask::query()->count());
        $items = $this->itemsByArticle($runId);
        self::assertSame(SeoAuditRewriteBriefState::STAGE_PROVIDER, $items[101]['failure_stage']);
        self::assertSame([], (new SeoAuditRewriteBriefState)->openIntakeArticleIds(self::PROJECT_ID), 'Exhausted items become available again.');
    }

    public function test_feature_off_queues_nothing(): void
    {
        config([SeoAuditRewriteBriefFeature::CONFIG_KEY => false]);
        $plan = (new SeoAuditRewriteBriefPlanningStage(new ContentProjectPlannerRunService))
            ->planIntake(SeoProject::query()->findOrFail(self::PROJECT_ID), Site::query()->findOrFail(self::SITE_ID), [$this->seedArticle(1)], null, 1);
        self::assertSame(0, $plan['queued']);
        self::assertSame('disabled', $plan['reason']);
        Bus::assertNotDispatched(GenerateSeoAuditRewriteBriefsJob::class);
    }

    /**
     * @param  array<int, int>  $failPersistFor  article_id => number of persistence failures
     */
    private function service(PlanningPromptTransport $transport, array $failPersistFor): SeoAuditRewriteBriefService
    {
        $assigner = function (SeoArticle $article, int $projectId, ?string $note, string $keyword, string $title) use (&$failPersistFor): array {
            $id = (int) $article->getKey();
            if (($failPersistFor[$id] ?? 0) > 0) {
                $failPersistFor[$id]--;
                throw new \RuntimeException('DB write failed');
            }
            DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
                'project_id' => $projectId,
                'site_id' => self::SITE_ID,
                'article_id' => $id,
                'type' => SeoProjectTask::TYPE_REWRITE,
                'post_type' => 'post',
                'status' => SeoProjectTask::STATUS_PENDING,
                'source_content' => (string) $article->title,
                'keyword' => $keyword,
                'title' => $title,
                'description' => $note,
                'rewrite_mode' => 'content',
                'rewrite_notes' => $note,
            ]);

            return ['added' => 1];
        };
        $originWriter = static function (SeoProject $project, int $siteId, SeoProjectTask $task, int $articleId, array $codes, ?int $actorId, int $runId): void {
            DB::connection('omi_seo_ai')->table('seo_content_project_item_origins')->insert([
                'project_id' => (int) $project->getKey(),
                'planner_run_id' => $runId,
                'project_task_id' => (int) $task->getKey(),
                'source_type' => 'seo_audit',
                'source_article_id' => $articleId,
                'reason_codes' => json_encode($codes),
                'created_at' => now(),
            ]);
        };

        return new SeoAuditRewriteBriefService(
            new PlanningDiscoveryPromptExecutor($transport),
            languageResolver: static fn (): string => 'vi',
            focusKeywordResolver: static fn (): ?string => null,
            intakePersister: new SeoAuditRewriteIntakePersister(assigner: $assigner, originWriter: $originWriter),
        );
    }

    /**
     * @param  list<string>  $omit
     * @param  list<string>  $emptyBrief
     */
    private function transport(array $omit, array $emptyBrief): PlanningPromptTransport
    {
        return new class($omit, $emptyBrief) implements PlanningPromptTransport
        {
            /** @var list<list<string>> */
            public array $refsPerCall = [];

            private int $id = 300;

            /**
             * @param  list<string>  $omit
             * @param  list<string>  $emptyBrief
             */
            public function __construct(public array $omit, public array $emptyBrief) {}

            public function run(string $hookKey, string $version, array $legacyVariables, PromptHookExecutionInput $envelope): array
            {
                preg_match_all('/article_ref=(article:\d+)/', (string) $legacyVariables['brief'], $m);
                $refs = array_values(array_unique($m[1]));
                $this->refsPerCall[] = $refs;
                $rows = [];
                foreach ($refs as $ref) {
                    if (in_array($ref, $this->omit, true)) {
                        continue;
                    }
                    $n = substr($ref, 8);
                    $rows[] = [
                        'keyword' => 'keyword moi '.$n,
                        'suggested_title' => 'Tiêu đề mới '.$n,
                        'description' => in_array($ref, $this->emptyBrief, true) ? '' : 'Content Brief mới cho bài '.$n.'.',
                        'suggestion_reason' => 'intent rõ hơn',
                        'source_signal' => 'keyword_gap',
                        'cluster_ref' => $ref,
                    ];
                }

                return ['value' => json_encode($rows, JSON_UNESCAPED_UNICODE), 'prompt_result_id' => ++$this->id];
            }
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function itemsByArticle(int $runId): array
    {
        $out = [];
        foreach ((new SeoAuditRewriteBriefState)->forRun($runId, true)['items'] as $item) {
            $out[(int) $item['article_id']] = $item;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function seedArticle(int $n): array
    {
        $articleId = 100 + $n;
        DB::connection('omi_seo_ai')->table('articles')->insert([
            'id' => $articleId,
            'site_id' => self::SITE_ID,
            'title' => 'Bài cũ '.$articleId,
            'slug' => 'bai-cu-'.$articleId,
            'body' => '<h2>Mục A</h2><p>một hai ba</p>',
        ]);

        return [
            'article_id' => $articleId,
            'site_id' => self::SITE_ID,
            'post_type' => 'post',
            'note' => self::AUDIT_REASON,
            'audit' => ['codes' => ['h2_low'], 'labels' => ['Cần ít nhất 2 thẻ H2'], 'summary' => self::AUDIT_REASON],
        ];
    }
}
