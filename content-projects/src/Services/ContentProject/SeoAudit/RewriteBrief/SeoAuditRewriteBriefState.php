<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectPlannerRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Illuminate\Support\Facades\DB;

/**
 * Persistence + gate for SEO Audit Rewrite AI briefs — NO new table.
 *
 * State lives in seo_content_project_planner_runs.result_summary['rewrite_brief'] of the
 * SEO Audit planner run referenced by seo_content_project_item_origins.planner_run_id:
 *
 *   rewrite_brief = {
 *     version, hook, status, actor_id, retry_cycle, max_items_per_request,
 *     items:   { "<task_id>": { task_id, article_id, site_id, content_type, batch, status, attempts,
 *                               error, prompt_result_id, snapshot_hash, audit{codes,labels,summary},
 *                               suggestion_reason, source_signal, dna_phrases } },
 *     batches: { "rb-<n>": { task_ids, site_id, content_type } },
 *     chunk_ledger: PromptChunkLedger state (per batch: input_hash, status, meta.prompt_result_ids)
 *   }
 *
 * A task belongs to the AI Rewrite brief flow iff it has an item entry. Such a task may only be
 * split/executed when its item is approved (ready | user_override) and secondary_description is non-empty.
 *
 * Intake mode (current entry points): items are keyed "article:<id>" with mode=intake and NO task exists
 * until the AI result is valid; the persister then creates the Draft task and records
 * task_items["<task_id>"] = "article:<id>". Legacy attach items (keyed by task id) keep working.
 */
final class SeoAuditRewriteBriefState
{
    public const KEY = 'rewrite_brief';

    public const VERSION = 1;

    public const ITEM_PENDING = 'pending';

    public const ITEM_RUNNING = 'running';

    public const ITEM_READY = 'ready';

    public const ITEM_FAILED = 'failed';

    /** User edited title/keyword/brief before AI applied — user content wins and is accepted. */
    public const ITEM_USER_OVERRIDE = 'user_override';

    /** Task left Draft / was removed before AI applied — never written. */
    public const ITEM_SKIPPED = 'skipped';

    public const MAX_ATTEMPTS_PER_ITEM = 3;

    /** Item created from selected article ids — the Draft task is persisted only after a valid AI result. */
    public const MODE_INTAKE = 'intake';

    /** Legacy: item attached to an already-created Draft task (runs registered before intake mode). */
    public const MODE_ATTACH = 'attach';

    public const STAGE_PROVIDER = 'provider';

    public const STAGE_PARSE = 'parse';

    public const STAGE_VALIDATION = 'validation';

    public const STAGE_PERSISTENCE = 'persistence';

    /** Look-back window for intake items still waiting on AI (dedup + suggestions availability). */
    public const INTAKE_LOOKBACK_DAYS = 7;

    public const RUN_QUEUED = 'queued';

    public const RUN_RUNNING = 'running';

    public const RUN_WAITING_RETRY = 'waiting_retry';

    public const RUN_COMPLETED = 'completed';

    public const RUN_PARTIAL = 'partial';

    public const RUN_FAILED = 'failed';

    public const RUN_DISABLED = 'disabled';

    /** @var array<int, array<string, mixed>|null> planner_run_id => rewrite_brief state */
    private array $runCache = [];

    /** @var array<int, int|null> task_id => planner_run_id */
    private array $taskRunCache = [];

