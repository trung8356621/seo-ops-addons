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

    /** @var list<int> */
    public array $selectedTaskIds = [];

    public bool $bulkRunning = false;

    /** @var list<int> Presentation-only pending row ids */
    public array $pendingTaskIds = [];

    public ?string $pendingOp = null;

    /** updating | accepted | null — presentation only, not DB enum */
    public ?string $pendingPhase = null;

    public ?string $pendingOperationId = null;

    public bool $selectAllMatching = false;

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
        $this->selectedTaskIds = [];
        $this->selectAllMatching = false;
    }

    public function clearSearch(): void
    {
        $this->searchInput = '';
        $this->search = '';
        $this->selectedTaskIds = [];
        $this->selectAllMatching = false;
    }

    public function updatedStateFilter(): void
    {
        $this->selectedTaskIds = [];
        $this->selectAllMatching = false;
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
     * Eligible (unscheduled) count + estimated completion per cadence — project scope.
     *
     * @return array<string, array{eligible: int, first_publish_at: string|null, last_publish_at: string|null}>
     */
    public function getCadencePreviewProperty(): array
    {
        $out = [];
        foreach (PublishingCadencePolicy::modes() as $mode) {
            $preview = $this->project instanceof SeoProject
                ? app(ContentProjectAutoScheduleService::class)->preview($this->project, [], [
                    'mode' => $mode,
                    'allow_reschedule' => false,
                ])
                : [];
            $out[$mode] = [
                'eligible' => count($preview['eligible_ids'] ?? []),
                'first_publish_at' => $preview['first_publish_at'] ?? null,
                'last_publish_at' => $preview['last_publish_at'] ?? null,
            ];
        }

        return $out;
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
        $this->selectedTaskIds = [];
        $this->selectAllMatching = false;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->searchInput = '';
        $this->stateFilter = '';
        $this->selectedTaskIds = [];
        $this->selectAllMatching = false;
    }

    public function clearSelection(): void
    {
        $this->selectedTaskIds = [];
        $this->selectAllMatching = false;
    }

    /**
     * Client-driven selection sync. skipRender keeps checkbox UX instant.
     *
     * @param  list<int|string>  $ids
     */
    public function syncSelectedTaskIds(array $ids = []): void
    {
        $this->selectedTaskIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        )));
        $this->selectAllMatching = false;
        $this->skipRender();
    }

    public function selectPage(): void
    {
        $ids = [];
        foreach ($this->queuePayload['rows'] ?? [] as $row) {
            $id = (int) ($row['task_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $this->selectedTaskIds = array_values(array_unique($ids));
        $this->selectAllMatching = false;
        $this->skipRender();
    }

    public function selectAllMatchingResults(): void
    {
        $this->selectPage();
        $this->selectAllMatching = true;
    }

    public function togglePageSelection(): void
    {
        $pageIds = [];
        foreach ($this->queuePayload['rows'] ?? [] as $row) {
            $id = (int) ($row['task_id'] ?? 0);
            if ($id > 0) {
                $pageIds[] = $id;
            }
        }

        if ($pageIds === []) {
            return;
        }

        $selected = $this->selectedItemIds();
        $allSelected = count(array_diff($pageIds, $selected)) === 0;
        if ($allSelected) {
            $this->selectedTaskIds = array_values(array_diff($selected, $pageIds));
            $this->selectAllMatching = false;
            $this->skipRender();

            return;
        }

        $this->selectedTaskIds = array_values(array_unique(array_merge($selected, $pageIds)));
        $this->skipRender();
    }

    /**
     * @return list<int>
     */
    protected function selectedItemIds(): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $id): int => (int) $id,
            $this->selectedTaskIds,
        ), static fn (int $id): bool => $id > 0));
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

    public function bulkReturn(): void
    {
        $this->withProjectFromItems($this->selectedItemIds(), function (): void {
            $this->dispatchPublishingCommand(new ReturnToContentProjectCommand(
                (int) $this->requireProject()->getKey(),
                $this->selectedItemIds(),
            ), 'return_to_content_project');
        });
    }

    /**
     * Bulk cadence schedule (urgent | normal). Selected items may be rescheduled.
     */
    public function bulkScheduleCadence(string $mode): void
    {
        if (! $this->assertCadenceMode($mode)) {
            return;
        }

        $this->withProjectFromItems($this->selectedItemIds(), function () use ($mode): void {
            $this->dispatchPublishingCommand(new AutoScheduleProjectItemsCommand(
                (int) $this->requireProject()->getKey(),
                $this->selectedItemIds(),
                ['mode' => $mode, 'allow_reschedule' => true],
            ), 'auto_schedule');
        });
    }

    /** Legacy entry point — no user-chosen time; maps to Normal cadence. */
    public function bulkSchedule(?string $at = null): void
    {
        $this->bulkScheduleCadence(PublishingCadencePolicy::NORMAL);
    }

    public function bulkUnschedule(): void
    {
        $this->withProjectFromItems($this->selectedItemIds(), function (): void {
            $this->dispatchPublishingCommand(new UnscheduleProjectItemsCommand(
                (int) $this->requireProject()->getKey(),
                $this->selectedItemIds(),
            ), 'unschedule');
        });
    }

    public function bulkPublishNow(): void
    {
        $this->withProjectFromItems($this->selectedItemIds(), function (): void {
            $this->dispatchPublishingCommand(new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\PublishProjectItemsNowCommand(
                (int) $this->requireProject()->getKey(),
                $this->selectedItemIds(),
            ), 'publish_now');
        });
    }

    public function bulkRetryPublish(): void
    {
        $this->withProjectFromItems($this->selectedItemIds(), function (): void {
            $this->dispatchPublishingCommand(new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\RetryProjectItemPublishingCommand(
                (int) $this->requireProject()->getKey(),
                $this->selectedItemIds(),
            ), 'retry');
        });
    }

    public function bulkReobserveWordPressStatus(): void
    {
        $ids = $this->selectedItemIds();
        if ($ids === []) {
            Notification::make()->title(__('publishing::filament.queue_hub.select_at_least_one'))->warning()->send();

            return;
        }

        $action = app(\Omnichannel\Addons\Publishing\Services\Publishing\ObservedWordPressStatusReconcileAction::class);
        $ok = 0;
        foreach ($ids as $taskId) {
            $task = SeoProjectTask::query()->find((int) $taskId);
            if (! $task instanceof SeoProjectTask) {
                continue;
            }
            $result = $action->forTask($task);
            if (($result['ok'] ?? false) === true) {
                $ok++;
            }
        }

        Notification::make()
            ->title(__('publishing::filament.queue_hub.recheck_status_title'))
            ->body(__('publishing::filament.queue_hub.recheck_status_body', [
                'ok' => $ok,
                'total' => count($ids),
            ]))
            ->success()
            ->send();
        $this->refreshQueueHealth();
    }

    public function bulkCancelPublish(): void
    {
        $this->withProjectFromItems($this->selectedItemIds(), function (): void {
            $this->dispatchPublishingCommand(new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\CancelProjectItemPublishingCommand(
                (int) $this->requireProject()->getKey(),
                $this->selectedItemIds(),
            ), 'cancel');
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
     * Project-level cadence: every eligible unscheduled item; existing schedules are kept.
     */
    public function scheduleProjectCadence(string $mode): void
    {
        if (! $this->assertCadenceMode($mode)) {
            return;
        }

        $this->dispatchPublishingCommand(new AutoScheduleProjectItemsCommand(
            (int) $this->requireProject()->getKey(),
            [],
            ['mode' => $mode, 'allow_reschedule' => false],
        ), 'auto_schedule');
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

    public function recoverStuckSelected(): void
    {
        $ids = $this->selectedItemIds();
        if ($ids === []) {
            $ids = $this->stuckPublishingIds;
        }

        $this->withProjectFromItems($ids, function () use ($ids): void {
            $this->dispatchPublishingCommand(new RecoverStuckPublishingCommand(
                (int) $this->requireProject()->getKey(),
                $ids,
                $this->recoverTarget,
                force: false,
            ), 'recover_stuck');
        });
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

    public function forceRecoverStuckSelected(): void
    {
        $ids = $this->selectedItemIds();
        if ($ids === []) {
            $ids = $this->stuckPublishingIds;
        }

        $this->withProjectFromItems($ids, function () use ($ids): void {
            $this->dispatchPublishingCommand(new RecoverStuckPublishingCommand(
                (int) $this->requireProject()->getKey(),
                $ids,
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
