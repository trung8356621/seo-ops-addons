<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use App\Models\ApiConnection;
use Illuminate\Support\Collection;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\PromptResultRoutingAttempt;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;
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
        self::assertStringContainsString("options: array_merge(\$executionOptions, ['prompt_result_id' => (int) \$replay->getKey()])", $source);
        self::assertStringNotContainsString('PromptCompiler', $source);
        self::assertStringNotContainsString('ArticleOutlineResolver', $source);
    }

    public function test_failed_replay_reuses_canonical_routing_attempt_history(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);

        self::assertStringContainsString("->with('routingAttempts')", $source);
        self::assertStringContainsString("'failure_stage' => (string) (\$raw['failure_stage'] ?? '')", $source);
        self::assertStringContainsString("'http_status' => \$attempt?->http_status", $source);
        self::assertStringContainsString("'raw_output' => \$rawOutput", $source);
    }

    public function test_failed_attempt_diagnostics_are_presented_from_existing_history(): void
    {
        $result = new PromptResult([
            'status' => 'failed',
            'error_message' => 'AI_ROUTES_EXHAUSTED: 1 AI attempt(s) failed',
            'input_snapshot' => [
                'preferred_model_id' => 154,
                'selected_model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'selected_connection' => 'new-ops-new',
                'latency_ms' => 26138,
            ],
        ]);
        $result->setRelation('routingAttempts', new Collection([
            new PromptResultRoutingAttempt([
                'sequence' => 1,
                'attempted' => true,
                'provider' => 'openrouter',
                'provider_model' => 'nvidia/nemotron-3-ultra-550b-a55b:free',
                'connection_name' => 'new-ops-new',
                'failure_code' => 'provider_empty_output',
                'duration_ms' => 26001,
                'raw' => [
                    'failure_stage' => 'output',
                    'fallback_reason' => 'Provider returned empty output.',
                    'request_sent' => true,
                    'response_received' => true,
                ],
            ]),
        ]));

        $reflection = new ReflectionClass(ArticlePromptReplayService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('historyPayload');
        $payload = $method->invoke($service, $result);

        self::assertSame('Provider returned empty output.', $payload['error']);
        self::assertSame('output', $payload['failure_stage']);
        self::assertSame('provider_empty_output', $payload['error_code']);
        self::assertSame('new-ops-new', $payload['connection']);
        self::assertTrue($payload['request_sent']);
        self::assertTrue($payload['response_received']);
    }

    public function test_length_finish_is_incomplete_not_completed(): void
    {
        $reflection = new ReflectionClass(ArticlePromptReplayService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('isIncompleteUsage');

        self::assertTrue($method->invoke($service, ['finish_reason' => 'length']));
        self::assertTrue($method->invoke($service, ['provider_terminal_reason' => 'output_truncated']));
        self::assertFalse($method->invoke($service, ['finish_reason' => 'stop']));
    }

    public function test_source_and_custom_envelopes_use_only_target_supported_parameters(): void
    {
        $prompt = 'exact prompt';
        $source = new PromptResult([
            'input_snapshot' => ['compiled_prompt_hash' => hash('sha256', $prompt)],
            'token_usage' => ['execution_envelope' => [
                'messages' => [
                    ['role' => 'system', 'content' => 'system'],
                    ['role' => 'user', 'content' => $prompt],
                ],
                'parameters' => [
                    'max_tokens' => ['sent' => false, 'value' => null],
                    'max_completion_tokens' => ['sent' => false, 'value' => null],
                    'temperature' => ['sent' => false, 'value' => null],
                ],
            ]],
        ]);
        $model = new SeoAiModel(['capabilities' => ['provider_metadata' => ['supported_parameters' => [
            'max_completion_tokens', 'temperature', 'reasoning',
        ]]]]);
        $model->setRelation('apiConnection', new ApiConnection(['provider' => 'openrouter']));
        $reflection = new ReflectionClass(ArticlePromptReplayService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('executionOptions');

        [$sourceOptions, $sourceMeta] = $method->invoke($service, $source, $prompt, $model, ['mode' => 'source']);
        self::assertTrue($sourceOptions['omit_application_output_ceiling']);
        self::assertSame(['system', 'user'], array_column($sourceOptions['messages'], 'role'));
        self::assertTrue($sourceMeta['source_exact']);

        [$customOptions] = $method->invoke($service, $source, $prompt, $model, [
            'mode' => 'custom',
            'output_tokens' => 4096,
            'temperature' => 0.2,
            'reasoning_effort' => 'high',
            'reasoning_budget' => 900,
        ]);
        self::assertSame(4096, $customOptions['max_output']);
        self::assertSame('max_completion_tokens', $customOptions['output_token_parameter']);
        self::assertSame(0.2, $customOptions['temperature']);
        self::assertSame(['effort' => 'high', 'max_tokens' => 900], $customOptions['reasoning']);
        self::assertArrayNotHasKey('reasoning_effort', $customOptions);
    }

    public function test_legacy_source_is_explicitly_marked_partial(): void
    {
        $reflection = new ReflectionClass(ArticlePromptReplayService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('sourceEnvelopeBootstrap');
        $bootstrap = $method->invoke($service, new PromptResult(['token_usage' => []]));

        self::assertFalse($bootstrap['source_envelope_exact']);
        self::assertNotSame('', $bootstrap['source_envelope_warning']);
    }

    public function test_paid_single_legacy_prompt_uses_reconstruction_without_claiming_exact_replay(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);
        $rawDetail = $this->source(\Omnichannel\Addons\Content\Services\ArticleAiHistory\ArticleAiCallRawDetailService::class);

        self::assertStringContainsString('$this->replayPromptAuthority($source)', $source);
        self::assertStringNotContainsString("trim((string) (\$sourceSnapshot['compiled_prompt'] ?? '')) === ''", $source);
        self::assertStringContainsString("'source_prompt_exact'", $source);
        self::assertStringContainsString("? (string) (\$snapshot['compiled_prompt'] ?? '')", $rawDetail);
        self::assertStringContainsString(": (string) (\$resolved['prompt'] ?? '')", $rawDetail);
        self::assertStringContainsString("'replay_prompt_available'", $rawDetail);
    }

    public function test_replay_retains_usage_finish_reason_cost_and_raw_output_without_article_mutation(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);

        self::assertStringContainsString("'token_usage' => \$usage", $source);
        self::assertStringContainsString("'finish_reason' => \$usage['finish_reason'] ?? null", $source);
        self::assertStringContainsString("'cost' => \$usage['cost'] ?? null", $source);
        self::assertStringContainsString("'output_text' => \$execution->text", $source);
        self::assertStringNotContainsString('article->update(', $source);
    }

    public function test_replay_is_strictly_pinned_to_one_model_and_connection_without_fallback(): void
    {
        $source = $this->source(ArticlePromptReplayService::class);

        self::assertStringContainsString('preferredModelId: $modelId', $source);
        self::assertStringContainsString('explicitConnectionId: $connectionId', $source);
        self::assertStringContainsString('requirePreferredModel: $modelId !== null', $source);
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

    public function test_replay_preserves_source_writing_contract_version(): void
    {
        $reflection = new ReflectionClass(ArticlePromptReplayService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('sourceWritingContract');

        self::assertSame('body_only_v1', $method->invoke($service, [
            'variables' => ['writing_contract' => 'body_only_v1'],
        ]));
        self::assertNull($method->invoke($service, ['variables' => []]));

        $source = $this->source(ArticlePromptReplayService::class);
        self::assertStringContainsString("'source_writing_contract' => \$this->sourceWritingContract(\$sourceSnapshot)", $source);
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
