<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\ProviderTemplates;

use App\Models\ApiConnection;
use Omnichannel\Addons\AiPrompt\DataTransfer\NormalizedAiProviderTemplate;
use Omnichannel\Addons\AiPrompt\Exceptions\AiProviderTemplateException;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Support\AiProviderProtocol;
use Omnichannel\Addons\AiPrompt\Support\AiLatencyDiag;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionEnvelopeSnapshot;
use Omnichannel\Addons\AiPrompt\Support\ProviderChatMessageBuilder;

final class OpenAiCompatibleProtocolAdapter
{
    /** Default text generation timeout (long-form / background). Short hooks override via options. */
    public const DEFAULT_TEXT_TIMEOUT_SECONDS = 180;

    public function __construct(
        private readonly ProviderConnectionResolver $resolver = new ProviderConnectionResolver(),
        private readonly AiProviderSecureHttpClient $http = new AiProviderSecureHttpClient(),
        private readonly AiProviderDotPath $paths = new AiProviderDotPath(),
    ) {}

    public function templateForConnection(ApiConnection $connection): NormalizedAiProviderTemplate
    {
        return $this->resolver->resolve($connection)->effectiveTemplate();
    }

    /**
     * @param  array<string, scalar>  $query
     * @return list<array{id: string, display_name: string, metadata: array<string, mixed>}>
     */
    public function listModels(ApiConnection $connection, array $query = []): array
    {
        $template = $this->templateForConnection($connection);
        $response = $this->http->request($template, 'models', (string) $connection->api_key, [], null, 20, $query);
        if (! $response->successful()) {
            throw new PromptRunException(
                'Model discovery failed ('.$response->status().'): '.AiProviderSecureHttpClient::redact($response->body()),
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw AiProviderTemplateException::rejected('Model discovery failed: response is not JSON.');
        }

        $mapping = $template->endpoints['models']['response'] ?? [];
        $itemsPath = (string) ($mapping['items_path'] ?? 'data');
        $idPath = (string) ($mapping['id_path'] ?? 'id');
        $namePath = (string) ($mapping['name_path'] ?? 'id');
        $items = $this->paths->get($json, $itemsPath);
        if (! is_array($items)) {
            throw AiProviderTemplateException::rejected('Model discovery failed: expected model list at "'.$itemsPath.'".');
        }

        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            try {
                $id = trim((string) $this->paths->get($item, $idPath));
            } catch (AiProviderTemplateException) {
                continue;
            }
            $id = str_replace('models/', '', $id);
            if ($id === '') {
                continue;
            }
            $name = $id;
            try {
                $name = trim((string) $this->paths->get($item, $namePath)) ?: $id;
            } catch (AiProviderTemplateException) {
            }
            $out[] = [
                'id' => $id,
                'display_name' => $name,
                'metadata' => $this->safeMetadata($item),
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    public function generate(ApiConnection $connection, string $prompt, string $model, array $options = []): array
    {
        $prepareStarted = AiLatencyDiag::isEnabled() ? hrtime(true) : 0;
        $template = $this->templateForConnection($connection);
        if (empty($template->endpoints['text']['enabled'])) {
            throw new PromptRunException('Text endpoint is not configured.');
        }

        $system = isset($options['system']) ? trim((string) $options['system']) : '';
        $user = $prompt;
        if (isset($options['user']) && is_string($options['user']) && trim($options['user']) !== '') {
            $user = (string) $options['user'];
        }
        $payload = [
            'model' => $model,
            'messages' => $this->messages($options, $system, $user),
        ];
        if (isset($options['temperature']) && is_numeric($options['temperature'])) {
            $payload['temperature'] = (float) $options['temperature'];
        }
        if (($options['structured_output'] ?? false) === true) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $omitCeiling = \Omnichannel\Addons\AiPrompt\Support\ArticleOutboundCeilingPolicy::shouldOmitApplicationCeiling($options);

        if (! $omitCeiling && isset($options['max_output']) && is_numeric($options['max_output'])) {
            $outputParameter = ($options['output_token_parameter'] ?? null) === 'max_completion_tokens'
                ? 'max_completion_tokens'
                : 'max_tokens';
            $payload[$outputParameter] = (int) $options['max_output'];
        }
        foreach (['reasoning', 'reasoning_effort', 'include_reasoning'] as $parameter) {
            if (array_key_exists($parameter, $options)) {
                $payload[$parameter] = $options[$parameter];
            }
        }

        if ($prepareStarted > 0) {
            AiLatencyDiag::addAttemptMs('provider_adapter_prepare_ms', (hrtime(true) - $prepareStarted) / 1_000_000);
        }

        $gateStarted = AiLatencyDiag::isEnabled() ? hrtime(true) : 0;
        if (! $omitCeiling && function_exists('app') && app()->bound(\Omnichannel\Addons\AiPrompt\Services\PromptBudgetPreflightService::class)) {
            $gate = new \Omnichannel\Addons\AiPrompt\Services\AiOutboundBudgetGate(
                app(\Omnichannel\Addons\AiPrompt\Services\PromptBudgetPreflightService::class),
            );
            $plan = $gate->verifyCompiled(
                null,
                $connection,
                $prompt,
                $model,
                (string) $connection->provider,
                is_string($options['hook_key'] ?? null) ? (string) $options['hook_key'] : null,
                $options,
            );
            if ($plan->requestedMaxOutputTokens > 0
                && ! isset($payload['max_tokens'])
                && ! isset($payload['max_completion_tokens'])) {
                $outputParameter = ($options['output_token_parameter'] ?? null) === 'max_completion_tokens'
                    ? 'max_completion_tokens'
                    : 'max_tokens';
                $payload[$outputParameter] = $plan->requestedMaxOutputTokens;
            }
        }
        if ($gateStarted > 0) {
            AiLatencyDiag::addAttemptMs('outbound_budget_gate_ms', (hrtime(true) - $gateStarted) / 1_000_000);
        }

        $timeoutSeconds = self::DEFAULT_TEXT_TIMEOUT_SECONDS;
        if (isset($options['http_timeout_seconds']) && is_numeric($options['http_timeout_seconds'])) {
            $timeoutSeconds = max(1, (int) $options['http_timeout_seconds']);
        }

        $response = $this->http->request(
            $template,
            'text',
            (string) $connection->api_key,
            jsonBody: $payload,
            timeoutSeconds: $timeoutSeconds,
        );
        if (! $response->successful()) {
            throw new PromptRunException(
                'Provider API error ('.$response->status().'): '.AiProviderSecureHttpClient::redact($response->body()),
                $response->status(),
                null,
                [
                    'http_status' => $response->status(),
                    'response_body' => $response->json(),
                    'headers' => $response->headers(),
                    'usage' => AiExecutionEnvelopeSnapshot::attach(
                        null,
                        AiExecutionEnvelopeSnapshot::capture((string) $connection->provider, $model, $payload, $options),
                    ),
                ],
            );
        }

        $parseStarted = AiLatencyDiag::isEnabled() ? hrtime(true) : 0;
        $json = $response->json();
        if (! is_array($json)) {
            throw new PromptRunException(
                "Provider returned empty content.\nfinish_reason=\ncontent_type=null\nresponse_shape=non_array",
                0,
                null,
                ['usage' => AiExecutionEnvelopeSnapshot::attach(
                    null,
                    AiExecutionEnvelopeSnapshot::capture((string) $connection->provider, $model, $payload, $options),
                )],
            );
        }

        $text = $this->extractTextResponse($json);
        $finishReason = trim((string) data_get($json, 'choices.0.finish_reason', ''));
        if ($finishReason === '') {
            $finishReason = trim((string) data_get($json, 'finish_reason', ''));
        }
        if (trim($text) === '') {
            $content = data_get($json, 'choices.0.message.content');
            $contentType = match (true) {
                is_string($content) => 'string',
                is_array($content) => 'array',
                $content === null => 'null',
                default => gettype($content),
            };
            $shape = data_get($json, 'choices.0.message') !== null
                ? 'choices.message'
                : (data_get($json, 'choices.0.text') !== null ? 'choices.text' : 'unknown');
            $reasoning = data_get($json, 'choices.0.message.reasoning_content');
            $hasReasoning = is_string($reasoning) && trim($reasoning) !== '';
            $reasoningTokens = (int) data_get($json, 'usage.completion_tokens_details.reasoning_tokens', 0);
            $failureUsage = data_get($json, 'usage');
            $failureUsage = is_array($failureUsage) ? $failureUsage : [];
            if ($finishReason !== '') {
                $failureUsage['finish_reason'] = $finishReason;
            }
            $emptyClass = match (true) {
                $hasReasoning && $finishReason === 'length' => 'reasoning_truncated',
                $hasReasoning => 'reasoning_only',
                default => 'empty_content',
            };

            // Never promote reasoning_content to the final user-facing answer.
            throw new PromptRunException(
                "Provider returned empty content.\n"
                .'finish_reason='.$finishReason."\n"
                .'content_type='.$contentType."\n"
                .'response_shape='.$shape."\n"
                .'empty_class='.$emptyClass."\n"
                .'has_reasoning_content='.($hasReasoning ? '1' : '0')."\n"
                .'reasoning_tokens='.$reasoningTokens,
                0,
                null,
                ['usage' => AiExecutionEnvelopeSnapshot::attach(
                    $failureUsage,
                    AiExecutionEnvelopeSnapshot::capture((string) $connection->provider, $model, $payload, $options),
                )],
            );
        }
        $usage = data_get($json, 'usage');
        $usageBag = is_array($usage) ? $usage : [];
        if ($finishReason !== '') {
            $usageBag['finish_reason'] = $finishReason;
        }
        $responseStatus = trim((string) ($json['status'] ?? ''));
        if ($responseStatus !== '') {
            $usageBag['response_status'] = $responseStatus;
        }
        $incompleteDetails = $json['incomplete_details'] ?? null;
        if (is_array($incompleteDetails)) {
            $usageBag['incomplete_details'] = $incompleteDetails;
        }
        $resolved = trim((string) ($json['model'] ?? ''));
        if ($resolved !== '') {
            $usageBag['requested_model'] = $model;
            $usageBag['resolved_model'] = $resolved;
        }

        if ($parseStarted > 0) {
            AiLatencyDiag::addAttemptMs('response_parse_ms', (hrtime(true) - $parseStarted) / 1_000_000);
        }

        return [$text, AiExecutionEnvelopeSnapshot::attach(
            $usageBag !== [] ? $usageBag : null,
            AiExecutionEnvelopeSnapshot::capture((string) $connection->provider, $model, $payload, $options),
        )];
    }

    /** @param array<string, mixed> $options */
    private function messages(array $options, string $system, string $user): array
    {
        if (is_array($options['messages'] ?? null)) {
            $messages = array_values(array_filter(
                $options['messages'],
                static fn (mixed $message): bool => is_array($message)
                    && trim((string) ($message['role'] ?? '')) !== ''
                    && array_key_exists('content', $message),
            ));
            if ($messages !== []) {
                return $messages;
            }
        }

        return ProviderChatMessageBuilder::openAiCompatible(
            $system !== '' ? $system : null,
            $user,
            supportsSystemRole: true,
        );
    }

    /**
     * Extract final assistant text from OpenAI-compatible JSON.
     * Does not treat reasoning/thinking blocks as the article body.
     *
     * @param  array<string, mixed>  $json
     */
    public function extractTextResponse(array $json): string
    {
        $messageContent = data_get($json, 'choices.0.message.content');
        if (is_string($messageContent) && trim($messageContent) !== '') {
            return trim($messageContent);
        }

        if (is_array($messageContent)) {
            $parts = [];
            foreach ($messageContent as $block) {
                if (! is_array($block)) {
                    if (is_string($block) && trim($block) !== '') {
                        $parts[] = trim($block);
                    }
                    continue;
                }

                $type = strtolower(trim((string) ($block['type'] ?? '')));
                if (in_array($type, ['reasoning', 'thinking', 'thought'], true)) {
                    continue;
                }

                foreach (['text', 'content', 'value'] as $key) {
                    $chunk = $block[$key] ?? null;
                    if (is_string($chunk) && trim($chunk) !== '') {
                        $parts[] = trim($chunk);
                        break;
                    }
                }
            }

            $joined = trim(implode("\n", $parts));
            if ($joined !== '') {
                return $joined;
            }
        }

        $legacyText = data_get($json, 'choices.0.text');
        if (is_string($legacyText) && trim($legacyText) !== '') {
            return trim($legacyText);
        }

        // Some OpenAI-compatible templates expose a top-level response string.
        $topLevel = $json['output_text'] ?? $json['text'] ?? null;
        if (is_string($topLevel) && trim($topLevel) !== '') {
            return trim($topLevel);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function safeMetadata(array $item): array
    {
        $keep = [];
        foreach (['architecture', 'context_length', 'pricing', 'supported_parameters', 'canonical_slug'] as $key) {
            if (isset($item[$key]) && ! is_object($item[$key])) {
                $keep[$key] = $item[$key];
            }
        }

        return $keep;
    }

    public function supportsProvider(string $provider): bool
    {
        return in_array($provider, [
            AiProviderProtocol::OpenaiCompatible->value,
            AiProviderProtocol::Openrouter->value,
            'deepseek',
            'openrouter',
        ], true);
    }
}
