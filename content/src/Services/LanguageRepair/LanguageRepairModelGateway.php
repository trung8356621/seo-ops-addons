<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\DataTransfer\AiRoutingContext;
use Omnichannel\Addons\AiPrompt\DataTransfer\PromptExecutionResult;
use Omnichannel\Addons\AiPrompt\Exceptions\AiRoutesExhaustedException;
use Omnichannel\Addons\AiPrompt\Models\AiRoutingTarget;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\EffectiveAiRoutingPolicyResolver;
use Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor;
use Omnichannel\Addons\AiPrompt\Services\PromptExecutionProfileResolver;
use Omnichannel\Addons\AiPrompt\Support\AiCandidateCostClass;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;

/**
 * The only BLR model boundary: one compiled prompt per batch through the shared interactive
 * executor (AI Routing, failover, health, cost policy) with a PromptResult history row.
 * The batch routing owner (resolved from stored issue context) is passed explicitly: the history
 * prompt is owned by that user and the routing context carries the same userId, so the canonical
 * owner resolver never falls back to the acting CLI/web user.
 * Tests replace this class in the container; nothing else in BLR talks to a provider.
 */
class LanguageRepairModelGateway
{
    public function __construct(private readonly InteractivePromptExecutor $executor) {}

    public function routingPolicy(): AiRoutingPolicy
    {
        return AiRoutingPolicy::tryFromMixed(config('language-repair.routing_policy', 'free_only'))
            ?? AiRoutingPolicy::FreeOnly;
    }

    /**
     * @param  array{batch_id: int, site_id: int|null, issue_ids: list<int>, routing_owner_id: int}  $context
     * @return array{text: string, prompt_result_id: int|null, execution: array<string, mixed>}
     *
     * @throws LanguageRepairModelException
     */
    public function complete(string $compiledPrompt, array $context): array
    {
        $ownerId = (int) ($context['routing_owner_id'] ?? 0);
        if ($ownerId <= 0) {
            throw new LanguageRepairModelException('routing_owner_missing');
        }
        $policy = $this->routingPolicy();
        $prompt = $this->ensurePrompt($ownerId);
        $historyId = $this->openHistory($context, $policy, $prompt);
        $budget = max(256, min(LanguageRepairOutputBudget::CAP, (int) ($context['output_budget'] ?? 2048)));
        $options = $this->requestOptions($budget, $historyId);

        try {
            $result = $this->executor->executeCompiled(
                $compiledPrompt,
                LanguageRepairPromptBuilder::HOOK_KEY,
                null,
                $policy,
                $prompt,
                $options,
                $this->routingContext($ownerId, $context),
            );
        } catch (AiRoutesExhaustedException $exception) {
            $this->closeHistory($historyId, null, 'failed', 'routes_exhausted');
            throw new LanguageRepairModelException('no_model_available', $historyId, $exception);
        } catch (\Throwable $exception) {
            $this->closeHistory($historyId, null, 'failed', $exception::class);
            throw new LanguageRepairModelException('model_call_failed', $historyId, $exception);
        }

        if ($policy === AiRoutingPolicy::FreeOnly
            && ($result->routingPolicyEffective !== AiRoutingPolicy::FreeOnly
                || ($result->candidate !== null && ! $result->candidate->isFree))) {
            $this->closeHistory($historyId, $result, 'failed', 'paid_route_blocked');
            throw new LanguageRepairModelException('paid_route_blocked', $historyId);
        }

        if (trim((string) $result->text) === '') {
            $this->closeHistory($historyId, $result, 'failed', 'empty_output');
            throw new LanguageRepairModelException('empty_output', $historyId);
        }

        $this->closeHistory($historyId, $result, 'completed');

        return [
            'text' => (string) $result->text,
            'prompt_result_id' => $historyId,
            'execution' => [
                'output_budget' => $budget,
                'usage' => is_array($result->usage) ? array_intersect_key($result->usage, array_flip([
                    'prompt_tokens', 'completion_tokens', 'total_tokens', 'input_tokens', 'output_tokens',
                    'reasoning_tokens', 'completion_tokens_details', 'finish_reason', 'resolved_model',
                ])) : null,
                'routing_owner_id' => $ownerId,
                'routing_policy' => $result->routingPolicyEffective->value,
                'provider' => $result->candidate?->provider,
                'model' => $result->candidate?->model,
                'is_free' => $result->candidate?->isFree,
            ],
        ];
    }

