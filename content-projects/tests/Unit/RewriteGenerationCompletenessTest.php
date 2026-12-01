<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectWorkflowRunService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint;
use ReflectionClass;
use Tests\TestCase;

/**
 * E2E Run #58, article #3196 / task #110500: Generate on a Rewrite task skipped Outline/Vocabulary,
 * and an Outline-only rerun (run #1003) reported the task Generated while the article kept its old
 * body (Writing A2 never ran).
 */
final class RewriteGenerationCompletenessTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $seo = Schema::connection('omi_seo_ai');
        $seo->dropIfExists('articles');
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->longText('body')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::connection('omi_seo_ai')->table('articles')->insert([
            ['id' => 3196, 'body' => '<p>original body</p>'],
            ['id' => 4001, 'body' => '<p>generated create body</p>'],
            ['id' => 4002, 'body' => ''],
        ]);
    }

    public function test_outline_only_rerun_requires_writing_for_rewrite_and_bodyless_create(): void
    {
        $service = (new ReflectionClass(CreateArticlesFromTaskService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(CreateArticlesFromTaskService::class))->getMethod('outlineOnlyRerunRequiresWriting');
        $method->setAccessible(true);

        self::assertTrue($method->invoke($service, SeoProjectTask::TYPE_REWRITE, 3196), 'Rewrite body is still the source article.');
        self::assertTrue($method->invoke($service, SeoProjectTask::TYPE_CREATE, 4002), 'Create without body is not generated.');
        self::assertFalse($method->invoke($service, SeoProjectTask::TYPE_CREATE, 4001), 'Create with generated body: unchanged behaviour.');
        self::assertFalse($method->invoke($service, SeoProjectTask::TYPE_IMPROVE, 3196), 'Improve: unchanged.');
    }

    public function test_outline_only_rerun_pauses_at_checkpoint_instead_of_reporting_success(): void
    {
        $method = $this->methodSource(CreateArticlesFromTaskService::class, 'runRerunFromStepForContext');
        $outlineOnly = substr($method, (int) strpos($method, '// Outline-only: vẫn chạy Extract keywords'));

        self::assertStringContainsString('$this->outlineOnlyRerunRequiresWriting($projectType', $outlineOnly);
        self::assertStringContainsString('ContentProjectOutlineReviewCheckpoint::markWaitingReview', $outlineOnly);
        self::assertStringContainsString('ContentProjectOutlineReviewCheckpoint::pausedResult', $outlineOnly);
        self::assertTrue(
            strpos($outlineOnly, 'outlineOnlyRerunRequiresWriting') < strpos($outlineOnly, 'pausedResult'),
            'Writing-required check gates the paused result.',
        );
    }

    public function test_rewrite_full_generate_routes_through_outline_vocabulary_writing(): void
    {
        $method = $this->methodSource(CreateArticlesFromTaskService::class, 'runPublishWorkflowForContext');
        $twoPhase = strpos($method, 'runOutlineThenArticleForContext');
        $rewriteGate = strpos($method, '|| $projectType === SeoProjectTask::TYPE_REWRITE');

        self::assertNotFalse($twoPhase);
        self::assertNotFalse($rewriteGate, 'Rewrite is part of the two-phase gate.');
        self::assertTrue($rewriteGate < $twoPhase);
        // No Rewrite-only Content-node shortcut before/after the two-phase gate.
        self::assertStringNotContainsString('if ($projectType === SeoProjectTask::TYPE_REWRITE) {', $method);
    }

    public function test_rewrite_success_without_writing_is_not_reported_as_generated(): void
    {
        $service = (new ReflectionClass(SeoProjectWorkflowRunService::class))->newInstanceWithoutConstructor();
        $guard = (new ReflectionClass(SeoProjectWorkflowRunService::class))->getMethod('guardRewriteSuccessRequiresWriting');
        $guard->setAccessible(true);

        $rewrite = new SeoProjectTask;
        $rewrite->forceFill(['id' => 110500, 'type' => 'rewrite', 'article_id' => 3196]);
        $create = new SeoProjectTask;
        $create->forceFill(['id' => 1, 'type' => 'create', 'article_id' => 4001]);

        // Outline/Vocabulary-only "success" (no Writing persist outcome) — run #1003 shape.
        $outlineOnly = ['success' => true, 'article_id' => 3196, 'steps' => [['status' => 'completed']], 'message' => 'Đã chạy quy trình và tạo/cập nhật bài.'];
        $guarded = $guard->invoke($service, $rewrite, $outlineOnly);
        self::assertFalse($guarded['success']);
        self::assertSame('rewrite_writing_not_executed', $guarded['error_code']);
        self::assertSame($outlineOnly['steps'], $guarded['steps'], 'Step evidence is kept.');

        $skipped = $guard->invoke($service, $rewrite, [...$outlineOnly, 'persist_status' => 'skipped']);
        self::assertFalse($skipped['success']);

        foreach (['applied', 'ignored_stale'] as $status) {
            $ok = [...$outlineOnly, 'persist_status' => $status];
            self::assertSame($ok, $guard->invoke($service, $rewrite, $ok), $status.' is a Writing outcome.');
        }

        $paused = ContentProjectOutlineReviewCheckpoint::pausedResult(3196, []);
        self::assertSame($paused, $guard->invoke($service, $rewrite, $paused));
        self::assertSame($outlineOnly, $guard->invoke($service, $create, $outlineOnly), 'Create unchanged.');

        $failed = ['success' => false, 'message' => 'x'];
        self::assertSame($failed, $guard->invoke($service, $rewrite, $failed));
    }

    public function test_guard_runs_before_success_branch_marks_task_completed(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/SeoProjectWorkflowRunService.php');
        $guardPos = strpos($src, '$result = $this->guardRewriteSuccessRequiresWriting($task, $result);');
        $dispatchPos = strpos($src, '$result = $this->articleRunner->runRerunFromStepForContext(');
        $completedPos = strpos($src, '$this->markTaskCompleted($task, $articleId > 0 ? $articleId : (int) ($task->article_id ?? 0));');

        self::assertNotFalse($guardPos);
        self::assertNotFalse($dispatchPos);
        self::assertNotFalse($completedPos);
        self::assertTrue($dispatchPos < $guardPos && $guardPos < $completedPos);
    }

    private function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = file((string) $ref->getFileName());

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
