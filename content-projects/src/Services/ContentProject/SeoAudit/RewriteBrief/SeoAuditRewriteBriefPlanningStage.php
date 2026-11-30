<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use App\Models\Site;
use Omnichannel\Addons\ContentProjects\Jobs\GenerateSeoAuditRewriteBriefsJob;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectPlannerRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentGenerationBatchPolicy;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentPlanningSlotSplitter;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionOptions;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Planner\ContentProjectPlannerRunService;
use Omnichannel\Addons\AiPrompt\PromptBudget\PromptChunkLedger;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningDiscoveryPromptExecutor;

/**
 * Rewrite orchestration step 1 (sync, inside "Tạo nháp cải thiện" / Add / MCP):
 * register newly created SEO Audit Rewrite Draft tasks into rewrite_brief state, split them into
 * batches of ≤ 5 articles with the shared slot splitter, then queue the brief job.
 *
 * Idempotent: a task already present in state is never re-registered (no duplicate briefs).
 * Improve tasks are ignored (Improve stays untouched).
 */
final class SeoAuditRewriteBriefPlanningStage
{
    public function __construct(
        private readonly ContentProjectPlannerRunService $plannerRuns,
        private readonly SeoAuditRewriteBriefState $state = new SeoAuditRewriteBriefState,
        private readonly NewContentPlanningSlotSplitter $splitter = new NewContentPlanningSlotSplitter,
    ) {}

