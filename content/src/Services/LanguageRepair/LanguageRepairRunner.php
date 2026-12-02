<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;

/**
 * Orchestrates BLR-B then BLR-C for eligible groups. Runs only from explicit operator
 * commands (never from the article generation path).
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
     * @return list<array<string, mixed>>
     */
    public function run(?int $siteId, ?string $language, array $articleIds, bool $force, bool $dryRun, bool $applyOutputs = true): array
    {
        $reports = [];
        foreach ($this->groups($siteId, $language) as $group) {
            $reports[] = $dryRun
                ? $this->dryRun($group, $force, $articleIds)
                : $this->execute($group, $force, $articleIds, $applyOutputs);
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
    private function execute(array $group, bool $force, array $articleIds, bool $applyOutputs): array
    {
        $owner = $this->owners->resolve($group);
        if ($owner['owner_id'] === null) {
            return ['group' => $group, 'status' => 'routing_owner_unresolved', 'reason' => $owner['reason']];
        }
        $batch = $this->batches->claim($group, $force, $articleIds);
        if ($batch === null) {
            return ['group' => $group, 'status' => 'not_eligible'];
        }
        $items = $this->batches->prepare($batch);
        $gateway = app(LanguageRepairModelGateway::class);
        $dispatch = $this->batches->dispatch($batch, $items, $gateway);
        $applied = $applyOutputs && $dispatch['ready'] > 0 ? $this->apply->applyBatch($batch->fresh()) : null;

        return [
            'group' => $group,
            'batch_id' => (int) $batch->getKey(),
            'items' => count($items),
            'dispatch' => $dispatch,
            'actual_attempts' => $gateway->actualAttempts(isset($dispatch['prompt_result_id']) ? (int) $dispatch['prompt_result_id'] : null),
            'apply' => $applied,
            'batch_status' => (string) $batch->fresh()?->status,
        ];
    }

    /**
     * Claim + revalidate + compile inside a rolled-back transaction: shows exactly what would be
     * sent, without a model call and without persisting any state.
     *
     * @param array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string} $group
     * @param list<int> $articleIds
     * @return array<string, mixed>
     */
    private function dryRun(array $group, bool $force, array $articleIds): array
    {
        $connection = DB::connection('omi_seo_ai');
        $connection->beginTransaction();
        try {
            $batch = $this->batches->claim($group, $force, $articleIds);
            if ($batch === null) {
                return ['group' => $group, 'status' => 'not_eligible', 'dry_run' => true];
            }
            $items = $this->batches->prepare($batch);
            $owner = $this->owners->resolve($group);

            return [
                'group' => $group,
                'dry_run' => true,
                'routing_owner' => $owner,
                'routing' => $owner['owner_id'] !== null
                    ? app(LanguageRepairModelGateway::class)->routingPreview((int) $owner['owner_id'])
                    : null,
                'claimed' => (int) $batch->issue_count,
                'items' => array_map(static fn (array $item): array => [
                    'issue_id' => $item['issue_id'],
                    'article_id' => $item['article_id'],
                    'locator' => $item['locator'],
                    'foreign_tokens' => $item['foreign_tokens'],
                ], $items),
                'prompt' => $items !== [] ? $this->prompts->compile($group['target_language'], $items) : null,
            ];
        } finally {
            $connection->rollBack();
        }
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
