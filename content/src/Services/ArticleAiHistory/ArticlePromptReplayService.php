<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\ArticleAiHistory;

use App\Models\ApiConnection;
use Omnichannel\Addons\AiPrompt\DataTransfer\AiRoutingContext;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;
use Omnichannel\Addons\AiPrompt\Services\ArticlePromptResultOwnershipResolver;
use Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor;
use Omnichannel\Addons\AiPrompt\Services\AiRoutingOwnerResolver;
use Omnichannel\Addons\AiPrompt\Services\ModelCapabilityRegistry;
use Omnichannel\Addons\AiPrompt\Services\AiRoutingTargetService;
use Omnichannel\Addons\AiPrompt\Support\AiCandidateCostClass;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionProfile;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;
use Omnichannel\Addons\Content\Models\SeoArticle;

final class ArticlePromptReplayService
{
    public const HOOK_KEY = 'ai_history.prompt_replay';

    public function __construct(
        private readonly InteractivePromptExecutor $executor,
        private readonly ArticlePromptResultOwnershipResolver $ownership,
        private readonly ModelCapabilityRegistry $capabilities,
        private readonly AiRoutingOwnerResolver $routingOwner,
        private readonly AiRoutingTargetService $routingTargets,
    ) {}

    /** @return list<array{id: int, label: string}> */
    public function modelOptions(int $userId, AiExecutionProfile $profile = AiExecutionProfile::TextLongform): array
    {
        return $this->modelSelection($userId, $profile)['models'];
    }

    /**
     * @return array{models: list<array{id: int, label: string}>, message: ?string, counts: array<string, int>}
     */
    public function modelSelection(int $userId, AiExecutionProfile $profile): array
    {
        $ownerId = $this->routingOwner->resolve(explicitUserId: $userId);
        if ($ownerId <= 0) {
            return $this->emptySelection('Không xác định được AI routing owner cho người dùng hiện tại.');
        }

        $connections = ApiConnection::query()
            ->where('status', 'active')
            ->where(function ($query) use ($ownerId): void {
                $query->where('user_id', $ownerId)->orWhere('is_global', true);
            })
            ->get(['id', 'name', 'provider', 'user_id', 'is_global', 'status']);

        if ($connections->isEmpty()) {
            return $this->emptySelection('Không có connection AI active mà bạn được phép sử dụng.');
        }

        $activeModels = SeoAiModel::query()
            ->with('apiConnection:id,name,provider,user_id,is_global,status')
            ->whereIn('api_connection_id', $connections->pluck('id'))
            ->where('status', SeoAiModel::STATUS_ACTIVE)
            ->orderBy('display_name')
            ->get(['id', 'api_connection_id', 'display_name', 'raw_model_name', 'capabilities', 'status']);

        $registryEligibleCount = $activeModels
            ->filter(fn (SeoAiModel $model): bool => $this->isModelCapabilityEligible($model, $ownerId, $profile))
            ->count();
        $freeContext = $this->routingContext($ownerId, $profile, AiRoutingPolicy::FreeOnly);
        $paidContext = $this->routingContext($ownerId, $profile, AiRoutingPolicy::Normal);
        $candidates = array_merge(
            $this->routingTargets->freeModelsCandidates($ownerId, $profile, $freeContext),
            $this->routingTargets->paidAreaCandidates($ownerId, $profile, $paidContext),
        );
        $executableIds = array_fill_keys(array_values(array_filter(array_map(
            static fn ($candidate): int => (int) ($candidate->seoAiModelId ?? 0),
            $candidates,
        ))), true);

        $models = $activeModels
            ->filter(static fn (SeoAiModel $model): bool => isset($executableIds[(int) $model->getKey()]))
            ->map(static function (SeoAiModel $model): array {
                $name = trim((string) ($model->display_name ?: $model->raw_model_name));
                $connection = trim((string) ($model->apiConnection?->name ?? ''));

                return [
                    'id' => (int) $model->getKey(),
                    'label' => $connection !== '' ? $connection.' — '.$name : $name,
                    'provider' => (string) ($model->apiConnection?->provider ?? ''),
                    'supported_parameters' => self::supportedParameters($model),
                ];
            })
            ->values()
            ->all();

        return [
            'models' => $models,
            'message' => $models === []
                ? 'Không có model active đáp ứng capability '.$profile->displayName().' trong các connection được phép.'
                : null,
            'counts' => [
                'accessible_active_connections' => $connections->count(),
                'active_models' => SeoAiModel::query()
                    ->whereIn('api_connection_id', $connections->pluck('id'))
                    ->where('status', SeoAiModel::STATUS_ACTIVE)
                    ->count(),
                'eligible_models' => count($models),
                'registry_capability_models' => $registryEligibleCount,
            ],
        ];
    }