    /**
     * @param  list<int>  $taskIds  tasks just created by addToDraftProject
     * @param  array<int, array{codes?: list<string>, labels?: list<string>, summary?: string}>  $auditByArticle
     * @return array{planned: int, batches: int, planner_run_id: int|null, dispatched: bool, reason: string|null}
     */
    public function plan(
        SeoProject $project,
        Site $site,
        array $taskIds,
        ?int $plannerRunId,
        ?int $actorId,
        array $auditByArticle = [],
    ): array {
        $none = static fn (?string $reason, ?int $runId = null): array => [
            'planned' => 0,
            'batches' => 0,
            'planner_run_id' => $runId,
            'dispatched' => false,
            'reason' => $reason,
        ];

        if (! SeoAuditRewriteBriefFeature::enabled()) {
            return $none('disabled', $plannerRunId);
        }

        $taskIds = array_values(array_unique(array_filter(array_map('intval', $taskIds), static fn (int $id): bool => $id > 0)));
        if ($taskIds === []) {
            return $none('no_tasks', $plannerRunId);
        }

        $tasks = SeoProjectTask::query()
            ->whereIn('id', $taskIds)
            ->whereNull('archived_at')
            ->with('itemOrigin')
            ->orderBy('article_id')
            ->orderBy('id')
            ->get()
            ->filter(static function (SeoProjectTask $task): bool {
                $origin = $task->itemOrigin;

                return SeoProjectTask::normalizeType($task->type) === SeoProjectTask::TYPE_REWRITE
                    && (int) ($task->article_id ?? 0) > 0
                    && $origin instanceof SeoContentProjectItemOrigin
                    && (string) $origin->source_type === SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT;
            })
            ->values();

        if ($tasks->isEmpty()) {
            return $none('no_rewrite_tasks', $plannerRunId);
        }

        $runId = $plannerRunId !== null && $plannerRunId > 0 ? $plannerRunId : null;
        if ($runId === null) {
            $run = $this->plannerRuns->recordExecuted(
                $project,
                SeoContentProjectPlannerRun::SOURCE_SEO_AUDIT,
                $tasks->count(),
                ['entry' => 'seo_audit_add', 'site_id' => (int) $site->getKey()],
                ['matched_count' => $tasks->count(), 'added_count' => $tasks->count(), 'skipped_count' => 0],
                $actorId,
            );
            $runId = (int) $run->getKey();
        }

        // Every flow task must point at the run holding its state (gate lookup).
        SeoContentProjectItemOrigin::query()
            ->whereIn('project_task_id', $tasks->map(static fn (SeoProjectTask $t): int => (int) $t->getKey())->all())
            ->where(function ($q) use ($runId): void {
                $q->whereNull('planner_run_id')->orWhere('planner_run_id', '!=', $runId);
            })
            ->update(['planner_run_id' => $runId]);

        // Group by site + content type (one prompt language/mode per batch), then ≤ 5 per batch.
        $groups = [];
        foreach ($tasks as $task) {
            $contentType = SeoProjectTask::normalizePostType($task->post_type ?? null) === SeoProjectTask::POST_TYPE_PRODUCT
                ? NewContentSuggestionOptions::CONTENT_TYPE_PRODUCT
                : NewContentSuggestionOptions::CONTENT_TYPE_POST;
            $siteId = (int) ($task->site_id ?? 0) > 0 ? (int) $task->site_id : (int) $site->getKey();
            $groups[$siteId.'|'.$contentType][] = $task;
        }

        $planned = 0;
        $batchCount = 0;
        $this->state->mutate($runId, function (?array $state) use ($groups, $actorId, $auditByArticle, &$planned, &$batchCount): array {
            $state = is_array($state) ? $state : [
                'version' => SeoAuditRewriteBriefState::VERSION,
                'hook' => PlanningDiscoveryPromptExecutor::HOOK_KEY,
                'max_items_per_request' => NewContentGenerationBatchPolicy::MAX_ITEMS_PER_REQUEST,
                'status' => SeoAuditRewriteBriefState::RUN_QUEUED,
                'actor_id' => $actorId,
                'retry_cycle' => 0,
                'created_at' => gmdate('c'),
                'items' => [],
                'batches' => [],
                'chunk_ledger' => (new PromptChunkLedger)->toArray(),
            ];
            $state['items'] = is_array($state['items'] ?? null) ? $state['items'] : [];
            $state['batches'] = is_array($state['batches'] ?? null) ? $state['batches'] : [];
            $nextIndex = count($state['batches']);

            foreach ($groups as $groupKey => $groupTasks) {
                [$siteId, $contentType] = explode('|', (string) $groupKey, 2);
                $byRef = [];
                $noteItems = [];
                foreach ($groupTasks as $task) {
                    $taskKey = (string) $task->getKey();
                    if (isset($state['items'][$taskKey])) {
                        continue; // idempotent — never re-register / duplicate
                    }
                    $articleId = (int) $task->article_id;
                    $ref = SeoAuditRewriteBriefInputBuilder::articleRef($articleId);
                    $byRef[$ref] = $task;
                    $noteItems[] = [
                        'cluster_ref' => $ref,
                        'cluster_name_snapshot' => $ref,
                        'target_dna_count' => 1,
                    ];
                }
                if ($noteItems === []) {
                    continue;
                }

                foreach ($this->splitter->split($noteItems, NewContentGenerationBatchPolicy::MAX_ITEMS_PER_REQUEST) as $batch) {
                    $batchKey = 'rb-'.$nextIndex;
                    $nextIndex++;
                    $batchTaskIds = [];
                    foreach ($batch['note_items'] as $noteItem) {
                        $task = $byRef[(string) $noteItem['cluster_ref']] ?? null;
                        if (! $task instanceof SeoProjectTask) {
                            continue;
                        }
                        $taskId = (int) $task->getKey();
                        $articleId = (int) $task->article_id;
                        $audit = $auditByArticle[$articleId] ?? [];
                        $batchTaskIds[] = $taskId;
                        $state['items'][(string) $taskId] = [
                            'task_id' => $taskId,
                            'article_id' => $articleId,
                            'site_id' => (int) $siteId,
                            'content_type' => $contentType,
                            'batch' => $batchKey,
                            'status' => SeoAuditRewriteBriefState::ITEM_PENDING,
                            'attempts' => 0,
                            'error' => null,
                            'prompt_result_id' => null,
                            'snapshot_hash' => SeoAuditRewriteBriefState::taskSnapshotHash($task),
                            'audit' => [
                                'codes' => array_values(array_map('strval', $audit['codes'] ?? [])),
                                'labels' => array_values(array_map('strval', $audit['labels'] ?? [])),
                                'summary' => (string) ($audit['summary'] ?? ($task->rewrite_notes ?? '')),
                            ],
                        ];
                        $planned++;
                    }
                    if ($batchTaskIds !== []) {
                        $state['batches'][$batchKey] = [
                            'task_ids' => $batchTaskIds,
                            'site_id' => (int) $siteId,
                            'content_type' => $contentType,
                        ];
                        $batchCount++;
                    }
                }
            }

            if ($planned > 0) {
                $state['status'] = SeoAuditRewriteBriefState::RUN_QUEUED;
                $state['actor_id'] = $state['actor_id'] ?? $actorId;
            }

            return $state;
        });

        $dispatched = false;
        if ($planned > 0) {
            GenerateSeoAuditRewriteBriefsJob::dispatch($runId, (int) ($actorId ?? 0));
            $dispatched = true;
        }

        return [
            'planned' => $planned,
            'batches' => $batchCount,
            'planner_run_id' => $runId,
            'dispatched' => $dispatched,
            'reason' => $planned > 0 ? null : 'already_registered',
        ];
    }
}