    public static function intakeKey(int $articleId): string
    {
        return 'article:'.$articleId;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public static function isIntakeItem(array $item): bool
    {
        return (string) ($item['mode'] ?? self::MODE_ATTACH) === self::MODE_INTAKE;
    }

    /**
     * Intake item still waiting for a Draft task (pending / running / failed with retries left).
     *
     * @param  array<string, mixed>  $item
     */
    public static function isOpenIntakeItem(array $item): bool
    {
        if (! self::isIntakeItem($item) || (int) ($item['task_id'] ?? 0) > 0) {
            return false;
        }
        $status = (string) ($item['status'] ?? self::ITEM_PENDING);
        if (in_array($status, [self::ITEM_PENDING, self::ITEM_RUNNING], true)) {
            return true;
        }

        return $status === self::ITEM_FAILED && (int) ($item['attempts'] ?? 0) < self::MAX_ATTEMPTS_PER_ITEM;
    }

    /**
     * Article ids of a project still queued for AI Rewrite intake (no Draft task yet).
     *
     * @return list<int>
     */
    public function openIntakeArticleIds(int $projectId): array
    {
        if ($projectId <= 0) {
            return [];
        }
        try {
            $runs = SeoContentProjectPlannerRun::query()
                ->where('project_id', $projectId)
                ->where('updated_at', '>=', now()->subDays(self::INTAKE_LOOKBACK_DAYS))
                ->where('result_summary', 'like', '%"'.self::MODE_INTAKE.'"%')
                ->get(['id', 'result_summary']);
        } catch (\Throwable) {
            return [];
        }
        $ids = [];
        foreach ($runs as $run) {
            $state = self::fromRun($run);
            foreach ((array) ($state['items'] ?? []) as $item) {
                if (is_array($item) && self::isOpenIntakeItem($item) && (int) ($item['article_id'] ?? 0) > 0) {
                    $ids[(int) $item['article_id']] = true;
                }
            }
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * @return list<string>
     */
    public static function approvedStatuses(): array
    {
        return [self::ITEM_READY, self::ITEM_USER_OVERRIDE];
    }

    public static function snapshotHash(?string $title, ?string $keyword, ?string $secondaryDescription): string
    {
        return hash('sha256', (string) json_encode([
            trim((string) $title),
            trim((string) $keyword),
            trim((string) $secondaryDescription),
        ], JSON_UNESCAPED_UNICODE));
    }

    public static function taskSnapshotHash(SeoProjectTask $task): string
    {
        return self::snapshotHash(
            isset($task->title) ? (string) $task->title : null,
            isset($task->keyword) ? (string) $task->keyword : null,
            isset($task->secondary_description) ? (string) $task->secondary_description : null,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function fromRun(SeoContentProjectPlannerRun $run): ?array
    {
        $summary = is_array($run->result_summary) ? $run->result_summary : [];
        $state = $summary[self::KEY] ?? null;

        return is_array($state) ? $state : null;
    }

    /**
     * Atomic read-modify-write of the run's rewrite_brief state (row lock on the planner run).
     *
     * @param  callable(array<string, mixed>|null): (array<string, mixed>|null)  $mutator  return null to keep unchanged
     * @return array<string, mixed>|null new state
     */
    public function mutate(int $plannerRunId, callable $mutator): ?array
    {
        $result = null;
        DB::connection('omi_seo_ai')->transaction(function () use ($plannerRunId, $mutator, &$result): void {
            /** @var SeoContentProjectPlannerRun|null $run */
            $run = SeoContentProjectPlannerRun::query()->whereKey($plannerRunId)->lockForUpdate()->first();
            if (! $run instanceof SeoContentProjectPlannerRun) {
                return;
            }
            $current = self::fromRun($run);
            $next = $mutator($current);
            if (! is_array($next)) {
                $result = $current;

                return;
            }
            $next['updated_at'] = gmdate('c');
            $summary = is_array($run->result_summary) ? $run->result_summary : [];
            $summary[self::KEY] = $next;
            $run->result_summary = $summary;
            $run->save();
            $result = $next;
        });
        $this->runCache[$plannerRunId] = $result;

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forRun(int $plannerRunId, bool $fresh = false): ?array
    {
        if (! $fresh && array_key_exists($plannerRunId, $this->runCache)) {
            return $this->runCache[$plannerRunId];
        }
        try {
            $run = SeoContentProjectPlannerRun::query()->find($plannerRunId);
        } catch (\Throwable) {
            $run = null;
        }
        $state = $run instanceof SeoContentProjectPlannerRun ? self::fromRun($run) : null;
        $this->runCache[$plannerRunId] = $state;

        return $state;
    }

    /**
     * Batch-load planner runs for tasks (Draft read model) — avoids N+1.
     *
     * @param  iterable<SeoProjectTask>  $tasks
     */
    public function preloadForTasks(iterable $tasks): void
    {
        $runIds = [];
        foreach ($tasks as $task) {
            if (! $task instanceof SeoProjectTask || SeoProjectTask::normalizeType($task->type) !== SeoProjectTask::TYPE_REWRITE) {
                continue;
            }
            $runId = $this->runIdForTask($task);
            if ($runId !== null && ! array_key_exists($runId, $this->runCache)) {
                $runIds[$runId] = true;
            }
        }
        if ($runIds === []) {
            return;
        }
        $runs = SeoContentProjectPlannerRun::query()->whereIn('id', array_keys($runIds))->get();
        foreach (array_keys($runIds) as $id) {
            $this->runCache[$id] = null;
        }
        foreach ($runs as $run) {
            $this->runCache[(int) $run->getKey()] = self::fromRun($run);
        }
    }

    /**
     * @return array<string, mixed>|null item entry when the task belongs to the AI Rewrite brief flow
     */
    public function itemForTask(SeoProjectTask $task): ?array
    {
        $taskId = (int) $task->getKey();
        if ($taskId <= 0 || SeoProjectTask::normalizeType($task->type) !== SeoProjectTask::TYPE_REWRITE) {
            return null;
        }
        $runId = $this->runIdForTask($task);
        if ($runId === null) {
            return null;
        }
        $state = $this->forRun($runId);
        $key = self::itemKeyForTask(is_array($state) ? $state : [], $taskId);
        $item = $key !== null ? ($state['items'][$key] ?? null) : null;

        return is_array($item) ? $item : null;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function itemKeyForTask(array $state, int $taskId): ?string
    {
        $direct = (string) $taskId;
        if (is_array($state['items'][$direct] ?? null)) {
            return $direct;
        }
        $mapped = $state['task_items'][$direct] ?? null;

        return is_string($mapped) && is_array($state['items'][$mapped] ?? null) ? $mapped : null;
    }

    public function isFlowTask(SeoProjectTask $task): bool
    {
        return $this->itemForTask($task) !== null;
    }

    public function statusForTask(SeoProjectTask $task): ?string
    {
        $item = $this->itemForTask($task);

        return $item !== null ? (string) ($item['status'] ?? self::ITEM_PENDING) : null;
    }

    /**
     * Approved = flow task whose AI brief was applied (or user wrote their own) and brief is non-empty.
     */
    public function isApproved(SeoProjectTask $task): bool
    {
        $status = $this->statusForTask($task);
        if ($status === null) {
            return false;
        }

        return in_array($status, self::approvedStatuses(), true)
            && trim((string) ($task->secondary_description ?? '')) !== '';
    }

    /**
     * Null when the task may proceed (not in flow, or approved). Otherwise a user-facing reason.
     */
    public function blockingReason(SeoProjectTask $task): ?string
    {
        $status = $this->statusForTask($task);
        if ($status === null || $this->isApproved($task)) {
            return null;
        }

        $id = (int) $task->getKey();

        return match ($status) {
            self::ITEM_FAILED => 'Item '.$id.': AI Content Brief cho Rewrite bị lỗi — chờ retry hoặc nhập Content Brief thủ công trước khi chạy.',
            self::ITEM_READY, self::ITEM_USER_OVERRIDE => 'Item '.$id.': Content Brief đang trống — nhập Content Brief trước khi chạy.',
            self::ITEM_SKIPPED => 'Item '.$id.': AI Content Brief cho Rewrite đã bị bỏ qua — nhập Content Brief trước khi chạy.',
            default => 'Item '.$id.': AI Content Brief cho Rewrite chưa sẵn sàng — chờ AI tạo brief trước khi chạy.',
        };
    }

    /**
     * User saved their own brief in Draft while AI was pending/failed → accept user content.
     */
    public function markUserOverride(SeoProjectTask $task): void
    {
        $taskId = (int) $task->getKey();
        $runId = $this->runIdForTask($task);
        if ($taskId <= 0 || $runId === null) {
            return;
        }
        $this->mutate($runId, static function (?array $state) use ($taskId): ?array {
            $key = is_array($state) ? self::itemKeyForTask($state, $taskId) : null;
            if ($key === null) {
                return null;
            }
            $status = (string) ($state['items'][$key]['status'] ?? '');
            if (! in_array($status, [self::ITEM_PENDING, self::ITEM_FAILED, self::ITEM_SKIPPED], true)) {
                return null;
            }
            $state['items'][$key]['status'] = self::ITEM_USER_OVERRIDE;
            $state['items'][$key]['error'] = null;

            return $state;
        });
    }

    public function runIdForTask(SeoProjectTask $task): ?int
    {
        $taskId = (int) $task->getKey();
        if ($taskId <= 0) {
            return null;
        }
        if (array_key_exists($taskId, $this->taskRunCache)) {
            return $this->taskRunCache[$taskId];
        }

        try {
            $origin = $task->relationLoaded('itemOrigin')
                ? $task->itemOrigin
                : SeoContentProjectItemOrigin::query()->where('project_task_id', $taskId)->first();
        } catch (\Throwable) {
            // No origin store (DB-less unit context): task cannot be in the AI Rewrite brief flow.
            return $this->taskRunCache[$taskId] = null;
        }

        $runId = null;
        if ($origin instanceof SeoContentProjectItemOrigin
            && (string) $origin->source_type === SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT
            && (int) ($origin->planner_run_id ?? 0) > 0
        ) {
            $runId = (int) $origin->planner_run_id;
        }

        return $this->taskRunCache[$taskId] = $runId;
    }

    public function forget(): void
    {
        $this->runCache = [];
        $this->taskRunCache = [];
    }
}
