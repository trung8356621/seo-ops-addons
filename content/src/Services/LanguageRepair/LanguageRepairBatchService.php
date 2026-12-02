<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageIssue;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;

/**
 * BLR-B: claim one eligible group, revalidate every block against the persisted article,
 * call the model once with only the affected blocks, and persist validated outputs.
 * Never writes article bodies (that is BLR-C).
 */
final class LanguageRepairBatchService
{
    private const CONNECTION = 'omi_seo_ai';

    public function __construct(
        private readonly LanguageRepairQueueService $queue,
        private readonly LanguageRepairPromptBuilder $prompts,
        private readonly LanguageRepairOutputValidator $validator,
        private readonly UnexpectedUnicodeScriptDetector $detector,
        private readonly LanguageRepairRoutingOwnerResolver $owners,
        private readonly ArticleTextBlockIndex $index = new ArticleTextBlockIndex(),
    ) {}

    /** Maximum issues sent in ONE model request (independent of the group eligibility threshold). */
    public function maxIssuesPerBatch(): int
    {
        return max(1, min(50, (int) config('language-repair.request_max_issues', 5)));
    }

    /**
     * Group eligibility on the whole pending set (threshold, default 6, or forced), evaluated once
     * per run before partitioning into request-sized batches.
     *
     * @param  array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string}  $group
     * @param  list<int>  $articleIds
     * @param  list<int>  $excludeIds
     * @return array{eligible: bool, available: int}
     */
    public function eligibility(array $group, bool $force = false, array $articleIds = [], array $excludeIds = []): array
    {
        $query = $this->groupQuery($group, $articleIds);
        if ($excludeIds !== []) {
            $query->whereNotIn('id', $excludeIds);
        }
        $available = $query->count();

        return ['eligible' => $available > 0 && $this->queue->isEligible($available, $force), 'available' => $available];
    }

    public function maxAttempts(): int
    {
        return max(1, (int) config('language-repair.max_attempts', 2));
    }

    /**
     * Claim up to request_max_issues pending high-confidence issues of exactly one group.
     * Without $eligibilityEstablished the group must hold ≥ threshold pending issues (within the
     * article filter) unless forced. A run that already established eligibility passes true so the
     * final remainder (< threshold) is still processed. $excludeIds keeps issues already handled in
     * this run (e.g. released after an infrastructure failure) out of later batches: no hidden retry.
     *
     * @param  array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string}  $group
     * @param  list<int>  $articleIds  optional canary filter
     * @param  list<int>  $excludeIds
     */
    public function claim(
        array $group,
        bool $force = false,
        array $articleIds = [],
        array $excludeIds = [],
        bool $eligibilityEstablished = false,
    ): ?SeoArticleLanguageRepairBatch {
        $lock = Cache::lock('content:language-repair:claim:'.$this->groupKey($group), 30);

        return $lock->block(10, function () use ($group, $force, $articleIds, $excludeIds, $eligibilityEstablished): ?SeoArticleLanguageRepairBatch {
            return DB::connection(self::CONNECTION)->transaction(function () use ($group, $force, $articleIds, $excludeIds, $eligibilityEstablished): ?SeoArticleLanguageRepairBatch {
                $pending = $this->groupQuery($group, $articleIds);
                $available = (clone $pending)->count();
                if ($available === 0 || (! $eligibilityEstablished && ! $this->queue->isEligible($available, $force))) {
                    return null;
                }
                if ($excludeIds !== []) {
                    $pending->whereNotIn('id', $excludeIds);
                }

                $ids = (clone $pending)
                    ->orderBy('article_id')
                    ->orderBy('id')
                    ->limit($this->maxIssuesPerBatch())
                    ->lockForUpdate()
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();
                if ($ids === []) {
                    return null;
                }

                $batch = SeoArticleLanguageRepairBatch::query()->create([
                    'target_language' => $group['target_language'],
                    'routing_owner_type' => $group['routing_owner_type'],
                    'routing_owner_id' => $group['routing_owner_id'],
                    'security_scope' => $group['security_scope'],
                    'status' => LanguageRepairStatus::BATCH_CLAIMED,
                    'issue_count' => count($ids),
                    'forced' => $force && $available < $this->queue->threshold(),
                    'started_at' => now(),
                ]);

                $claimed = SeoArticleLanguageIssue::query()
                    ->whereIn('id', $ids)
                    ->where('status', LanguageRepairStatus::ISSUE_PENDING)
                    ->whereNull('repair_batch_id')
                    ->update([
                        'status' => LanguageRepairStatus::ISSUE_CLAIMED,
                        'repair_batch_id' => (int) $batch->getKey(),
                        'lock_version' => DB::raw('lock_version + 1'),
                        'updated_at' => now(),
                    ]);
                if ($claimed !== count($ids)) {
                    throw new \RuntimeException('language_repair_claim_race');
                }

                return $batch;
            });
        });
    }

