<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Filament\Pages;


use Omnichannel\Addons\Seo\Filament\Pages\SeoPanelPage;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithContentProjectPublishingActions;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\AutoScheduleProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\RecoverStuckPublishingCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ReturnToContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\UnscheduleProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectAutoScheduleService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectQueueHealthService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Publishing\PublishingCadencePolicy;
use Omnichannel\Addons\Publishing\Support\PublishingQueue\PublishingQueueStuckPublishingDefinition;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Content\Support\SystemDateTime;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * Publishing Queue hub — nested under Dự án module, slug /publishing-queue.
 */
final class PublishingQueueHub extends SeoPanelPage
{
    use InteractsWithContentProjectPublishingActions;

    protected static ?string $slug = 'publishing-queue';

    protected static ?string $navigationIcon = 'heroicon-o-queue-list';

    protected static ?string $navigationGroup = null;

    protected static ?int $navigationSort = \Omnichannel\Addons\Seo\Support\SeoUserNavigation::SORT_PROJECTS + 3;

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'seo-content-ai::filament.pages.publishing-queue-hub';

    public static function getNavigationParentItem(): ?string
    {
        return SeoProjectResource::getNavigationLabel();
    }

    #[Url]
    public ?int $projectId = null;

    #[Url(as: 'state')]
    public string $stateFilter = '';

    public ?SeoProject $project = null;

    public string $search = '';

    public string $searchInput = '';

    public bool $bulkRunning = false;

    /** @var list<int> Presentation-only pending row ids */
    public array $pendingTaskIds = [];

    public ?string $pendingOp = null;

    /** updating | accepted | null — presentation only, not DB enum */
    public ?string $pendingPhase = null;

    public ?string $pendingOperationId = null;

    public string $recoverTarget = 'scheduled';

    public static function getNavigationLabel(): string
    {
        return __('seo-content-ai::filament.projects.publishing_queue_nav_label');
    }

    public static function canAccess(): bool
    {
        return SeoAccessControl::canManageContentProjectWorkflow();
    }

