<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\DataTransfer\PromptExecutionResult;
use Omnichannel\Addons\AiPrompt\Exceptions\AiRoutesExhaustedException;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\InteractivePromptExecutor;
use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;

/**
 * The only BLR model boundary: one compiled prompt per batch through the shared interactive
 * executor (AI Routing, failover, health, cost policy) with a PromptResult history row.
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
     * @param  array{batch_id: int, site_id: int|null, issue_ids: list<int>}  $context
     * @return array{text: string, prompt_result_id: int|null, execution: array<string, mixed>}
     *
     * @throws LanguageRepairModelException
     */
    public function complete(string $compiledPrompt, array $context): array
    {
        $policy = $this->routingPolicy();
        $historyId = $this->openHistory($context, $policy);

        try {
            $result = $this->executor->executeCompiled(
                $compiledPrompt,
                LanguageRepairPromptBuilder::HOOK_KEY,
                null,
                $policy,
                null,
                $historyId !== null ? ['prompt_result_id' => $historyId] : [],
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

        $this->closeHistory($historyId, $result, 'completed');

        return [
            'text' => (string) $result->text,
            'prompt_result_id' => $historyId,
            'execution' => [
                'routing_policy' => $result->routingPolicyEffective->value,
                'provider' => $result->candidate?->provider,
                'model' => $result->candidate?->model,
                'is_free' => $result->candidate?->isFree,
            ],
        ];
    }

    /** @param array{batch_id: int, site_id: int|null, issue_ids: list<int>} $context */
    private function openHistory(array $context, AiRoutingPolicy $policy): ?int
    {
        try {
            $promptId = $this->ensurePrompt();
            if ($promptId === null) {
                return null;
            }

            return (int) PromptResult::query()->create([
                'prompt_id' => $promptId,
                'user_id' => (int) (auth()->id() ?: 1),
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

    private function ensurePrompt(): ?int
    {
        $existing = SeoPrompt::query()->where('hook_key', LanguageRepairPromptBuilder::HOOK_KEY)->value('id');
        if ($existing !== null && (int) $existing > 0) {
            return (int) $existing;
        }
        $prompt = new SeoPrompt();
        $prompt->fill([
            'name' => 'Batch Language Repair',
            'title' => 'Batch Language Repair',
            'markdown_content' => 'Hook article.language.repair. Body is compiled from the versioned hook JSON.',
            'description' => 'Persistent history parent for BLR repair batches.',
            'hook_key' => LanguageRepairPromptBuilder::HOOK_KEY,
            'hook_version' => LanguageRepairPromptBuilder::HOOK_VERSION,
            'tools' => 'default',
            'is_active' => true,
            'user_id' => (int) (auth()->id() ?: 1),
            'settings' => ['is_system_default' => true, 'ownership' => 'language_repair_history'],
        ]);
        $prompt->save();

        return (int) $prompt->getKey();
    }
}