    /**
     * Revalidate claimed issues against the current persisted article and build model items.
     * Changed blocks become `stale`; policy-blocked articles are released back to `pending`.
     *
     * @return list<array{issue_id: int, article_id: int, text: string, foreign_tokens: list<string>, section_heading: string, article_title: string, locator: string, target_language: string, protected_terms: list<string>}>
     */
    public function prepare(SeoArticleLanguageRepairBatch $batch): array
    {
        $items = [];
        $issues = $this->issuesIn($batch, LanguageRepairStatus::ISSUE_CLAIMED);
        foreach ($issues->groupBy('article_id') as $articleId => $articleIssues) {
            $article = SeoArticle::query()->find((int) $articleId);
            $deferReason = $this->policyBlocker($article);
            if ($deferReason !== null) {
                $this->release($articleIssues->all(), $deferReason);

                continue;
            }
            $blocks = $this->index->blocks((string) ($article->body ?? ''));
            $title = (string) ($article->title ?? '');
            foreach ($articleIssues as $issue) {
                $block = $this->matchBlock($blocks, $issue);
                $tokens = $block !== null
                    ? $this->detector->detect($block['text'], (string) $issue->target_language, [], [$title])
                    : [];
                if ($block === null || $tokens === []) {
                    $this->markStale($issue, $block === null ? 'source_block_changed' : 'no_longer_contaminated');

                    continue;
                }
                $items[] = [
                    'issue_id' => (int) $issue->getKey(),
                    'article_id' => (int) $articleId,
                    'text' => $block['text'],
                    'foreign_tokens' => array_values(array_unique(array_column($tokens, 'token'))),
                    'section_heading' => $block['heading'],
                    'article_title' => $title,
                    'locator' => $block['locator'],
                    'target_language' => (string) $issue->target_language,
                    'protected_terms' => [$title],
                ];
            }
        }

        return $items;
    }

