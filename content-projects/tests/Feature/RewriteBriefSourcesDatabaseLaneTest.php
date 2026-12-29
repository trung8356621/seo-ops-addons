<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\AiPrompt\Services\TaskTestInputResolver;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanPublisher;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectRewriteKeywordCanonicalizer;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefState;
use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder as Builder;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * An approved rewrite brief reaches the writing input whichever way the task was prepared (SEO Audit, Agent Plan,
 * Planning V2), the same on the Web and for the Native Agent; a brief nobody approved never does.
 * Lane databases are *_test (TestDatabaseGuard); every row is rolled back. No AI is called.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class RewriteBriefSourcesDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const OLD = 'Túi canvas giá rẻ';

    private const NEW = 'Túi canvas in logo cho sự kiện';

    private const KEYWORD = 'túi canvas in logo';

    /** What Planning V2 writes for the proposal of proposal(). */
    private const BRIEF = "Viết lại toàn bộ theo hướng mới (giữ nguyên bài và URL).\nCách chọn túi canvas cho sự kiện\nHướng viết: So sánh theo số lượng đặt\nYêu cầu thêm: Nêu thời gian giao hàng";

    private int $site;

    private int $user;

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();

        $core = DB::connection('mysql');
        $this->user = (int) $core->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $this->site = (int) $core->table('sites')->insertGetId(['user_id' => $this->user, 'domain' => uniqid('lane').'.test', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        if ($this->app !== null) {
            foreach ([self::SEO, 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    public function test_planning_v2_rewrite_carries_the_whole_approved_brief(): void
    {
        $task = $this->handedOver(approved: true);

        self::assertSame(self::BRIEF, $task->secondary_description);
        self::assertSame($this->approvedInput(self::BRIEF), $this->sameInput($task));
        self::assertSame(self::NEW, $this->titleWrittenOnWeb($task));
    }

    public function test_agent_plan_rewrite_is_unchanged(): void
    {
        $task = $this->rewrite(SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN, 'Brief của Agent Plan');

        self::assertSame($this->approvedInput('Brief của Agent Plan'), $this->sameInput($task));
        self::assertSame(self::NEW, $this->titleWrittenOnWeb($task));
    }

    public function test_seo_audit_rewrite_is_unchanged_and_never_carries_the_audit_reason(): void
    {
        $task = $this->rewrite(SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT, 'Brief của SEO Audit', SeoAuditRewriteBriefState::ITEM_READY);

        self::assertSame($this->approvedInput('Brief của SEO Audit'), $this->sameInput($task));
        self::assertStringNotContainsString('Lý do audit', $this->sameInput($task));
    }

    public function test_seo_audit_brief_without_approval_still_stops_the_item(): void
    {
        $task = $this->rewrite(SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT, 'Brief chưa duyệt', SeoAuditRewriteBriefState::ITEM_PENDING);

        $native = $this->native($task);
        self::assertStringContainsString('chưa sẵn sàng', (string) $native['error']);
        self::assertSame([], $native['variables']);
        $this->expectException(\InvalidArgumentException::class);
        $this->web($task);
    }

    public function test_planning_v2_brief_without_approval_is_not_used(): void
    {
        $task = $this->handedOver(approved: false);
        self::assertNotNull($task->planning_reviewed_at, 'The hand-over marks every task: it proves nothing.');

        self::assertSame('Tiêu đề bài hiện có: '.self::OLD."\nTừ khóa chính: ".self::KEYWORD, $this->sameInput($task));
        foreach ([$this->web($task)->variables, $this->native($task)['variables']] as $variables) {
            self::assertArrayNotHasKey(Builder::VAR_REWRITE_BRIEF_APPROVED, $variables);
            self::assertArrayNotHasKey('secondary_description', $variables);
            self::assertStringNotContainsString(self::NEW, json_encode($variables, JSON_UNESCAPED_UNICODE));
        }
        self::assertSame(self::OLD, $this->titleWrittenOnWeb($task));
    }

    public function test_the_approval_of_another_item_does_not_count(): void
    {
        $task = $this->handedOver(approved: true);
        SeoContentPlanItem::query()->where('task_id', $task->id)->update(['object_id' => $this->article('Trang khác')]);

        self::assertStringNotContainsString('Mô tả:', $this->sameInput($task));
    }

    public function test_a_manual_rewrite_and_new_articles_are_unchanged(): void
    {
        $manual = $this->rewrite(SeoContentProjectItemOrigin::SOURCE_MANUAL, 'Ghi chú tay');
        $manual->update(['title' => self::OLD]);
        self::assertSame('Tiêu đề bài hiện có: '.self::OLD."\nTừ khóa chính: ".self::KEYWORD, $this->sameInput($manual));

        foreach ([SeoContentProjectItemOrigin::SOURCE_AI_NEW_CONTENT, SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN, 'planning_v2'] as $i => $source) {
            $new = $this->task($source, [
                'type' => SeoProjectTask::TYPE_CREATE, 'post_type' => SeoProjectTask::POST_TYPE_PRODUCT, 'title' => 'Túi mới '.$i, 'keyword' => 'túi mới '.$i,
                'source_content' => 'Túi mới '.$i, 'secondary_description' => 'Brief mới', 'description' => 'Vải canvas 12oz', 'loai_san_pham' => 'Túi tote',
            ]);
            self::assertSame("Ý tưởng: Túi mới $i\nTừ khóa chính: túi mới $i\nMô tả: Brief mới\nMô tả sản phẩm: Vải canvas 12oz\nLoại sản phẩm: Túi tote", $this->sameInput($new), $source);
        }
    }

    private function approvedInput(string $brief): string
    {
        return 'Ý tưởng: '.self::NEW."\nTiêu đề bài hiện có: ".self::OLD."\nTừ khóa chính: ".self::KEYWORD."\nMô tả: ".$brief;
    }

    /** The writing input, after checking that the Web and the Native Agent get the same one. */
    private function sameInput(SeoProjectTask $task): string
    {
        $native = $this->native($task);
        self::assertNull($native['error']);
        $web = $this->web($task)->variables;
        foreach (['input', 'post_title', 'title', 'focus_keyword', 'secondary_description', 'loai_san_pham'] as $key) {
            self::assertSame($web[$key] ?? null, $native['variables'][$key] ?? null, 'Web and Native differ: '.$key);
        }

        return (string) $web['input'];
    }

    /** @return array<string, mixed> */
    private function native(SeoProjectTask $task): array
    {
        return app(ExternalAgentGenerationInputService::class)->forTask($task->fresh(), [$this->site]);
    }

    /** The same calls as SeoProjectWorkflowRunService for a full run. */
    private function web(SeoProjectTask $task): TaskTestContext
    {
        $task = $task->fresh();
        $context = app(TaskTestInputResolver::class)->resolveForProjectTask($task, null, cleanRestart: true);
        $context = app(ContentProjectRewriteKeywordCanonicalizer::class)->canonicalize($task, $context);

        return $context->withVariables(Builder::stamp($context->variables, SeoProjectTask::normalizeType($task->type), $task));
    }

    private function titleWrittenOnWeb(SeoProjectTask $task): string
    {
        $protect = new \ReflectionMethod(CreateArticlesFromTaskService::class, 'protectExistingArticleMetadata');

        return (string) $protect->invoke((new \ReflectionClass(CreateArticlesFromTaskService::class))->newInstanceWithoutConstructor(), $this->web($task))->variables['post_title'];
    }

    private function article(string $title): int
    {
        $db = DB::connection(self::SEO);
        $id = (int) $db->table('articles')->insertGetId(['site_id' => $this->site, 'user_id' => $this->user, 'title' => $title, 'slug' => uniqid('p'), 'status' => 'publish', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['content_type' => 'article', 'seo_focus_keyword' => 'từ khóa cũ'] as $key => $value) {
            $db->table('article_meta')->insert(['article_id' => $id, 'meta_key' => $key, 'meta_value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function project(): SeoProject
    {
        return SeoProject::query()->create(['name' => 'Lane', 'month' => '2026-12-01', 'status' => SeoProject::STATUS_PENDING, 'user_id' => $this->user, 'total_tasks' => 0]);
    }

    /** @param array<string, mixed> $attributes */
    private function task(string $source, array $attributes, ?int $runId = null): SeoProjectTask
    {
        $project = $this->project();
        $task = SeoProjectTask::query()->create($attributes + ['project_id' => $project->id, 'site_id' => $this->site, 'status' => SeoProjectTask::STATUS_PENDING, 'target_date' => '2026-12-01']);
        SeoContentProjectItemOrigin::query()->create(['project_id' => $project->id, 'project_task_id' => $task->id, 'planner_run_id' => $runId, 'source_type' => $source, 'created_at' => now()]);

        return $task;
    }

    private function rewrite(string $source, string $brief, ?string $briefStatus = null): SeoProjectTask
    {
        $article = $this->article(self::OLD);
        $runId = null;
        if ($briefStatus !== null) {
            $runId = (int) DB::connection(self::SEO)->table('seo_content_project_planner_runs')->insertGetId([
                'project_id' => $this->project()->id, 'site_id' => $this->site, 'source_type' => $source, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $task = $this->task($source, [
            'type' => SeoProjectTask::TYPE_REWRITE, 'article_id' => $article, 'title' => self::NEW, 'keyword' => self::KEYWORD, 'source_content' => self::OLD,
            'secondary_description' => $brief, 'description' => 'Lý do audit: thiếu H2', 'rewrite_notes' => 'Lý do audit: thiếu H2',
        ], $runId);
        if ($runId !== null) {
            app(SeoAuditRewriteBriefState::class)->mutate($runId, static fn (): array => ['items' => [(string) $task->id => ['task_id' => (int) $task->id, 'status' => $briefStatus]]]);
        }

        return $task;
    }

    /** A rewrite handed over by the real Planning V2 step that creates the task. */
    private function handedOver(bool $approved): SeoProjectTask
    {
        $plan = SeoContentPlan::query()->create(['plan_ref' => uniqid('cp_'), 'site_id' => $this->site, 'owner_user_id' => $this->user, 'source' => 'planning_v2', 'status' => SeoContentPlan::STATUS_IDEAS]);
        $item = SeoContentPlanItem::query()->create([
            'plan_id' => $plan->id, 'site_id' => $this->site, 'kind' => SeoContentPlanItem::KIND_REWRITE, 'object_type' => 'article', 'object_id' => $this->article(self::OLD),
            'state' => SeoContentPlanItem::STATE_IDEA, 'approved_at' => $approved ? now() : null, 'instruction' => 'Nêu thời gian giao hàng',
            'proposal' => [
                'title' => self::NEW, 'primary_keyword' => self::KEYWORD, 'description' => 'Cách chọn túi canvas cho sự kiện',
                'writing_direction' => 'So sánh theo số lượng đặt', 'treatment' => 'full_rewrite', 'reason' => 'Trang mất thứ hạng',
            ],
        ]);
        self::assertSame(self::BRIEF, ContentPlanPublisher::rewrite($item, ContentPlanPublisher::brief($item))['secondary_description']);
        $assign = new \ReflectionMethod(PlanningExecutionService::class, 'assignItem');
        $out = $assign->invoke(app(PlanningExecutionService::class), $plan, $this->project(), ['item_id' => $item->id, 'title' => self::NEW], '2026-12', $this->user, hash('sha256', uniqid()));

        return SeoProjectTask::query()->findOrFail($out['task_id']);
    }
}
