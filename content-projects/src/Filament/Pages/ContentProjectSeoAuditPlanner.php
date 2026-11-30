<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Filament\Pages;

use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithDraftSplit;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithAuditNotes;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithDiscoverNewTopics;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithIdeaCandidates;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithNewContentSuggestions;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithPlannerPlanClone;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithSeoAuditSuggestions;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefState;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ArchiveProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\SkipSeoAuditArticlesCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\UpdateContentProjectItemCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectDraftPlanningItemsReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\SplitDraftContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\MoveSharedDraftToIdeaManagerService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftIntakeService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftResolver;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SeoAuditPublishMonthPreference;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SmartDraftPublishPlanner;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\SeoAuditSuggestionDecisionService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext;
use Omnichannel\Addons\Seo\Filament\Concerns\HidesFilamentPageHeader;
use Omnichannel\Addons\Seo\Filament\Pages\SeoPanelPage;
use Omnichannel\Addons\Seo\Support\DomainContext;
use Omnichannel\Addons\Seo\Support\DomainContextResolver;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use App\Models\Site;
use App\Support\RuntimeLogger;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Throwable;

/**
 * Canonical Project Planner page (UI label: Project Planner).
 * Route slug kept as content-projects/seo-audit for deep-link compatibility.
 */
final class ContentProjectSeoAuditPlanner extends SeoPanelPage
{
    use HidesFilamentPageHeader;
    use InteractsWithAuditNotes;
    use InteractsWithDiscoverNewTopics;
    use InteractsWithDraftSplit {
        draftSplitUiState as protected traitDraftSplitUiState;
        confirmDraftSplit as protected traitConfirmDraftSplit;
        openDraftSplitModal as protected traitOpenDraftSplitModal;
    }
    use InteractsWithIdeaCandidates;
    use InteractsWithNewContentSuggestions;
    use InteractsWithPlannerPlanClone;
    use InteractsWithSeoAuditSuggestions;
    use WithPagination;

    protected static ?string $slug = 'content-projects/seo-audit';

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationGroup = null;

    protected static ?int $navigationSort = \Omnichannel\Addons\Seo\Support\SeoUserNavigation::SORT_PROJECTS + 2;

    protected static bool $shouldRegisterNavigation = false;

    protected static string $view = 'seo-content-ai::filament.pages.content-project-seo-audit-planner';

    #[Url(as: 'project')]
    public ?int $projectId = null;

    /** Working Site mirror of Global Domain Context — not a separate URL SSOT. */
    public ?int $filterSiteId = null;

    /**
     * Draft list Domain filter (bottom table) — independent of Working Site (?site=).
     * Allowed: all | 0 (no domain) | {accessible site id}.
     */
    #[Url(as: 'draft_domain', except: 'all')]
    public string $draftDomainFilter = 'all';

    public ?SeoProject $project = null;

    /** @var list<int> */
    public array $selectedTaskIds = [];

    /** Monthly limit for Smart Publish on sticky Draft bar (auto-calculated or user-overridden). */
    public int $publishMonthlyLimit = 30;

    /** Whether user manually edited publishMonthlyLimit in this session. */
    public bool $publishMonthlyLimitOverridden = false;

    /** Preview fingerprint for Smart Publish stale-preview rejection. */
    public string $smartPublishPreviewHash = '';

    /** all|unreviewed|reviewed */
    public string $draftReviewFilter = 'all';

    /** all|rewrite|improve|create */
    public string $draftTypeFilter = 'all';

    /**
     * Bumped on cp-ops-refresh so Alpine Draft snapshot remounts with fresh read-model rows.
     */
    public int $draftPlanningRefreshNonce = 0;

    public static function getNavigationLabel(): string
    {
        return __('seo-content-ai::filament.projects.content_planning_nav_label');
    }

    public static function getNavigationParentItem(): ?string
    {
        return \Omnichannel\Addons\Seo\Support\SeoUserNavigation::moduleProjects();
    }

    public static function canAccess(): bool
    {
        return SeoAccessControl::canManageContentProjectWorkflow();
    }

    public function mount(): void
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $this->draftDomainFilter = $this->normalizeDraftDomainFilter($this->draftDomainFilter);

        $this->migrateLegacyPlannerSiteQuery();
        $this->ensureConcreteGlobalWorkingSite();

        if ($this->shouldRedirectLegacyAdvancedParam()) {
            $this->redirect(static::getUrl($this->canonicalPlannerQueryParams()), navigate: false);

            return;
        }

        if ($this->shouldCanonicalizePlannerUrl()) {
            $this->redirect(static::getUrl($this->canonicalPlannerQueryParams()), navigate: false);

            return;
        }

