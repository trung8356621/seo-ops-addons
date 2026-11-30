<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Models\SeoTask;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionRoleRegistry;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionRoleResolver;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionSnapshotBuilder;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class OutlineFaqRequestWiringTest extends TestCase
{
    private const INSTRUCTION = 'Include one FAQ position before the conclusion. Use the exact heading `## Câu hỏi thường gặp`, assign zero target words, and do not generate FAQ questions or answers.';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('wp_options');
        Schema::create('wp_options', function (Blueprint $table): void {
            $table->id();
            $table->string('option_name')->nullable();
            $table->longText('option_value')->nullable();
            $table->string('autoload')->nullable();
        });
    }

    public function test_b3_requested_and_not_requested_differ_only_by_explicit_input_instruction(): void
    {
        config()->set('specialized-workflow.requests_enabled', true);
        config()->set('specialized-workflow.faq_enabled', true);

        $requested = $this->wire($this->context(), $this->task(true));
        $notRequested = $this->wire($this->context(), $this->task(false));
        $requestedInput = (string) ($requested->variables['input'] ?? '');
        $notRequestedInput = (string) ($notRequested->variables['input'] ?? '');

        self::assertSame("may túi giữ nhiệt\n\n".self::INSTRUCTION, $requestedInput);
        self::assertSame('may túi giữ nhiệt', $notRequestedInput);
        self::assertStringNotContainsString('specialized_features', $requestedInput);
        self::assertStringNotContainsString('article.faq.generate', $requestedInput);

        $prompt = new SeoPrompt([
            'id' => 22,
            'hook_key' => 'article.outline.structure.generate',
            'markdown_content' => (string) file_get_contents(
                dirname(__DIR__, 3).'/ai-prompt/tests/Fixtures/outline-prompt-candidate-b3-en.md',
            ),
        ]);
        $runner = $this->runner();
        $compiledRequested = $runner->compilePrompt($prompt, [
            'input' => $requestedInput,
            'article_length' => '1200',
        ]);
        $compiledNotRequested = $runner->compilePrompt($prompt, [
            'input' => $notRequestedInput,
            'article_length' => '1200',
        ]);

        self::assertNotSame($compiledNotRequested, $compiledRequested);
        self::assertSame(1, substr_count($compiledRequested, self::INSTRUCTION));
        self::assertStringNotContainsString(self::INSTRUCTION, $compiledNotRequested);
        self::assertStringContainsString('Số từ mục tiêu: 0', $compiledRequested);
    }

    public function test_checkpoint_resume_does_not_duplicate_instruction(): void
    {
        config()->set('specialized-workflow.requests_enabled', true);
        config()->set('specialized-workflow.faq_enabled', true);

        $once = $this->wire($this->context(), $this->task(true));
        $resumed = $this->wire($once, $this->task(true));

        self::assertSame(1, substr_count((string) ($resumed->variables['input'] ?? ''), self::INSTRUCTION));
    }

    public function test_flags_off_and_non_requested_workflow_preserve_legacy_input(): void
    {
        config()->set('specialized-workflow.requests_enabled', false);
        config()->set('specialized-workflow.faq_enabled', false);
        self::assertSame('may túi giữ nhiệt', $this->wire($this->context(), $this->task(true))->variables['input']);

        config()->set('specialized-workflow.requests_enabled', true);
        config()->set('specialized-workflow.faq_enabled', true);
        $headingOnly = $this->context('may túi giữ nhiệt FAQ ## Câu hỏi thường gặp');
        self::assertSame(
            'may túi giữ nhiệt FAQ ## Câu hỏi thường gặp',
            $this->wire($headingOnly, $this->task(false))->variables['input'],
        );
    }

    private function context(string $input = 'may túi giữ nhiệt'): TaskTestContext
    {
        return new TaskTestContext(
            article: null,
            isNewArticle: true,
            matchedBy: null,
            variables: ['input' => $input],
            summary: '',
            siteId: 4,
        );
    }

    private function task(bool $withFaq): SeoTask
    {
        $nodes = [[
            'id' => 'outline',
            'type' => 'prompt',
            'data' => ['hook_key' => 'article.outline.structure.generate'],
        ]];
        if ($withFaq) {
            $nodes[] = [
                'id' => 'faq',
                'type' => 'prompt',
                'data' => ['hook_key' => 'article.faq.generate@0.1.0'],
            ];
        }

        $task = new SeoTask();
        $task->id = 901;
        $task->exists = true;
        $task->flow_data = ['nodes' => $nodes, 'edges' => []];

        return $task;
    }

    private function wire(TaskTestContext $context, SeoTask $task): TaskTestContext
    {
        $registry = new WorkflowExecutionRoleRegistry();
        $builder = new WorkflowExecutionSnapshotBuilder(new WorkflowExecutionRoleResolver($registry));
        $reflection = new ReflectionClass(CreateArticlesFromTaskService::class);
        /** @var CreateArticlesFromTaskService $service */
        $service = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('workflowSnapshotBuilder');
        $property->setAccessible(true);
        $property->setValue($service, $builder);
        $method = new ReflectionMethod(CreateArticlesFromTaskService::class, 'withFaqOutlineRequestInstruction');
        $method->setAccessible(true);

        /** @var TaskTestContext $wired */
        $wired = $method->invoke($service, $context, $task);

        return $wired;
    }

    private function runner(): PromptRunnerService
    {
        $reflection = new ReflectionClass(PromptRunnerService::class);
        /** @var PromptRunnerService $runner */
        $runner = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('partsCompiler');
        $property->setAccessible(true);
        $property->setValue($runner, new SeoPromptPartsCompiler());

        return $runner;
    }
}
