<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\ArticleAiHistory;

use App\Models\ApiConnection;
use Omnichannel\Addons\AiPrompt\DataTransfer\AiRoutingContext;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;
use Omnichannel\Addons\AiPrompt\Services\ArticlePromptResultOwnershipResolver;
use Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionProfile;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;
use Omnichannel\Addons\Content\Models\SeoArticle;

final class ArticlePromptReplayService
{
    public const HOOK_KEY = 'ai_history.prompt_replay';

    public function __construct(
        private readonly InteractivePromptExecutor $executor,
        private readonly ArticlePromptResultOwnershipResolver $ownership,
    ) {}

    /** @return list<array{id: int, label: string}> */
    public function modelOptions(int $userId): array
    {
        $connectionIds = ApiConnection::query()
            ->where('status', 'active')
            ->where(function ($query) use ($userId): void {
                $query->where('user_id', $userId)->orWhere('is_global', true);
            })
            ->pluck('id');

        if ($connectionIds->isEmpty()) {
            return [];
        }

        return SeoAiModel::query()
            ->with('apiConnection:id,name,provider')
            ->whereIn('api_connection_id', $connectionIds)
            ->where('status', SeoAiModel::STATUS_ACTIVE)
            ->orderBy('display_name')
            ->get(['id', 'api_connection_id', 'display_name', 'raw_model_name', 'capabilities'])
            ->filter(static function (SeoAiModel $model): bool {
                $capabilities = is_array($model->capabilities) ? $model->capabilities : [];

                return in_array('text.generate', $capabilities, true)
                    || in_array('text.reasoning', $capabilities, true);
            })
            ->map(static function (SeoAiModel $model): array {
                $name = trim((string) ($model->display_name ?: $model->raw_model_name));
                $connection = trim((string) ($model->apiConnection?->name ?? ''));

                return [
                    'id' => (int) $model->getKey(),
                    'label' => $connection !== '' ? $connection.' — '.$name : $name,
                ];
            })
            ->values()
            ->all();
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
    ): array {
        if (! $this->ownership->isOwned((int) $article->getKey(), $sourcePromptResultId, $accessibleProjectIds)) {
            return ['success' => false, 'message' => 'Không tìm thấy AI call này trong lịch sử bài viết.'];
        }

        $source = PromptResult::query()->find($sourcePromptResultId);
        $sourceSnapshot = is_array($source?->input_snapshot) ? $source->input_snapshot : [];
        if (! $source instanceof PromptResult || trim((string) ($sourceSnapshot['compiled_prompt'] ?? '')) === '') {
            return ['success' => false, 'message' => 'Execution này không có compiled prompt nguyên văn để test lại.'];
        }

        if (trim($compiledPrompt) === '') {
            return ['success' => false, 'message' => 'Prompt test không được để trống.'];
        }

        $model = SeoAiModel::query()->with('apiConnection')->find($modelId);
        if (! $model instanceof SeoAiModel || ! $this->isModelAccessible($model, $userId)) {
            return ['success' => false, 'message' => 'Model đã chọn không khả dụng.'];
        }

        $connectionId = (int) $model->api_connection_id;
        $profile = AiExecutionProfile::tryFrom(trim((string) ($sourceSnapshot['model_area'] ?? '')))
            ?? AiExecutionProfile::TextLongform;
        if ($profile->group() !== 'text') {
            return ['success' => false, 'message' => 'Prompt Replay chỉ hỗ trợ provider execution dạng text.'];
        }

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
                'preferred_model_id' => $modelId,
                'require_preferred_model' => true,
                'connection_id' => $connectionId,
                'allow_legacy_fallback' => false,
                'max_ai_attempts' => 1,
            ],
            'started_at' => now(),
        ]);

        try {
            $execution = $this->executor->executeCompiled(
                compiledPrompt: $compiledPrompt,
                hookKey: self::HOOK_KEY,
                profile: $profile,
                routingPolicy: AiRoutingPolicy::Normal,
                prompt: null,
                options: [],
                context: new AiRoutingContext(
                    userId: $userId,
                    allowLegacyFallback: false,
                    preferredModelId: $modelId,
                    requirePreferredModel: true,
                    hookKey: self::HOOK_KEY,
                    canonicalPromptKey: self::HOOK_KEY,
                    promptTaskType: 'prompt_replay',
                    modelArea: $profile->value,
                    maxAiAttempts: 1,
                    maxFreeAttempts: 1,
                    routingDecisionSource: 'ai_history_prompt_replay',
                    explicitConnectionId: $connectionId,
                ),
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
            $replay->update([
                'status' => 'completed',
                'output_text' => $execution->text,
                'token_usage' => $execution->usage,
                'input_snapshot' => $snapshot,
                'finished_at' => now(),
            ]);

            return [
                'success' => true,
                'replay_prompt_result_id' => (int) $replay->getKey(),
                'output' => $execution->text,
                'model' => trim((string) ($candidate?->model ?? $model->raw_model_name)),
                'provider' => trim((string) ($candidate?->provider ?? $model->apiConnection?->provider)),
                'token_usage' => $execution->usage ?? [],
                'latency_ms' => $latencyMs,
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

            return ['success' => false, 'message' => $error->getMessage(), 'replay_prompt_result_id' => (int) $replay->getKey()];
        }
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
            ->get()
            ->map(static function (PromptResult $result): array {
                $snapshot = is_array($result->input_snapshot) ? $result->input_snapshot : [];

                return [
                    'id' => (int) $result->getKey(),
                    'status' => (string) $result->status,
                    'output' => (string) ($result->output_text ?? ''),
                    'error' => (string) ($result->error_message ?? ''),
                    'model' => (string) ($snapshot['actual_model'] ?? ''),
                    'provider' => (string) ($snapshot['actual_provider'] ?? ''),
                    'latency_ms' => (int) ($snapshot['latency_ms'] ?? 0),
                    'token_usage' => is_array($result->token_usage) ? $result->token_usage : [],
                    'created_at' => optional($result->created_at)->format('d/m/Y H:i:s'),
                ];
            })
            ->all();
    }

    private function isModelAccessible(SeoAiModel $model, int $userId): bool
    {
        $connection = $model->apiConnection;

        return $model->status === SeoAiModel::STATUS_ACTIVE
            && $connection instanceof ApiConnection
            && $connection->status === 'active'
            && ((int) $connection->user_id === $userId || (bool) $connection->is_global);
    }
}
