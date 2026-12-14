<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Services\Publishing;

use App\Models\Site;
use App\Support\RuntimeLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\ContentProjects\Enums\ContentProjectPublishQueueStatus;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishFailureClassification;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishingSiteIncidentClassifier;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishingSiteIncidentSignal;
use Omnichannel\Addons\SiteSync\Models\SiteHealthState;
use Omnichannel\Addons\SiteSync\Services\SiteHealth\SiteHealthResult;
use Omnichannel\Addons\SiteSync\Services\SiteHealth\SiteHealthStateService;
use Throwable;

/**
 * Aggregates publishing failures by site_id + error fingerprint into SiteHealthStateService
 * and feeds publish-success recovery signals without duplicating state machines or notifications.
 */
final class PublishingSiteHealthTracker
{
    public const AGGREGATION_WINDOW_MINUTES = 30;

    public function __construct(
        private readonly PublishingSiteIncidentClassifier $classifier,
        private readonly SiteHealthStateService $states,
    ) {}

    public function recordFailure(SeoProjectTask $task, PublishFailureClassification $classification): void
    {
        try {
            if (! Schema::connection('omi_seo_ai')->hasTable('seo_site_health_states')) {
                return;
            }

            $signal = $this->classifier->classify($classification);
            if (! $signal instanceof PublishingSiteIncidentSignal) {
                return;
            }

            $siteId = $this->resolveSiteId($task);
            if ($siteId <= 0) {
                return;
            }

            $site = Site::query()->find($siteId);
            if (! $site instanceof Site) {
                return;
            }

            $distinctCount = $this->countDistinctAffectedTasksInWindow($siteId, $signal->fingerprint, (int) $task->getKey());

            $result = SiteHealthResult::failed(
                status: $signal->stateStatus,
                severity: $signal->severity,
                code: $signal->errorCode,
                reason: $signal->reason,
                stages: [
                    'publishing_queue' => [
                        'status' => 'failed',
                        'detail' => $signal->errorCode.' ('.$distinctCount.' bài)',
                    ],
                ],
                technical: $classification->message,
                source: 'publishing_queue',
                fingerprint: $signal->fingerprint,
                incidentCategory: $signal->category,
                confirmThreshold: $signal->confirmThreshold,
                distinctAffectedCount: $distinctCount,
            );

            $this->states->record($site, $result);
        } catch (Throwable $e) {
            RuntimeLogger::warning('publishing.site_health_track_failure_error', [
                'task_id' => (int) $task->getKey(),
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function recordSuccess(SeoProjectTask $task): void
    {
        try {
            if (! Schema::connection('omi_seo_ai')->hasTable('seo_site_health_states')) {
                return;
            }

            $siteId = $this->resolveSiteId($task);
            if ($siteId <= 0) {
                return;
            }

            $hasOpen = SiteHealthState::query()
                ->where('site_id', $siteId)
                ->whereNotNull('active_incident_id')
                ->exists();

            if (! $hasOpen) {
                return;
            }

            $site = Site::query()->find($siteId);
            if (! $site instanceof Site) {
                return;
            }

            $this->states->record($site, SiteHealthResult::ok(
                stages: [
                    'publishing_queue' => [
                        'status' => 'ok',
                        'detail' => 'Published task #'.(int) $task->getKey(),
                    ],
                ],
                source: 'publishing_queue',
            ));
        } catch (Throwable $e) {
            RuntimeLogger::warning('publishing.site_health_track_recovery_error', [
                'task_id' => (int) $task->getKey(),
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Query distinct affected tasks & earliest next_publish_retry_at directly from seo_project_tasks
     * (cross-project, no duplicate JSON column).
     *
     * @param  list<int>  $siteIds
     * @param  array<int, string|null>  $fingerprintBySiteId
     * @return array<int, array{affected_count: int, next_retry_at: ?CarbonInterface, tasks: list<array<string, mixed>>}>
     */
    public function affectedSummaryForSites(array $siteIds, array $fingerprintBySiteId = []): array
    {
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        if ($siteIds === []) {
            return [];
        }

        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_project_tasks') || ! $schema->hasColumn('seo_project_tasks', 'publish_queue_status')) {
            return [];
        }

        $tasks = SeoProjectTask::query()
            ->active()
            ->whereIn('publish_queue_status', [
                ContentProjectPublishQueueStatus::Retrying->value,
                ContentProjectPublishQueueStatus::Failed->value,
            ])
            ->where(static function ($q) use ($siteIds): void {
                $q->whereIn('site_id', $siteIds)
                    ->orWhere(static function ($sub) use ($siteIds): void {
                        $sub->where(static fn ($n) => $n->whereNull('site_id')->orWhere('site_id', 0))
                            ->whereHas('project', static fn ($p) => $p->whereIn('site_id', $siteIds));
                    });
            })
            ->with(['article:id,title,site_id', 'project:id,name,site_id'])
            ->orderBy('id')
            ->get();

        $grouped = [];
        foreach ($siteIds as $sid) {
            $grouped[$sid] = ['affected_count' => 0, 'next_retry_at' => null, 'tasks' => [], '_seen' => []];
        }

        foreach ($tasks as $task) {
            $sid = $this->resolveSiteId($task);
            if ($sid <= 0 || ! isset($grouped[$sid])) {
                continue;
            }

            $taskId = (int) $task->getKey();
            if (isset($grouped[$sid]['_seen'][$taskId])) {
                continue;
            }

            $expectedFingerprint = $fingerprintBySiteId[$sid] ?? null;
            if ($expectedFingerprint !== null && $expectedFingerprint !== '') {
                $signal = $this->classifyTaskError($task);
                if (! $signal instanceof PublishingSiteIncidentSignal || $signal->fingerprint !== $expectedFingerprint) {
                    continue;
                }
            }

            $grouped[$sid]['_seen'][$taskId] = true;
            $grouped[$sid]['affected_count']++;

            if ((string) ($task->publish_queue_status ?? '') === ContentProjectPublishQueueStatus::Retrying->value
                && $task->next_publish_retry_at instanceof CarbonInterface) {
                $currentMin = $grouped[$sid]['next_retry_at'];
                if ($currentMin === null || $task->next_publish_retry_at->lt($currentMin)) {
                    $grouped[$sid]['next_retry_at'] = $task->next_publish_retry_at;
                }
            }

            if (count($grouped[$sid]['tasks']) < 50) {
                $grouped[$sid]['tasks'][] = [
                    'task_id' => $taskId,
                    'title' => (string) ($task->article?->title ?? $task->keyword ?? ('#'.$taskId)),
                    'project_name' => (string) ($task->project?->name ?? ''),
                    'queue_status' => (string) ($task->publish_queue_status ?? ''),
                    'error_code' => (string) ($task->last_publish_error_code ?? ''),
                    'next_retry_at' => $task->next_publish_retry_at?->toIso8601String(),
                    'article_edit_url' => $task->article_id
                        ? ArticleResource::getUrl('edit', ['record' => (int) $task->article_id])
                        : null,
                ];
            }
        }

        foreach ($grouped as $sid => $entry) {
            unset($grouped[$sid]['_seen']);
        }

        return $grouped;
    }

    private function countDistinctAffectedTasksInWindow(int $siteId, string $fingerprint, int $currentTaskId): int
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_project_tasks')) {
            return 1;
        }

        $timeCol = $schema->hasColumn('seo_project_tasks', 'last_publish_failed_at')
            ? 'last_publish_failed_at'
            : 'last_publish_attempt_at';

        $candidates = SeoProjectTask::query()
            ->active()
            ->whereIn('publish_queue_status', [
                ContentProjectPublishQueueStatus::Retrying->value,
                ContentProjectPublishQueueStatus::Failed->value,
            ])
            ->where(static function ($q) use ($siteId): void {
                $q->where('site_id', $siteId)
                    ->orWhere(static function ($sub) use ($siteId): void {
                        $sub->where(static fn ($n) => $n->whereNull('site_id')->orWhere('site_id', 0))
                            ->whereHas('project', static fn ($p) => $p->where('site_id', $siteId));
                    });
            })
            ->where($timeCol, '>=', now()->subMinutes(self::AGGREGATION_WINDOW_MINUTES))
            ->get();

        $distinctIds = [$currentTaskId => true];
        foreach ($candidates as $candidate) {
            $signal = $this->classifyTaskError($candidate);
            if ($signal instanceof PublishingSiteIncidentSignal && $signal->fingerprint === $fingerprint) {
                $distinctIds[(int) $candidate->getKey()] = true;
            }
        }

        return count($distinctIds);
    }

    private function classifyTaskError(SeoProjectTask $task): ?PublishingSiteIncidentSignal
    {
        $code = trim((string) ($task->last_publish_error_code ?? ''));
        $message = trim((string) ($task->last_publish_error_message ?? $task->last_publish_error ?? ''));
        $httpStatus = isset($task->last_publish_http_status) ? (int) $task->last_publish_http_status : null;
        if ($code === '' && $message === '' && ($httpStatus === null || $httpStatus <= 0)) {
            return null;
        }

        $classification = new PublishFailureClassification(
            retryable: true,
            code: $code !== '' ? $code : 'unknown_error',
            message: $message,
            httpStatus: ($httpStatus !== null && $httpStatus > 0) ? $httpStatus : null,
        );

        return $this->classifier->classify($classification);
    }

    private function resolveSiteId(SeoProjectTask $task): int
    {
        $siteId = (int) ($task->site_id ?? 0);
        if ($siteId <= 0 && $task->article !== null) {
            $siteId = (int) ($task->article->site_id ?? 0);
        }
        if ($siteId <= 0 && $task->project !== null) {
            $siteId = (int) ($task->project->site_id ?? 0);
        }

        return $siteId;
    }
}
