<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageIssue;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;

/**
 * Orchestrates BLR-B then BLR-C for eligible groups. Runs only from explicit operator
 * commands (never from the article generation path).
 *
 * Eligibility is decided once on the whole group (threshold, default 6, or forced). The selected
 * issues are then partitioned into request-sized batches (request_max_issues, default 5),
 * including a final remainder smaller than the threshold. Issues handled earlier in the same run
 * are excluded from later batches, so a released (failed) issue is never retried within a run.
 */
final class LanguageRepairRunner
{
    public function __construct(
        private readonly LanguageRepairQueueService $queue,
        private readonly LanguageRepairBatchService $batches,
        private readonly LanguageRepairApplyService $apply,
        private readonly LanguageRepairPromptBuilder $prompts,
        private readonly LanguageRepairRoutingOwnerResolver $owners,
    ) {}

    /**
     * @param  list<int>  $articleIds
     * @param  int|null  $maxBatches  stop after this many request batches per group (canary); null = all
     * @return list<array<string, mixed>>
     */
    public function run(
        ?int $siteId,
        ?string $language,
        array $articleIds,
        bool $force,
        bool $dryRun,
        bool $applyOutputs = true,
        ?int $maxBatches = null,
    ): array {
        $reports = [];
        foreach ($this->groups($siteId, $language) as $group) {
            $reports[] = $dryRun
                ? $this->dryRun($group, $force, $articleIds, $maxBatches)
                : $this->execute($group, $force, $articleIds, $applyOutputs, $maxBatches);
        }

        return $reports;
    }

    /** @return array<string, mixed> */
    public function applyStored(SeoArticleLanguageRepairBatch $batch): array
    {
        return $this->apply->applyBatch($batch);
    }

    /**
     * @param array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string} $group
     * @param list<int> $articleIds
     * @return array<string, mixed>
     */
    private function execute(array $group, bool $force, array $articleIds, bool $applyOutputs, ?int $maxBatches): array
    {
        $owner = $this->owners->resolve($group);
        if ($owner['owner_id'] === null) {
            return ['group' => $group, 'status' => 'routing_owner_unresolved', 'reason' => $owner['reason']];
        }
        $eligibility = $this->batches->eligibility($group, $force, $articleIds);
        if (! $eligibility['eligible']) {
            return ['group' => $group, 'status' => 'not_eligible', 'eligibility' => $eligibility];
        }
        $forced = $force && $eligibility['available'] < $this->queue->threshold();

        $gateway = app(LanguageRepairModelGateway::class);
        $handled = [];
        $batches = [];
        while ($maxBatches === null || count($batches) < $maxBatches) {
            $batch = $this->batches->claim($group, $forced, $articleIds, $handled, true);
            if ($batch === null) {
                break;
            }
            $claimedIds = $this->claimedIds($batch);
            $handled = array_values(array_unique(array_merge($handled, $claimedIds)));
            $items = $this->batches->prepare($batch);
            $dispatch = $this->batches->dispatch($batch, $items, $gateway);
            $applied = $applyOutputs && $dispatch['ready'] > 0 ? $this->apply->applyBatch($batch->fresh()) : null;
            $batches[] = [
                'batch_id' => (int) $batch->getKey(),
                'issue_ids' => $claimedIds,
                'items' => count($items),
                'dispatch' => $dispatch,
                'actual_attempts' => $gateway->actualAttempts(isset($dispatch['prompt_result_id']) ? (int) $dispatch['prompt_result_id'] : null),
                'apply' => $applied,
                'batch_status' => (string) $batch->fresh()?->status,
            ];
        }

        return [
            'group' => $group,
            'eligibility' => $eligibility,
            'request_max_issues' => $this->batches->maxIssuesPerBatch(),
            'batches' => $batches,
            'stopped' => $maxBatches !== null && count($batches) >= $maxBatches ? 'max_batches_reached' : 'group_exhausted',
            // Pending issues not yet handled in this run (released ones are excluded: no retry here).
            'remaining_unprocessed' => $this->batches->eligibility($group, true, $articleIds, $handled)['available'],
        ];
    }

    /**
     * Partition plan inside a rolled-back transaction: every batch is claimed, revalidated and
     * compiled exactly as a real run would, without a model call and without persisting state.
     *
     * @param array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string} $group
     * @param list<int> $articleIds
     * @return array<string, mixed>
     */
    private function dryRun(array $group, bool $force, array $articleIds, ?int $maxBatches): array
    {
        $connection = DB::connection('omi_seo_ai');
        $connection->beginTransaction();
        try {
            $eligibility = $this->batches->eligibility($group, $force, $articleIds);
            if (! $eligibility['eligible']) {
                return ['group' => $group, 'status' => 'not_eligible', 'dry_run' => true, 'eligibility' => $eligibility];
            }
            $forced = $force && $eligibility['available'] < $this->queue->threshold();
            $owner = $this->owners->resolve($group);
            $handled = [];
            $plan = [];
            while ($maxBatches === null || count($plan) < $maxBatches) {
                $batch = $this->batches->claim($group, $forced, $articleIds, $handled, true);
                if ($batch === null) {
                    break;
                }
                $claimedIds = $this->claimedIds($batch);
                $handled = array_values(array_unique(array_merge($handled, $claimedIds)));
                $items = $this->batches->prepare($batch);
                $plan[] = [
                    'claimed' => (int) $batch->issue_count,
                    'items' => array_map(static fn (array $item): array => [
                        'issue_id' => $item['issue_id'],
                        'article_id' => $item['article_id'],
                        'locator' => $item['locator'],
                        'foreign_tokens' => $item['foreign_tokens'],
                    ], $items),
                    'output_budget' => LanguageRepairOutputBudget::forItems($items),
                    'prompt' => $items !== [] ? $this->prompts->compile($group['target_language'], $items) : null,
                ];
            }

            return [
                'group' => $group,
                'dry_run' => true,
                'eligibility' => $eligibility,
                'request_max_issues' => $this->batches->maxIssuesPerBatch(),
                'routing_owner' => $owner,
                'routing' => $owner['owner_id'] !== null
                    ? app(LanguageRepairModelGateway::class)->routingPreview((int) $owner['owner_id'])
                    : null,
                'batches' => $plan,
                // First batch at top level for quick inspection.
                'claimed' => $plan[0]['claimed'] ?? 0,
                'items' => $plan[0]['items'] ?? [],
                'prompt' => $plan[0]['prompt'] ?? null,
            ];
        } finally {
            $connection->rollBack();
        }
    }

    /** @return list<int> */
    private function claimedIds(SeoArticleLanguageRepairBatch $batch): array
    {
        return SeoArticleLanguageIssue::query()
            ->where('repair_batch_id', (int) $batch->getKey())
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /** @return list<array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string}> */
    private function groups(?int $siteId, ?string $language): array
    {
        $groups = [];
        foreach ($this->queue->pendingGroups() as $group) {
            if ($language !== null && $language !== '' && $group['target_language'] !== $language) {
                continue;
            }
            if ($siteId !== null && ! ($group['routing_owner_type'] === 'site' && $group['routing_owner_id'] === $siteId)) {
                continue;
            }
            $groups[] = [
                'target_language' => $group['target_language'],
                'routing_owner_type' => $group['routing_owner_type'],
                'routing_owner_id' => $group['routing_owner_id'],
                'security_scope' => $group['security_scope'],
            ];
        }

        return $groups;
    }
}