    /**
     * One model call for the batch; persist each validated output before any article write.
     *
     * @param  list<array<string, mixed>>  $items  from prepare()
     * @return array{status: string, ready: int, rejected: int, retry: int}
     */
    public function dispatch(SeoArticleLanguageRepairBatch $batch, array $items, LanguageRepairModelGateway $gateway): array
    {
        if ($items === []) {
            $this->finishBatch($batch, LanguageRepairStatus::BATCH_SKIPPED, 'no_items_after_revalidation');

            return ['status' => LanguageRepairStatus::BATCH_SKIPPED, 'ready' => 0, 'rejected' => 0, 'retry' => 0];
        }

        // Resolve the AI routing owner from the batch's stored routing context BEFORE dispatch.
        // Unresolvable owner: no model call, issues return to pending with no attempt consumed.
        $owner = $this->owners->resolve([
            'routing_owner_type' => (string) $batch->routing_owner_type,
            'routing_owner_id' => $batch->routing_owner_id !== null ? (int) $batch->routing_owner_id : null,
        ]);
        if ($owner['owner_id'] === null) {
            $this->releaseItems($items, 'routing_owner_unresolved');
            $this->finishBatch($batch, LanguageRepairStatus::BATCH_FAILED, 'routing_owner_unresolved:'.$owner['reason']);

            return ['status' => LanguageRepairStatus::BATCH_FAILED, 'ready' => 0, 'rejected' => 0, 'retry' => count($items), 'reason' => 'routing_owner_unresolved'];
        }

        $prompt = $this->prompts->compile((string) $batch->target_language, $items);
        $batch->forceFill(['status' => LanguageRepairStatus::BATCH_DISPATCHED])->save();

        try {
            $response = $gateway->complete($prompt, [
                'batch_id' => (int) $batch->getKey(),
                'site_id' => $batch->routing_owner_type === 'site' ? $batch->routing_owner_id : null,
                'issue_ids' => array_column($items, 'issue_id'),
                'routing_owner_id' => (int) $owner['owner_id'],
                'output_budget' => LanguageRepairOutputBudget::forItems($items),
            ]);
        } catch (LanguageRepairModelException $exception) {
            if ($exception->failureCode === 'routing_owner_missing') {
                $this->releaseItems($items, 'routing_owner_missing');
                $this->finishBatch($batch, LanguageRepairStatus::BATCH_FAILED, 'routing_owner_missing');

                return ['status' => LanguageRepairStatus::BATCH_FAILED, 'ready' => 0, 'rejected' => 0, 'retry' => count($items), 'reason' => 'routing_owner_missing'];
            }
            // Infrastructure failure (no model, provider error/timeout/rate limit, empty output, routes
            // exhausted): never consumes a repair validation attempt; history is kept on each issue.
            $batch->forceFill(['prompt_result_id' => $exception->promptResultId])->save();
            $this->recordInfrastructureFailure($items, $exception->failureCode, $exception->promptResultId, (int) $batch->getKey());
            $this->finishBatch($batch, LanguageRepairStatus::BATCH_FAILED, 'infrastructure:'.$exception->failureCode);

            return [
                'status' => LanguageRepairStatus::BATCH_FAILED,
                'ready' => 0,
                'rejected' => 0,
                'retry' => count($items),
                'reason' => 'infrastructure:'.$exception->failureCode,
                'prompt_result_id' => $exception->promptResultId,
            ];
        }

        $batch->forceFill(['prompt_result_id' => $response['prompt_result_id']])->save();
        $validation = $this->validator->validate($items, $response['text']);

        $ready = 0;
        $rejected = 0;
        $retry = 0;
        foreach ($items as $item) {
            $result = $validation['results'][$item['issue_id']];
            $issue = SeoArticleLanguageIssue::query()->find($item['issue_id']);
            if ($issue === null) {
                continue;
            }
            if ($result['ok']) {
                $issue->forceFill([
                    'status' => LanguageRepairStatus::ISSUE_REPAIR_READY,
                    'repair_output' => json_encode([
                        'repaired_text' => $result['repaired_text'],
                        'source_text' => $item['text'],
                        'source_locator' => $item['locator'],
                        'edits' => $result['edits'],
                        'prompt_result_id' => $response['prompt_result_id'],
                        'execution' => $response['execution'],
                        'validated_at' => now()->toIso8601String(),
                    ], JSON_UNESCAPED_UNICODE),
                    'attempt_count' => (int) $issue->attempt_count + 1,
                    'lock_version' => (int) $issue->lock_version + 1,
                ])->save();
                $ready++;

                continue;
            }
            $exhausted = $this->recordRejection($issue, (string) $result['code'], $response['prompt_result_id']);
            $exhausted ? $rejected++ : $retry++;
        }

        $batch->forceFill([
            'status' => $ready > 0 ? LanguageRepairStatus::BATCH_OUTPUTS_READY : LanguageRepairStatus::BATCH_FAILED,
            'failure_message' => $ready > 0 ? null : 'no_valid_repairs',
            'finished_at' => $ready > 0 ? null : now(),
        ])->save();

        return [
            'status' => (string) $batch->status,
            'ready' => $ready,
            'rejected' => $rejected,
            'retry' => $retry,
            'prompt_result_id' => $response['prompt_result_id'],
            'execution' => $response['execution'],
            'validation' => array_map(static fn (array $r): array => ['ok' => $r['ok'], 'code' => $r['code']], $validation['results']),
        ];
    }

