<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use App\Models\Site;
use Omnichannel\Addons\AiPrompt\PromptBudget\PromptChunkLedger;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Jobs\GenerateSeoAuditRewriteBriefsJob;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentAutoContinuationPolicy;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningDiscoveryPromptExecutor;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\WordPress\Services\SitePrimaryLanguageService;
use Throwable;

/**
 * Rewrite orchestration step 2 (queued): run each pending/failed batch (≤ 5 articles) through the
 * shared Planning executor (Prompt #25 V2, routing, parser, validation), map results by article_ref,
 * then persist: intake items → create the Draft task ONLY from a valid AI result
 * (SeoAuditRewriteIntakePersister); legacy attach items → update the existing Draft task.
 * PromptResult ids are recorded per batch in PromptChunkLedger.
 *
 * Retry is per item: only items still pending/failed (attempts < max) are re-sent; ready / user_override /
 * skipped items and completed batches are never re-run. A persistence failure stores the validated AI row
 * (pending_candidate) and is replayed WITHOUT a new AI call. Failed AI never falls back to a legacy Draft.
 */
final class SeoAuditRewriteBriefService
{
    public const RETRY_DELAYS = [15, 45, 120, 300];

    public function __construct(
        private readonly PlanningDiscoveryPromptExecutor $executor,
        private readonly SeoAuditRewriteBriefInputBuilder $inputBuilder = new SeoAuditRewriteBriefInputBuilder,
        private readonly SeoAuditRewriteBriefResultMapper $mapper = new SeoAuditRewriteBriefResultMapper,
        private readonly SeoAuditRewriteBriefApplier $applier = new SeoAuditRewriteBriefApplier,
        private readonly SeoAuditRewriteBriefState $state = new SeoAuditRewriteBriefState,
        private readonly ?\Closure $languageResolver = null,
        private readonly ?\Closure $focusKeywordResolver = null,
        private readonly ?SeoAuditRewriteIntakePersister $intakePersister = null,
    ) {}

    private function intakePersister(): SeoAuditRewriteIntakePersister
    {
        return $this->intakePersister ?? app(SeoAuditRewriteIntakePersister::class);
    }

    /**
     * @param  array<string, mixed>  $batch
     * @return list<string>
     */
    private static function batchItemKeys(array $batch): array
    {
        if (is_array($batch['item_keys'] ?? null)) {
            return array_values(array_map('strval', $batch['item_keys']));
        }

        return array_values(array_map(static fn (mixed $id): string => (string) (int) $id, (array) ($batch['task_ids'] ?? [])));
    }

    /**
     * @return array{processed_batches: int, needs_retry: bool, retry_delay_seconds: int, status: string|null}
     */
    public function executeRun(int $plannerRunId, ?int $actorId = null): array
    {
        $out = ['processed_batches' => 0, 'needs_retry' => false, 'retry_delay_seconds' => 0, 'status' => null];

        $current = $this->state->forRun($plannerRunId, true);
        if (! is_array($current)) {
            return $out;
        }

        if (! SeoAuditRewriteBriefFeature::enabled()) {
            $this->state->mutate($plannerRunId, static function (?array $s): ?array {
                if (! is_array($s)) {
                    return null;
                }
                $s['status'] = SeoAuditRewriteBriefState::RUN_DISABLED;

                return $s;
            });
            $out['status'] = SeoAuditRewriteBriefState::RUN_DISABLED;

            return $out;
        }

        $actorId = $actorId !== null && $actorId > 0 ? $actorId : ((int) ($current['actor_id'] ?? 0) ?: null);
        $this->state->mutate($plannerRunId, static function (?array $s): ?array {
            if (! is_array($s)) {
                return null;
            }
            $s['status'] = SeoAuditRewriteBriefState::RUN_RUNNING;

            return $s;
        });

        $batches = is_array($current['batches'] ?? null) ? $current['batches'] : [];
        $mergeOrder = 0;
        foreach ($batches as $batchKey => $batch) {
            $batchKey = (string) $batchKey;
            $fresh = $this->state->forRun($plannerRunId, true) ?? [];
            $items = is_array($fresh['items'] ?? null) ? $fresh['items'] : [];
            $runnable = [];
            foreach (self::batchItemKeys(is_array($batch) ? $batch : []) as $key) {
                $item = $items[$key] ?? null;
                if (is_array($item) && $this->isRunnable($item)) {
                    $runnable[$key] = $item;
                }
            }
            if ($runnable !== []) {
                $this->runBatch($plannerRunId, $batchKey, $mergeOrder, $batch, $runnable, $actorId);
                $out['processed_batches']++;
            }
            $mergeOrder++;
        }

        return array_merge($out, $this->finalize($plannerRunId));
    }

