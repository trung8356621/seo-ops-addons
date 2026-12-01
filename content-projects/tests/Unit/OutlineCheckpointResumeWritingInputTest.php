<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\WpOption;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Enums\ArticleWritingPromptOwnerType;
use Omnichannel\Addons\AiPrompt\Models\SeoTask;
use Omnichannel\Addons\Content\Enums\ArticleWritingSourceType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleWriting\OutlineArticleWritingSourceProvider;
use Omnichannel\Addons\Content\Services\ArticleWritingExecutionService;
use Omnichannel\Addons\Content\Support\ArticleWritingExecutionContext;
use Omnichannel\Addons\Content\Support\ArticleWritingExecutionResult;
use Omnichannel\Addons\Content\Support\ArticleWritingInput;
use Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep;
use Omnichannel\Addons\ContentProjects\Enums\WorkflowExecutionRole;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRunItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ArticleGenerationInputResolver;
use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectRunItemService;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionRoleResolver;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionSnapshotBuilder;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use ReflectionClass;
use Tests\TestCase;

/**
 * E2E Run #58, #3196 / task #110500: «Tiếp tục sau review» → run #1006 failed with
 * "Không tìm thấy đầy đủ dàn ý và hướng dẫn viết để tạo lại bài." although run #1003 had a complete
 * Outline + Vocabulary. The checkpoint marks the outline-producer run item `paused`; the canonical
 * resolver only read success/failed items, and seo_article_outline holds the outline without markers.
 */
final class OutlineCheckpointResumeWritingInputTest extends TestCase
{
    private const OUTLINE = "# TOP 15 địa chỉ cửa hàng balo chính hãng\n\n## 1. Sportee\n\n- Gợi ý: dòng sản phẩm, giá, vị trí\n\n## 2. Vascara\n\n- Gợi ý: ưu nhược điểm";

    private const VOCABULARY = "### Synonyms\n- shop bán balo auth TP.HCM\n- địa chỉ bán balo chuẩn hãng Sài Gòn\n\n### Long-tail Keywords\n- mua balo chính hãng ở đâu tphcm";