    /**
     * @param array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string} $group
     * @param list<int> $articleIds
     */
    private function groupQuery(array $group, array $articleIds): \Illuminate\Database\Eloquent\Builder
    {
        $query = SeoArticleLanguageIssue::query()
            ->where('status', LanguageRepairStatus::ISSUE_PENDING)
            ->where('confidence', 'high')
            ->whereNull('repair_batch_id')
            ->where('target_language', $group['target_language'])
            ->where('routing_owner_type', $group['routing_owner_type'])
            ->where('security_scope', $group['security_scope']);
        $group['routing_owner_id'] === null
            ? $query->whereNull('routing_owner_id')
            : $query->where('routing_owner_id', $group['routing_owner_id']);
        if ($articleIds !== []) {
            $query->whereIn('article_id', $articleIds);
        }

        return $query;
    }

    /**
     * Never trust the stored locator alone: the block text at the locator must equal the
     * detected source text; otherwise a unique block with that exact text is accepted.
     *
     * @param list<array{locator: string, tag: string, text: string, heading: string}> $blocks
     * @return array{locator: string, tag: string, text: string, heading: string}|null
     */
    public function matchBlock(array $blocks, SeoArticleLanguageIssue $issue): ?array
    {
        $source = ArticleTextBlockIndex::normalize((string) $issue->source_text);
        $atLocator = $this->index->find($blocks, (string) $issue->block_locator);
        if ($atLocator !== null && $atLocator['text'] === $source) {
            return $atLocator;
        }
        $same = array_values(array_filter($blocks, static fn (array $block): bool => $block['text'] === $source));

        return count($same) === 1 ? $same[0] : null;
    }

    /** Null when BLR may touch the article; otherwise a reason to leave its issues pending. */
    public function policyBlocker(?SeoArticle $article): ?string
    {
        if (! $article instanceof SeoArticle) {
            return 'article_missing';
        }
        if (method_exists($article, 'trashed') && $article->trashed()) {
            return 'article_trashed';
        }
        $statuses = (array) config('language-repair.apply_article_statuses', ['draft']);
        if (! in_array((string) ($article->status ?? ''), $statuses, true)) {
            return 'article_status_not_allowed';
        }
        if (trim((string) ($article->body ?? '')) === '') {
            return 'article_body_empty';
        }

        return null;
    }

    /** @return \Illuminate\Support\Collection<int, SeoArticleLanguageIssue> */
    public function issuesIn(SeoArticleLanguageRepairBatch $batch, string $status): \Illuminate\Support\Collection
    {
        return SeoArticleLanguageIssue::query()
            ->where('repair_batch_id', (int) $batch->getKey())
            ->where('status', $status)
            ->orderBy('article_id')
            ->orderBy('id')
            ->get();
    }

    public function finishBatch(SeoArticleLanguageRepairBatch $batch, string $status, ?string $message = null): void
    {
        $batch->forceFill([
            'status' => $status,
            'failure_message' => $message,
            'finished_at' => now(),
            'lock_version' => (int) $batch->lock_version + 1,
        ])->save();
    }

    /** @param list<array<string, mixed>> $items */
    private function releaseItems(array $items, string $reason): void
    {
        $issues = SeoArticleLanguageIssue::query()
            ->whereIn('id', array_column($items, 'issue_id'))
            ->where('status', LanguageRepairStatus::ISSUE_CLAIMED)
            ->get()
            ->all();
        $this->release($issues, $reason);
    }

