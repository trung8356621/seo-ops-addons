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
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use App\Models\Site;
use Tests\TestCase;

/**
 * SEO Audit Rewrite brief flow with mock AI responses (no real AI, no queue worker).
 */
final class SeoAuditRewriteBriefFlowTest extends TestCase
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

    public function test_seven_rewrites_run_in_two_batches_map_by_article_ref_and_retry_only_failed_item(): void
    {
        $taskIds = [];
        for ($i = 1; $i <= 7; $i++) {
            $taskIds[] = $this->seedRewrite($i);
        }

        $project = SeoProject::query()->findOrFail(self::PROJECT_ID);
        $site = Site::query()->findOrFail(self::SITE_ID);
        $stage = new SeoAuditRewriteBriefPlanningStage(new ContentProjectPlannerRunService);
        $plan = $stage->plan($project, $site, $taskIds, null, 1, [
            101 => ['codes' => ['h2_low'], 'labels' => ['Cần ít nhất 2 thẻ H2'], 'summary' => self::AUDIT_REASON],
        ]);

        self::assertSame(7, $plan['planned']);
        self::assertSame(2, $plan['batches']);
        Bus::assertDispatched(GenerateSeoAuditRewriteBriefsJob::class);
        $runId = (int) $plan['planner_run_id'];

        // Idempotent: registering the same tasks again creates nothing.
        $again = $stage->plan($project, $site, $taskIds, $runId, 1);
        self::assertSame(0, $again['planned']);

        $state = new SeoAuditRewriteBriefState;
        $first = SeoProjectTask::query()->findOrFail($taskIds[0]);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_PENDING, $state->statusForTask($first));
        self::assertNotNull($state->blockingReason($first), 'Execution blocked until brief is approved.');

        // Batch rb-0 (articles 101..105): AI omits article 105. Batch rb-1 (106,107): complete.
        $transport = new class implements PlanningPromptTransport
        {
            /** @var list<list<string>> */
            public array $refsPerCall = [];

            /** @var list<string> */
            public array $omit = ['article:105'];

            private int $id = 200;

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
                        'description' => 'Content Brief mới cho bài '.$n.'.',
                        'suggestion_reason' => 'intent rõ hơn',
                        'source_signal' => 'keyword_gap',
                        'cluster_ref' => $ref,
                        'dna_phrases' => ['góc mới'],
                    ];
                }

                return ['value' => json_encode($rows, JSON_UNESCAPED_UNICODE), 'prompt_result_id' => ++$this->id];
            }
        };

        $service = new SeoAuditRewriteBriefService(
            new PlanningDiscoveryPromptExecutor($transport),
            languageResolver: static fn (): string => 'vi',
            focusKeywordResolver: static fn (): ?string => null,
        );

        $result = $service->executeRun($runId, 1);
        self::assertCount(2, $transport->refsPerCall);
        self::assertCount(5, $transport->refsPerCall[0], 'Max 5 articles per request.');
        self::assertCount(2, $transport->refsPerCall[1]);
        self::assertTrue($result['needs_retry']);

        $s = (new SeoAuditRewriteBriefState)->forRun($runId, true);
        $byArticle = [];
        foreach ($s['items'] as $item) {
            $byArticle[(int) $item['article_id']] = $item;
        }
        self::assertSame(SeoAuditRewriteBriefState::ITEM_FAILED, $byArticle[105]['status']);
        self::assertSame(1, $byArticle[105]['attempts']);
        self::assertSame(SeoAuditRewriteBriefState::ITEM_READY, $byArticle[101]['status']);
        self::assertSame('failed', $s['chunk_ledger']['chunks']['rb-0']['status']);
        self::assertSame('completed', $s['chunk_ledger']['chunks']['rb-1']['status']);
        self::assertSame([201], $s['chunk_ledger']['chunks']['rb-0']['meta']['prompt_result_ids']);
        self::assertSame([202], $s['chunk_ledger']['chunks']['rb-1']['meta']['prompt_result_ids']);

        $t101 = SeoProjectTask::query()->where('article_id', 101)->firstOrFail();
        self::assertSame('Tiêu đề mới 101', $t101->title);
        self::assertSame('keyword moi 101', $t101->keyword);
        self::assertSame('Content Brief mới cho bài 101.', $t101->secondary_description);
        self::assertSame(self::AUDIT_REASON, $t101->description, 'SEO Audit reason stays separate.');
        self::assertSame(self::AUDIT_REASON, $t101->rewrite_notes);
        self::assertSame('Bài cũ 101', $t101->source_content, 'Dedup identity untouched.');

        // Retry: only article 105 is sent again; successful items/batches are not re-run.
        $transport->omit = [];
        $retry = $service->executeRun($runId, 1);
        self::assertFalse($retry['needs_retry']);
        self::assertSame(SeoAuditRewriteBriefState::RUN_COMPLETED, $retry['status']);
        self::assertCount(3, $transport->refsPerCall);
        self::assertSame(['article:105'], $transport->refsPerCall[2]);
        $s = (new SeoAuditRewriteBriefState)->forRun($runId, true);
        self::assertSame('completed', $s['chunk_ledger']['chunks']['rb-0']['status']);
        self::assertSame([201, 203], $s['chunk_ledger']['chunks']['rb-0']['meta']['prompt_result_ids']);
        self::assertSame(7, SeoProjectTask::query()->count(), 'No task is ever created by the brief flow.');

        // Approved → canonical input equivalent to Create (+ existing title reference); no audit reason.
        $task = SeoProjectTask::query()->where('article_id', 105)->firstOrFail();
        self::assertTrue((new SeoAuditRewriteBriefState)->isApproved($task));
        $vars = ContentProjectTaskCanonicalInputBuilder::stamp([
            'post_title' => (string) $task->title,
            'focus_keyword' => (string) $task->keyword,
            'secondary_description' => (string) $task->secondary_description,
        ], SeoProjectTask::TYPE_REWRITE, $task);
        self::assertSame(
            "Ý tưởng: Tiêu đề mới 105\nTiêu đề bài hiện có: Bài cũ 105\nTừ khóa chính: keyword moi 105\nMô tả: Content Brief mới cho bài 105.",
            $vars['input'],
        );
        self::assertSame('1', $vars[ContentProjectTaskCanonicalInputBuilder::VAR_REWRITE_BRIEF_APPROVED]);
        self::assertStringNotContainsString('Cần ít nhất', $vars['input']);
    }

    public function test_user_edit_during_generation_wins_and_unapproved_flow_task_fails_closed(): void
    {
        $taskId = $this->seedRewrite(1);
        $project = SeoProject::query()->findOrFail(self::PROJECT_ID);
        $site = Site::query()->findOrFail(self::SITE_ID);
        $plan = (new SeoAuditRewriteBriefPlanningStage(new ContentProjectPlannerRunService))->plan($project, $site, [$taskId], null, 1);
        $task = SeoProjectTask::query()->findOrFail($taskId);

        try {
            ContentProjectTaskCanonicalInputBuilder::stamp(['post_title' => 'x', 'focus_keyword' => 'y'], SeoProjectTask::TYPE_REWRITE, $task);
            self::fail('Pending AI Rewrite must not execute.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('chưa sẵn sàng', $e->getMessage());
        }

        // User writes own brief before AI applies.
        $task->secondary_description = 'Brief do người dùng viết.';
        $task->save();

        $transport = new class implements PlanningPromptTransport
        {
            public function run(string $hookKey, string $version, array $legacyVariables, PromptHookExecutionInput $envelope): array
            {
                return ['value' => '[{"keyword":"ai kw","suggested_title":"AI title","description":"AI brief","cluster_ref":"article:101"}]', 'prompt_result_id' => 9];
            }
        };
        (new SeoAuditRewriteBriefService(new PlanningDiscoveryPromptExecutor($transport), languageResolver: static fn (): string => 'vi', focusKeywordResolver: static fn (): ?string => null))
            ->executeRun((int) $plan['planner_run_id'], 1);

        $task->refresh();
        self::assertSame('Brief do người dùng viết.', $task->secondary_description);
        self::assertSame('Bài cũ 101', $task->title);
        $state = new SeoAuditRewriteBriefState;
        self::assertSame(SeoAuditRewriteBriefState::ITEM_USER_OVERRIDE, $state->statusForTask($task));
        self::assertNull($state->blockingReason($task));
    }

    public function test_feature_off_keeps_legacy_behaviour(): void
    {
        config([SeoAuditRewriteBriefFeature::CONFIG_KEY => false]);
        $taskId = $this->seedRewrite(1);
        $plan = (new SeoAuditRewriteBriefPlanningStage(new ContentProjectPlannerRunService))
            ->plan(SeoProject::query()->findOrFail(self::PROJECT_ID), Site::query()->findOrFail(self::SITE_ID), [$taskId], null, 1);

        self::assertSame(0, $plan['planned']);
        self::assertSame('disabled', $plan['reason']);
        Bus::assertNotDispatched(GenerateSeoAuditRewriteBriefsJob::class);
        self::assertSame(0, SeoContentProjectPlannerRun::query()->count());
        self::assertNull((new SeoAuditRewriteBriefState)->blockingReason(SeoProjectTask::query()->findOrFail($taskId)));
    }

    private function seedRewrite(int $n): int
    {
        $articleId = 100 + $n;
        DB::connection('omi_seo_ai')->table('articles')->insert([
            'id' => $articleId,
            'site_id' => self::SITE_ID,
            'title' => 'Bài cũ '.$articleId,
            'slug' => 'bai-cu-'.$articleId,
            'body' => '<h2>Mục A</h2><p>một hai ba</p><h3>Mục B</h3>',
        ]);
        $taskId = (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId([
            'project_id' => self::PROJECT_ID,
            'site_id' => self::SITE_ID,
            'article_id' => $articleId,
            'type' => SeoProjectTask::TYPE_REWRITE,
            'post_type' => 'post',
            'status' => SeoProjectTask::STATUS_PENDING,
            'source_content' => 'Bài cũ '.$articleId,
            'keyword' => 'keyword cu '.$articleId,
            'title' => 'Bài cũ '.$articleId,
            'description' => self::AUDIT_REASON,
            'rewrite_mode' => 'content',
            'rewrite_notes' => self::AUDIT_REASON,
        ]);
        DB::connection('omi_seo_ai')->table('seo_content_project_item_origins')->insert([
            'project_id' => self::PROJECT_ID,
            'project_task_id' => $taskId,
            'source_type' => 'seo_audit',
            'source_article_id' => $articleId,
            'reason_codes' => '[]',
            'created_at' => now(),
        ]);

        return $taskId;
    }
}