    /**
     * Manual retry of failed items only (successful batches/items untouched). Returns re-queued item count.
     */
    public function retryFailed(int $plannerRunId, ?int $actorId = null): int
    {
        $requeued = 0;
        $this->state->mutate($plannerRunId, static function (?array $s) use (&$requeued): ?array {
            if (! is_array($s) || ! is_array($s['items'] ?? null)) {
                return null;
            }
            foreach ($s['items'] as $key => $item) {
                if (is_array($item) && ($item['status'] ?? '') === SeoAuditRewriteBriefState::ITEM_FAILED) {
                    $s['items'][$key]['status'] = SeoAuditRewriteBriefState::ITEM_PENDING;
                    $s['items'][$key]['attempts'] = 0;
                    $requeued++;
                }
            }
            if ($requeued === 0) {
                return null;
            }
            $s['status'] = SeoAuditRewriteBriefState::RUN_QUEUED;
            $s['retry_cycle'] = 0;

            return $s;
        });

        if ($requeued > 0) {
            GenerateSeoAuditRewriteBriefsJob::dispatch($plannerRunId, (int) ($actorId ?? 0));
        }

        return $requeued;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function isRunnable(array $item): bool
    {
        $status = (string) ($item['status'] ?? SeoAuditRewriteBriefState::ITEM_PENDING);
        if (in_array($status, [SeoAuditRewriteBriefState::ITEM_PENDING, SeoAuditRewriteBriefState::ITEM_RUNNING], true)) {
            return true;
        }

        return $status === SeoAuditRewriteBriefState::ITEM_FAILED
            && (int) ($item['attempts'] ?? 0) < SeoAuditRewriteBriefState::MAX_ATTEMPTS_PER_ITEM;
    }

    /**
     * @param  array<string, mixed>  $batch
     * @param  array<string, array<string, mixed>>  $runnable  item key => item
     */
    private function runBatch(int $plannerRunId, string $batchKey, int $mergeOrder, array $batch, array $runnable, ?int $actorId): void
    {
        // Persistence-only failures: replay the stored validated AI row — never call AI again.
        $outcomes = [];
        foreach ($runnable as $key => $item) {
            if (SeoAuditRewriteBriefState::isIntakeItem($item) && is_array($item['pending_candidate'] ?? null)) {
                $outcomes[(string) $key] = $this->persistIntake($plannerRunId, $item, $item['pending_candidate'], $actorId, $item['prompt_result_id'] ?? null);
                unset($runnable[$key]);
            }
        }
        if ($runnable === []) {
            $this->recordItemOutcomes($plannerRunId, $batchKey, $mergeOrder, null, $outcomes, []);

            return;
        }

        $siteId = (int) ($batch['site_id'] ?? 0);
        $contentType = (string) ($batch['content_type'] ?? 'post');
        $site = $siteId > 0 ? Site::query()->find($siteId) : null;
        $language = $site instanceof Site ? $this->resolveLanguage($site) : null;

        if (! $site instanceof Site || $language === null) {
            $this->recordItemOutcomes($plannerRunId, $batchKey, $mergeOrder, null, $outcomes + array_fill_keys(
                array_map('strval', array_keys($runnable)),
                ['status' => SeoAuditRewriteBriefState::ITEM_FAILED, 'error' => 'Primary language / site is not configured.', 'final' => true, 'failure_stage' => 'configuration'],
            ), []);

            return;
        }

        $attachTaskIds = [];
        $intakeArticleIds = [];
        foreach ($runnable as $key => $item) {
            if (SeoAuditRewriteBriefState::isIntakeItem($item)) {
                $intakeArticleIds[] = (int) ($item['article_id'] ?? 0);
            } else {
                $attachTaskIds[] = (int) ($item['task_id'] ?? $key);
            }
        }
        $tasks = $attachTaskIds === [] ? collect() : SeoProjectTask::query()
            ->whereIn('id', $attachTaskIds)
            ->with([
                'article',
                'article.seoProfile',
                'article.articleMetas' => static fn ($q) => $q->whereIn('meta_key', ['wp_permalink']),
            ])
            ->get()
            ->keyBy(static fn (SeoProjectTask $t): int => (int) $t->getKey());
        $articles = $intakeArticleIds === [] ? collect() : SeoArticle::query()
            ->whereIn('id', $intakeArticleIds)
            ->notContentArchived()
            ->with([
                'seoProfile',
                'articleMetas' => static fn ($q) => $q->whereIn('meta_key', ['wp_permalink']),
            ])
            ->get()
            ->keyBy(static fn (SeoArticle $a): int => (int) $a->getKey());

        $entries = [];
        foreach ($runnable as $key => $item) {
            $key = (string) $key;
            $task = null;
            if (SeoAuditRewriteBriefState::isIntakeItem($item)) {
                $article = $articles->get((int) ($item['article_id'] ?? 0));
                if (! $article instanceof SeoArticle) {
                    $outcomes[$key] = ['status' => SeoAuditRewriteBriefState::ITEM_SKIPPED, 'error' => 'Article no longer exists or was archived.', 'final' => true];

                    continue;
                }
            } else {
                $task = $tasks->get((int) ($item['task_id'] ?? $key));
                if (! $task instanceof SeoProjectTask) {
                    $outcomes[$key] = ['status' => SeoAuditRewriteBriefState::ITEM_SKIPPED, 'error' => 'Task no longer exists.', 'final' => true];

                    continue;
                }
                $article = $task->article instanceof SeoArticle ? $task->article : null;
            }
            $entries[] = [
                'key' => $key,
                'task' => $task,
                'article' => $article,
                'item' => $item,
                'focus_keyword' => $article !== null ? $this->focusKeyword($article) : null,
                'permalink' => $article !== null ? $this->permalink($article) : null,
                'seo_score' => $article !== null && $article->seoProfile !== null && $article->seoProfile->seo_score !== null
                    ? (int) round((float) $article->seoProfile->seo_score)
                    : null,
            ];
        }

        if ($entries === []) {
            $this->recordItemOutcomes($plannerRunId, $batchKey, $mergeOrder, null, $outcomes, []);

            return;
        }

        $input = $this->inputBuilder->build($entries, (string) ($site->domain ?? ''), $language, $contentType);
        $inputHash = hash('sha256', $input['brief'].'|'.$input['count']);

        $this->markItemsRunning($plannerRunId, array_values($input['ref_to_item']));

        $promptIds = [];
        try {
            $response = $this->executor->execute(
                legacyVariables: $input['legacy_variables'],
                seedTopic: $input['seed_topic'],
                count: $input['count'],
                brief: $input['brief'],
                primaryLanguage: $language,
                contentType: $input['content_type'],
                actorId: $actorId,
                siteId: $siteId,
                automationPolicyMeta: [],
                allowedClusterRefs: $input['allowed_refs'],
                exactlyOnePerRef: true,
            );
            $promptIds = $response['prompt_result_ids'];
            $lastId = $response['prompt_result_id'];
            $mapped = $this->mapper->map($response['value'], $input['allowed_refs']);

            foreach ($input['ref_to_item'] as $ref => $key) {
                $item = $runnable[$key];
                $row = $mapped['results'][$ref] ?? null;
                if ($row === null) {
                    $outcomes[$key] = [
                        'status' => SeoAuditRewriteBriefState::ITEM_FAILED,
                        'error' => (string) ($mapped['errors'][$ref] ?? SeoAuditRewriteBriefResultMapper::ERROR_MISSING),
                        'failure_stage' => SeoAuditRewriteBriefState::STAGE_VALIDATION,
                        'prompt_result_id' => $lastId,
                    ];

                    continue;
                }
                if (SeoAuditRewriteBriefState::isIntakeItem($item)) {
                    $outcomes[$key] = $this->persistIntake($plannerRunId, $item, $row, $actorId, $lastId);

                    continue;
                }
                $status = $this->applier->apply((int) ($item['task_id'] ?? $key), (string) ($item['snapshot_hash'] ?? ''), $row);
                $outcomes[$key] = [
                    'status' => $status,
                    'error' => $status === SeoAuditRewriteBriefState::ITEM_SKIPPED ? 'Task left Draft before AI brief was applied.' : null,
                    'final' => true,
                    'prompt_result_id' => $lastId,
                    'suggestion_reason' => (string) ($row['suggestion_reason'] ?? ''),
                    'source_signal' => (string) ($row['source_signal'] ?? ''),
                    'dna_phrases' => is_array($row['dna_phrases'] ?? null) ? array_values($row['dna_phrases']) : [],
                    'gallery_description' => (string) ($row['gallery_description'] ?? ''),
                ];
            }
        } catch (Throwable $e) {
            $promptIds = $this->executor->lastPromptResultIds();
            $final = $this->isDeterministic($e);
            $stage = $this->aiFailureStage($e);
            foreach ($input['ref_to_item'] as $key) {
                $outcomes[$key] = [
                    'status' => SeoAuditRewriteBriefState::ITEM_FAILED,
                    'error' => mb_substr(trim($e->getMessage()) !== '' ? $e->getMessage() : $e::class, 0, 300),
                    'failure_stage' => $stage,
                    'final' => $final,
                    'prompt_result_id' => $promptIds !== [] ? $promptIds[count($promptIds) - 1] : null,
                ];
            }
        }

        $this->recordItemOutcomes($plannerRunId, $batchKey, $mergeOrder, $inputHash, $outcomes, $promptIds);
    }

    /**
     * Intake persistence for one validated AI row. Persistence exceptions keep the row for replay.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function persistIntake(int $plannerRunId, array $item, array $row, ?int $actorId, mixed $promptResultId): array
    {
        $extras = [
            'article_ref' => SeoAuditRewriteBriefState::intakeKey((int) ($item['article_id'] ?? 0)),
            'prompt_result_id' => $promptResultId !== null ? (int) $promptResultId : null,
            'suggestion_reason' => (string) ($row['suggestion_reason'] ?? ''),
            'source_signal' => (string) ($row['source_signal'] ?? ''),
            'dna_phrases' => is_array($row['dna_phrases'] ?? null) ? array_values($row['dna_phrases']) : [],
            'gallery_description' => (string) ($row['gallery_description'] ?? ''),
        ];
        try {
            $persisted = $this->intakePersister()->persist($plannerRunId, $item, $row, $actorId);
        } catch (Throwable $e) {
            report($e);

            return $extras + [
                'status' => SeoAuditRewriteBriefState::ITEM_FAILED,
                'error' => mb_substr(trim($e->getMessage()) !== '' ? $e->getMessage() : $e::class, 0, 300),
                'failure_stage' => SeoAuditRewriteBriefState::STAGE_PERSISTENCE,
                'exception' => $e::class,
                'pending_candidate' => $row,
            ];
        }

        return $extras + [
            'status' => $persisted['status'],
            'error' => $persisted['error'],
            'failure_stage' => $persisted['stage'],
            'task_id' => $persisted['task_id'],
            'final' => $persisted['status'] !== SeoAuditRewriteBriefState::ITEM_FAILED,
            'pending_candidate' => null,
        ];
    }

    private function aiFailureStage(Throwable $e): string
    {
        $msg = strtolower($e->getMessage());
        if (str_contains($msg, 'structured attribution')) {
            return SeoAuditRewriteBriefState::STAGE_VALIDATION;
        }
        if (str_contains($msg, 'structured output') || str_contains($msg, 'truncated')
            || str_contains($msg, 'incomplete') || str_contains($msg, 'invalid after repair') || str_contains($msg, 'json')) {
            return SeoAuditRewriteBriefState::STAGE_PARSE;
        }

        return SeoAuditRewriteBriefState::STAGE_PROVIDER;
    }

    /**
     * @param  list<string>  $itemKeys
     */
    private function markItemsRunning(int $plannerRunId, array $itemKeys): void
    {
        $this->state->mutate($plannerRunId, static function (?array $s) use ($itemKeys): ?array {
            if (! is_array($s)) {
                return null;
            }
            foreach ($itemKeys as $key) {
                $key = (string) $key;
                $status = (string) ($s['items'][$key]['status'] ?? '');
                if (in_array($status, [SeoAuditRewriteBriefState::ITEM_PENDING, SeoAuditRewriteBriefState::ITEM_FAILED], true)) {
                    $s['items'][$key]['status'] = SeoAuditRewriteBriefState::ITEM_RUNNING;
                }
            }

            return $s;
        });
    }

    /**
     * Merge outcomes into fresh state (a concurrent user_override is never downgraded) + ledger.
     *
     * @param  array<string, array<string, mixed>>  $outcomes  item key => outcome
     * @param  list<int>  $promptIds
     */
    private function recordItemOutcomes(
        int $plannerRunId,
        string $batchKey,
        int $mergeOrder,
        ?string $inputHash,
        array $outcomes,
        array $promptIds,
    ): void {
        $this->state->mutate($plannerRunId, static function (?array $s) use ($plannerRunId, $batchKey, $mergeOrder, $inputHash, $outcomes, $promptIds): ?array {
            if (! is_array($s)) {
                return null;
            }
            $allGood = true;
            $s['task_items'] = is_array($s['task_items'] ?? null) ? $s['task_items'] : [];
            foreach ($outcomes as $key => $outcome) {
                $key = (string) $key;
                if (! is_array($s['items'][$key] ?? null)) {
                    continue;
                }
                $item = $s['items'][$key];
                if (($item['status'] ?? '') === SeoAuditRewriteBriefState::ITEM_USER_OVERRIDE) {
                    continue; // user content saved meanwhile — keep it
                }
                $status = (string) $outcome['status'];
                $item['status'] = $status;
                $item['error'] = $outcome['error'] ?? null;
                if (array_key_exists('prompt_result_id', $outcome) && $outcome['prompt_result_id'] !== null) {
                    $item['prompt_result_id'] = (int) $outcome['prompt_result_id'];
                }
                if ($status === SeoAuditRewriteBriefState::ITEM_FAILED) {
                    $item['attempts'] = ! empty($outcome['final'])
                        ? SeoAuditRewriteBriefState::MAX_ATTEMPTS_PER_ITEM
                        : (int) ($item['attempts'] ?? 0) + 1;
                    $allGood = false;
                } else {
                    $item['attempts'] = (int) ($item['attempts'] ?? 0) + 1;
                }
                foreach (['article_ref', 'suggestion_reason', 'source_signal', 'dna_phrases', 'gallery_description', 'failure_stage', 'exception'] as $extra) {
                    if (array_key_exists($extra, $outcome)) {
                        $item[$extra] = $outcome[$extra];
                    }
                }
                if ($status !== SeoAuditRewriteBriefState::ITEM_FAILED) {
                    $item['failure_stage'] = null;
                    unset($item['exception']);
                }
                if (array_key_exists('pending_candidate', $outcome)) {
                    if (is_array($outcome['pending_candidate'])) {
                        $item['pending_candidate'] = $outcome['pending_candidate'];
                    } else {
                        unset($item['pending_candidate']);
                    }
                }
                if ((int) ($outcome['task_id'] ?? 0) > 0) {
                    $item['task_id'] = (int) $outcome['task_id'];
                    $s['task_items'][(string) (int) $outcome['task_id']] = $key;
                }
                $item['applied_at'] = $status === SeoAuditRewriteBriefState::ITEM_READY ? gmdate('c') : ($item['applied_at'] ?? null);
                $s['items'][$key] = $item;
            }

            $ledger = PromptChunkLedger::fromMetadata([
                'chunk_ledger' => is_array($s['chunk_ledger'] ?? null) ? $s['chunk_ledger'] : [],
            ]);
            $ledger->setRun('seo-audit-rewrite-'.$plannerRunId, PlanningDiscoveryPromptExecutor::HOOK_KEY);
            $previous = $ledger->toArray()['chunks'][$batchKey]['meta'] ?? [];
            $previousIds = is_array($previous['prompt_result_ids'] ?? null) ? $previous['prompt_result_ids'] : [];
            $allIds = array_values(array_unique(array_map('intval', array_merge($previousIds, $promptIds))));
            $ledger->planChunk($batchKey, (string) ($inputHash ?? ''), $mergeOrder, null, [
                'prompt_result_ids' => $allIds,
                'item_keys' => SeoAuditRewriteBriefService::batchKeysForLedger(is_array($s['batches'][$batchKey] ?? null) ? $s['batches'][$batchKey] : [], array_keys($outcomes)),
                'attempt_count' => (int) ($previous['attempt_count'] ?? 0) + 1,
            ]);
            if ($allGood) {
                $ledger->markCompleted($batchKey, (string) json_encode(array_map(
                    static fn (array $o): string => (string) $o['status'],
                    $outcomes,
                ), JSON_UNESCAPED_UNICODE));
            } else {
                $ledger->markFailed($batchKey);
            }
            $s['chunk_ledger'] = $ledger->toArray();

            return $s;
        });
    }

    /**
     * @return array{needs_retry: bool, retry_delay_seconds: int, status: string, notify?: array{created: int, failed: int, skipped: int}}
     */
    private function finalize(int $plannerRunId): array
    {
        $result = ['needs_retry' => false, 'retry_delay_seconds' => 0, 'status' => SeoAuditRewriteBriefState::RUN_COMPLETED];
        $this->state->mutate($plannerRunId, static function (?array $s) use (&$result): ?array {
            if (! is_array($s)) {
                return null;
            }
            $retriable = 0;
            $exhausted = 0;
            $good = 0;
            foreach ((array) ($s['items'] ?? []) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $status = (string) ($item['status'] ?? '');
                if ($status === SeoAuditRewriteBriefState::ITEM_FAILED || $status === SeoAuditRewriteBriefState::ITEM_RUNNING) {
                    if ((int) ($item['attempts'] ?? 0) < SeoAuditRewriteBriefState::MAX_ATTEMPTS_PER_ITEM) {
                        $retriable++;
                    } else {
                        $exhausted++;
                    }
                } elseif ($status === SeoAuditRewriteBriefState::ITEM_PENDING) {
                    $retriable++;
                } else {
                    $good++;
                }
            }

            if ($retriable > 0) {
                $cycle = (int) ($s['retry_cycle'] ?? 0);
                $delays = SeoAuditRewriteBriefService::RETRY_DELAYS;
                $result['needs_retry'] = true;
                $result['retry_delay_seconds'] = $delays[min($cycle, count($delays) - 1)];
                $result['status'] = SeoAuditRewriteBriefState::RUN_WAITING_RETRY;
                $s['retry_cycle'] = $cycle + 1;
            } elseif ($exhausted > 0) {
                $result['status'] = $good > 0 ? SeoAuditRewriteBriefState::RUN_PARTIAL : SeoAuditRewriteBriefState::RUN_FAILED;
            }
            $s['status'] = $result['status'];

            // One summary notification per intake round once nothing is left to retry.
            if (! $result['needs_retry']) {
                $created = 0;
                $failed = 0;
                $skipped = 0;
                $unnotified = false;
                foreach ((array) ($s['items'] ?? []) as $key => $item) {
                    if (! is_array($item) || ! SeoAuditRewriteBriefState::isIntakeItem($item) || ! empty($item['notified'])) {
                        continue;
                    }
                    $unnotified = true;
                    $status = (string) ($item['status'] ?? '');
                    if ($status === SeoAuditRewriteBriefState::ITEM_READY) {
                        $created++;
                    } elseif ($status === SeoAuditRewriteBriefState::ITEM_SKIPPED) {
                        $skipped++;
                    } else {
                        $failed++;
                    }
                    $s['items'][$key]['notified'] = true;
                }
                if ($unnotified) {
                    $result['notify'] = ['created' => $created, 'failed' => $failed, 'skipped' => $skipped];
                }
            }

            return $s;
        });

        return $result;
    }

    /**
     * @param  array<string, mixed>  $batch
     * @param  list<int|string>  $fallback
     * @return list<string>
     */
    public static function batchKeysForLedger(array $batch, array $fallback): array
    {
        $keys = self::batchItemKeys($batch);

        return $keys !== [] ? $keys : array_values(array_map('strval', $fallback));
    }

    private function resolveLanguage(Site $site): ?string
    {
        if ($this->languageResolver !== null) {
            $code = trim((string) ($this->languageResolver)($site));

            return $code !== '' ? $code : null;
        }
        try {
            $svc = app(SitePrimaryLanguageService::class);
            $code = $svc->resolvePrimaryLanguage($site) ?? $svc->seedCandidate($site);
        } catch (Throwable) {
            return null;
        }
        $code = trim((string) $code);

        return $code !== '' ? $code : null;
    }

    private function focusKeyword(SeoArticle $article): ?string
    {
        if ($this->focusKeywordResolver !== null) {
            return ($this->focusKeywordResolver)($article);
        }
        try {
            return app(SeoAnalyzerService::class)->resolveFocusKeywordForArticle($article);
        } catch (Throwable) {
            return null;
        }
    }

    private function permalink(SeoArticle $article): ?string
    {
        if (! $article->relationLoaded('articleMetas')) {
            return null;
        }
        foreach ($article->articleMetas as $meta) {
            if ((string) ($meta->meta_key ?? '') === 'wp_permalink') {
                $value = trim((string) ($meta->meta_value ?? ''));

                return $value !== '' ? $value : null;
            }
        }

        return null;
    }

    private function isDeterministic(Throwable $e): bool
    {
        if ($e instanceof \Error || $e instanceof \Illuminate\Database\QueryException) {
            return true;
        }
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'prompt is not bound')
            || str_contains($msg, 'prompt record is missing');
    }

    /** Exposed for the job: same backoff family as Idea Generation auto-continuation. */
    public static function continuationPolicyClass(): string
    {
        return NewContentAutoContinuationPolicy::class;
    }
}
