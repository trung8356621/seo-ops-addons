<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject;

use App\Models\Site;
use App\Services\Users\SeoOpsSystemUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectArticleOwnerSyncService;
use Omnichannel\Addons\ContentProjects\Services\WriterMonthlyCapacityGate;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment;
use Omnichannel\Addons\ContentProjects\Enums\ContentProjectPublishQueueStatus;

/**
 * Reassign execution project writer (seo_projects.user_id) without lifecycle resets.
 *
 * Syncs linked Article Laravel owner via {@see SeoProjectArticleOwnerSyncService}
 * (access/assignment owner — not WordPress post author).
 */
final class ChangeContentProjectWriterService
{
    public function __construct(
        private readonly WriterMonthlyCapacityGate $capacityGate,
        private readonly SeoProjectArticleOwnerSyncService $articleOwnerSync,
    ) {}

    /**
     * @return array{
     *     can_change: bool,
     *     blocked_reason: string|null,
     *     ai_running: bool,
     *     queue_processing: bool,
     * }
     */
    public function changeWriterGate(SeoProject $project): array
    {
        $projectId = (int) $project->getKey();

        if ($project->isProjectArchived() || $project->archived_at !== null) {
            return [
                'can_change' => false,
                'blocked_reason' => (string) __('seo-content-ai::filament.projects.change_writer_blocked_archived'),
                'ai_running' => false,
                'queue_processing' => false,
            ];
        }

        if ($project->isDraftPlanning() || (string) ($project->status ?? '') === SeoProject::STATUS_DRAFT) {
            return [
                'can_change' => false,
                'blocked_reason' => (string) __('seo-content-ai::filament.projects.change_writer_blocked_draft'),
                'ai_running' => false,
                'queue_processing' => false,
            ];
        }

        $aiRunning = SeoProjectRun::query()
            ->where('project_id', $projectId)
            ->notConsolidated()
            ->whereIn('status', [SeoProjectRun::STATUS_RUNNING, SeoProjectRun::STATUS_STOPPING])
            ->exists();

        $queueProcessing = false;
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'publish_queue_status')) {
            $queueProcessing = SeoProjectTask::query()
                ->where('project_id', $projectId)
                ->active()
                ->where('publish_queue_status', ContentProjectPublishQueueStatus::Processing->value)
                ->exists();
        }

        $blockedReason = null;
        if ($aiRunning) {
            $blockedReason = (string) __('seo-content-ai::filament.projects.change_writer_blocked_ai_running');
        } elseif ($queueProcessing) {
            $blockedReason = (string) __('seo-content-ai::filament.projects.change_writer_blocked_queue_processing');
        }

        return [
            'can_change' => $blockedReason === null,
            'blocked_reason' => $blockedReason,
            'ai_running' => $aiRunning,
            'queue_processing' => $queueProcessing,
        ];
    }

    /**
     * @return array{
     *     ok: true,
     *     project_id: int,
     *     from_user_id: int,
     *     to_user_id: int,
     *     articles_synced: int,
     * }|array{
     *     ok: false,
     *     code: string,
     *     reason: string,
     *     project_id: int,
     *     metadata?: array<string, mixed>,
     * }
     */
    public function changeWriter(SeoProject $project, int $newWriterId): array
    {
        $projectId = (int) $project->getKey();
        $gate = $this->changeWriterGate($project);
        if (! $gate['can_change']) {
            return [
                'ok' => false,
                'code' => ContentProjectActionCodes::LIFECYCLE_INVALID,
                'reason' => (string) ($gate['blocked_reason'] ?? ContentProjectActionCodes::LIFECYCLE_INVALID),
                'project_id' => $projectId,
                'metadata' => ['gate' => $gate],
            ];
        }

        if ($newWriterId <= 0 || SeoOpsSystemUser::isSystemUserId($newWriterId)) {
            return [
                'ok' => false,
                'code' => ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                'reason' => ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                'project_id' => $projectId,
                'metadata' => ['user_id' => $newWriterId],
            ];
        }

        $fromUserId = (int) ($project->user_id ?? 0);
        if ($fromUserId === $newWriterId) {
            return [
                'ok' => false,
                'code' => ContentProjectActionCodes::VALIDATION_FAILED,
                'reason' => (string) __('seo-content-ai::filament.projects.change_writer_same_writer'),
                'project_id' => $projectId,
            ];
        }

        return DB::connection('omi_seo_ai')->transaction(function () use ($projectId, $newWriterId, $fromUserId): array {
            /** @var SeoProject|null $locked */
            $locked = SeoProject::query()
                ->whereKey($projectId)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof SeoProject) {
                return [
                    'ok' => false,
                    'code' => ContentProjectActionCodes::PROJECT_NOT_FOUND,
                    'reason' => ContentProjectActionCodes::PROJECT_NOT_FOUND,
                    'project_id' => $projectId,
                ];
            }

            $result = $this->applyLockedReassignment($locked, $newWriterId, 0);
            if (($result['ok'] ?? false) === true && (int) $result['from_user_id'] <= 0) {
                $result['from_user_id'] = $fromUserId;
            }

            return $result;
        });
    }

    /**
     * Swap writers between two execution projects atomically:
     * Project A receives Project B's writer, Project B receives Project A's original writer.
     *
     * Both sides go through {@see applyLockedReassignment()} (same gate, capacity and article-owner
     * sync as {@see changeWriter()}) inside ONE transaction; any failure rolls back both sides.
     * $expected*WriterId = assignments the operator confirmed (revalidated under row locks).
     *
     * @return array{
     *     ok: true,
     *     project_id: int,
     *     swap_project_id: int,
     *     project_from_user_id: int,
     *     project_to_user_id: int,
     *     articles_synced: int,
     *     swap_articles_synced: int,
     * }|array{
     *     ok: false,
     *     code: string,
     *     reason: string,
     *     project_id: int,
     *     metadata?: array<string, mixed>,
     * }
     */
    public function swapWriters(
        SeoProject $project,
        int $swapProjectId,
        int $expectedCurrentWriterId,
        int $expectedSwapWriterId,
    ): array {
        $projectId = (int) $project->getKey();

        if ($swapProjectId <= 0 || $swapProjectId === $projectId) {
            return $this->swapFail(
                ContentProjectActionCodes::VALIDATION_FAILED,
                (string) __('seo-content-ai::filament.projects.change_writer_swap_invalid_target'),
                $projectId,
                ['swap_project_id' => $swapProjectId],
            );
        }

        try {
            return DB::connection('omi_seo_ai')->transaction(function () use ($projectId, $swapProjectId, $expectedCurrentWriterId, $expectedSwapWriterId): array {
                // Lock both rows in id order so concurrent swaps on the same pair cannot deadlock.
                $locked = SeoProject::query()
                    ->whereKey([$projectId, $swapProjectId])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy(static fn (SeoProject $row): int => (int) $row->getKey());

                $a = $locked->get($projectId);
                $b = $locked->get($swapProjectId);
                if (! $a instanceof SeoProject) {
                    return $this->swapFail(ContentProjectActionCodes::PROJECT_NOT_FOUND, ContentProjectActionCodes::PROJECT_NOT_FOUND, $projectId);
                }
                // Swap is month-scoped: target must be in the same execution month as the project.
                if (! $b instanceof SeoProject || ! $this->isSwapEligible($b) || ! $this->sameMonth($a, $b)) {
                    return $this->swapFail(
                        ContentProjectActionCodes::VALIDATION_FAILED,
                        (string) __('seo-content-ai::filament.projects.change_writer_swap_invalid_target'),
                        $projectId,
                        ['swap_project_id' => $swapProjectId],
                    );
                }

                $writerA = (int) ($a->user_id ?? 0);
                $writerB = (int) ($b->user_id ?? 0);

                if ($writerA !== $expectedCurrentWriterId || $writerB !== $expectedSwapWriterId) {
                    return $this->swapFail(
                        ContentProjectActionCodes::CONFIRMATION_STALE,
                        (string) __('seo-content-ai::filament.projects.change_writer_swap_stale'),
                        $projectId,
                        [
                            'swap_project_id' => $swapProjectId,
                            'expected' => ['project' => $expectedCurrentWriterId, 'swap_project' => $expectedSwapWriterId],
                            'actual' => ['project' => $writerA, 'swap_project' => $writerB],
                        ],
                    );
                }

                if (! ContentProjectWriterAssignment::hasRealWriter($a) || ! ContentProjectWriterAssignment::hasRealWriter($b)) {
                    return $this->swapFail(
                        ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                        ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                        $projectId,
                        ['swap_project_id' => $swapProjectId],
                    );
                }

                // Same month: B's items leave writer B's workload as A's arrive → net capacity delta.
                $first = $this->applyLockedReassignment($a, $writerB, $b->registeredTaskCount());
                if (($first['ok'] ?? false) !== true) {
                    $first['metadata'] = array_merge((array) ($first['metadata'] ?? []), [
                        'swap_project_id' => $swapProjectId,
                        'failed_project_id' => $projectId,
                    ]);

                    return $first;
                }

                // A already released writer A's slots (same month) → no offset needed.
                $second = $this->applyLockedReassignment($b, $writerA, 0);
                if (($second['ok'] ?? false) !== true) {
                    $second['project_id'] = $projectId;
                    $second['metadata'] = array_merge((array) ($second['metadata'] ?? []), [
                        'swap_project_id' => $swapProjectId,
                        'failed_project_id' => $swapProjectId,
                    ]);

                    // Throwing rolls back the first reassignment (incl. article owner sync).
                    throw new ContentProjectWriterSwapAborted($second);
                }

                return [
                    'ok' => true,
                    'project_id' => $projectId,
                    'swap_project_id' => $swapProjectId,
                    'project_from_user_id' => $writerA,
                    'project_to_user_id' => $writerB,
                    'articles_synced' => (int) $first['articles_synced'],
                    'swap_articles_synced' => (int) $second['articles_synced'],
                ];
            });
        } catch (ContentProjectWriterSwapAborted $aborted) {
            return $aborted->result;
        }
    }

    /**
     * Swap targets: active execution projects of $writerId in the SAME month as $project
     * (excluding $project) that pass the gate. Usually 0 or 1 (one project per writer per month).
     *
     * @return array<int, string> project id => "domain · project name"
     */
    public function swapCandidateOptions(SeoProject $project, int $writerId): array
    {
        if ($writerId <= 0 || SeoOpsSystemUser::isSystemUserId($writerId) || $project->month === null) {
            return [];
        }

        $candidates = SeoProject::query()
            ->where('user_id', $writerId)
            ->whereKeyNot((int) $project->getKey())
            ->whereNull('archived_at')
            ->where('status', '!=', SeoProject::STATUS_DRAFT)
            ->where('kind', SeoProject::KIND_MONTHLY)
            ->whereDate('month', ContentProjectMonthContext::toDateString($project->month))
            ->orderBy('name')
            ->limit(200)
            ->get();

        $options = [];
        foreach ($candidates as $candidate) {
            if (! $this->isSwapEligible($candidate)) {
                continue;
            }
            $options[(int) $candidate->getKey()] = $this->swapProjectLabel($candidate);
        }

        return $options;
    }

    /**
     * "domain1, domain2 · Project name" — projects are domain-neutral, so domains come from items.
     */
    public function swapProjectLabel(SeoProject $project): string
    {
        $siteIds = SeoProjectTask::query()
            ->where('project_id', (int) $project->getKey())
            ->whereNotNull('site_id')
            ->distinct()
            ->pluck('site_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        if ((int) ($project->site_id ?? 0) > 0) {
            array_unshift($siteIds, (int) $project->site_id);
        }
        $siteIds = array_values(array_unique(array_filter($siteIds, static fn (int $id): bool => $id > 0)));

        $domains = [];
        if ($siteIds !== []) {
            $domains = Site::query()
                ->whereIn('id', $siteIds)
                ->orderBy('domain')
                ->pluck('domain')
                ->map(static fn (mixed $d): string => trim((string) $d))
                ->filter(static fn (string $d): bool => $d !== '')
                ->values()
                ->all();
        }

        $domainLabel = '—';
        if ($domains !== []) {
            $domainLabel = implode(', ', array_slice($domains, 0, 3));
            if (count($domains) > 3) {
                $domainLabel .= ' +'.(count($domains) - 3);
            }
        }

        return $domainLabel.' · '.trim((string) $project->name);
    }

    private function sameMonth(SeoProject $a, SeoProject $b): bool
    {
        if ($a->month === null || $b->month === null) {
            return false;
        }

        return ContentProjectMonthContext::toDateString($a->month) === ContentProjectMonthContext::toDateString($b->month);
    }

    private function isSwapEligible(SeoProject $project): bool
    {
        if ($project->isArchive() || $project->isProjectArchived()) {
            return false;
        }

        return $this->changeWriterGate($project)['can_change'];
    }

    /**
     * Shared reassignment core (caller holds the row lock inside a transaction).
     *
     * @param  int  $releasedTaskCount  items the target writer gives up in the same month (swap only)
     * @return array{ok: true, project_id: int, from_user_id: int, to_user_id: int, articles_synced: int}|array{ok: false, code: string, reason: string, project_id: int, metadata?: array<string, mixed>}
     */
    private function applyLockedReassignment(SeoProject $locked, int $newWriterId, int $releasedTaskCount): array
    {
        $projectId = (int) $locked->getKey();

        $liveGate = $this->changeWriterGate($locked);
        if (! $liveGate['can_change']) {
            return [
                'ok' => false,
                'code' => ContentProjectActionCodes::LIFECYCLE_INVALID,
                'reason' => (string) ($liveGate['blocked_reason'] ?? ContentProjectActionCodes::LIFECYCLE_INVALID),
                'project_id' => $projectId,
                'metadata' => ['gate' => $liveGate],
            ];
        }

        if ($newWriterId <= 0 || SeoOpsSystemUser::isSystemUserId($newWriterId)) {
            return [
                'ok' => false,
                'code' => ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                'reason' => ContentProjectActionCodes::SYSTEM_USER_REJECTED,
                'project_id' => $projectId,
                'metadata' => ['user_id' => $newWriterId],
            ];
        }

        $liveFrom = (int) ($locked->user_id ?? 0);
        if ($liveFrom === $newWriterId) {
            return [
                'ok' => false,
                'code' => ContentProjectActionCodes::VALIDATION_FAILED,
                'reason' => (string) __('seo-content-ai::filament.projects.change_writer_same_writer'),
                'project_id' => $projectId,
            ];
        }

        $incoming = $locked->registeredTaskCount();
        $month = $locked->month ?? ContentProjectMonthContext::current();
        $this->lockWriterMonthProjects($newWriterId, $month);

        $capacity = $this->capacityGate->assertCanAccept($newWriterId, $month, $incoming - max(0, $releasedTaskCount));
        if (($capacity['ok'] ?? false) !== true) {
            return [
                'ok' => false,
                'code' => (string) ($capacity['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED),
                'reason' => (string) ($capacity['code'] ?? ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED),
                'project_id' => $projectId,
                'metadata' => [
                    'remaining' => (int) ($capacity['remaining'] ?? 0),
                    'incoming' => $incoming,
                    'user_id' => $newWriterId,
                ],
            ];
        }

        $locked->user_id = $newWriterId;
        $locked->save();

        $articlesSynced = 0;
        if (ContentProjectWriterAssignment::hasRealWriter($locked)) {
            $articlesSynced = $this->articleOwnerSync->syncProjectArticles($locked->fresh() ?? $locked);
        }

        return [
            'ok' => true,
            'project_id' => $projectId,
            'from_user_id' => $liveFrom,
            'to_user_id' => $newWriterId,
            'articles_synced' => $articlesSynced,
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{ok: false, code: string, reason: string, project_id: int, metadata: array<string, mixed>}
     */
    private function swapFail(string $code, string $reason, int $projectId, array $metadata = []): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'reason' => $reason,
            'project_id' => $projectId,
            'metadata' => $metadata,
        ];
    }

    private function lockWriterMonthProjects(int $userId, mixed $month): void
    {
        if ($userId <= 0) {
            return;
        }

        $monthDate = ContentProjectMonthContext::toDateString($month);

        SeoProject::query()
            ->where('user_id', $userId)
            ->where('status', '!=', SeoProject::STATUS_DRAFT)
            ->whereDate('month', $monthDate)
            ->lockForUpdate()
            ->get(['id']);
    }
}