    /**
     * BLR executor options: per-call output budget (payload + reasoning headroom) and an opt-in
     * reasoning control the executor applies only to candidates that support it.
     *
     * @return array<string, mixed>
     */
    public function requestOptions(int $budget, ?int $historyId): array
    {
        $options = [
            'max_output' => $budget,
            'desired_output_tokens' => $budget,
        ];
        $reasoning = config('language-repair.candidate_reasoning', ['enabled' => false]);
        if (is_array($reasoning) && $reasoning !== []) {
            $options[\Omnichannel\Addons\AiPrompt\Support\CandidateReasoningControl::OPTION] = $reasoning;
        }
        if ($historyId !== null) {
            $options['prompt_result_id'] = $historyId;
        }

        return $options;
    }

    /**
     * Read-only view of what a dispatch for this owner would use (no provider call, no writes).
     *
     * @return array<string, mixed>
     */
    public function routingPreview(int $ownerId): array
    {
        $policy = $this->routingPolicy();
        $profile = (new PromptExecutionProfileResolver())->resolve(null, LanguageRepairPromptBuilder::HOOK_KEY);
        $resolution = (new EffectiveAiRoutingPolicyResolver())->resolve(
            null,
            LanguageRepairPromptBuilder::HOOK_KEY,
            $policy,
            $this->routingContext($ownerId, []),
            [],
        );
        $effective = $resolution['effective'];
        $targets = [];
        $targetRows = AiRoutingTarget::query()->with(['apiConnection', 'seoAiModel'])
            ->where('user_id', $ownerId)
            ->where('profile_key', $profile->value)
            ->where('enabled', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();
        foreach ($targetRows as $target) {
            $free = $target->seoAiModel !== null && AiCandidateCostClass::fromModel($target->seoAiModel)->isFree();
            if ($effective === AiRoutingPolicy::FreeOnly && ! $free) {
                continue;
            }
            $targets[] = [
                'priority' => (int) $target->priority,
                'connection' => (string) ($target->apiConnection?->name ?? ''),
                'model' => (string) ($target->seoAiModel?->raw_model_name ?? $target->model_key),
                'free' => $free,
            ];
        }

        $limits = app(\Omnichannel\Addons\AiPrompt\Services\AiResilienceSettingsService::class)->get($ownerId);

        return [
            'routing_owner_id' => $ownerId,
            'execution_profile' => $profile->value,
            'routing_policy_requested' => $resolution['requested']->value,
            'routing_policy_effective' => $effective->value,
            'global_free_only' => (bool) $resolution['global_free_only'],
            'runtime_limits' => [
                'max_ai_attempts' => (int) ($limits['max_ai_attempts'] ?? 0),
                'max_free_attempts' => (int) ($limits['max_free_attempts'] ?? 0),
            ],
            'configured_targets' => [
                'source' => 'AI Center targets of the routing owner (configuration only)',
                'enabled_total' => $targetRows->count(),
                'matching_policy_in_priority_order' => $targets,
            ],
            'runtime_candidates' => 'NOT KNOWN BEFORE DISPATCH: the router expands provider free pools and '
                .'applies catalog eligibility, health, cooldown, circuit and the attempt budgets above. '
                .'Actual candidates are reported as actual_attempts after a real dispatch.',
        ];
    }

    /**
     * Actual routing attempts the executor recorded for one PromptResult (read-only).
     *
     * @return list<array<string, mixed>>
     */
    public function actualAttempts(?int $promptResultId): array
    {
        if ($promptResultId === null || $promptResultId <= 0) {
            return [];
        }

        return \Omnichannel\Addons\AiPrompt\Models\PromptResultRoutingAttempt::query()
            ->where('prompt_result_id', $promptResultId)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->map(static fn ($row): array => [
                'sequence' => (int) $row->sequence,
                'provider' => (string) $row->provider,
                'model' => (string) $row->provider_model,
                'cost_class' => (string) $row->cost_class,
                'state' => (string) $row->state,
                'skip_reason' => $row->skip_reason,
                'http_status' => $row->http_status,
                'failure_code' => $row->failure_code,
                'input_tokens' => $row->input_tokens,
                'output_tokens' => $row->output_tokens,
                'duration_ms' => $row->duration_ms,
            ])
            ->all();
    }

    /** @param array<string, mixed> $context */
    private function routingContext(int $ownerId, array $context): AiRoutingContext
    {
        return new AiRoutingContext(
            userId: $ownerId,
            allowLegacyFallback: false,
            hookKey: LanguageRepairPromptBuilder::HOOK_KEY,
            canonicalPromptKey: LanguageRepairPromptBuilder::HOOK_KEY,
            promptTaskType: 'interactive_text',
            correlationId: isset($context['batch_id']) ? 'language-repair-batch:'.$context['batch_id'] : null,
        );
    }

    /** @param array{batch_id: int, site_id: int|null, issue_ids: list<int>, routing_owner_id: int} $context */
    private function openHistory(array $context, AiRoutingPolicy $policy, SeoPrompt $prompt): ?int
    {
        try {
            return (int) PromptResult::query()->create([
                'prompt_id' => (int) $prompt->getKey(),
                'user_id' => (int) $context['routing_owner_id'],
                'site_id' => (int) ($context['site_id'] ?? 0),
                'status' => 'running',
                'canonical_prompt_key' => LanguageRepairPromptBuilder::HOOK_KEY,
                'stage' => LanguageRepairPromptBuilder::HOOK_KEY,
                'correlation_id' => 'language-repair-batch:'.$context['batch_id'],
                'input_snapshot' => [
                    'hook_key' => LanguageRepairPromptBuilder::HOOK_KEY,
                    'prompt_version' => LanguageRepairPromptBuilder::HOOK_VERSION,
                    'language_repair_batch_id' => $context['batch_id'],
                    'issue_ids' => $context['issue_ids'],
                    'routing_policy_requested' => $policy->value,
                    'routing_owner_id' => (int) $context['routing_owner_id'],
                ],
                'started_at' => now(),
            ])->getKey();
        } catch (\Throwable $exception) {
            Log::warning('language_repair.history_persist_failed', ['error_type' => $exception::class]);

            return null;
        }
    }

    private function closeHistory(?int $id, ?PromptExecutionResult $result, string $status, ?string $error = null): void
    {
        if ($id === null) {
            return;
        }
        try {
            $row = PromptResult::query()->find($id);
            if ($row === null) {
                return;
            }
            $snapshot = is_array($row->input_snapshot) ? $row->input_snapshot : [];
            if ($result !== null) {
                $snapshot['routing_policy'] = $result->routingPolicyEffective->value;
                $snapshot['provider'] = $result->candidate?->provider;
                $snapshot['candidate_model'] = $result->candidate?->model;
                $snapshot['is_free_candidate'] = $result->candidate?->isFree;
            }
            $row->status = $status;
            $row->output_text = $result !== null ? $result->text : null;
            $row->token_usage = $result !== null && is_array($result->usage) ? $result->usage : null;
            $row->error_message = $error;
            $row->input_snapshot = $snapshot;
            $row->finished_at = now();
            $row->save();
        } catch (\Throwable $exception) {
            Log::warning('language_repair.history_persist_failed', ['error_type' => $exception::class]);
        }
    }

    /** History parent per routing owner: its user_id is what the canonical owner resolver reads. */
    private function ensurePrompt(int $ownerId): SeoPrompt
    {
        $existing = SeoPrompt::query()
            ->where('hook_key', LanguageRepairPromptBuilder::HOOK_KEY)
            ->where('user_id', $ownerId)
            ->orderBy('id')
            ->first();
        if ($existing instanceof SeoPrompt) {
            return $existing;
        }
        $prompt = new SeoPrompt();
        $prompt->fill([
            'name' => 'Batch Language Repair',
            'title' => 'Batch Language Repair',
            'markdown_content' => 'Hook article.language.repair. Body is compiled from the versioned hook JSON.',
            'description' => 'Persistent history parent for BLR repair batches (one per AI routing owner).',
            'hook_key' => LanguageRepairPromptBuilder::HOOK_KEY,
            'hook_version' => LanguageRepairPromptBuilder::HOOK_VERSION,
            'tools' => 'default',
            'is_active' => true,
            'user_id' => $ownerId,
            'settings' => ['is_system_default' => true, 'ownership' => 'language_repair_history'],
        ]);
        $prompt->save();

        return $prompt;
    }
}