    /**
     * @param  list<int>  $accessibleProjectIds
     * @return array{models: list<array{id: int, label: string}>, message: ?string, counts: array<string, int>}
     */
    public function selectionForSource(
        SeoArticle $article,
        int $sourcePromptResultId,
        int $userId,
        array $accessibleProjectIds,
    ): array {
        if (! $this->ownership->isOwned((int) $article->getKey(), $sourcePromptResultId, $accessibleProjectIds)) {
            return $this->emptySelection('Không tìm thấy AI call này trong lịch sử bài viết.');
        }

        $source = PromptResult::query()->with(['prompt', 'promptVersion'])->find($sourcePromptResultId);
        if (! $source instanceof PromptResult) {
            return $this->emptySelection('Không tìm thấy provider execution nguồn.');
        }

        return array_merge(
            $this->modelSelection($userId, $this->profileFor($source)),
            $this->sourceEnvelopeBootstrap($source),
        );
    }

    /**
     * @param  list<int>  $accessibleProjectIds
     * @return array<string, mixed>
     */
    public function execute(
        SeoArticle $article,
        int $sourcePromptResultId,
        string $compiledPrompt,
        int $modelId,
        int $userId,
        array $accessibleProjectIds,
        array $envelopeSettings = [],
    ): array {
        if (! $this->ownership->isOwned((int) $article->getKey(), $sourcePromptResultId, $accessibleProjectIds)) {
            return ['success' => false, 'message' => 'Không tìm thấy AI call này trong lịch sử bài viết.'];
        }

        $source = PromptResult::query()->with(['prompt', 'promptVersion'])->find($sourcePromptResultId);
        $sourceSnapshot = is_array($source?->input_snapshot) ? $source->input_snapshot : [];
        if (! $source instanceof PromptResult) {
            return ['success' => false, 'message' => 'Không tìm thấy provider execution nguồn.'];
        }
        $promptAuthority = $this->replayPromptAuthority($source);
        if (trim((string) ($promptAuthority['prompt'] ?? '')) === '') {
            return ['success' => false, 'message' => 'Execution này không còn đủ dữ liệu prompt để test lại.'];
        }

        if (trim($compiledPrompt) === '') {
            return ['success' => false, 'message' => 'Prompt test không được để trống.'];
        }

        $profile = $this->profileFor($source);
        if ($profile->group() !== 'text') {
            return ['success' => false, 'message' => 'Prompt Replay chỉ hỗ trợ provider execution dạng text.'];
        }

        $ownerId = $this->routingOwner->resolve(explicitUserId: $userId);
        $model = SeoAiModel::query()->with('apiConnection')->find($modelId);
        if (! $model instanceof SeoAiModel) {
            return ['success' => false, 'message' => 'Model đã chọn không tồn tại.'];
        }

        $connectionId = (int) $model->api_connection_id;
        $routingPolicy = AiCandidateCostClass::fromModel($model)->isFree()
            ? AiRoutingPolicy::FreeOnly
            : AiRoutingPolicy::Normal;
        $routingContext = $this->routingContext(
            $ownerId,
            $profile,
            $routingPolicy,
            $modelId,
            $connectionId,
        );
        if (! $this->routingTargets->eligibleExactCandidate($ownerId, $profile, $routingContext, $modelId)) {
            return ['success' => false, 'message' => 'Model đã chọn không còn đủ điều kiện canonical routing cho execution này.'];
        }

        [$executionOptions, $envelopeMeta] = $this->executionOptions(
            $source,
            $compiledPrompt,
            $model,
            $envelopeSettings,
        );
        $envelopeMeta['source_prompt_exact'] = (bool) ($promptAuthority['exact_execution_prompt'] ?? false);
        $envelopeMeta['source_prompt_source'] = (string) ($promptAuthority['prompt_source'] ?? '');
        $envelopeMeta['source_prompt_warning'] = $promptAuthority['warning'] ?? null;

        $started = microtime(true);
        $replay = PromptResult::query()->create([
            'prompt_id' => $source->prompt_id,
            'prompt_version_id' => $source->prompt_version_id,
            'canonical_prompt_key' => self::HOOK_KEY,
            'stage' => 'prompt_replay',
            'status' => 'running',
            'user_id' => $userId,
            'site_id' => $source->site_id,
            'compiled_prompt_hash' => hash('sha256', $compiledPrompt),
            'input_snapshot' => [
                'compiled_prompt' => $compiledPrompt,
                'compiled_prompt_hash' => hash('sha256', $compiledPrompt),
                'manual_compiled' => true,
                'retain_compiled_prompt' => true,
                'prompt_replay' => true,
                'source_prompt_result_id' => $sourcePromptResultId,
                'hook_key' => self::HOOK_KEY,
                'source_hook_key' => $source->canonical_prompt_key ?? ($sourceSnapshot['hook_key'] ?? null),
                'writing_contract' => $this->sourceWritingContract($sourceSnapshot),
                'source_writing_contract' => $this->sourceWritingContract($sourceSnapshot),
                'preferred_model_id' => $modelId,
                'selected_model' => (string) ($model->raw_model_name ?? ''),
                'selected_connection' => (string) ($model->apiConnection?->name ?? ''),
                'require_preferred_model' => true,
                'connection_id' => $connectionId,
                'allow_legacy_fallback' => false,
                'max_ai_attempts' => 1,
                'replay_envelope' => $envelopeMeta,
            ],
            'started_at' => now(),
        ]);

        try {
            $execution = $this->executor->executeCompiled(
                compiledPrompt: $compiledPrompt,
                hookKey: self::HOOK_KEY,
                profile: $profile,
                routingPolicy: $routingPolicy,
                prompt: null,
                options: array_merge($executionOptions, ['prompt_result_id' => (int) $replay->getKey()]),
                context: $routingContext,
            );

            $latencyMs = (int) round((microtime(true) - $started) * 1000);
            $candidate = $execution->candidate;
            $snapshot = array_merge($replay->input_snapshot ?? [], [
                'actual_provider' => $candidate?->provider,
                'actual_model' => $candidate?->model,
                'actual_model_id' => $candidate?->seoAiModelId,
                'actual_connection_id' => $candidate?->connection->id,
                'actual_is_free' => $candidate?->isFree,
                'latency_ms' => $latencyMs,
            ]);
            $usage = is_array($execution->usage) ? $execution->usage : [];
            $incomplete = $this->isIncompleteUsage($usage);
            $replay->update([
                'status' => $incomplete ? 'incomplete' : 'completed',
                'output_text' => $execution->text,
                'token_usage' => $usage,
                'input_snapshot' => $snapshot,
                'finished_at' => now(),
            ]);

            return [
                'success' => ! $incomplete,
                'incomplete' => $incomplete,
                'message' => $incomplete ? 'Output bị cắt do chạm giới hạn token; không phải kết quả hoàn chỉnh.' : null,
                'replay_prompt_result_id' => (int) $replay->getKey(),
                'output' => $execution->text,
                'model' => trim((string) ($candidate?->model ?? $model->raw_model_name)),
                'provider' => trim((string) ($candidate?->provider ?? $model->apiConnection?->provider)),
                'token_usage' => $usage,
                'latency_ms' => $latencyMs,
                'finish_reason' => $usage['finish_reason'] ?? null,
                'provider_terminal_reason' => $usage['provider_terminal_reason'] ?? null,
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'reasoning_tokens' => (int) ($usage['completion_tokens_details']['reasoning_tokens'] ?? 0),
                'cost' => $usage['cost'] ?? null,
                'envelope' => $envelopeMeta,
            ];
        } catch (\Throwable $error) {
            $replay->update([
                'status' => 'failed',
                'error_message' => mb_substr($error->getMessage(), 0, 2000),
                'finished_at' => now(),
                'input_snapshot' => array_merge($replay->input_snapshot ?? [], [
                    'latency_ms' => (int) round((microtime(true) - $started) * 1000),
                ]),
            ]);

            $replay->load('routingAttempts');
            $payload = $this->historyPayload($replay);

            return array_merge($payload, [
                'success' => false,
                'message' => $payload['error'] !== '' ? $payload['error'] : $error->getMessage(),
                'replay_prompt_result_id' => (int) $replay->getKey(),
            ]);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function sourceWritingContract(array $snapshot): ?string
    {
        $variables = is_array($snapshot['variables'] ?? null) ? $snapshot['variables'] : [];

        return \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::fromVariables(
            array_merge($variables, [
                \Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::VARIABLE
                    => $snapshot[\Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::VARIABLE]
                        ?? ($variables[\Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract::VARIABLE] ?? null),
            ]),
        );
    }

    /** @return list<array<string, mixed>> */
    public function history(
        SeoArticle $article,
        int $sourcePromptResultId,
        int $userId,
        array $accessibleProjectIds,
    ): array
    {
        if (! $this->ownership->isOwned((int) $article->getKey(), $sourcePromptResultId, $accessibleProjectIds)) {
            return [];
        }

        return PromptResult::query()
            ->where('stage', 'prompt_replay')
            ->where('user_id', $userId)
            ->where('input_snapshot->source_prompt_result_id', $sourcePromptResultId)
            ->latest('id')
            ->limit(20)
            ->with('routingAttempts')
            ->get()
            ->map(fn (PromptResult $result): array => $this->historyPayload($result))
            ->all();
    }

    /** @return array<string, mixed> */
    private function historyPayload(PromptResult $result): array
    {
        $snapshot = is_array($result->input_snapshot) ? $result->input_snapshot : [];
        $attempt = $result->routingAttempts
            ->where('attempted', true)
            ->sortByDesc('sequence')
            ->first();
        $raw = is_array($attempt?->raw) ? $attempt->raw : [];
        $attemptUsage = is_array($attempt?->token_usage) ? $attempt->token_usage : [];
        $safeError = trim((string) (
            $raw['fallback_reason']
            ?? $raw['safe_message']
            ?? $result->error_message
            ?? ''
        ));
        $rawOutput = (string) (
            $raw['raw_output']
            ?? $raw['rejected_output']
            ?? $raw['provider_output']
            ?? ''
        );

        return [
            'id' => (int) $result->getKey(),
            'status' => (string) $result->status,
            'output' => (string) ($result->output_text ?? ''),
            'error' => $safeError,
            'selected_model' => (string) ($snapshot['selected_model'] ?? ('#'.(string) ($snapshot['preferred_model_id'] ?? ''))),
            'selected_connection' => (string) ($snapshot['selected_connection'] ?? ''),
            'model' => (string) ($attempt?->provider_model ?? $snapshot['actual_model'] ?? ''),
            'provider' => (string) ($attempt?->provider ?? $snapshot['actual_provider'] ?? ''),
            'connection' => (string) ($attempt?->connection_name ?? $snapshot['selected_connection'] ?? ''),
            'failure_stage' => (string) ($raw['failure_stage'] ?? ''),
            'error_code' => (string) ($raw['provider_error_code'] ?? $attempt?->failure_code ?? ''),
            'http_status' => $attempt?->http_status,
            'request_sent' => $raw['request_sent'] ?? null,
            'response_received' => $raw['response_received'] ?? null,
            'latency_ms' => (int) ($attempt?->duration_ms ?? $snapshot['latency_ms'] ?? 0),
            'token_usage' => $attemptUsage !== [] ? $attemptUsage : (is_array($result->token_usage) ? $result->token_usage : []),
            'raw_output' => $rawOutput,
            'incomplete' => (string) $result->status === 'incomplete',
            'finish_reason' => (string) ($attemptUsage['finish_reason'] ?? $result->token_usage['finish_reason'] ?? ''),
            'provider_terminal_reason' => (string) ($attemptUsage['provider_terminal_reason'] ?? $result->token_usage['provider_terminal_reason'] ?? ''),
            'completion_tokens' => (int) ($attemptUsage['completion_tokens'] ?? $result->token_usage['completion_tokens'] ?? 0),
            'reasoning_tokens' => (int) ($attemptUsage['completion_tokens_details']['reasoning_tokens'] ?? $result->token_usage['completion_tokens_details']['reasoning_tokens'] ?? 0),
            'cost' => $attemptUsage['cost'] ?? $result->token_usage['cost'] ?? null,
            'envelope' => is_array($snapshot['replay_envelope'] ?? null) ? $snapshot['replay_envelope'] : [],
            'created_at' => optional($result->created_at)->format('d/m/Y H:i:s'),
        ];
    }

    /** @return array<string, mixed> */
    private function sourceEnvelopeBootstrap(PromptResult $source): array
    {
        $usage = is_array($source->token_usage) ? $source->token_usage : [];
        $envelope = is_array($usage['execution_envelope'] ?? null) ? $usage['execution_envelope'] : [];
        $exact = $envelope !== [] && is_array($envelope['messages'] ?? null);
        $promptAuthority = $this->replayPromptAuthority($source);
        $promptAvailable = trim((string) ($promptAuthority['prompt'] ?? '')) !== '';

        return [
            'source_envelope' => $envelope,
            'source_envelope_exact' => $exact,
            'source_envelope_warning' => $exact
                ? null
                : 'Execution nguồn là legacy hoặc thiếu provider envelope; Replay chỉ có thể reconstruction một phần.',
            'source_prompt_available' => $promptAvailable,
            'source_prompt_exact' => (bool) ($promptAuthority['exact_execution_prompt'] ?? false),
            'source_prompt_source' => (string) ($promptAuthority['prompt_source'] ?? ''),
            'source_prompt_warning' => $promptAvailable
                ? ($promptAuthority['warning'] ?? null)
                : 'Execution nguồn không còn đủ dữ liệu để reconstruction prompt.',
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function executionOptions(
        PromptResult $source,
        string $compiledPrompt,
        SeoAiModel $model,
        array $settings,
    ): array {
        $usage = is_array($source->token_usage) ? $source->token_usage : [];
        $sourceEnvelope = is_array($usage['execution_envelope'] ?? null) ? $usage['execution_envelope'] : [];
        $supported = self::supportedParameters($model);
        $mode = strtolower(trim((string) ($settings['mode'] ?? 'source')));
        $mode = $mode === 'custom' ? 'custom' : 'source';
        $options = [];
        $differences = [];
        $sourceExact = $sourceEnvelope !== [] && is_array($sourceEnvelope['messages'] ?? null);
        $sourceSnapshot = is_array($source->input_snapshot) ? $source->input_snapshot : [];
        $promptUnchanged = hash_equals(
            (string) ($sourceSnapshot['compiled_prompt_hash'] ?? hash('sha256', (string) ($sourceSnapshot['compiled_prompt'] ?? ''))),
            hash('sha256', $compiledPrompt),
        );

        if ($sourceExact && $promptUnchanged) {
            $options['messages'] = $sourceEnvelope['messages'];
        } else {
            $options['messages'] = [['role' => 'user', 'content' => $compiledPrompt]];
            $differences[] = $sourceExact
                ? 'Prompt đã chỉnh sửa; message content được reconstruction thành một user message.'
                : 'Source execution thiếu message envelope; dùng một user message từ compiled prompt.';
        }

        $parameters = is_array($sourceEnvelope['parameters'] ?? null) ? $sourceEnvelope['parameters'] : [];
        $sourceProvider = trim((string) ($sourceEnvelope['provider'] ?? ''));
        $targetProvider = trim((string) ($model->apiConnection?->provider ?? ''));
        if ($sourceProvider !== '' && $targetProvider !== '' && $sourceProvider !== $targetProvider) {
            $differences[] = "Provider thay đổi {$sourceProvider} → {$targetProvider}; request mapping không thể exact.";
        }
        $sourceTransport = trim((string) ($sourceEnvelope['transport'] ?? ''));
        if ($sourceTransport !== '' && $sourceTransport !== 'interactive') {
            $differences[] = "Source transport là {$sourceTransport}; Prompt Replay vẫn thực thi đồng bộ bằng interactive transport.";
        }
        $sourceOutputKey = null;
        foreach (['max_completion_tokens', 'max_tokens'] as $key) {
            if (($parameters[$key]['sent'] ?? false) === true) {
                $sourceOutputKey = $key;
                break;
            }
        }
        if ($sourceOutputKey !== null && in_array($sourceOutputKey, $supported, true)) {
            $options['max_output'] = max(1, (int) ($parameters[$sourceOutputKey]['value'] ?? 0));
            $options['output_token_parameter'] = $sourceOutputKey;
        } elseif ($sourceOutputKey === null) {
            $options['omit_application_output_ceiling'] = true;
        } else {
            $differences[] = "Model đích không hỗ trợ {$sourceOutputKey}; output ceiling nguồn không được gửi.";
            $options['omit_application_output_ceiling'] = true;
        }

        foreach (['temperature', 'reasoning_effort', 'reasoning', 'include_reasoning'] as $key) {
            if (($parameters[$key]['sent'] ?? false) !== true) {
                continue;
            }
            if (in_array($key, $supported, true)) {
                $options[$key] = $parameters[$key]['value'] ?? null;
            } else {
                $differences[] = "Model đích không hỗ trợ {$key}; tham số nguồn bị bỏ qua.";
            }
        }

        if ($mode === 'custom') {
            if (isset($settings['output_tokens']) && is_numeric($settings['output_tokens'])) {
                $outputKey = in_array('max_completion_tokens', $supported, true)
                    ? 'max_completion_tokens'
                    : (in_array('max_tokens', $supported, true) ? 'max_tokens' : null);
                if ($outputKey !== null) {
                    unset($options['omit_application_output_ceiling']);
                    $options['max_output'] = max(1, (int) $settings['output_tokens']);
                    $options['output_token_parameter'] = $outputKey;
                } else {
                    $differences[] = 'Model đích không hỗ trợ output token override.';
                }
            }
            if (isset($settings['temperature']) && is_numeric($settings['temperature'])) {
                if (in_array('temperature', $supported, true)) {
                    $options['temperature'] = (float) $settings['temperature'];
                } else {
                    $differences[] = 'Model đích không hỗ trợ temperature.';
                }
            }
            $effort = trim((string) ($settings['reasoning_effort'] ?? ''));
            if ($effort !== '') {
                if (in_array('reasoning_effort', $supported, true)) {
                    $options['reasoning_effort'] = $effort;
                } elseif (in_array('reasoning', $supported, true)) {
                    $options['reasoning'] = ['effort' => $effort];
                } else {
                    $differences[] = 'Model đích không hỗ trợ reasoning effort.';
                }
            }
            if (isset($settings['reasoning_budget']) && is_numeric($settings['reasoning_budget'])) {
                if (in_array('reasoning', $supported, true)) {
                    $reasoning = is_array($options['reasoning'] ?? null) ? $options['reasoning'] : [];
                    $reasoning['max_tokens'] = max(0, (int) $settings['reasoning_budget']);
                    $options['reasoning'] = $reasoning;
                } else {
                    $differences[] = 'Model đích không hỗ trợ reasoning budget.';
                }
            }
        }

        return [$options, [
            'mode' => $mode,
            'source_exact' => $sourceExact && $promptUnchanged && $differences === [],
            'partial_reconstruction' => ! ($sourceExact && $promptUnchanged && $differences === []),
            'differences' => $differences,
            'supported_parameters' => $supported,
            'effective_options' => array_intersect_key($options, array_flip([
                'max_output', 'output_token_parameter', 'temperature', 'reasoning_effort',
                'reasoning', 'include_reasoning', 'omit_application_output_ceiling',
            ])),
        ]];
    }

    /** @return list<string> */
    private static function supportedParameters(SeoAiModel $model): array
    {
        $capabilities = is_array($model->capabilities) ? $model->capabilities : [];
        $parameters = $capabilities['provider_metadata']['supported_parameters'] ?? [];

        return is_array($parameters)
            ? array_values(array_unique(array_filter(array_map('strval', $parameters))))
            : [];
    }

    /** @return array{prompt: string, prompt_source: string, exact_execution_prompt: bool, warning: ?string} */
    private function replayPromptAuthority(PromptResult $source): array
    {
        try {
            $resolved = ArticleAiCallRawDetailService::resolvePromptAuthority($source);

            return [
                'prompt' => (string) ($resolved['prompt'] ?? ''),
                'prompt_source' => (string) ($resolved['prompt_source'] ?? ''),
                'exact_execution_prompt' => (bool) ($resolved['exact_execution_prompt'] ?? false),
                'warning' => isset($resolved['warning']) ? (string) $resolved['warning'] : null,
            ];
        } catch (\Throwable) {
            return [
                'prompt' => '',
                'prompt_source' => '',
                'exact_execution_prompt' => false,
                'warning' => 'Execution nguồn không còn đủ dữ liệu để reconstruction prompt.',
            ];
        }
    }

    /** @param array<string, mixed> $usage */
    private function isIncompleteUsage(array $usage): bool
    {
        $terminalReason = strtolower(trim((string) ($usage['provider_terminal_reason'] ?? '')));
        $finishReason = strtolower(trim((string) ($usage['finish_reason'] ?? '')));

        return $terminalReason === 'output_truncated'
            || in_array($finishReason, ['length', 'max_tokens', 'max_completion_tokens'], true);
    }

    private function isModelCapabilityEligible(SeoAiModel $model, int $ownerId, AiExecutionProfile $profile): bool
    {
        $connection = $model->apiConnection;

        return $model->status === SeoAiModel::STATUS_ACTIVE
            && $connection instanceof ApiConnection
            && $connection->status === 'active'
            && ((int) $connection->user_id === $ownerId || (bool) $connection->is_global)
            && $this->capabilities->satisfiesAll(
                $connection,
                (string) $model->raw_model_name,
                $profile->requiredCapabilityKeys(),
            );
    }

    private function routingContext(
        int $ownerId,
        AiExecutionProfile $profile,
        AiRoutingPolicy $policy,
        ?int $modelId = null,
        ?int $connectionId = null,
    ): AiRoutingContext {
        return new AiRoutingContext(
            userId: $ownerId,
            allowLegacyFallback: false,
            preferredModelId: $modelId,
            requirePreferredModel: $modelId !== null,
            hookKey: self::HOOK_KEY,
            freeOnly: $policy === AiRoutingPolicy::FreeOnly,
            canonicalPromptKey: self::HOOK_KEY,
            promptTaskType: 'prompt_replay',
            modelArea: $profile->value,
            maxAiAttempts: 1,
            maxFreeAttempts: 1,
            routingDecisionSource: 'ai_history_prompt_replay',
            routingPolicy: $policy,
            routingPolicyRequested: $policy,
            routingPolicyEffective: $policy,
            explicitConnectionId: $connectionId,
        );
    }

    private function profileFor(PromptResult $source): AiExecutionProfile
    {
        $snapshot = is_array($source->input_snapshot) ? $source->input_snapshot : [];
        $usage = is_array($source->token_usage) ? $source->token_usage : [];
        $envelope = is_array($usage['execution_envelope'] ?? null) ? $usage['execution_envelope'] : [];

        return AiExecutionProfile::tryFrom(trim((string) ($envelope['execution_profile'] ?? $snapshot['model_area'] ?? '')))
            ?? AiExecutionProfile::TextLongform;
    }

    /** @return array{models: list<array{id: int, label: string}>, message: string, counts: array<string, int>} */
    private function emptySelection(string $message): array
    {
        return [
            'models' => [],
            'message' => $message,
            'counts' => [
                'accessible_active_connections' => 0,
                'active_models' => 0,
                'eligible_models' => 0,
                'registry_capability_models' => 0,
            ],
        ];
    }
}