        $this->workspaceTab = 'suggestions';
        $this->resolveSelectedProject();
        $this->autoSelectSharedDraftIfNeeded();
        $this->applyWorkingSiteContext(null, remount: true);
    }

    #[On('domain-context-changed')]
    #[On('seoGlobalSiteChanged')]
    public function onDomainContextChanged(mixed $domain = null, mixed $siteId = null): void
    {
        $resolved = is_numeric($siteId) && (int) $siteId > 0
            ? (int) $siteId
            : SeoAccessControl::globalSiteId();

        $this->ensureConcreteGlobalWorkingSite();
        $this->applyWorkingSiteContext($resolved, remount: true);
    }

    public function getTitle(): string|Htmlable
    {
        return __('seo-content-ai::filament.projects.content_planning_title');
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            SeoProjectResource::getUrl() => SeoProjectResource::getNavigationLabel(),
            static::getUrl() => (string) __('seo-content-ai::filament.projects.content_planning_title'),
        ];
    }

    public function updatedProjectId(): void
    {
        $this->resolveSelectedProject();
        $this->clearSuggestionSelection();
        $this->selectedTaskIds = [];
        $this->resetPage('suggestionsPage');
        $this->mountInteractsWithSeoAuditSuggestions();
        $this->mountInteractsWithNewContentSuggestions();
        $this->mountInteractsWithAuditNotes();
        $this->mountInteractsWithDiscoverNewTopics();
        $this->mountInteractsWithIdeaCandidates();
        $this->mountInteractsWithDraftSplit();
        $this->draftSplitTargetMonth = SeoAuditPublishMonthPreference::get();
        $this->smartPublishPreviewHash = '';
        $this->publishMonthlyLimitOverridden = false;
        $this->syncAutoPublishMonthlyLimit();
    }

    public function updatedFilterSiteId(): void
    {
        $this->applyWorkingSiteContext(null, remount: true);
    }

    private function applyWorkingSiteContext(?int $siteId, bool $remount = false): void
    {
        $resolved = $siteId ?? SeoAccessControl::globalSiteId();
        $this->filterSiteId = ($resolved !== null && $resolved > 0) ? $resolved : null;

        // Working site is data context only — Shared Draft id must stay the same.
        // Draft Domain filter stays independent unless the referenced site becomes inaccessible.
        $this->draftDomainFilter = $this->normalizeDraftDomainFilter($this->draftDomainFilter);
        $this->draftSplitTargetMonth = SeoAuditPublishMonthPreference::get();
        $this->smartPublishPreviewHash = '';
        $this->draftSplitModalOpen = false;
        $this->draftSplitError = null;

        $this->selectedTaskIds = [];
        $this->clearSuggestionSelection();
        $this->resetPage('suggestionsPage');

        if (! $this->project instanceof SeoProject || ! $this->project->isDraftPlanning()) {
            $this->autoSelectSharedDraftIfNeeded();
        }

        if ($remount) {
            $this->mountInteractsWithSeoAuditSuggestions();
            $this->mountInteractsWithNewContentSuggestions();
            $this->mountInteractsWithAuditNotes();
            $this->mountInteractsWithDiscoverNewTopics();
            $this->mountInteractsWithIdeaCandidates();
            $this->mountInteractsWithDraftSplit();
        $this->draftSplitTargetMonth = SeoAuditPublishMonthPreference::get();
        $this->smartPublishPreviewHash = '';
        $this->publishMonthlyLimitOverridden = false;
        $this->syncAutoPublishMonthlyLimit();
        }
    }

    private function migrateLegacyPlannerSiteQuery(): void
    {
        $legacySite = (int) request()->query('site', 0);
        if ($legacySite <= 0 || ! SeoAccessControl::canAccessSite($legacySite)) {
            return;
        }

        if (app(DomainContextResolver::class)->hasExplicitRequestKey()) {
            return;
        }

        SeoAccessControl::setGlobalSiteId($legacySite);
    }

    private function ensureConcreteGlobalWorkingSite(): void
    {
        $siteId = SeoAccessControl::globalSiteId();
        if ($siteId !== null && $siteId > 0) {
            return;
        }

        $first = SeoAccessControl::accessibleSitesQuery()->orderBy('domain')->first();
        if ($first instanceof Site) {
            SeoAccessControl::setGlobalSiteId((int) $first->getKey());
        }
    }

    private function shouldCanonicalizePlannerUrl(): bool
    {
        // Legacy Working Site query (?site=) → rewrite to ?site_id=.
        // Do NOT redirect merely to inject site_id when missing: GlobalSeoBar may
        // briefly bind the first accessible site before client domain-context.js
        // hydrates sessionStorage/last-used and syncs ?site_id= (same as Keywords).
        return request()->has('site');
    }

    /**
     * Persist Draft list Domain filter to URL and remount the Alpine projection
     * with domain-scoped rows + counts from the read model.
     */
    public function setDraftDomainFilter(string $value): void
    {
        $this->draftDomainFilter = $this->normalizeDraftDomainFilter($value);
        $this->selectedTaskIds = [];
        $this->draftPlanningRefreshNonce++;
    }

    /**
     * @return array{site_id: int|null, domain: string, count: int, can_clear: bool}
     */
    public function getDraftQuarantineStateProperty(): array
    {
        $draft = $this->project;
        if (! $draft instanceof SeoProject || ! $draft->isDraftPlanning()) {
            return ['site_id' => null, 'domain' => '', 'count' => 0, 'can_clear' => false];
        }

        $filter = $this->normalizeDraftDomainFilter($this->draftDomainFilter);
        if ($filter === 'all' || $filter === '0' || ! ctype_digit($filter)) {
            return ['site_id' => null, 'domain' => '', 'count' => 0, 'can_clear' => false];
        }

        $siteId = (int) $filter;
        if ($siteId <= 0 || ! SeoAccessControl::canAccessSite($siteId)) {
            return ['site_id' => null, 'domain' => '', 'count' => 0, 'can_clear' => false];
        }

        $options = $this->siteFilterOptions;
        $domain = trim((string) ($options[$siteId] ?? ''));
        if ($domain === '') {
            $domain = trim((string) (Site::query()->whereKey($siteId)->value('domain') ?? ('#'.$siteId)));
        }

        $count = app(SeoAuditSuggestionDecisionService::class)->countDismissedForSite($draft, $siteId);

        return [
            'site_id' => $siteId,
            'domain' => $domain,
            'count' => $count,
            'can_clear' => $count > 0,
        ];
    }

    public function clearDraftQuarantine(): void
    {
        if (! SeoAccessControl::canMutateInSeoPanel()) {
            return;
        }

        $state = $this->draftQuarantineState;
        $siteId = (int) ($state['site_id'] ?? 0);
        if ($siteId <= 0) {
            Notification::make()
                ->warning()
                ->title('Vui lòng chọn một tên miền cụ thể để gỡ cách ly.')
                ->send();

            return;
        }

        $draft = $this->project;
        if (! $draft instanceof SeoProject || ! $draft->isDraftPlanning()) {
            return;
        }

        $cleared = app(SeoAuditSuggestionDecisionService::class)->clearDismissedForSite($draft, $siteId);
        $this->draftPlanningRefreshNonce++;
        $this->dispatch('cp-ops-refresh');

        Notification::make()
            ->success()
            ->title("Đã gỡ cách ly {$cleared} mục SEO Audit cho {$state['domain']}.")
            ->send();
    }

    /**
     * @return 'all'|'0'|string concrete accessible site id as string
     */
    private function normalizeDraftDomainFilter(string $value): string
    {
        $normalized = strtolower(trim($value));
        if ($normalized === '' || $normalized === 'all') {
            return 'all';
        }

        if ($normalized === '0') {
            return '0';
        }

        if (! ctype_digit($normalized)) {
            return 'all';
        }

        $siteId = (int) $normalized;
        if ($siteId <= 0) {
            return 'all';
        }

        if (! SeoAccessControl::canAccessSite($siteId)) {
            return 'all';
        }

        return (string) $siteId;
    }

    /**
     * @return array{id: int, name: string, site_id: int|null, domain: string, item_count: int}|null
     */
    public function getCanonicalPlanningDraftProperty(): ?array
    {
        $draft = $this->project instanceof SeoProject && $this->project->isDraftPlanning()
            ? $this->project
            : app(PlanningDraftResolver::class)->findCanonicalSharedDraft();

        if (! $draft instanceof SeoProject) {
            return null;
        }

        return [
            'id' => (int) $draft->getKey(),
            'name' => (string) $draft->name,
            'site_id' => $draft->site_id !== null ? (int) $draft->site_id : null,
            'domain' => '',
            'item_count' => method_exists($draft, 'registeredTaskCount')
                ? (int) $draft->registeredTaskCount()
                : (int) ($draft->total_tasks ?? 0),
        ];
    }

    /**
     * @deprecated Prefer canonicalPlanningDraft — kept for blade/test compatibility.
     * @return list<array{id: int, name: string, site_id: int, domain: string}>
     */
    public function getDraftProjectOptionsProperty(): array
    {
        $canonical = $this->canonicalPlanningDraft;

        return $canonical !== null ? [$canonical] : [];
    }

    /**
     * @return array<int, string>
     */
    public function getSiteFilterOptionsProperty(): array
    {
        $query = Site::query()->orderBy('domain');

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $query->where('user_id', SeoAccessControl::accountSiteOwnerId());
        }

        return $query->pluck('domain', 'id')->all();
    }

    public function getDraftSupportsProductProperty(): bool
    {
        $site = $this->resolvePlanningSite();
        if ($site instanceof Site) {
            return $this->newContentSiteSupportsProductForSite($site);
        }

        if (! $this->project instanceof SeoProject) {
            return false;
        }

        return $this->newContentSiteSupportsProduct($this->project);
    }

    /**
     * Canonical working Site for Project Planner (filterSiteId).
     * Shared Draft remains domain-neutral — this is explicit context, not project.site_id.
     */
    public function resolvePlanningSite(): ?Site
    {
        $siteId = (int) (SeoAccessControl::globalSiteId() ?? $this->filterSiteId ?? 0);
        if ($siteId <= 0) {
            return null;
        }

        if (! SeoAccessControl::canAccessSite($siteId)) {
            return null;
        }

        $site = Site::query()->find($siteId);

        return $site instanceof Site ? $site : null;
    }

    /**
     * @return array{
     *   rows: list<array<string, mixed>>,
     *   counts: array{all: int, unreviewed: int, reviewed: int}
     * }
     */
    public function getDraftPlanningPayloadProperty(): array
    {
        if (! $this->project instanceof SeoProject || ! $this->project->isDraftPlanning()) {
            return [
                'rows' => [],
                'counts' => ['all' => 0, 'unreviewed' => 0, 'reviewed' => 0],
            ];
        }

        app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\DraftItemDomainRepairService::class)
            ->repairProject($this->project, persist: true);

        // Draft list is month-independent — Target month lives only in Publish modal.
        return app(ContentProjectDraftPlanningItemsReadModel::class)->forProject($this->project, [
            'review' => $this->draftReviewFilter,
            'type' => $this->draftTypeFilter,
            'domain' => $this->draftDomainFilter,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getDraftPlanningItemsProperty(): array
    {
        return $this->draftPlanningPayload['rows'] ?? [];
    }

    /**
     * @return array{all: int, unreviewed: int, reviewed: int}
     */
    public function getDraftPlanningCountsProperty(): array
    {
        $counts = $this->draftPlanningPayload['counts'] ?? [];

        return [
            'all' => (int) ($counts['all'] ?? 0),
            'unreviewed' => (int) ($counts['unreviewed'] ?? 0),
            'reviewed' => (int) ($counts['reviewed'] ?? 0),
        ];
    }

    public function setDraftReviewFilter(string $filter): void
    {
        $normalized = strtolower(trim($filter));
        $this->draftReviewFilter = in_array($normalized, ['all', 'unreviewed', 'reviewed'], true)
            ? $normalized
            : 'all';
        $this->selectedTaskIds = [];
    }

    public function setDraftTypeFilter(string $filter): void
    {
        $normalized = strtolower(trim($filter));
        $this->draftTypeFilter = in_array($normalized, ['all', 'rewrite', 'improve', 'create'], true)
            ? $normalized
            : 'all';
        $this->selectedTaskIds = [];
    }

    public function setPlanningReviewed(int $taskId, bool $reviewed): void
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        if (! $this->ensurePlanningReviewColumnAvailable()) {
            throw new Halt;
        }

        $project = $this->requireProject();
        $task = SeoProjectTask::query()
            ->where('project_id', (int) $project->getKey())
            ->whereKey($taskId)
            ->first();

        if (! $task instanceof SeoProjectTask) {
            throw new Halt;
        }

        if ($reviewed) {
            if ((int) ($task->site_id ?? 0) <= 0) {
                Notification::make()
                    ->title(__('seo-content-ai::filament.projects.planning_domain_required_before_review'))
                    ->danger()
                    ->send();

                throw new Halt;
            }
            $task->planning_reviewed_at = now();
            $task->planning_reviewed_by = auth()->id() !== null ? (int) auth()->id() : null;
        } else {
            $task->planning_reviewed_at = null;
            $task->planning_reviewed_by = null;
        }
        $task->save();
    }

    /**
     * Bulk mark selected Draft rows as planning-reviewed (Duyệt).
     *
     * @return array{ok: bool, reviewed_ids: list<int>, skipped_no_domain: int}
     */
    public function markReviewedSelected(): array
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $empty = ['ok' => false, 'reviewed_ids' => [], 'skipped_no_domain' => 0];

        if (! $this->ensurePlanningReviewColumnAvailable()) {
            return $empty;
        }

        try {
            $project = $this->requireProject();
        } catch (Halt) {
            return $empty;
        }

        $ids = $this->normalizeSelectedIds($this->selectedTaskIds);
        if ($ids === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.queue_select_required'))
                ->warning()
                ->send();

            return $empty;
        }

        /** @var list<SeoProjectTask> $tasks */
        $tasks = SeoProjectTask::query()
            ->where('project_id', (int) $project->getKey())
            ->whereIn('id', $ids)
            ->get()
            ->all();

        $reviewedIds = [];
        $skippedNoDomain = 0;
        $actorId = auth()->id() !== null ? (int) auth()->id() : null;
        $now = now();

        foreach ($tasks as $task) {
            if ($task->planning_reviewed_at !== null) {
                continue;
            }
            if ((int) ($task->site_id ?? 0) <= 0) {
                $skippedNoDomain++;

                continue;
            }
            $task->planning_reviewed_at = $now;
            $task->planning_reviewed_by = $actorId;
            $task->save();
            $reviewedIds[] = (int) $task->getKey();
        }

        if ($reviewedIds === [] && $skippedNoDomain > 0) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.planning_domain_required_before_review'))
                ->danger()
                ->send();

            return ['ok' => false, 'reviewed_ids' => [], 'skipped_no_domain' => $skippedNoDomain];
        }

        if ($reviewedIds === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.queue_select_required'))
                ->warning()
                ->send();

            return $empty;
        }

        Notification::make()
            ->title(__('seo-content-ai::filament.projects.planning_bulk_mark_reviewed_completed'))
            ->body($skippedNoDomain > 0
                ? __('seo-content-ai::filament.projects.planning_bulk_mark_reviewed_body_with_skip', [
                    'count' => count($reviewedIds),
                    'skipped' => $skippedNoDomain,
                ])
                : __('seo-content-ai::filament.projects.planning_bulk_mark_reviewed_body', [
                    'count' => count($reviewedIds),
                ]))
            ->success()
            ->send();

        return [
            'ok' => true,
            'reviewed_ids' => $reviewedIds,
            'skipped_no_domain' => $skippedNoDomain,
        ];
    }

    /**
     * Bulk revert selected Draft rows from planning-reviewed back to unreviewed (Hủy duyệt).
     *
     * Same field semantics as setPlanningReviewed($id, false): only clears
     * planning_reviewed_at / planning_reviewed_by. Brief, keyword, title and all other
     * task data are left untouched; Rewrite Brief guards still run at Split time.
     *
     * @return array{ok: bool, unreviewed_ids: list<int>}
     */
    public function markUnreviewedSelected(mixed $taskIds = null): array
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $empty = ['ok' => false, 'unreviewed_ids' => []];

        if (! $this->ensurePlanningReviewColumnAvailable()) {
            return $empty;
        }

        try {
            $project = $this->requireProject();
        } catch (Halt) {
            return $empty;
        }

        if (is_array($taskIds)) {
            $this->selectedTaskIds = $this->normalizeSelectedIds($taskIds);
        }

        $ids = $this->normalizeSelectedIds($this->selectedTaskIds);
        if ($ids === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.queue_select_required'))
                ->warning()
                ->send();

            return $empty;
        }

        /** @var list<SeoProjectTask> $tasks */
        $tasks = SeoProjectTask::query()
            ->where('project_id', (int) $project->getKey())
            ->whereIn('id', $ids)
            ->whereNotNull('planning_reviewed_at')
            ->get()
            ->all();

        $unreviewedIds = [];
        foreach ($tasks as $task) {
            $task->planning_reviewed_at = null;
            $task->planning_reviewed_by = null;
            $task->save();
            $unreviewedIds[] = (int) $task->getKey();
        }

        if ($unreviewedIds === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.planning_bulk_mark_unreviewed_none'))
                ->warning()
                ->send();

            return $empty;
        }

        Notification::make()
            ->title(__('seo-content-ai::filament.projects.planning_bulk_mark_unreviewed_completed'))
            ->body(__('seo-content-ai::filament.projects.planning_bulk_mark_unreviewed_body', [
                'count' => count($unreviewedIds),
            ]))
            ->success()
            ->send();

        return [
            'ok' => true,
            'unreviewed_ids' => $unreviewedIds,
        ];
    }

    public function archiveSelected(mixed $taskIds = null): bool
    {
        if (is_array($taskIds)) {
            $this->selectedTaskIds = $this->normalizeSelectedIds($taskIds);
        }

        return $this->dispatchDraftArchive($this->selectedTaskIds);
    }

    /**
     * Row action: MOVE 1 Shared Planning Draft keyword → Idea Manager + delete Draft.
     *
     * @return array<string, mixed>
     */
    public function moveToIdeaManagerOne(int $taskId): array
    {
        return $this->dispatchMoveToIdeaManager([$taskId]);
    }

    /**
     * Bulk action: MOVE selected Shared Planning Draft keywords → Idea Manager + delete Drafts.
     *
     * @return array<string, mixed>
     */
    public function moveToIdeaManagerSelected(mixed $taskIds = null): array
    {
        if (is_array($taskIds)) {
            $this->selectedTaskIds = $this->normalizeSelectedIds($taskIds);
        }

        return $this->dispatchMoveToIdeaManager($this->selectedTaskIds);
    }

    /**
     * One-click Clone idea (Create plan only). Returns payload for Alpine row insert.
     *
     * @return array<string, mixed>
     */
    public function cloneDraftIdea(int $taskId): array
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $project = $this->requireProject();

        try {
            $result = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\CloneDraftCreateIdeaService::class)
                ->clone(
                    $project,
                    $taskId,
                    auth()->id() !== null ? (int) auth()->id() : null,
                );
        } catch (\InvalidArgumentException $e) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.planning_clone_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            throw new Halt;
        }

        $cloneId = (int) ($result['clone_id'] ?? 0);
        $payload = app(ContentProjectDraftPlanningItemsReadModel::class)
            ->forProject($project->fresh() ?? $project, [
                'review' => 'all',
                'type' => 'all',
                'domain' => $this->draftDomainFilter,
            ]);

        $row = null;
        foreach ($payload['rows'] as $candidate) {
            if ((int) ($candidate['id'] ?? 0) === $cloneId) {
                $row = $candidate;
                break;
            }
        }

        // Alpine inserts the returned row locally only when it matches current domain projection.
        return [
            'clone_id' => $cloneId,
            'source_id' => (int) ($result['source_id'] ?? 0),
            'row' => $row,
            'counts' => $payload['counts'],
        ];
    }

    /**
     * Inline Draft metadata save (Title / Keyword / Description / Post type).
     * post_type goes through UpdateContentProjectItemCommand (strict CREATE-only).
     */
    public function updatePlanningField(int $taskId, string $field, string $value): void
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $field = strtolower(trim($field));
        if ($field === 'post_type') {
            $this->updateDraftPlanningItem($taskId, 'post_type', $value);

            return;
        }

        if (! in_array($field, ['title', 'keyword', 'description', 'site_id'], true)) {
            return;
        }

        $project = $this->requireProject();
        $task = SeoProjectTask::query()
            ->where('project_id', (int) $project->getKey())
            ->whereKey($taskId)
            ->first();

        if (! $task instanceof SeoProjectTask) {
            return;
        }

        if ($field === 'site_id') {
            $siteId = (int) trim($value);
            if ($siteId > 0 && ! SeoAccessControl::canAccessSite($siteId)) {
                Notification::make()
                    ->title(__('seo-content-ai::filament.projects.planning_domain_save_failed'))
                    ->danger()
                    ->send();

                throw new Halt;
            }
            $task->site_id = $siteId > 0 ? $siteId : null;
            $task->save();

            return;
        }

        $trimmed = trim($value);

        if ($field === 'description' && ! SeoProjectTask::isNewArticleType($task->type)
            && ! (new SeoAuditRewriteBriefState)->isFlowTask($task)
        ) {
            // Rewrite/Improve reason is informational — ignore client mutations.
            // (SEO Audit AI Rewrite flow edits its Content Brief = secondary_description; reason stays read-only.)
            return;
        }

        match ($field) {
            'title' => $task->title = $trimmed !== '' ? $trimmed : null,
            'keyword' => $this->applyPlanningKeyword($task, $trimmed),
            'description' => $this->applyPlanningDescription($task, $trimmed),
        };

        $task->save();
    }

    /**
     * Command-bus Draft planning field update (post_type correction).
     */
    public function updateDraftPlanningItem(int $itemId, string $field, mixed $value): void
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $field = strtolower(trim($field));
        if ($field !== 'post_type') {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.planner_generate_failed'))
                ->body(__('Unsupported planning field.'))
                ->danger()
                ->send();

            throw new Halt;
        }

        $project = $this->requireProject();
        $actor = ActorContext::user(
            auth()->id() !== null ? (int) auth()->id() : null,
            (int) ($project->site_id ?? 0) ?: null,
        );

        $result = app(ContentProjectCommandBus::class)->dispatch(
            new UpdateContentProjectItemCommand($itemId, [
                'post_type' => is_scalar($value) || $value === null ? (string) $value : '',
            ]),
            $actor,
        );

        if (! $result->success) {
            Notification::make()
                ->title(__('Failed'))
                ->body($result->message)
                ->danger()
                ->send();

            throw new Halt;
        }
    }

    /**
     * Re-query Draft planning rows after SEO Audit / AI New Content mutations.
     */
    public function refreshDraftPlanningSnapshot(): void
    {
        $this->draftPlanningRefreshNonce++;
    }

    /**
     * Re-query Draft planning rows after AI New Content / SEO Audit mutations.
     * Alpine Draft table boots from a one-time snapshot — bump wire:key to remount.
     */
    #[On('cp-ops-refresh')]
    public function onCpOpsRefresh(): void
    {
        $this->refreshDraftPlanningSnapshot();
    }

    public function archiveOne(int $taskId): bool
    {
        return $this->dispatchDraftArchive([$taskId]);
    }

    public function skipSeoAuditOne(int $taskId): bool
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        try {
            $project = $this->requireProject();
        } catch (Halt) {
            return false;
        }

        $task = SeoProjectTask::query()
            ->where('project_id', (int) $project->getKey())
            ->whereKey($taskId)
            ->first();

        $articleId = (int) ($task?->article_id ?? 0);
        if ($articleId <= 0 || ! $task instanceof SeoProjectTask) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.queue_select_required'))
                ->warning()
                ->send();

            return false;
        }

        $actor = ActorContext::user(
            auth()->id() !== null ? (int) auth()->id() : null,
            (int) ($project->site_id ?? 0) ?: null,
        );

        $skipResult = app(ContentProjectCommandBus::class)->dispatch(
            new SkipSeoAuditArticlesCommand(
                (int) $project->getKey(),
                [$articleId],
            ),
            $actor,
        );

        if (! $skipResult->success) {
            Notification::make()
                ->title(__('Failed'))
                ->body($skipResult->message)
                ->danger()
                ->send();

            return false;
        }

        // Soft-remove from Draft without project-scoped dismissal (Restore → Fill again).
        $archiveResult = app(ContentProjectCommandBus::class)->dispatch(
            new ArchiveProjectItemsCommand(
                (int) $project->getKey(),
                [(int) $task->getKey()],
                note: 'global_skip_seo_audit',
                removeReason: ArchiveProjectItemsCommand::REASON_GLOBAL_SKIP,
            ),
            $actor,
        );

        if ($archiveResult->success) {
            $archived = [(int) $task->getKey() => true];
            $this->selectedTaskIds = array_values(array_filter(
                $this->normalizeSelectedIds($this->selectedTaskIds),
                static fn (int $id): bool => ! isset($archived[$id]),
            ));
            unset($this->draftPlanningPayload);
            $this->draftPlanningRefreshNonce++;
        }

        Notification::make()
            ->title(__('seo-content-ai::filament.article_list.seo_audit_skipped_on'))
            ->body($archiveResult->success
                ? $skipResult->message
                : $skipResult->message.' · '.$archiveResult->message)
            ->{$archiveResult->success ? 'success' : 'warning'}()
            ->send();

        return $archiveResult->success;
    }

    public function plannerRunDetailUrl(int $plannerRunId): string
    {
        $project = $this->project;
        if (! $project instanceof SeoProject || $plannerRunId <= 0) {
            return '#';
        }

        return ContentProjectPlannerRunDetail::urlFor($project, $plannerRunId);
    }

    public function draftAiHistoryUrl(): string
    {
        $project = $this->project;
        if (! $project instanceof SeoProject) {
            return '#';
        }

        return ContentProjectDraftAiHistory::urlForProject($project);
    }

    /**
     * @return array<string, mixed>
     */
    public function sitePlanningPayload(): array
    {
        $overrideLimit = $this->publishMonthlyLimitOverridden && $this->publishMonthlyLimit > 0
            ? (int) $this->publishMonthlyLimit
            : null;

        return app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\SitePlanning\SitePlanningReadModel::class)
            ->overview(null, $this->resolvePlannerActiveMonth(), $overrideLimit);
    }

    /**
     * @return array<string, mixed>
     */
    public function sitePlanningCellDetail(int $siteId, string $planningMonth): array
    {
        return app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\SitePlanning\SitePlanningReadModel::class)
            ->cellDetail($siteId, $planningMonth);
    }

    /**
     * Site Planning matrix anchor + attribution stamp for newly created ideas.
     * Not a draft-list filter and not synced from URL ?month=.
     */
    public function resolvePlannerActiveMonth(): string
    {
        return ContentProjectMonthContext::current();
    }

    private function applyPlanningKeyword(SeoProjectTask $task, string $keyword): void
    {
        if ($keyword === '') {
            return;
        }

        $task->keyword = $keyword;
        // Keep Create identity / list source aligned with Content Project Edit Keyword.
        if (SeoProjectTask::isNewArticleType($task->type) || trim((string) ($task->source_content ?? '')) === '') {
            $task->source_content = $keyword;
        }
    }

    private function applyPlanningDescription(SeoProjectTask $task, string $description): void
    {
        // Create: planning brief → secondary_description.
        // Rewrite/Improve SEO Audit reason is read-only metadata (description / rewrite_notes) —
        // never treat it as an editable writing brief.
        // SEO Audit AI Rewrite flow: Content Brief → secondary_description (same field/UI as Create);
        // the SEO Audit reason is never touched.
        if (! SeoProjectTask::isNewArticleType($task->type)) {
            $state = new SeoAuditRewriteBriefState;
            if (! $state->isFlowTask($task)) {
                return;
            }
            $task->secondary_description = $description !== '' ? $description : null;
            if ($description !== '') {
                $state->markUserOverride($task);
            }

            return;
        }

        $task->secondary_description = $description !== '' ? $description : null;
    }

    /**
     * @deprecated Per-site Create Draft removed — Shared Draft is system-managed via ensureSharedDraft().
     */
    public function createDraftForPlanner(): void
    {
        $this->autoSelectSharedDraftIfNeeded(showErrors: true);
    }

    public function updatedPublishMonthlyLimit(mixed $value): void
    {
        $this->publishMonthlyLimitOverridden = true;
        $this->publishMonthlyLimit = max(1, (int) $value);
    }

    /**
     * @return array{
     *     valid: bool,
     *     limit: ?int,
     *     writer_count: int,
     *     per_writer_capacity: int,
     *     site_count: int,
     *     formula_text: string,
     *     is_custom: bool,
     *     effective_limit: int
     * }
     */
    public function getAutoMonthlyLimitInfoProperty(): array
    {
        $month = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null)
            ?? $this->resolvePlannerActiveMonth();
        $auto = app(SmartDraftPublishPlanner::class)->resolveAutoMonthlyLimit($month);
        $isCustom = $this->publishMonthlyLimitOverridden
            && (! $auto['valid'] || (int) $this->publishMonthlyLimit !== (int) ($auto['limit'] ?? 0));
        $effective = $this->publishMonthlyLimitOverridden
            ? max(1, (int) $this->publishMonthlyLimit)
            : (int) ($auto['limit'] ?? 0);

        return array_merge($auto, [
            'is_custom' => $isCustom,
            'effective_limit' => $effective,
        ]);
    }

    private function syncAutoPublishMonthlyLimit(): void
    {
        if ($this->publishMonthlyLimitOverridden) {
            return;
        }
        $month = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null)
            ?? $this->resolvePlannerActiveMonth();
        $auto = app(SmartDraftPublishPlanner::class)->resolveAutoMonthlyLimit($month);
        $this->publishMonthlyLimit = $auto['valid'] ? (int) $auto['limit'] : 0;
    }

    private function resolveEffectivePublishLimit(string $targetMonth): ?int
    {
        if ($this->publishMonthlyLimitOverridden) {
            return max(1, (int) $this->publishMonthlyLimit);
        }

        $auto = app(SmartDraftPublishPlanner::class)->resolveAutoMonthlyLimit($targetMonth);

        return $auto['valid'] ? (int) $auto['limit'] : null;
    }

    public function getTotalMissingForPublishMonthProperty(): ?int
    {
        $targetMonth = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null);
        if ($targetMonth === null) {
            return null;
        }
        $limit = $this->resolveEffectivePublishLimit($targetMonth);
        if ($limit === null || $limit <= 0) {
            return null;
        }

        return app(SmartDraftPublishPlanner::class)->totalMissingForSites(
            array_keys($this->siteFilterOptions),
            $targetMonth,
            $limit,
        );
    }

    protected function resolvePublishDraftSiteScope(): ?int
    {
        return null;
    }

    public function openPublishFromPlanner(): void
    {
        $this->openDraftSplitModal(SplitDraftContentProjectCommand::MODE_ALL);
    }

    public function openDraftSplitModal(?string $preferredMode = null): void
    {
        unset($preferredMode);
        $project = $this->requireProject();
        if (! $project->isDraftPlanning()) {
            return;
        }

        $targetMonth = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null);
        if ($targetMonth === null) {
            Notification::make()
                ->warning()
                ->title('Vui lòng chọn Tháng Publish trước khi Publish.')
                ->send();

            return;
        }

        $limit = $this->resolveEffectivePublishLimit($targetMonth);
        if ($limit === null || $limit <= 0) {
            Notification::make()
                ->warning()
                ->title('Chưa xác định được hạn mức tháng (thiếu Writer hoặc Site hợp lệ).')
                ->send();

            return;
        }

        $this->publishMonthlyLimit = $limit;
        $multiPlan = app(SmartDraftPublishPlanner::class)->planAllSites(
            $project,
            $this->siteFilterOptions,
            $targetMonth,
            $limit,
        );

        if ($multiPlan['total_approved'] <= 0) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.draft_split_empty_title'))
                ->body(__('seo-content-ai::filament.projects.draft_split_empty_reviewed_body'))
                ->warning()
                ->send();

            return;
        }

        $this->draftSplitMode = SplitDraftContentProjectCommand::MODE_ALL;
        $this->draftSplitQuantity = max(1, $multiPlan['total_publish']);
        $this->draftSplitTargetMonth = $multiPlan['month'];
        $this->smartPublishPreviewHash = $this->computeSmartPublishPreviewHash($multiPlan);
        $this->draftSplitIncludedUserIds = $this->defaultEligibleIncludedUserIds();
        $this->draftSplitError = null;
        $this->draftSplitModalOpen = true;
    }

    public function updatedDraftSplitTargetMonth(mixed $value): void
    {
        $parsed = ContentProjectMonthContext::parseOrNull(is_string($value) ? $value : null);
        $this->draftSplitTargetMonth = SeoAuditPublishMonthPreference::set($parsed);
        $this->syncAutoPublishMonthlyLimit();
        if ($parsed !== null && $this->draftSplitModalOpen && $this->project instanceof SeoProject) {
            $limit = $this->resolveEffectivePublishLimit($parsed);
            if ($limit !== null && $limit > 0) {
                $multiPlan = app(SmartDraftPublishPlanner::class)->planAllSites(
                    $this->project,
                    $this->siteFilterOptions,
                    $parsed,
                    $limit,
                );
                $this->smartPublishPreviewHash = $this->computeSmartPublishPreviewHash($multiPlan);

                return;
            }
        }
        $this->smartPublishPreviewHash = '';
    }

    public function draftSplitUiState(): array
    {
        $state = $this->traitDraftSplitUiState();
        $project = $this->project;
        $targetMonth = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null);

        if (! $project instanceof SeoProject || ! $project->isDraftPlanning() || $targetMonth === null) {
            $state['can_create'] = false;

            return $state;
        }

        $limit = $this->resolveEffectivePublishLimit($targetMonth);
        if ($limit === null || $limit <= 0) {
            $state['can_create'] = false;

            return $state;
        }
        $multiPlan = app(SmartDraftPublishPlanner::class)->planAllSites(
            $project,
            $this->siteFilterOptions,
            $targetMonth,
            $limit,
        );

        $state['selected'] = $multiPlan['total_publish'];
        $state['can_create'] = $multiPlan['can_publish']
            && ! empty($state['included_writers'])
            && ! empty($state['can_create']);
        $state['smart_publish'] = $multiPlan;

        return $state;
    }

    public function confirmDraftSplit(): void
    {
        $project = $this->requireProject();
        if (! $project->isDraftPlanning()) {
            return;
        }

        $targetMonth = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null);
        if ($targetMonth === null) {
            $this->failDraftSplit('Vui lòng chọn Tháng Publish trước khi Publish.');

            return;
        }

        $lock = Cache::lock("smart_draft_publish:all:{$targetMonth}", 30);
        if (! $lock->get()) {
            $this->failDraftSplit('Đang có thao tác Publish đồng thời cho tháng này. Vui lòng thử lại.');

            return;
        }

        try {
            $limit = $this->resolveEffectivePublishLimit($targetMonth);
            if ($limit === null || $limit <= 0) {
                $this->failDraftSplit('Chưa xác định được hạn mức tháng (thiếu Writer hoặc Site hợp lệ).');

                return;
            }
            $this->publishMonthlyLimit = $limit;
            $multiPlan = app(SmartDraftPublishPlanner::class)->planAllSites(
                $project,
                $this->siteFilterOptions,
                $targetMonth,
                $limit,
            );

            if ($multiPlan['total_publish'] <= 0) {
                $this->failDraftSplit(sprintf(
                    'Tháng %s đã đạt hạn mức trên toàn bộ site hoặc không có Draft đã duyệt phù hợp.',
                    $multiPlan['month_label'],
                ));

                return;
            }

            $freshHash = $this->computeSmartPublishPreviewHash($multiPlan);
            if ($this->smartPublishPreviewHash !== '' && ! hash_equals($this->smartPublishPreviewHash, $freshHash)) {
                $this->smartPublishPreviewHash = $freshHash;
                $this->failDraftSplit('Dữ liệu tháng hoặc danh sách nháp đã thay đổi kể từ lúc xem trước. Vui lòng kiểm tra lại số liệu mới và xác nhận lại.');

                return;
            }

            $this->draftSplitMode = SplitDraftContentProjectCommand::MODE_ALL;
            $this->draftSplitTargetMonth = $multiPlan['month'];
            $this->traitConfirmDraftSplit();

            if (! $this->draftSplitModalOpen && $this->draftSplitError === null) {
                $this->smartPublishPreviewHash = '';
            }
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Smart Publish ignores bulk checkboxes and Domain filter, selecting per-site up to remaining capacity.
     *
     * @return list<int>
     */
    protected function resolvePublishEligibleTaskIds(SeoProject $project): array
    {
        $targetMonth = ContentProjectMonthContext::parseOrNull($this->draftSplitTargetMonth ?: null);
        if ($targetMonth === null) {
            return [];
        }

        $limit = $this->resolveEffectivePublishLimit($targetMonth);
        if ($limit === null || $limit <= 0) {
            return [];
        }

        return app(SmartDraftPublishPlanner::class)
            ->planAllSites($project, $this->siteFilterOptions, $targetMonth, $limit)['task_ids'];
    }

    /**
     * @param  array<string, mixed>  $smart
     */
    private function computeSmartPublishPreviewHash(array $smart): string
    {
        return hash('sha256', json_encode([
            'month' => (string) ($smart['month'] ?? ''),
            'limit' => (int) ($smart['limit'] ?? 0),
            'total_missing' => (int) ($smart['total_missing'] ?? 0),
            'task_ids' => array_values(array_map('intval', is_array($smart['task_ids'] ?? null) ? $smart['task_ids'] : [])),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Unreviewed count among currently selected Draft rows (warning only).
     */
    public function selectedUnreviewedCount(): int
    {
        $selected = array_flip($this->normalizeSelectedIds($this->selectedTaskIds));
        if ($selected === []) {
            return 0;
        }

        $count = 0;
        foreach ($this->draftPlanningItems as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && isset($selected[$id]) && empty($row['planning_reviewed'])) {
                $count++;
            }
        }

        return $count;
    }

    protected function requireProject(): SeoProject
    {
        if ($this->project instanceof SeoProject) {
            return $this->project;
        }

        Notification::make()
            ->warning()
            ->title((string) __('seo-content-ai::filament.projects.seo_audit_draft_required_title'))
            ->body((string) __('seo-content-ai::filament.projects.seo_audit_draft_required_body'))
            ->send();

        throw new Halt;
    }

    protected function resolvePlannerProject(): ?SeoProject
    {
        return $this->project instanceof SeoProject ? $this->project : null;
    }

    private function autoSelectSharedDraftIfNeeded(bool $showErrors = false): void
    {
        $resolver = app(PlanningDraftResolver::class);
        $draft = $resolver->findCanonicalSharedDraft();

        if (! $draft instanceof SeoProject) {
            $bootstrap = (int) ($this->filterSiteId ?? 0);
            if ($bootstrap <= 0) {
                $bootstrap = (int) (array_key_first($this->siteFilterOptions) ?? 0);
            }

            if ($bootstrap <= 0) {
                if ($showErrors) {
                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.seo_audit_draft_site_required'))
                        ->warning()
                        ->send();
                }

                return;
            }

            try {
                $draft = app(PlanningDraftIntakeService::class)->ensureSharedDraft(
                    auth()->id() !== null ? (int) auth()->id() : null,
                    $bootstrap,
                );
            } catch (Throwable $e) {
                RuntimeLogger::report($e, [
                    'endpoint' => 'content_project.content_planning.ensure_shared_draft',
                    'bootstrap_site_id' => $bootstrap,
                ]);
                if ($showErrors) {
                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.suggestions_create_draft_failed'))
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }

                return;
            }
        }

        if (! $draft instanceof SeoProject) {
            return;
        }

        if ($this->projectId === null || $this->projectId <= 0 || (int) $this->projectId !== (int) $draft->getKey()) {
            $this->projectId = (int) $draft->getKey();
            $this->resolveSelectedProject();
        }
    }

    private function resolveSelectedProject(): void
    {
        $this->project = null;
        if ($this->projectId === null || $this->projectId <= 0) {
            return;
        }

        // Prefer unscoped model lookup — Shared Draft has site_id NULL and must not fail canAccessSite(0).
        $project = SeoProject::query()
            ->with('site:id,domain')
            ->find($this->projectId);

        if (! $project instanceof SeoProject) {
            $this->projectId = null;

            return;
        }

        $projectSiteId = (int) ($project->site_id ?? 0);
        $isSharedDraft = $project->isDraftPlanning() && $projectSiteId <= 0;
        if (! $isSharedDraft && $projectSiteId > 0 && ! SeoAccessControl::canAccessSite($projectSiteId)) {
            $this->projectId = null;

            return;
        }

        if (! $project->isDraftPlanning()) {
            $canonical = app(PlanningDraftResolver::class)->findCanonicalSharedDraft();
            if ($canonical instanceof SeoProject) {
                $this->projectId = (int) $canonical->getKey();
                $this->project = $canonical;

                return;
            }
            $this->projectId = null;

            return;
        }

        $this->project = $project;
    }

    private function shouldRedirectLegacyAdvancedParam(): bool
    {
        $advanced = request()->query('advanced');

        return in_array(strtolower(trim((string) $advanced)), ['1', 'true'], true);
    }

    /**
     * @return array<string, int|string>
     */
    private function canonicalPlannerQueryParams(): array
    {
        $params = [];

        $projectId = (int) ($this->projectId ?? 0);
        if ($projectId > 0) {
            $params['project'] = $projectId;
        }

        $siteId = (int) (SeoAccessControl::globalSiteId() ?? $this->filterSiteId ?? 0);
        if ($siteId > 0) {
            $params[DomainContext::SITE_ID_QUERY_KEY] = $siteId;
        }

        $draftDomain = $this->normalizeDraftDomainFilter($this->draftDomainFilter);
        if ($draftDomain !== 'all') {
            $params['draft_domain'] = $draftDomain;
        }

        $domain = trim((string) request()->query('domain', ''));
        if ($domain !== '') {
            $params['domain'] = $domain;
        }

        return $params;
    }

    private function ensurePlanningReviewColumnAvailable(): bool
    {
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'planning_reviewed_at')) {
            return true;
        }

        Notification::make()
            ->title(__('seo-content-ai::filament.projects.planning_review_unavailable'))
            ->body(__('seo-content-ai::filament.projects.planning_review_migration_required'))
            ->danger()
            ->send();

        return false;
    }

    /**
     * @param  list<int>  $taskIds
     */
    private function dispatchDraftArchive(array $taskIds): bool
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $ids = $this->normalizeSelectedIds($taskIds);
        if ($ids === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.queue_select_required'))
                ->warning()
                ->send();

            return false;
        }

        try {
            $project = $this->requireProject();
        } catch (Halt) {
            return false;
        }

        try {
            $result = app(ContentProjectCommandBus::class)->dispatch(
                new ArchiveProjectItemsCommand(
                    (int) $project->getKey(),
                    $ids,
                ),
                ActorContext::user(
                    auth()->id() !== null ? (int) auth()->id() : null,
                    (int) ($project->site_id ?? 0) ?: null,
                ),
            );

            Notification::make()
                ->title($result->success
                    ? ($project->isDraftPlanning()
                        ? __('seo-content-ai::filament.projects.draft_remove_completed')
                        : __('seo-content-ai::filament.projects.archive_item_completed'))
                    : ($project->isDraftPlanning()
                        ? __('seo-content-ai::filament.projects.draft_remove_failed')
                        : __('seo-content-ai::filament.projects.archive_failed')))
                ->body($result->success
                    ? ($project->isDraftPlanning()
                        ? __('seo-content-ai::filament.projects.draft_remove_completed_body', [
                            'archived' => (int) ($result->metadata['affected_count'] ?? count($ids)),
                        ])
                        : __('seo-content-ai::filament.projects.archive_item_completed_body', [
                            'archived' => (int) ($result->metadata['affected_count'] ?? count($ids)),
                        ]))
                    : $result->message)
                ->{$result->success ? 'success' : 'danger'}()
                ->send();

            if (! $result->success) {
                return false;
            }

            $archived = array_flip($ids);
            $this->selectedTaskIds = array_values(array_filter(
                $this->normalizeSelectedIds($this->selectedTaskIds),
                static fn (int $id): bool => ! isset($archived[$id]),
            ));

            // Remount Alpine Draft table with fresh rows/counts (tbody is wire:ignore).
            unset($this->draftPlanningPayload);
            $this->draftPlanningRefreshNonce++;

            return true;
        } catch (Throwable $e) {
            RuntimeLogger::report($e, [
                'endpoint' => 'content_project.content_planning.archive',
                'project_id' => (int) $project->getKey(),
            ]);
            Notification::make()
                ->title($project->isDraftPlanning()
                    ? __('seo-content-ai::filament.projects.draft_remove_failed')
                    : __('seo-content-ai::filament.projects.archive_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            return false;
        }
    }

    /**
     * @param  list<int>  $taskIds
     * @return array<string, mixed>
     */
    private function dispatchMoveToIdeaManager(array $taskIds): array
    {
        abort_unless(SeoAccessControl::canManageContentProjectWorkflow(), 403);

        $empty = [
            'ok' => false,
            'moved_ids' => [],
            'added_count' => 0,
            'already_exists_count' => 0,
            'deleted_count' => 0,
            'skipped_unsafe' => [],
            'failed' => [],
            'counts' => null,
        ];

        $ids = $this->normalizeSelectedIds($taskIds);
        if ($ids === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.queue_select_required'))
                ->warning()
                ->send();

            return $empty;
        }

        try {
            $project = $this->requireProject();
        } catch (Halt) {
            return $empty;
        }

        $actorId = auth()->id() !== null ? (int) auth()->id() : null;
        $res = app(MoveSharedDraftToIdeaManagerService::class)->move($project, $ids, $actorId);

        $movedIds = is_array($res['moved_ids'] ?? null) ? $res['moved_ids'] : [];
        if ($movedIds !== []) {
            $movedLookup = array_flip($movedIds);
            $this->selectedTaskIds = array_values(array_filter(
                $this->normalizeSelectedIds($this->selectedTaskIds),
                static fn (int $id): bool => ! isset($movedLookup[$id]),
            ));
            unset($this->draftPlanningPayload);
            $this->draftPlanningRefreshNonce++;
            $res['counts'] = $this->draftPlanningPayload['counts'] ?? null;
        } else {
            $res['counts'] = null;
        }

        $added = (int) ($res['added_count'] ?? 0);
        $already = (int) ($res['already_exists_count'] ?? 0);
        $deleted = (int) ($res['deleted_count'] ?? 0);
        $skipped = is_array($res['skipped_unsafe'] ?? null) ? $res['skipped_unsafe'] : [];
        $failed = is_array($res['failed'] ?? null) ? $res['failed'] : [];

        $lines = [];
        if ($added > 0 || $already > 0 || $deleted > 0) {
            $lines[] = sprintf(
                'Thêm mới: %d • Đã có trong kho: %d • Đã xóa Draft: %d',
                $added,
                $already,
                $deleted,
            );
        }
        if ($skipped !== []) {
            $reasons = array_slice(array_map(
                static fn (array $r): string => '#'.(int) ($r['task_id'] ?? 0).': '.(string) ($r['reason'] ?? ''),
                $skipped,
            ), 0, 3);
            $lines[] = sprintf('Bỏ qua (%d không an toàn): %s', count($skipped), implode('; ', $reasons));
        }
        if ($failed !== []) {
            $reasons = array_slice(array_map(
                static fn (array $r): string => '#'.(int) ($r['task_id'] ?? 0).': '.(string) ($r['reason'] ?? ''),
                $failed,
            ), 0, 3);
            $lines[] = sprintf('Lỗi (%d): %s', count($failed), implode('; ', $reasons));
        }

        $title = __('seo-content-ai::filament.projects.planning_move_to_idea_completed');
        $level = 'success';
        if ($movedIds === []) {
            $title = __('seo-content-ai::filament.projects.planning_move_to_idea_failed');
            $level = $skipped !== [] && $failed === [] ? 'warning' : 'danger';
        } elseif ($skipped !== [] || $failed !== []) {
            $title = __('seo-content-ai::filament.projects.planning_move_to_idea_partial');
            $level = 'warning';
        } elseif ($added === 0 && $already > 0) {
            $title = __('seo-content-ai::filament.projects.planning_move_to_idea_already');
        }

        Notification::make()
            ->title($title)
            ->body(implode("\n", $lines))
            ->{$level}()
            ->send();

        return $res;
    }
}
