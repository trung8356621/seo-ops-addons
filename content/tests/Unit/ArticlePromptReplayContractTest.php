<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Services\CanonicalAiTextExecutionService;
use Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor;
use Omnichannel\Addons\Content\Services\ArticleAiHistory\ArticlePromptReplayService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ArticlePromptReplayContractTest extends TestCase
{
    public function test_replay_sends_the_edited_compiled_prompt_without_recompiling_or_context_injection(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);

        self::assertStringContainsString('compiledPrompt: $compiledPrompt', $source);
        self::assertStringContainsString('prompt: null', $source);
        self::assertStringContainsString('options: []', $source);
        self::assertStringNotContainsString('PromptCompiler', $source);
        self::assertStringNotContainsString('ArticleOutlineResolver', $source);
    }

    public function test_replay_is_strictly_pinned_to_one_model_and_connection_without_fallback(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);

        self::assertStringContainsString('preferredModelId: $modelId', $source);
        self::assertStringContainsString('explicitConnectionId: $connectionId', $source);
        self::assertStringContainsString('requirePreferredModel: true', $source);
        self::assertStringContainsString('allowLegacyFallback: false', $source);
        self::assertStringContainsString('maxAiAttempts: 1', $source);
    }

    public function test_replay_history_is_independent_and_has_no_article_mutation_path(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);

        self::assertStringContainsString("'stage' => 'prompt_replay'", $source);
        self::assertStringContainsString("'source_prompt_result_id' => \$sourcePromptResultId", $source);
        self::assertStringNotContainsString('SeoArticle::query()->update', $source);
        self::assertStringNotContainsString('SeoPromptResultLink', $source);
        self::assertStringNotContainsString('updateOrCreateArticle', $source);
    }

    public function test_compiled_prompt_transport_preserves_verbatim_outer_whitespace(): void
    {
        $interactive = $this->source(InteractivePromptExecutor::class);
        $canonical = $this->source(CanonicalAiTextExecutionService::class);

        self::assertStringContainsString("\$compiled = (string) (\$request->compiledPrompt ?? '');", $interactive);
        self::assertStringNotContainsString('$compiled = trim(', $interactive);
        self::assertStringNotContainsString('$compiledPrompt = trim($compiledPrompt);', $canonical);
    }

    private function source(string $class): string
    {
        return (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());
    }
}