    public function mount(): void
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);
        $this->resolveProject();
        $this->searchInput = $this->search;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->project instanceof SeoProject
            ? __('seo-content-ai::filament.projects.publishing_queue_title', ['name' => (string) $this->project->name])
            : __('seo-content-ai::filament.projects.publishing_queue_hub_title');
    }

    public function updatedProjectId(): void
    {
        $this->resolveProject();
        $this->clearFilters();
    }

    public function applySearch(): void
    {
        $this->search = trim($this->searchInput);
    }

    public function clearSearch(): void
    {
        $this->searchInput = '';
        $this->search = '';
    }

    public function updatedStateFilter(): void
    {
    }

    private function resolveProject(): void
    {
        $this->project = null;
        if ($this->projectId === null || $this->projectId <= 0) {
            return;
        }

        $requestedProjectId = $this->projectId;
        $project = SeoProjectResource::getRecordRouteBindingEloquentQuery()->find($requestedProjectId);
        // Reuse Content Project workspace access (canView + domain-neutral item ownership).
        // Never canAccessSite(0) — that clears projectId for execution projects with null site_id.
        if (! $project instanceof SeoProject || ! SeoProjectResource::canAccessPublishingQueueProject($project)) {
            $this->projectId = null;

            return;
        }

        // Keep URL projectId stable after successful resolve (Livewire #[Url]).
        $this->projectId = $requestedProjectId;
        $this->project = $project;
    }

    /**
     * @return array{stats: array<string, int>, rows: list<array<string, mixed>>}
     */
    public function getQueuePayloadProperty(): array
    {
        return app(ContentProjectPublishingQueueReadModel::class)->forHub(
            $this->project instanceof SeoProject ? (int) $this->project->getKey() : null,
            [
                'search' => $this->search,
                'state' => $this->stateFilter,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getQueueHealthProperty(): array
    {
        $siteIds = null;
        $projectId = null;
        if ($this->project instanceof SeoProject) {
            $projectId = (int) $this->project->getKey();
            $resolved = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard::class)
                ->resolveProjectQueueHealthSiteIds($this->project);
            // Never pass [0] — empty means "no site filter beyond projectId".
            $siteIds = $resolved !== [] ? $resolved : null;
        }

        $connectionId = null;
        $current = \Omnichannel\Addons\Seo\Support\SeoConnectionContext::current();
        if ($current instanceof \App\Models\SeoDatabaseConnection) {
            $connectionId = (int) $current->getKey();
        }

        return app(ContentProjectQueueHealthService::class)->snapshot($siteIds, $connectionId, $projectId);
    }

    /**
     * Active/recovering site health incidents for the current Publishing Queue scope.
     *
     * @return array{incidents: list<array<string, mixed>>, by_site_id: array<int, array<string, mixed>>}
     */
    public function getSiteHealthAlertsProperty(): array
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (! $user instanceof \App\Models\User) {
            return ['incidents' => [], 'by_site_id' => []];
        }

        $alert = app(\Omnichannel\Addons\SiteSync\Services\SiteHealth\GlobalSiteHealthReadModel::class)->forUser($user);
        $incidents = is_array($alert['incidents'] ?? null) ? $alert['incidents'] : [];
        if ($incidents === []) {
            return ['incidents' => [], 'by_site_id' => []];
        }

        if ($this->project instanceof SeoProject) {
            $scopedSiteIds = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard::class)
                ->resolveProjectQueueHealthSiteIds($this->project);
            if ($scopedSiteIds !== []) {
                $incidents = array_values(array_filter(
                    $incidents,
                    static fn (array $item): bool => in_array((int) ($item['site_id'] ?? 0), $scopedSiteIds, true),
                ));
            }
        }

        if ($incidents === []) {
            return ['incidents' => [], 'by_site_id' => []];
        }

        $siteIds = array_values(array_map(static fn (array $i): int => (int) ($i['site_id'] ?? 0), $incidents));
        $fingerprints = [];
        foreach ($incidents as $i) {
            $sid = (int) ($i['site_id'] ?? 0);
            $fingerprints[$sid] = isset($i['fingerprint']) && is_string($i['fingerprint']) ? $i['fingerprint'] : null;
        }

        $affected = app(\Omnichannel\Addons\Publishing\Services\Publishing\PublishingSiteHealthTracker::class)
            ->affectedSummaryForSites($siteIds, $fingerprints);

        $enriched = [];
        $bySiteId = [];
        foreach ($incidents as $item) {
            $sid = (int) ($item['site_id'] ?? 0);
            $status = (string) ($item['status'] ?? 'degraded');
            $summary = $affected[$sid] ?? ['affected_count' => 0, 'next_retry_at' => null, 'tasks' => []];
            $nextRetryDisplay = $summary['next_retry_at'] !== null
                ? SystemDateTime::formatDateTime($summary['next_retry_at'])
                : null;
            $lastCheckedDisplay = ! empty($item['last_checked_at'])
                ? SystemDateTime::formatDateTime($item['last_checked_at'])
                : null;
            $detectedDisplay = ! empty($item['detected_at'])
                ? SystemDateTime::formatDateTime($item['detected_at'])
                : null;

            $statusLabel = match ($status) {
                'unreachable', 'down' => 'Unreachable',
                'action_required' => 'Action Required',
                'recovering' => 'Recovering',
                'degraded', 'suspected' => 'Degraded',
                default => 'Healthy',
            };

            $row = $item + [
                'status_label' => $statusLabel,
                'affected_count' => (int) ($summary['affected_count'] ?? 0),
                'next_retry_display' => $nextRetryDisplay ?: '—',
                'last_checked_display' => $lastCheckedDisplay ?: '—',
                'detected_display' => $detectedDisplay ?: '—',
                'affected_tasks' => $summary['tasks'] ?? [],
                'recovery_status_label' => $status === 'recovering'
                    ? 'Đang phục hồi (chờ xác nhận thành công lần 2)'
                    : 'Đang theo dõi tự động',
            ];
            $enriched[] = $row;
            $bySiteId[$sid] = [
                'status' => $status,
                'label' => $statusLabel,
                'reason' => (string) ($item['reason'] ?? ''),
                'error_code' => (string) ($item['error_code'] ?? ''),
            ];
        }

        return ['incidents' => $enriched, 'by_site_id' => $bySiteId];
    }

    public function probeSiteHealth(int $siteId): void
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        abort_unless($user instanceof \App\Models\User && SeoAccessControl::canManageContentProjectWorkflow(), 403);
        abort_unless(app(\App\Core\Sites\SiteAccess::class)->canAccessSite($siteId, $user), 403);

        $site = \App\Models\Site::query()->findOrFail($siteId);
        app(\Omnichannel\Addons\SiteSync\Services\SiteHealth\SiteHealthMonitor::class)->check($site);

        Notification::make()
            ->title('Đã kiểm tra lại sức khỏe website: '.$site->domain)
            ->success()
            ->send();
    }

    public function getTimezoneLabelProperty(): string
    {
        return SystemDateTime::timezoneChip();
    }

    public function getTimezoneNameProperty(): string
    {
        return SystemDateTime::timezone();
    }

    public function getDateTimeSettingsUrlProperty(): ?string
    {
        if (! \Omnichannel\Addons\Seo\Filament\Pages\SeoSettingsDateTime::canAccess()) {
            return null;
        }

        return \Omnichannel\Addons\Seo\Filament\Pages\SeoSettingsDateTime::getUrl();
    }

    /**
     * Eligible (unscheduled) count + estimated completion per cadence — scoped to current project, scope, and filters.
     *
     * @return array<string, array{eligible: int, first_publish_at: string|null, last_publish_at: string|null}>
     */
    public function getCadencePreviewProperty(): array
    {
        $out = [];
        $scoped = $this->quickActionTaskIdsByProject();
        $service = app(ContentProjectAutoScheduleService::class);

        foreach (PublishingCadencePolicy::modes() as $mode) {
            $eligible = 0;
            $blockedError = 0;
            $activePublishing = 0;
            $firstAt = null;
            $lastAt = null;

            foreach ($scoped as $projectId => $taskIds) {
                $project = $this->resolveAccessibleProjectById($projectId);
                if (! $project instanceof SeoProject) {
                    continue;
                }
                $preview = $service->preview($project, $taskIds, [
                    'mode' => $mode,
                    'allow_reschedule' => true,
                ]);
                $eligible += count($preview['eligible_ids'] ?? []);
                foreach ($preview['excluded'] ?? [] as $ex) {
                    $reason = (string) ($ex['reason'] ?? '');
                    if ($reason === 'blocked_error') {
                        $blockedError++;
                    } elseif ($reason === 'publishing') {
                        $activePublishing++;
                    }
                }
                $pFirst = $preview['first_publish_at'] ?? null;
                $pLast = $preview['last_publish_at'] ?? null;
                if (is_string($pFirst) && $pFirst !== '' && ($firstAt === null || strcmp($pFirst, $firstAt) < 0)) {
                    $firstAt = $pFirst;
                }
                if (is_string($pLast) && $pLast !== '' && ($lastAt === null || strcmp($pLast, $lastAt) > 0)) {
                    $lastAt = $pLast;
                }
            }

            $out[$mode] = [
                'eligible' => $eligible,
                'blocked_error' => $blockedError,
                'unpublished_total' => $eligible + $blockedError + $activePublishing,
                'first_publish_at' => $firstAt,
                'last_publish_at' => $lastAt,
            ];
        }

        return $out;
    }

    /**
     * Map project_id => list<int> task IDs for Quick Actions across the whole project/site scope
     * (independent of table stateFilter, search, or pagination). Empty taskIds list = all eligible in project.
     *
     * @return array<int, list<int>>
     */
    protected function quickActionTaskIdsByProject(): array
    {
        if ($this->project instanceof SeoProject) {
            return [(int) $this->project->getKey() => []];
        }

        $grouped = [];
        $projectIds = \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()
            ->active()
            ->whereNotNull('publishing_queued_at')
            ->whereNull('publish_published_at')
            ->distinct()
            ->pluck('project_id');

        foreach ($projectIds as $rawPid) {
            $pid = (int) $rawPid;
            if ($pid > 0 && $this->resolveAccessibleProjectById($pid) instanceof SeoProject) {
                $grouped[$pid] = [];
            }
        }

        return $grouped;
    }

    private function resolveAccessibleProjectById(int $projectId): ?SeoProject
    {
        if ($this->project instanceof SeoProject && (int) $this->project->getKey() === $projectId) {
            return $this->project;
        }
        if ($projectId <= 0) {
            return null;
        }
        $project = SeoProjectResource::getRecordRouteBindingEloquentQuery()->find($projectId);
        if (! $project instanceof SeoProject || ! SeoProjectResource::canAccessPublishingQueueProject($project)) {
            return null;
        }

        return $project;
    }

    public function getStuckPublishingIdsProperty(): array
    {
        $ids = [];
        foreach ($this->queuePayload['rows'] ?? [] as $row) {
            if (! PublishingQueueStuckPublishingDefinition::matches($row)) {
                continue;
            }
            $ids[] = (int) ($row['task_id'] ?? 0);
        }

        return array_values(array_filter($ids, static fn (int $id): bool => $id > 0));
    }

    public function applyStateFilter(string $state): void
    {
        $this->stateFilter = $state === $this->stateFilter ? '' : $state;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->searchInput = '';
        $this->stateFilter = '';
    }

    public function clearSelection(): void
    {
        // Selection removed from Publishing Queue; kept for InteractsWithContentProjectPublishingActions.
    }

    /**
     * @return list<int>
     */
    protected function selectedItemIds(): array
    {
        return [];
    }

    /** Temporary project for row actions when hub filter = all projects. */
    private ?SeoProject $actionProjectOverride = null;

    public function returnOne(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new ReturnToContentProjectCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
            ), 'return_to_content_project');
        });
    }

    /**
     * Individual cadence schedule (urgent | normal) — same policy as bulk.
     */
    public function scheduleOneCadence(int $taskId, string $mode): void
    {
        if (! $this->assertCadenceMode($mode)) {
            return;
        }

        $this->withProjectFromTask($taskId, function () use ($taskId, $mode): void {
            $this->dispatchPublishingCommand(new AutoScheduleProjectItemsCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
                ['mode' => $mode, 'allow_reschedule' => true],
            ), 'auto_schedule');
        });
    }

    /** Legacy entry point — maps to Normal cadence. */
    public function scheduleOne(int $taskId): void
    {
        $this->scheduleOneCadence($taskId, PublishingCadencePolicy::NORMAL);
    }

    public function unscheduleOne(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new UnscheduleProjectItemsCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
            ), 'unschedule');
        });
    }

    public function publishOneNow(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\PublishProjectItemsNowCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
            ), 'publish_now');
        });
    }

    public function retryPublishOne(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\RetryProjectItemPublishingCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
            ), 'retry');
        });
    }

    public function cancelPublishOne(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\CancelProjectItemPublishingCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
            ), 'cancel');
        });
    }

    /**
     * Quick Actions cadence: every eligible unscheduled item in current project, scope, and filter;
     * existing schedules and retry backoff are never overwritten.
     */
    public function scheduleProjectCadence(string $mode): void
    {
        if (! $this->assertCadenceMode($mode)) {
            return;
        }

        $scoped = $this->quickActionTaskIdsByProject();
        if ($scoped === []) {
            Notification::make()->warning()->title('Không có bài đủ điều kiện trong phạm vi hiện tại.')->send();

            return;
        }

        foreach ($scoped as $projectId => $taskIds) {
            $project = $this->resolveAccessibleProjectById($projectId);
            if (! $project instanceof SeoProject) {
                continue;
            }
            $previous = $this->actionProjectOverride;
            $this->actionProjectOverride = $project;
            try {
                $this->dispatchPublishingCommand(new AutoScheduleProjectItemsCommand(
                    (int) $project->getKey(),
                    $taskIds,
                    ['mode' => $mode, 'allow_reschedule' => true],
                ), 'auto_schedule');
            } finally {
                $this->actionProjectOverride = $previous;
            }
        }
    }

    /** Legacy entry point (trait) — maps to Normal cadence, project scope. */
    public function runAutoSchedule(): void
    {
        $this->scheduleProjectCadence(PublishingCadencePolicy::NORMAL);
    }

    /**
     * Trait hook: cadence apply reports count + estimated completion (trait sends no success toast).
     *
     * @param  list<int>  $embedded
     */
    protected function afterPublishingCommandSuccess(string $op, array $embedded, object $result): void
    {
        $message = (string) ($result->message ?? '');
        if ($op !== 'auto_schedule' || ! str_starts_with($message, 'Đã lên lịch')) {
            return;
        }

        Notification::make()->success()->title('Đã lên lịch xuất bản')->body($message)->send();
    }

    private function assertCadenceMode(string $mode): bool
    {
        if (PublishingCadencePolicy::isCadenceMode($mode)) {
            return true;
        }

        Notification::make()->warning()->title('Chế độ xuất bản không hợp lệ.')->send();

        return false;
    }

    public function recoverOne(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new RecoverStuckPublishingCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
                $this->recoverTarget,
                force: false,
            ), 'recover_stuck');
        });
    }

    public function forceRecoverOne(int $taskId): void
    {
        $this->withProjectFromTask($taskId, function () use ($taskId): void {
            $this->dispatchPublishingCommand(new RecoverStuckPublishingCommand(
                (int) $this->requireProject()->getKey(),
                [$taskId],
                $this->recoverTarget,
                force: true,
            ), 'recover_stuck');
        });
    }

    public function refreshQueueHealth(): void
    {
        // Livewire recomputes computed props on next render.
        unset($this->queueHealth, $this->queuePayload);
    }

    protected function getHeaderActions(): array
    {
        if (! $this->project instanceof SeoProject) {
            return [];
        }

        return [
            Actions\Action::make('back_to_project')
                ->label(__('seo-content-ai::filament.projects.ops_items_heading'))
                ->icon('heroicon-o-arrow-left')
                ->color('gray')
                ->url(SeoProjectResource::getUrl('view', ['record' => $this->project])),
        ];
    }

    protected function requireProject(): SeoProject
    {
        if ($this->actionProjectOverride instanceof SeoProject) {
            return $this->actionProjectOverride;
        }

        if ($this->project instanceof SeoProject) {
            return $this->project;
        }

        Notification::make()
            ->warning()
            ->title((string) __('seo-content-ai::filament.projects.publishing_queue_hub_select_project'))
            ->body((string) __('seo-content-ai::filament.projects.publishing_queue_hub_actions_disabled_hint'))
            ->send();

        throw new Halt;
    }

    /**
     * @param  callable(): void  $callback
     */
    private function withProjectFromTask(int $taskId, callable $callback): void
    {
        $this->withProjectFromItems([$taskId], $callback);
    }

    /**
     * @param  list<int>  $taskIds
     * @param  callable(): void  $callback
     */
    private function withProjectFromItems(array $taskIds, callable $callback): void
    {
        if ($this->project instanceof SeoProject || $this->actionProjectOverride instanceof SeoProject) {
            $callback();

            return;
        }

        $previous = $this->actionProjectOverride;
        $this->actionProjectOverride = $this->loadAccessibleProjectForTasks($taskIds);
        try {
            $callback();
        } finally {
            $this->actionProjectOverride = $previous;
        }
    }

    /**
     * @param  list<int>  $taskIds
     */
    private function loadAccessibleProjectForTasks(array $taskIds): SeoProject
    {
        $ids = array_values(array_filter(array_map(
            static fn (mixed $id): int => (int) $id,
            $taskIds,
        ), static fn (int $id): bool => $id > 0));

        if ($ids === []) {
            Notification::make()
                ->warning()
                ->title((string) __('seo-content-ai::filament.projects.publishing_queue_hub_select_project'))
                ->body((string) __('seo-content-ai::filament.projects.queue_select_required'))
                ->send();

            throw new Halt;
        }

        $projectIds = SeoProjectTask::query()
            ->whereIn('id', $ids)
            ->pluck('project_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($projectIds->count() !== 1) {
            Notification::make()
                ->warning()
                ->title((string) __('seo-content-ai::filament.projects.publishing_queue_hub_select_project'))
                ->body((string) __('seo-content-ai::filament.projects.publishing_queue_hub_actions_disabled_hint'))
                ->send();

            throw new Halt;
        }

        $project = SeoProjectResource::getRecordRouteBindingEloquentQuery()->find((int) $projectIds->first());
        if (! $project instanceof SeoProject || ! SeoProjectResource::canAccessPublishingQueueProject($project)) {
            Notification::make()
                ->danger()
                ->title(__('publishing::filament.queue_hub.project_not_found'))
                ->send();

            throw new Halt;
        }

        return $project;
    }
}