    /** @param list<SeoArticleLanguageIssue> $issues */
    private function release(array $issues, string $reason): void
    {
        foreach ($issues as $issue) {
            $issue->forceFill([
                'status' => LanguageRepairStatus::ISSUE_PENDING,
                'repair_batch_id' => null,
                'lock_version' => (int) $issue->lock_version + 1,
            ])->save();
        }
        Log::info('language_repair.issues_released', ['reason' => $reason, 'issue_ids' => array_map(static fn ($i) => (int) $i->getKey(), $issues)]);
    }

    private function markStale(SeoArticleLanguageIssue $issue, string $reason): void
    {
        $issue->forceFill([
            'status' => LanguageRepairStatus::ISSUE_STALE,
            'resolved_at' => now(),
            'repair_output' => json_encode(['stale_reason' => $reason], JSON_UNESCAPED_UNICODE),
            'lock_version' => (int) $issue->lock_version + 1,
        ])->save();
    }

    /**
     * Release claimed issues to pending WITHOUT consuming an attempt, appending the failure to the
     * issue's infrastructure history (capped) so repeated provider outages stay observable.
     *
     * @param list<array<string, mixed>> $items
     */
    private function recordInfrastructureFailure(array $items, string $code, ?int $promptResultId, int $batchId): void
    {
        foreach ($items as $item) {
            $issue = SeoArticleLanguageIssue::query()->find($item['issue_id']);
            if ($issue === null) {
                continue;
            }
            $output = json_decode((string) $issue->repair_output, true);
            $history = is_array($output['infrastructure_failures'] ?? null) ? $output['infrastructure_failures'] : [];
            $history[] = [
                'code' => $code,
                'batch_id' => $batchId,
                'prompt_result_id' => $promptResultId,
                'at' => now()->toIso8601String(),
            ];
            $issue->forceFill([
                'status' => LanguageRepairStatus::ISSUE_PENDING,
                'repair_batch_id' => null,
                'repair_output' => json_encode([
                    'last_infrastructure_failure' => $code,
                    'prompt_result_id' => $promptResultId,
                    'infrastructure_failures' => array_slice($history, -10),
                ], JSON_UNESCAPED_UNICODE),
                'lock_version' => (int) $issue->lock_version + 1,
            ])->save();
        }
    }

    /** @return bool true when attempts are exhausted (issue rejected) */
    private function recordRejection(SeoArticleLanguageIssue $issue, string $code, ?int $promptResultId): bool
    {
        $attempts = (int) $issue->attempt_count + 1;
        $exhausted = $attempts >= $this->maxAttempts();
        $previous = json_decode((string) $issue->repair_output, true);
        $infrastructure = is_array($previous['infrastructure_failures'] ?? null) ? $previous['infrastructure_failures'] : [];
        $issue->forceFill([
            'status' => $exhausted ? LanguageRepairStatus::ISSUE_REJECTED : LanguageRepairStatus::ISSUE_PENDING,
            'repair_batch_id' => $exhausted ? $issue->repair_batch_id : null,
            'attempt_count' => $attempts,
            'resolved_at' => $exhausted ? now() : null,
            'repair_output' => json_encode([
                'rejected_code' => $code,
                'prompt_result_id' => $promptResultId,
                'at' => now()->toIso8601String(),
                'infrastructure_failures' => $infrastructure,
            ], JSON_UNESCAPED_UNICODE),
            'lock_version' => (int) $issue->lock_version + 1,
        ])->save();

        return $exhausted;
    }

    /** @param array{target_language: string, routing_owner_type: string, routing_owner_id: int|null, security_scope: string} $group */
    private function groupKey(array $group): string
    {
        return implode(':', [
            $group['target_language'],
            $group['routing_owner_type'],
            (string) ($group['routing_owner_id'] ?? 'null'),
            $group['security_scope'],
        ]);
    }
}