    protected function setUp(): void
    {
        parent::setUp();
        $seo = Schema::connection('omi_seo_ai');
        foreach (['articles', 'article_meta', 'seo_project_run_items', 'seo_project_tasks'] as $t) {
            $seo->dropIfExists($t);
        }
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->longText('body')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
        });
        $seo->create('seo_project_run_items', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('task_id');
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('action', 64)->nullable();
            $t->string('status', 32);
            $t->unsignedInteger('attempt')->default(1);
            $t->string('message')->nullable();
            $t->string('error_code')->nullable();
            $t->text('error_message')->nullable();
            $t->longText('input_snapshot')->nullable();
            $t->longText('output_snapshot')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });
        $seo->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->boolean('review_checkpoint_enabled')->default(false);
            $t->timestamp('generation_paused_at')->nullable();
            $t->string('generation_pause_reason', 64)->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        $core = Schema::connection((new SeoTask)->getConnectionName());
        $core->dropIfExists('seo_tasks');
        $core->create('seo_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('name')->nullable();
            $t->boolean('is_active')->default(true);
            $t->longText('flow_data')->nullable();
            $t->timestamps();
        });
        Schema::dropIfExists('wp_options');
        Schema::create('wp_options', function (Blueprint $t): void {
            $t->id();
            $t->string('option_name')->nullable();
            $t->longText('option_value')->nullable();
            $t->string('autoload')->nullable();
            $t->timestamps();
        });

        // Production shape of #3196 after run #1003 (Outline-only rerun) + checkpoint.
        DB::connection('omi_seo_ai')->table('articles')->insert(['id' => 3196, 'site_id' => 3, 'title' => 'Bài gốc', 'body' => '<p>original body</p>', 'status' => 'publish']);
        // Split persist: outline meta WITHOUT [START_TASK_1_OUTLINE] markers.
        DB::connection('omi_seo_ai')->table('article_meta')->insert(['article_id' => 3196, 'meta_key' => 'seo_article_outline', 'meta_value' => self::OUTLINE]);
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert(['id' => 110500, 'project_id' => 2523, 'article_id' => 3196, 'type' => 'rewrite', 'status' => 'completed']);
        DB::connection('omi_seo_ai')->table('seo_project_run_items')->insert([
            ['id' => 2061, 'run_id' => 1002, 'task_id' => 110500, 'article_id' => 3196, 'action' => 'article.rewrite', 'status' => 'skipped', 'output_snapshot' => null],
            ['id' => 2062, 'run_id' => 1003, 'task_id' => 110500, 'article_id' => 3196, 'action' => 'article.rewrite', 'status' => 'success', 'output_snapshot' => json_encode(['steps' => [$this->outlineProducerStep()]], JSON_UNESCAPED_UNICODE)],
        ]);
        DB::connection((new SeoTask)->getConnectionName())->table('seo_tasks')->insert(['id' => 1, 'name' => 'Quy trình đăng bài viết', 'is_active' => true, 'flow_data' => json_encode(['nodes' => [], 'edges' => []])]);
        WpOption::set(SeoCreateArticleSettingsService::OPTION_KEY, [SeoCreateArticleSettingsService::KEY_PUBLISH_ARTICLE => 1]);
        WpOption::clearRequestCache();

        // Real checkpoint transition (what the outline-only pause / review checkpoint persists).
        app(SeoProjectRunItemService::class)->markPaused(SeoProjectRunItem::query()->findOrFail(2062), 'Waiting for review — outline ready.', 3196, ['steps' => [$this->outlineProducerStep()]]);
        ContentProjectOutlineReviewCheckpoint::markWaitingReview(SeoProjectTask::query()->findOrFail(110500));
    }

    public function test_checkpoint_paused_outline_run_resolves_canonical_writing_input(): void
    {
        self::assertSame('paused', (string) DB::connection('omi_seo_ai')->table('seo_project_run_items')->where('id', 2062)->value('status'));

        $result = app(ArticleGenerationInputResolver::class)->resolveForArticle(SeoArticle::query()->findOrFail(3196));

        self::assertSame(1003, $result->sourceRunId);
        self::assertSame(2062, $result->sourceRunItemId);
        self::assertSame(5607, $result->sourcePromptResultId);
        self::assertStringContainsString(self::OUTLINE, $result->rawArtifact);
        self::assertStringContainsString(self::VOCABULARY, $result->rawArtifact);
    }

    /**
     * «Tiếp tục sau review» plans rerun_from_step=article (no downstream); the worker runs
     * runRerunFromStepForContext(Article) → Writing → OutlineArticleWritingSourceProvider.
     */
    public function test_resume_after_review_worker_reaches_writing_with_run_1003_outline_and_vocabulary(): void
    {
        self::assertTrue(ContentProjectOutlineReviewCheckpoint::isWaitingReview(SeoProjectTask::query()->findOrFail(110500)));
        $captured = null;
        $service = $this->workerService($captured);

        $context = new TaskTestContext(
            article: SeoArticle::query()->findOrFail(3196),
            isNewArticle: false,
            matchedBy: 'project_task',
            variables: [
                'focus_keyword' => 'mua balo chính hãng TP.HCM',
                'post_title' => 'Top 15 cửa hàng balo chính hãng uy tín tại TP.HCM 2024',
                'project_task_id' => '110500',
                // Stale seeds that the Article branch must drop.
                'article_writing_raw_input' => 'stale',
                'input' => 'stale',
            ],
            summary: 'resume',
            siteId: 3,
            projectTaskType: SeoProjectTask::TYPE_REWRITE,
        );

        $result = $service->runRerunFromStepForContext($context, 3, ContentProjectRerunFromStep::Article, false);

        self::assertTrue($result['success'], (string) ($result['message'] ?? ''));
        self::assertNotNull($captured, 'Writing A2 was dispatched.');
        self::assertSame(1003, $captured->runId);
        self::assertSame(2062, $captured->runItemId);
        self::assertSame(5607, $captured->sourcePromptResultId);
        self::assertStringContainsString(self::OUTLINE, $captured->input);
        self::assertStringContainsString(self::VOCABULARY, $captured->input);
        self::assertFalse(
            ContentProjectOutlineReviewCheckpoint::isWaitingReview(SeoProjectTask::query()->findOrFail(110500)),
            'Resume clears the checkpoint pause.',
        );
    }

    public function test_resume_handler_plans_article_step_without_downstream_for_waiting_review(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/ContentProject/Application/Handlers/ResumeProjectItemFromFailedStepHandler.php');
        $branch = substr($src, (int) strpos($src, 'ContentProjectOutlineReviewCheckpoint::isWaitingReview($task)'), 900);

        self::assertStringContainsString('ContentProjectRerunFromStep::Article', $branch);
        self::assertStringContainsString("'include_downstream' => false", $branch);
        self::assertStringContainsString("'reused_steps' => ['outline']", $branch);
    }

    /**
     * @return array<string, mixed>
     */
    private function outlineProducerStep(): array
    {
        return [
            'node_id' => 'node_1779076194905',
            'type' => 'prompt',
            'status' => 'completed',
            'hook_key' => 'article.outline.structure.generate',
            'execution_role' => WorkflowExecutionRole::ArticleOutlineGenerate->value,
            'execution_source' => 'split_outline_vocabulary',
            'outputs' => [
                'task_1_outline' => self::OUTLINE,
                'task_2_vocabulary' => self::VOCABULARY,
                'out_outline' => self::OUTLINE,
            ],
            'sections' => ['outline' => self::OUTLINE, 'vocabulary' => self::VOCABULARY],
            'outline_markdown' => self::OUTLINE,
            'vocabulary_markdown' => self::VOCABULARY,
            'persists_as_outline' => true,
            'artifact_type' => 'article_outline',
            'result_id' => 5607,
            'outline_result_id' => 5606,
            'vocabulary_result_id' => 5607,
        ];
    }

    private function workerService(?ArticleWritingInput &$captured): CreateArticlesFromTaskService
    {
        $roleResolver = $this->createMock(WorkflowExecutionRoleResolver::class);
        $roleResolver->method('requireNodeId')->willReturn('node_1780563019334');
        $roleResolver->method('findNode')->willReturn(['node_id' => 'node_1780563019334', 'prompt_id' => 5]);

        // AI boundary only: resolve the Writing source exactly as ArticleWritingExecutionService::resolveSource
        // does for an empty seed, then stop before any provider call.
        $writing = $this->createMock(ArticleWritingExecutionService::class);
        $writing->expects(self::once())->method('execute')->willReturnCallback(
            function (ArticleWritingInput $input, ArticleWritingExecutionContext $ctx) use (&$captured): ArticleWritingExecutionResult {
                self::assertSame('', trim($input->input), 'Article branch drops stale seeds.');
                $captured = app(OutlineArticleWritingSourceProvider::class)->resolve($ctx->baseVariables, $ctx->taskContext?->article);

                return new ArticleWritingExecutionResult(
                    success: true,
                    message: 'stopped before AI',
                    sourceType: ArticleWritingSourceType::Outline,
                    promptOwnerType: ArticleWritingPromptOwnerType::WorkflowNode,
                    hookKey: ArticleWritingExecutionService::HOOK_KEY,
                    articleId: 3196,
                    persistStatus: ArticleWritingExecutionResult::PERSIST_IGNORED_STALE,
                );
            },
        );

        $snapshotBuilder = (new ReflectionClass(WorkflowExecutionSnapshotBuilder::class))->newInstanceWithoutConstructor();
        $prop = (new ReflectionClass(WorkflowExecutionSnapshotBuilder::class))->getProperty('roleResolver');
        $prop->setAccessible(true);
        $prop->setValue($snapshotBuilder, $roleResolver);

        $service = new class extends CreateArticlesFromTaskService {
            public function __construct() {}

            protected function assertSiteAccessible(int $siteId): void {}
        };
        $ref = new ReflectionClass(CreateArticlesFromTaskService::class);
        foreach ([
            'settings' => app(SeoCreateArticleSettingsService::class),
            'roleResolver' => $roleResolver,
            'articleWriting' => $writing,
            'workflowSnapshotBuilder' => $snapshotBuilder,
        ] as $name => $value) {
            $p = $ref->getProperty($name);
            $p->setAccessible(true);
            $p->setValue($service, $value);
        }

        return $service;
    }
}
