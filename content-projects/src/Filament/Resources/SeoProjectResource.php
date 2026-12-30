<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Filament\Resources;



use Omnichannel\Addons\Seo\Filament\Resources\SeoPanelResource;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectGlobalLegacyArchive;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Forms\ContentProjectItemAdvancedForm;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages;
use Omnichannel\Addons\Publishing\Filament\Pages\PublishingQueueHub;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectArchive;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ArchiveContentProjectService;
use Omnichannel\Addons\Content\Services\ArticleCompletedArchiveQueryService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ArchiveContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ChangeContentProjectWriterCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ChangeContentProjectTypeCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\GenerateProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ChangeContentProjectWriterService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResultNotifier;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectPublicRef;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectProjectActionDecision;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectProjectGenerationGate;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectArchiveService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectKeywordListParser;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectRunPreflightService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskMoveService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskSyncService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectRunConsolidationService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectWorkflowRunService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemContentLengthDefaults;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemHeaderLabel;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemIdentity;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectListBucket;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Seo\Support\SeoPanelRoutes;
use Omnichannel\Addons\Seo\Support\SeoConnectionContext;
use Omnichannel\Addons\Content\Support\SystemDateTime;
use App\Models\Site;
use App\Models\User;
use App\Support\RuntimeLogger;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class SeoProjectResource extends SeoPanelResource
{
    protected static ?string $model = SeoProject::class;

    public const PROJECT_WORKSPACE_TABS_ID = 'project_workspace';

    protected static ?string $slug = 'content-projects';

    protected static ?string $navigationIcon = 'heroicon-o-folder-open';

    protected static ?string $navigationGroup = null;




    protected static ?int $navigationSort = \Omnichannel\Addons\Seo\Support\SeoUserNavigation::SORT_PROJECTS;

    public static function canViewAny(): bool
    {
        return SeoAccessControl::canAccessContentFeatures();
    }

    public static function canCreate(): bool
    {
        return static::allowsSeoPanelMutation()
            && SeoAccessControl::canAccessPlannerFeatures();
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if ($record instanceof SeoProject && $record->isProjectArchived()) {
            return false;
        }

        return SeoAccessControl::canMutateContentProjects();
    }

    public static function canView(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if (! $record instanceof SeoProject) {
            return false;
        }

        if (SeoAccessControl::isContentManager()) {
            return (int) $record->user_id === (int) auth()->id();
        }

        if (! SeoAccessControl::canAccessPlannerFeatures()) {
            return false;
        }

        $siteId = (int) ($record->site_id ?? 0);

        // Domain-neutral rows (null site_id): Shared Draft AND execution projects created
        // by Publish/Split (packing sets site_id null; domain lives on items).
        if ($siteId <= 0) {
            return true;
        }

        return SeoAccessControl::canAccessSite($siteId);
    }

    /**
     * Publishing Queue hub / legacy redirect access — reuses canView, then domain-neutral
     * item ownership fail-closed (ContentProjectTenantGuard / archive multi-domain family).
     * Must not call canAccessSite(0) for null project.site_id.
     */
    public static function canAccessPublishingQueueProject(SeoProject $project): bool
    {
        if (! static::canView($project)) {
            return false;
        }

        if ((int) ($project->site_id ?? 0) > 0) {
            return true;
        }

        return app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectTenantGuard::class)
            ->domainNeutralProjectHasAccessibleItemOwnership(
                $project,
                SeoAccessControl::accessibleSiteIds(),
            );
    }

    /**
     * Archive action authorization for domain-bound AND domain-neutral projects.
     * Never call canAccessSite(0) — SiteAccess fail-closes on non-positive ids.
     */
    public static function canAccessArchiveProjectAction(SeoProject $project): bool
    {
        if (! SeoAccessControl::canArchiveContentProjects()) {
            return false;
        }

        return static::canAccessPublishingQueueProject($project);
    }

    public static function archiveFailureMessage(\Throwable $exception): string
    {
        if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
            && $exception->getStatusCode() === 403
        ) {
            return (string) __('seo-content-ai::filament.projects.archive_access_denied');
        }

        $message = trim($exception->getMessage());

        return $message !== ''
            ? $message
            : (string) __('seo-content-ai::filament.projects.archive_failed');
    }

    public static function projectRecordUrl(SeoProject $record): string
    {
        if ($record->isProjectArchived()) {
            $archiveId = static::currentArchiveIdFor($record);
            if ($archiveId > 0 && SeoAccessControl::canViewProjectArchives()) {
                return static::getUrl('archive-preview', ['archive' => $archiveId]);
            }

            if (SeoAccessControl::canViewProjectArchives()) {
                return static::getUrl('archive');
            }

            return static::getUrl('view', ['record' => $record]);
        }

        // Default entry: Content-manager / non-run roles go directly to Details.
        if (SeoAccessControl::isContentManager() || ! SeoAccessControl::canAccessContentProjectRun($record)) {
            return static::getDetailsUrl($record);
        }

        // Default entry = Progress; Details remains at `view`.
        if (static::canView($record)) {
            return static::getProgressUrl($record);
        }

        if (static::canEdit($record)) {
            return static::getUrl('edit', ['record' => $record]);
        }

        return static::getProgressUrl($record);
    }

    public static function currentArchiveIdFor(SeoProject $record): int
    {
        if ($record->relationLoaded('currentArchive')) {
            $loaded = $record->getRelation('currentArchive');

            return $loaded instanceof SeoProjectArchive
                ? (int) $loaded->getKey()
                : 0;
        }

        $archive = app(ArchiveContentProjectService::class)->getCurrentArchive($record);

        return $archive !== null ? (int) $archive->getKey() : 0;
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        if ($record instanceof SeoProject) {
            if ($record->isArchive() || $record->isProjectArchived() || $record->isDraftPlanning()) {
                return false;
            }
        }

        return static::allowsSeoPanelMutation()
            && SeoAccessControl::canAccessPlannerFeatures();
    }

    /**
     * List overflow (…) — hide when no operational action remains for this status.
     */
    public static function hasListOverflowActions(SeoProject $record): bool
    {
        if ($record->isProjectArchived() || $record->isArchive()) {
            return false;
        }

        if ($record->isDraftPlanning()) {
            // Draft: no Delete / Archive / Run in overflow — open workspace stays via Edit/View.
            return false;
        }

        return true;
    }

    public static function getNavigationLabel(): string
    {
        return __('seo-content-ai::filament.nav.content_projects');
    }

    /**
     * WordPress-style module: Dự án → list / create / planner / archived vault.
     * Publishing Queue hub remains available by URL; not exposed in this sidebar.
     *
     * @return array<int, \Filament\Navigation\NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        if (! static::shouldRegisterNavigation()) {
            return [];
        }

        $parentLabel = \Omnichannel\Addons\Seo\Support\SeoUserNavigation::moduleProjects();
        $children = [
            \Filament\Navigation\NavigationItem::make(__('seo-content-ai::filament.nav.all_projects'))
                ->icon(null)
                ->url(static::getUrl())
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isProjectsListNav()),
        ];

        if (static::canCreate()) {
            $children[] = \Filament\Navigation\NavigationItem::make(__('seo-content-ai::filament.nav.create_project'))
                ->icon(null)
                ->url(static::getUrl('create'))
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isProjectsCreateNav());
        }

        if (\Omnichannel\Addons\ContentProjects\Filament\Pages\ContentPlanning::canAccess()) {
            $children[] = \Filament\Navigation\NavigationItem::make(__('seo-content-ai::filament.nav.planning'))
                ->icon(null)
                ->parentItem($parentLabel)
                ->url(\Omnichannel\Addons\ContentProjects\Filament\Pages\ContentPlanning::getUrl())
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isPlanningNav());
        }

        $hidePlanner = false;
        $hideIdeas = false;
        try {
            $hidePlanner = \Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLegacyModules::hideProjectPlanner();
            $hideIdeas = \Omnichannel\Addons\ContentProjects\Services\Planning\PlanningLegacyModules::hideIdeaManager();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.legacy_nav.projects_failed', ['error' => $e->getMessage()]);
        }

        if (\Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectSeoAuditPlanner::canAccess()
            && ! $hidePlanner) {
            $children[] = \Filament\Navigation\NavigationItem::make(
                \Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectSeoAuditPlanner::getNavigationLabel()
            )
                ->icon(null)
                ->parentItem($parentLabel)
                ->url(\Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectSeoAuditPlanner::getUrl())
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isProjectPlannerNav() && ! SeoPanelRoutes::isIdeaManagerNav());
        }

        if (\Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectIdeaManager::canAccess()
            && ! $hideIdeas) {
            $children[] = \Filament\Navigation\NavigationItem::make(
                \Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectIdeaManager::getNavigationLabel()
            )
                ->icon(null)
                ->parentItem($parentLabel)
                ->url(\Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectIdeaManager::getUrl())
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isIdeaManagerNav());
        }

        if (SeoAccessControl::canViewProjectArchives()) {
            $children[] = \Filament\Navigation\NavigationItem::make(__('seo-content-ai::filament.nav.archived_projects'))
                ->icon(null)
                ->parentItem($parentLabel)
                ->url(static::getUrl('archive'))
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isProjectsArchiveNav());
        }

        return [
            \Filament\Navigation\NavigationItem::make($parentLabel)
                ->icon(static::getNavigationIcon())
                ->group(static::getNavigationGroup())
                ->sort(static::getNavigationSort())
                ->url(static::getUrl())
                ->isActiveWhen(fn (): bool => SeoPanelRoutes::isProjectsModule())
                ->childItems($children),
        ];
    }

    public static function getModelLabel(): string
    {
        return __('seo-content-ai::filament.nav.content_project');
    }

    public static function getPluralModelLabel(): string
    {
        return __('seo-content-ai::filament.nav.content_projects');
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema(static::currentArticlesFormSchema());
    }

    /**
     * @return list<\Filament\Forms\Components\Component>
     */
    public static function currentArticlesFormSchema(): array
    {
        return [
            Forms\Components\Section::make(__('seo-content-ai::filament.projects.project_info'))
                ->schema([
                    Forms\Components\Placeholder::make('archive_kind_banner')
                        ->label(__('seo-content-ai::filament.projects.archive_project_badge'))
                        ->content(__('seo-content-ai::filament.projects.archive_project_banner'))
                        ->visible(fn (?SeoProject $record): bool => $record instanceof SeoProject && $record->isArchive())
                        ->columnSpanFull(),

                    Forms\Components\Placeholder::make('planning_draft_domain_summary')
                        ->label(__('seo-content-ai::filament.projects.planning_draft_summary_heading'))
                        ->content(function (?SeoProject $record): \Illuminate\Support\HtmlString|string {
                            if (! $record instanceof SeoProject || ! $record->isDraftPlanning()) {
                                return '';
                            }
                            $summary = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftDomainSummary::class)
                                ->forDraft($record);
                            $lines = [
                                e((string) __('seo-content-ai::filament.projects.planning_draft_summary_items', [
                                    'count' => $summary['total_items'],
                                ])),
                            ];
                            if (! $summary['empty']) {
                                $lines[] = '<div class="mt-2 text-xs font-medium text-gray-500">'
                                    .e((string) __('seo-content-ai::filament.projects.planning_draft_summary_by_domain'))
                                    .'</div>';
                                $lines[] = '<ul class="mt-1 space-y-0.5 text-sm">';
                                foreach ($summary['rows'] as $row) {
                                    $lines[] = '<li class="flex justify-between gap-4"><span>'
                                        .e((string) $row['domain']).'</span><span class="tabular-nums">'
                                        .(int) $row['count'].'</span></li>';
                                }
                                $lines[] = '</ul>';
                            }

                            return new \Illuminate\Support\HtmlString(implode('', $lines));
                        })
                        ->visible(fn (?SeoProject $record): bool => $record instanceof SeoProject && $record->isDraftPlanning())
                        ->columnSpanFull(),

                    Forms\Components\Placeholder::make('project_name_preview')
                        ->label(__('seo-content-ai::filament.projects.project_name'))
                        ->content(
                            function (Get $get, ?SeoProject $record): string {
                                if ($record instanceof SeoProject && $record->isArchive()) {
                                    return (string) $record->name;
                                }

                                $month = $get('month');
                                if (! $month) {
                                    return __('seo-content-ai::filament.projects.project_name_placeholder');
                                }

                                $monthDate = \Carbon\Carbon::parse($month)->startOfMonth()->format('Y-m-d');
                                if ($record instanceof SeoProject) {
                                    $recordMonth = $record->month?->format('Y-m-d');
                                    if ($recordMonth === $monthDate) {
                                        return (string) $record->name;
                                    }
                                }

                                $writerId = (int) ($get('user_id') ?? 0);
                                if ($writerId > 0) {
                                    return app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SplitDraftContentProjectService::class)
                                        ->nextExecutionProjectName($writerId, $monthDate);
                                }

                                return SeoProject::defaultNameFromMonth($monthDate);
                            },
                        )
                        ->columnSpanFull(),

                    Forms\Components\Select::make('user_id')
                        ->label(__('seo-content-ai::filament.projects.assign_writer'))
                        ->options(fn (Get $get): array => static::groupedWriterSelectOptions(
                            is_string($get('month')) || $get('month') instanceof \DateTimeInterface
                                ? (string) $get('month')
                                : null,
                        ))
                        ->searchable()
                        ->preload()
                        ->required()
                        ->disabled(fn (): bool => SeoAccessControl::isContentManager())
                        ->dehydrated()
                        ->native(false)
                        ->live()
                        ->afterStateHydrated(function (Forms\Components\Select $component, mixed $state): void {
                            if (\App\Services\Users\SeoOpsSystemUser::isSystemUserId((int) ($state ?? 0))) {
                                $component->state(null);
                            }
                        })
                        ->helperText(__('seo-content-ai::filament.projects.assign_writer_help')),

                    Forms\Components\CheckboxList::make('unassigned_staff_ids')
                        ->label(__('seo-content-ai::filament.projects.unassigned_staff_heading'))
                        ->options(function (Get $get): array {
                            $month = is_string($get('month')) || $get('month') instanceof \DateTimeInterface
                                ? (string) $get('month')
                                : null;

                            return app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectStaffAvailabilityService::class)
                                ->groupedSelectOptions($month)['unassigned'];
                        })
                        ->searchable()
                        ->bulkToggleable(false)
                        ->columns(1)
                        ->visible(fn (?SeoProject $record): bool => $record === null
                            && app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectStaffAvailabilityService::class)->canViewUnassignedStaff())
                        ->dehydrated(false)
                        ->live()
                        ->afterStateUpdated(function ($state, callable $set): void {
                            $ids = is_array($state) ? array_values(array_filter(array_map('intval', $state))) : [];
                            if ($ids === []) {
                                return;
                            }
                            // Schema: 1 writer / project (user_id). Giữ lựa chọn mới nhất.
                            $set('user_id', (int) end($ids));
                            $set('unassigned_staff_ids', [(int) end($ids)]);
                            $set('assign_from_unassigned', true);
                        })
                        ->helperText(__('seo-content-ai::filament.projects.unassigned_staff_help')),

                    Forms\Components\Hidden::make('assign_from_unassigned')
                        ->default(false)
                        ->dehydrated(fn (?SeoProject $record): bool => $record === null),

                    // Project is domain-neutral — site/domain lives on items.
                    Forms\Components\Hidden::make('site_id')
                        ->dehydrated()
                        ->dehydrateStateUsing(fn (mixed $state, ?SeoProject $record): ?int => $record instanceof SeoProject
                            ? ((int) ($record->site_id ?? 0) ?: null)
                            : null),

                    Forms\Components\DatePicker::make('month')
                        ->label(__('seo-content-ai::filament.projects.execution_month'))
                        ->native(false)
                        ->displayFormat('m/Y')
                        ->format('Y-m-d')
                        ->default(function (): string {
                            $fromQuery = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext::parseOrNull(
                                is_string(request()->query('month')) ? (string) request()->query('month') : null,
                            );

                            return $fromQuery !== null
                                ? \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext::toDateString($fromQuery)
                                : now()->startOfMonth()->format('Y-m-d');
                        })
                        ->required(fn (?SeoProject $record): bool => ! ($record instanceof SeoProject && $record->isDraftPlanning()))
                        ->live()
                        ->afterStateUpdated(function ($state, callable $set, Get $get): void {
                            if ($state === null || $state === '') {
                                return;
                            }

                            $userId = (int) ($get('user_id') ?? 0);
                            if ($userId <= 0) {
                                return;
                            }

                            $service = app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectStaffAvailabilityService::class);
                            if ($service->isUnassigned($userId, (string) $state)) {
                                $set('assign_from_unassigned', true);
                                $set('unassigned_staff_ids', [$userId]);

                                return;
                            }

                            // Staff đã có project tháng mới — bỏ chọn + cảnh báo.
                            $set('user_id', null);
                            $set('unassigned_staff_ids', []);
                            $set('assign_from_unassigned', false);

                            $user = \App\Models\User::query()->find($userId);
                            $name = $user instanceof \App\Models\User
                                ? $service->formatLabel($user)
                                : '#'.$userId;

                            \Filament\Notifications\Notification::make()
                                ->warning()
                                ->title(__('seo-content-ai::filament.projects.unassigned_staff_already_assigned', [
                                    'name' => $name,
                                    'month' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext::display((string) $state),
                                ]))
                                ->send();
                        })
                        ->visible(fn (?SeoProject $record): bool => ! ($record instanceof SeoProject && ($record->isArchive() || $record->isDraftPlanning())))
                        ->dehydrated(fn (?SeoProject $record): bool => ! ($record instanceof SeoProject && ($record->isArchive() || $record->isDraftPlanning()))),

                    Forms\Components\Hidden::make('status')
                        ->default(SeoProject::STATUS_MANUAL)
                        ->dehydrated(),

                    Forms\Components\Hidden::make('kind')
                        ->default(SeoProject::KIND_MONTHLY)
                        ->dehydrated(),

                    Forms\Components\Placeholder::make('status_display')
                        ->label(__('seo-content-ai::filament.projects.status'))
                        ->content(fn (?SeoProject $record): string => $record instanceof SeoProject
                            ? \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectProjectStatusPresenter::label($record)
                            : __('seo-content-ai::filament.projects.status_manual_fixed')),

                    Forms\Components\Textarea::make('description')
                        ->label(__('seo-content-ai::filament.projects.description'))
                        ->rows(3)
                        ->columnSpanFull(),
                ])
                ->columns(2),

            Forms\Components\Section::make(__('seo-content-ai::filament.projects.article_keyword_list'))
                ->description(fn (?SeoProject $record): string => $record instanceof SeoProject && $record->isArchive()
                    ? __('seo-content-ai::filament.projects.archive_article_list_description')
                    : __('seo-content-ai::filament.projects.article_keyword_list_description'))
                ->schema([
                    Forms\Components\Placeholder::make('month_limit_hint')
                        ->label(fn (?SeoProject $record): string => $record instanceof SeoProject && $record->isArchive()
                            ? __('seo-content-ai::filament.projects.archive_capacity_label')
                            : __('seo-content-ai::filament.projects.item_count_label'))
                        ->content(function (Get $get, ?SeoProject $record): string {
                            $count = app(SeoProjectTaskSyncService::class)
                                ->countEffectiveTasks(is_array($get('tasks_data')) ? $get('tasks_data') : []);

                            if ($record instanceof SeoProject && $record->isArchive()) {
                                return __('seo-content-ai::filament.projects.archive_capacity_hint', [
                                    'count' => $count,
                                ]);
                            }

                            $month = $get('month');
                            if (! $month) {
                                return __('seo-content-ai::filament.projects.item_count_hint', [
                                    'count' => $count,
                                ]);
                            }

                            $carbon = Carbon::parse($month)->startOfMonth();

                            return __('seo-content-ai::filament.projects.item_count_month_hint', [
                                'month' => $carbon->format('m/Y'),
                                'count' => $count,
                            ]);
                        })
                        ->columnSpanFull(),

                    Forms\Components\Actions::make([
                        Action::make('import_keywords')
                            ->label(__('seo-content-ai::filament.projects.keyword_list'))
                            ->icon('heroicon-o-queue-list')
                            ->iconButton()
                            ->tooltip(__('seo-content-ai::filament.projects.keyword_list_tooltip'))
                            ->color('gray')
                            ->modalHeading(__('seo-content-ai::filament.projects.import_keyword_list'))
                            ->modalDescription(__('seo-content-ai::filament.projects.import_keyword_list_description'))
                            ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.add_to_project'))
                            ->form([
                                Forms\Components\Textarea::make('keywords_text')
                                    ->label(__('seo-content-ai::filament.projects.keywords'))
                                    ->placeholder(__("non-woven bags\nhow to sew fabric bags\n- canvas bags"))
                                    ->rows(12)
                                    ->required(),
                            ])
                            ->action(function (array $data, Get $get, Set $set): void {
                                static::appendKeywordsToFormState($get, $set, $data['keywords_text'] ?? '');
                            }),
                    ])
                        ->columnSpanFull(),

                    Forms\Components\Repeater::make('tasks_data')
                        ->label(__('seo-content-ai::filament.projects.article_items'))
                        ->schema([
                            Forms\Components\Hidden::make('id'),

                            // Title provenance round-trips silently; the sync service owns it.
                            Forms\Components\Hidden::make('title_protection'),

                            Forms\Components\Placeholder::make('connected_at_display')
                                ->label(__('seo-content-ai::filament.projects.connected_at'))
                                ->content(fn (Get $get): string => static::formatTaskTimestamp($get('connected_at')))
                                ->visible(fn (?SeoProject $record): bool => $record instanceof SeoProject && $record->isArchive()),

                            Forms\Components\Placeholder::make('completed_at_display')
                                ->label(__('seo-content-ai::filament.projects.completed_at'))
                                ->content(fn (Get $get): string => static::formatTaskTimestamp($get('completed_at')))
                                ->visible(fn (?SeoProject $record): bool => $record instanceof SeoProject && $record->isArchive()),

                            Forms\Components\Grid::make(2)->schema([
                                Forms\Components\Select::make('type')
                                    ->label(__('seo-content-ai::filament.projects.article_type'))
                                    ->options(SeoProjectTask::typeOptions())
                                    ->default(SeoProjectTask::TYPE_CREATE)
                                    ->required()
                                    ->native(false)
                                    ->live(),

                                Forms\Components\TextInput::make('keyword')
                                    ->label(__('seo-content-ai::filament.projects.keyword'))
                                    ->placeholder(__('seo-content-ai::filament.projects.keyword_placeholder'))
                                    ->maxLength(500)
                                    ->live(onBlur: true)
                                    ->rules([
                                        fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                            $type = SeoProjectTask::normalizeType($get('type'));
                                            if (! in_array(
                                                $type,
                                                [SeoProjectTask::TYPE_CREATE, SeoProjectTask::TYPE_REWRITE],
                                                true,
                                            )) {
                                                return;
                                            }

                                            $titleSide = $type === SeoProjectTask::TYPE_REWRITE
                                                ? (string) ($get('source_content') ?? '')
                                                : (string) ($get('title') ?? '');

                                            if (! ContentProjectItemIdentity::isValid(
                                                is_string($value) ? $value : (string) ($value ?? ''),
                                                $titleSide,
                                            )) {
                                                $fail(ContentProjectItemIdentity::failureMessage());
                                            }
                                        },
                                    ])
                                    ->visible(fn (Get $get): bool => in_array(
                                        SeoProjectTask::normalizeType($get('type')),
                                        [SeoProjectTask::TYPE_CREATE, SeoProjectTask::TYPE_REWRITE],
                                        true,
                                    )),
                            ])->columnSpanFull(),

                            Forms\Components\Select::make('source_content')
                                ->label(fn (Get $get): string => SeoProjectTask::normalizeType($get('type')) === SeoProjectTask::TYPE_IMPROVE
                                    ? __('seo-content-ai::filament.projects.title_of_article_to_improve')
                                    : __('seo-content-ai::filament.projects.title_of_article_to_rewrite'))
                                ->placeholder(__('seo-content-ai::filament.projects.title_to_rewrite_placeholder'))
                                ->searchable()
                                ->searchPrompt(__('seo-content-ai::filament.projects.rewrite_article_search_prompt'))
                                ->searchDebounce(300)
                                ->native(false)
                                ->required()
                                ->visible(fn (Get $get): bool => in_array(
                                    SeoProjectTask::normalizeType($get('type')),
                                    SeoProjectTask::articlePickerTypes(),
                                    true,
                                ))
                                ->getSearchResultsUsing(
                                    fn (string $search, Get $get): array => static::searchArticlesForRewriteTitle(
                                        $search,
                                        static::resolveRepeaterSiteId($get),
                                    ),
                                )
                                ->getOptionLabelUsing(
                                    fn ($value): ?string => is_string($value) && trim($value) !== ''
                                        ? trim($value)
                                        : null,
                                )
                                ->helperText(
                                    fn (Get $get): ?HtmlString => static::rewriteArticleWpLinkHelper(
                                        $get('source_content'),
                                        static::resolveRepeaterSiteId($get),
                                    ),
                                )
                                ->live()
                                ->afterStateUpdated(function (Forms\Components\Select $component, ?string $state, Get $get): void {
                                    if ($state === null || trim($state) === '') {
                                        $component->suffixAction(null);

                                        return;
                                    }

                                    $permalink = static::resolveArticlePermalinkByTitle(trim($state), static::resolveRepeaterSiteId($get));
                                    if ($permalink !== null) {
                                        $component->suffixAction(
                                            Forms\Components\Actions\Action::make('view_wp_link')
                                                ->icon('heroicon-o-link')
                                                ->color('info')
                                                ->url($permalink, shouldOpenInNewTab: true),
                                        );
                                    }
                                })
                                ->columnSpanFull(),

                            Forms\Components\TextInput::make('title')
                                ->label(__('seo-content-ai::filament.projects.title_field'))
                                ->placeholder(__('seo-content-ai::filament.projects.title_field_placeholder'))
                                ->maxLength(500)
                                ->live(onBlur: true)
                                ->rules([
                                    fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                                        // Create Post only — Rewrite uses source_content as original title.
                                        if (SeoProjectTask::normalizeType($get('type')) !== SeoProjectTask::TYPE_CREATE) {
                                            return;
                                        }

                                        if (! ContentProjectItemIdentity::isValid(
                                            (string) ($get('keyword') ?? ''),
                                            is_string($value) ? $value : (string) ($value ?? ''),
                                        )) {
                                            $fail(ContentProjectItemIdentity::failureMessage());
                                        }
                                    },
                                ])
                                ->visible(fn (Get $get): bool => SeoProjectTask::normalizeType($get('type')) === SeoProjectTask::TYPE_CREATE)
                                ->columnSpanFull(),

                            Forms\Components\Textarea::make('secondary_description')
                                ->label(__('seo-content-ai::filament.projects.secondary_description'))
                                ->placeholder(__('seo-content-ai::filament.projects.secondary_description_placeholder'))
                                ->rows(2)
                                ->autosize()
                                ->visible(fn (Get $get): bool => in_array(
                                    SeoProjectTask::normalizeType($get('type')),
                                    [SeoProjectTask::TYPE_CREATE, SeoProjectTask::TYPE_REWRITE],
                                    true,
                                ))
                                ->columnSpanFull(),

                            Forms\Components\Textarea::make('rewrite_notes')
                                ->label(__('seo-content-ai::filament.projects.improve_instruction'))
                                ->placeholder(__('seo-content-ai::filament.projects.improve_instruction_placeholder'))
                                ->rows(3)
                                ->required()
                                ->visible(fn (Get $get): bool => SeoProjectTask::normalizeType($get('type')) === SeoProjectTask::TYPE_IMPROVE)
                                ->columnSpanFull(),

                            Forms\Components\Grid::make(2)->schema([
                                Forms\Components\Select::make('post_type')
                                    ->label(__('seo-content-ai::filament.article_list.post_type'))
                                    ->options(static::postTypeSelectOptions())
                                    ->default(SeoProjectTask::POST_TYPE_POST)
                                    ->required()
                                    ->native(false)
                                    ->live()
                                    ->afterStateHydrated(function (Forms\Components\Select $component, mixed $state): void {
                                        $component->state(SeoProjectTask::normalizePostType($state));
                                    })
                                    ->dehydrateStateUsing(fn (mixed $state): string => SeoProjectTask::normalizePostType($state))
                                    ->afterStateUpdated(function (mixed $state, mixed $old, Forms\Set $set, Get $get): void {
                                        $words = (int) ($get('content_length_target_words') ?? 0);
                                        if (! ContentProjectItemContentLengthDefaults::isDefaultValue(
                                            $words > 0 ? $words : null,
                                            $old,
                                        )) {
                                            return;
                                        }
                                        $set(
                                            'content_length_target_words',
                                            ContentProjectItemContentLengthDefaults::forPostType($state),
                                        );
                                    })
                                    ->visible(fn (Get $get): bool => SeoProjectTask::isNewArticleType($get('type'))),

                                Forms\Components\TextInput::make('content_length_target_words')
                                    ->label(__('seo-content-ai::filament.projects.item_content_length'))
                                    ->numeric()
                                    ->integer()
                                    ->suffix('words')
                                    ->minValue(ContentProjectItemContentLengthDefaults::MIN_WORDS)
                                    ->maxValue(ContentProjectItemContentLengthDefaults::MAX_WORDS)
                                    ->default(fn (Get $get): int => ContentProjectItemContentLengthDefaults::forPostType($get('post_type')))
                                    ->required()
                                    ->live(onBlur: true)
                                    ->visible(fn (Get $get): bool => SeoProjectTask::isNewArticleType($get('type'))),
                            ])->columnSpanFull(),

                            ...ContentProjectItemAdvancedForm::schema(),

                            Forms\Components\TextInput::make('loai_san_pham')
                                ->label(__('seo-content-ai::filament.projects.loai_san_pham'))
                                ->placeholder(__('seo-content-ai::filament.projects.loai_san_pham_placeholder'))
                                ->maxLength(500)
                                ->visible(fn (Get $get): bool => SeoProjectTask::isNewArticleType($get('type'))
                                    && SeoProjectTask::normalizePostType($get('post_type')) === SeoProjectTask::POST_TYPE_PRODUCT)
                                ->columnSpanFull(),

                            Forms\Components\Textarea::make('description')
                                ->label(__('seo-content-ai::filament.projects.gallery_description'))
                                ->placeholder(__('seo-content-ai::filament.projects.gallery_description_placeholder'))
                                ->rows(3)
                                ->visible(fn (Get $get): bool => SeoProjectTask::isNewArticleType($get('type'))
                                    && SeoProjectTask::normalizePostType($get('post_type')) === SeoProjectTask::POST_TYPE_PRODUCT)
                                ->columnSpanFull(),
                        ])
                        ->columns(2)
                        ->defaultItems(1)
                        ->addActionLabel(__('seo-content-ai::filament.projects.add_article'))
                        ->addAction(fn (Action $action): Action => $action
                            ->disabled(fn (Get $get, ?SeoProject $record): bool => ! static::canAddTaskRowToForm($get, $record))
                            ->tooltip(fn (Get $get, ?SeoProject $record): ?string => static::addTaskRowTooltip($get, $record)))
                        ->reorderable()
                        ->collapsible()
                        ->collapsed()
                        ->extraItemActions([
                            Action::make('move_task')
                                ->label(__('seo-content-ai::filament.projects.move_task'))
                                ->icon('heroicon-m-arrows-right-left')
                                ->color('gray')
                                ->visible(fn (?SeoProject $record): bool => $record instanceof SeoProject
                                    && SeoAccessControl::canMutateContentProjects())
                                ->modalHeading(__('seo-content-ai::filament.projects.move_task_heading'))
                                ->modalDescription(__('seo-content-ai::filament.projects.move_task_description'))
                                ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.move_task_submit'))
                                ->form(function (?SeoProject $record): array {
                                    if (! $record instanceof SeoProject) {
                                        return [];
                                    }

                                    return [
                                        Forms\Components\Select::make('target_project_id')
                                            ->label(__('seo-content-ai::filament.projects.move_target'))
                                            ->options(app(SeoProjectTaskMoveService::class)->moveTargetOptions($record))
                                            ->searchable()
                                            ->required()
                                            ->native(false),
                                    ];
                                })
                                ->action(function (array $arguments, array $data, Forms\Components\Repeater $component, ?SeoProject $record): void {
                                    if (! $record instanceof SeoProject) {
                                        return;
                                    }

                                    $itemKey = (string) ($arguments['item'] ?? '');
                                    $items = $component->getState();
                                    $itemData = is_array($items[$itemKey] ?? null) ? $items[$itemKey] : [];
                                    $taskId = (int) ($itemData['id'] ?? 0);

                                    if ($taskId <= 0) {
                                        Notification::make()
                                            ->title(__('seo-content-ai::filament.projects.move_task_save_first'))
                                            ->warning()
                                            ->send();

                                        return;
                                    }

                                    $targetId = (int) ($data['target_project_id'] ?? 0);
                                    $target = SeoProject::query()->find($targetId);
                                    if (! $target instanceof SeoProject) {
                                        Notification::make()
                                            ->title(__('seo-content-ai::filament.projects.move_failed'))
                                            ->danger()
                                            ->send();

                                        return;
                                    }

                                    try {
                                        $result = app(SeoProjectTaskMoveService::class)
                                            ->moveTasksToProject($record, $target, [$taskId]);

                                        unset($items[$itemKey]);
                                        $component->state($items);

                                        Notification::make()
                                            ->title(__('seo-content-ai::filament.projects.move_completed'))
                                            ->body(__('seo-content-ai::filament.projects.move_completed_body', $result))
                                            ->success()
                                            ->send();
                                    } catch (ValidationException $exception) {
                                        Notification::make()
                                            ->title(__('seo-content-ai::filament.projects.move_failed'))
                                            ->body($exception->validator->errors()->first() ?: $exception->getMessage())
                                            ->danger()
                                            ->send();
                                    } catch (\Throwable $exception) {
                                        report($exception);

                                        Notification::make()
                                            ->title(__('seo-content-ai::filament.projects.move_failed'))
                                            ->body($exception->getMessage())
                                            ->danger()
                                            ->send();
                                    }
                                }),
                        ])
                        ->itemLabel(function (array $state, ?SeoProject $record): ?string {
                            $label = ContentProjectItemHeaderLabel::fromState($state);
                            if ($label === '') {
                                $label = (string) __('seo-content-ai::filament.projects.article_items');
                            }

                            if ($record instanceof SeoProject && $record->isArchive()) {
                                $connected = static::formatTaskTimestamp($state['connected_at'] ?? null);
                                $completed = static::formatTaskTimestamp($state['completed_at'] ?? null);
                                $label .= ' · '.__('seo-content-ai::filament.projects.archive_item_timestamps', [
                                    'connected' => $connected,
                                    'completed' => $completed,
                                ]);
                            }

                            return $label;
                        })
                        ->live()
                        ->columnSpanFull()
                        ->rules([
                            fn (Get $get, ?SeoProject $record): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get, $record): void {
                                if ($record instanceof SeoProject && $record->isArchive()) {
                                    return;
                                }

                                $month = $get('month');
                                if (! $month) {
                                    return;
                                }

                                try {
                                    app(SeoProjectTaskSyncService::class)
                                        ->assertWithinMonthlyLimit($month, is_array($value) ? $value : []);
                                } catch (\Illuminate\Validation\ValidationException $e) {
                                    $fail($e->validator->errors()->first('tasks_data') ?? __('seo-content-ai::filament.projects.exceeded_monthly_limit'));
                                }
                            },
                        ]),
                ]),
        ];
    }

    /**
     * Effective Projects-list column mode (Generate | Biên tập).
     * Content Manager presentation is always editorial.
     */
    public static function listTableViewMode(): string
    {
        $livewire = \Livewire\Livewire::current();
        if ($livewire instanceof Pages\ListSeoProjects) {
            return $livewire->effectiveListViewMode();
        }

        if (SeoAccessControl::usesContentManagerOpsPresentation()) {
            return Pages\ListSeoProjects::VIEW_EDITORIAL;
        }

        return Pages\ListSeoProjects::VIEW_GENERATE;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->searchPlaceholder('Nhập tên project rồi nhấn Enter để tìm...')
            ->recordUrl(
                fn (SeoProject $record): string => static::projectRecordUrl($record),
            )
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label(__('seo-content-ai::filament.projects.project_name'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->url(
                        fn (SeoProject $record): string => static::projectRecordUrl($record),
                    ),

                Tables\Columns\TextColumn::make('project_type')
                    ->label(__('seo-content-ai::filament.projects.plan_type'))
                    ->badge()
                    ->getStateUsing(fn (SeoProject $record): string => SeoProject::projectTypeOptions()[$record->projectType()])
                    ->color(fn (SeoProject $record): string => $record->projectType() === SeoProject::PROJECT_TYPE_MONTHLY ? 'info' : 'gray'),

                Tables\Columns\TextColumn::make('user.name')
                    ->label(__('seo-content-ai::filament.projects.writer'))
                    ->sortable()
                    ->searchable()
                    ->getStateUsing(fn (SeoProject $record): string => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment::displayLabel($record)),

                Tables\Columns\TextColumn::make('month')
                    ->label(__('seo-content-ai::filament.projects.month'))
                    ->formatStateUsing(function ($state, SeoProject $record): string {
                        if ($record->isDraftPlanning()) {
                            return '—';
                        }

                        return $state
                            ? Carbon::parse((string) $state)->format('m/Y')
                            : '—';
                    })
                    ->sortable(),

                Tables\Columns\TextColumn::make('active_tasks_count')
                    ->label(__('seo-content-ai::filament.projects.total_items'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable(),

                Tables\Columns\TextColumn::make('active_generated_count')
                    ->label(__('seo-content-ai::filament.projects.generated'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_GENERATE)
                    ->getStateUsing(fn (SeoProject $record): int => $record->displayGeneratedCount())
                    ->tooltip((string) __('seo-content-ai::filament.projects.generated_tooltip')),

                Tables\Columns\TextColumn::make('active_pending_count')
                    ->label(__('seo-content-ai::filament.projects.pending_never_generated'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_GENERATE)
                    ->getStateUsing(fn (SeoProject $record): int => $record->displayPendingCount()),

                Tables\Columns\TextColumn::make('active_failed_count')
                    ->label(__('seo-content-ai::filament.projects.failed'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->toggleable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_GENERATE)
                    ->getStateUsing(fn (SeoProject $record): int => $record->displayFailedCount()),

                Tables\Columns\TextColumn::make('ops_normal_count')
                    ->label(__('seo-content-ai::filament.projects.ops_normal'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_EDITORIAL)
                    ->getStateUsing(fn (SeoProject $record): int => (int) ($record->getAttribute('ops_normal_count') ?? 0))
                    ->tooltip(fn (): string => SeoAccessControl::usesContentManagerOpsPresentation()
                        ? (string) __('seo-content-ai::filament.projects.ops_normal_operational_hint')
                        : (string) __('seo-content-ai::filament.projects.ops_normal_hint')),

                Tables\Columns\TextColumn::make('ops_needs_review_count')
                    ->label(__('seo-content-ai::filament.projects.ops_needs_review'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_EDITORIAL)
                    ->getStateUsing(fn (SeoProject $record): int => (int) ($record->getAttribute('ops_needs_review_count') ?? 0))
                    ->tooltip((string) __('seo-content-ai::filament.projects.ops_needs_review_hint')),

                Tables\Columns\TextColumn::make('ops_reviewed_count')
                    ->label(__('seo-content-ai::filament.projects.ops_in_review'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_EDITORIAL)
                    ->getStateUsing(fn (SeoProject $record): int => (int) ($record->getAttribute('ops_reviewed_count') ?? 0))
                    ->tooltip((string) __('seo-content-ai::filament.projects.ops_in_review_hint')),

                Tables\Columns\TextColumn::make('ops_publishing_queue_count')
                    ->label(__('seo-content-ai::filament.projects.ops_publishing_queue'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_EDITORIAL)
                    ->getStateUsing(fn (SeoProject $record): int => (int) ($record->getAttribute('ops_publishing_queue_count') ?? 0))
                    ->tooltip((string) __('seo-content-ai::filament.projects.ops_publishing_queue_hint')),

                Tables\Columns\TextColumn::make('ops_published_count')
                    ->label(__('seo-content-ai::filament.projects.ops_published_list'))
                    ->numeric()
                    ->alignCenter()
                    ->sortable()
                    ->visible(fn (): bool => static::listTableViewMode() === Pages\ListSeoProjects::VIEW_EDITORIAL)
                    ->getStateUsing(fn (SeoProject $record): int => (int) ($record->getAttribute('ops_published_count') ?? 0))
                    // Project detail filtered to canonical Published: lists every published article
                    // of the project (direct, rewrite, legacy and Publishing Queue) — same set as the count.
                    ->url(fn (SeoProject $record): string => static::getUrl('view', [
                        'record' => $record,
                        'workflow' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishedDefinition::FILTER,
                    ]))
                    ->tooltip((string) __('seo-content-ai::filament.projects.ops_published_list_hint')),

                Tables\Columns\TextColumn::make('status')
                    ->label(__('seo-content-ai::filament.projects.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state, SeoProject $record): string => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectProjectStatusPresenter::label($record))
                    ->color(fn (string $state, SeoProject $record): string => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectProjectStatusPresenter::color($record)),

                Tables\Columns\TextColumn::make('updated_at')
                    ->label(__('seo-content-ai::filament.projects.updated'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('month', 'desc')
            ->filters([
                // Month + project_type are applied in ListSeoProjects::getTableQuery
                // (toolbar-driven buckets). Keep filter keys for URL/tableFilters sync only.
                Tables\Filters\Filter::make('month')
                    ->form([
                        Forms\Components\DatePicker::make('month')
                            ->label(__('seo-content-ai::filament.projects.month'))
                            ->native(false)
                            ->displayFormat('m/Y')
                            ->format('Y-m-d'),
                    ])
                    ->query(static fn (Builder $query): Builder => $query),

                Tables\Filters\Filter::make('project_type')
                    ->form([
                        Forms\Components\Select::make('value')
                            ->label(__('seo-content-ai::filament.projects.project_type'))
                            ->options([
                                ContentProjectListBucket::PROJECT => (string) __('seo-content-ai::filament.projects.project_type_project'),
                                ContentProjectListBucket::ARCHIVED => (string) __('seo-content-ai::filament.projects.project_type_archived'),
                            ])
                            ->native(false),
                    ])
                    ->query(static fn (Builder $query): Builder => $query),

                Tables\Filters\SelectFilter::make('user_id')
                    ->label(__('seo-content-ai::filament.projects.writer'))
                    ->options(fn (): array => static::userSelectOptions())
                    ->searchable()
                    ->preload()
                    ->native(false),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\Action::make('open_project_items')
                        ->label(__('seo-content-ai::filament.projects.open_project_items'))
                        ->icon('heroicon-o-queue-list')
                        ->color('gray')
                        ->url(fn (SeoProject $record): string => static::getProjectWorkspaceUrl($record)),
                    Tables\Actions\Action::make('change_writer')
                        ->label(__('seo-content-ai::filament.projects.change_writer'))
                        ->icon('heroicon-o-user-plus')
                        ->color('gray')
                        ->visible(fn (SeoProject $record): bool => SeoAccessControl::canMutateContentProjects()
                            && ! $record->isProjectArchived()
                            && ! $record->isArchive()
                            && ! $record->isDraftPlanning())
                        ->disabled(function (SeoProject $record): bool {
                            $gate = app(ChangeContentProjectWriterService::class)->changeWriterGate($record);

                            return ! $gate['can_change'];
                        })
                        ->tooltip(function (SeoProject $record): ?string {
                            $gate = app(ChangeContentProjectWriterService::class)->changeWriterGate($record);

                            return $gate['can_change'] ? null : (string) ($gate['blocked_reason'] ?? '');
                        })
                        ->modalHeading(fn (SeoProject $record): string => __('seo-content-ai::filament.projects.change_writer_heading', [
                            'name' => (string) $record->name,
                        ]))
                        ->modalDescription(fn (SeoProject $record): string => __('seo-content-ai::filament.projects.change_writer_confirm', [
                            'name' => (string) $record->name,
                            'writer' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment::displayLabel($record),
                        ]))
                        ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.change_writer_submit'))
                        ->form(function (SeoProject $record): array {
                            $currentWriterId = (int) ($record->user_id ?? 0);
                            $options = static::userSelectOptions();
                            if ($currentWriterId > 0) {
                                unset($options[$currentWriterId]);
                            }

                            return [
                                Forms\Components\Placeholder::make('current_writer')
                                    ->label(__('seo-content-ai::filament.projects.change_writer_current'))
                                    ->content(\Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment::displayLabel($record)),
                                Forms\Components\Select::make('new_writer_id')
                                    ->label(__('seo-content-ai::filament.projects.change_writer_new'))
                                    ->options($options)
                                    ->searchable()
                                    ->preload()
                                    ->native(false)
                                    ->required()
                                    ->rule('not_in:'.$currentWriterId)
                                    ->live()
                                    ->afterStateUpdated(fn (Get $get, callable $set) => static::syncChangeWriterSwapTarget($record, $get, $set)),
                                // Optional swap mode — unchecked = original Change Writer behavior.
                                // Month-scoped: only the new Writer's projects in this project's month.
                                Forms\Components\Hidden::make('expected_current_writer_id')
                                    ->default($currentWriterId),
                                // Confirmed swap target: auto-filled when the Writer has exactly 1 project
                                // this month, or from the selector when they have 2+.
                                Forms\Components\Hidden::make('swap_target_id'),
                                Forms\Components\Checkbox::make('swap_writers')
                                    ->label(__('seo-content-ai::filament.projects.change_writer_swap'))
                                    ->helperText(__('seo-content-ai::filament.projects.change_writer_swap_help'))
                                    ->default(false)
                                    ->live()
                                    ->afterStateUpdated(fn (Get $get, callable $set) => static::syncChangeWriterSwapTarget($record, $get, $set)),
                                Forms\Components\Select::make('swap_project_id')
                                    ->label(__('seo-content-ai::filament.projects.change_writer_swap_project'))
                                    ->options(fn (Get $get): array => static::changeWriterSwapCandidates($record, (int) ($get('new_writer_id') ?? 0)))
                                    ->searchable()
                                    ->native(false)
                                    ->visible(fn (Get $get): bool => (bool) $get('swap_writers')
                                        && count(static::changeWriterSwapCandidates($record, (int) ($get('new_writer_id') ?? 0))) >= 2)
                                    ->required(fn (Get $get): bool => (bool) $get('swap_writers'))
                                    ->live()
                                    ->afterStateUpdated(fn (mixed $state, callable $set) => $set('swap_target_id', (int) $state > 0 ? (int) $state : null)),
                                Forms\Components\Placeholder::make('swap_no_project')
                                    ->hiddenLabel()
                                    ->visible(fn (Get $get): bool => (bool) $get('swap_writers')
                                        && (int) ($get('new_writer_id') ?? 0) > 0
                                        && static::changeWriterSwapCandidates($record, (int) ($get('new_writer_id') ?? 0)) === [])
                                    ->content(fn (): HtmlString => new HtmlString(
                                        '<span class="text-sm text-danger-600 dark:text-danger-400">'
                                        .e((string) __('seo-content-ai::filament.projects.change_writer_swap_project_empty', [
                                            'month' => $record->month ? \Illuminate\Support\Carbon::parse($record->month)->format('m/Y') : '—',
                                        ]))
                                        .'</span>'
                                    )),
                                Forms\Components\Placeholder::make('swap_preview')
                                    ->label(__('seo-content-ai::filament.projects.change_writer_swap_preview'))
                                    ->visible(fn (Get $get): bool => (bool) $get('swap_writers') && (int) ($get('swap_target_id') ?? 0) > 0)
                                    ->content(fn (Get $get): HtmlString => static::changeWriterSwapPreview(
                                        $record,
                                        (int) ($get('swap_target_id') ?? 0),
                                    )),
                            ];
                        })
                        ->action(function (SeoProject $record, array $data): void {
                            try {
                                abort_unless(SeoAccessControl::canMutateContentProjects(), 403);
                                $siteId = (int) ($record->site_id ?? 0);
                                if ($siteId > 0) {
                                    abort_unless(SeoAccessControl::canAccessSite($siteId), 403);
                                }

                                if ((bool) ($data['swap_writers'] ?? false)) {
                                    static::dispatchChangeWriterSwap($record, $data);

                                    return;
                                }

                                $result = app(ContentProjectCommandBus::class)->dispatch(
                                    new ChangeContentProjectWriterCommand(
                                        (int) $record->getKey(),
                                        (int) ($data['new_writer_id'] ?? 0),
                                    ),
                                    ActorContext::user(
                                        auth()->id() !== null ? (int) auth()->id() : null,
                                        $siteId > 0 ? $siteId : null,
                                    ),
                                );

                                if ($result->success) {
                                    Notification::make()
                                        ->title(__('seo-content-ai::filament.projects.change_writer_completed'))
                                        ->body(__('seo-content-ai::filament.projects.change_writer_completed_body', [
                                            'name' => (string) $record->name,
                                        ]))
                                        ->success()
                                        ->send();

                                    return;
                                }

                                app(ContentProjectActionResultNotifier::class)->send($result, allowSuccessToast: true);
                            } catch (\Throwable $exception) {
                                RuntimeLogger::report($exception, [
                                    'endpoint' => 'content_project.change_writer',
                                    'project_id' => (int) $record->getKey(),
                                ]);

                                Notification::make()
                                    ->title(__('seo-content-ai::filament.projects.change_writer_failed'))
                                    ->body($exception->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),
                    Tables\Actions\Action::make('change_plan_type')
                        ->label(__('seo-content-ai::filament.projects.change_plan_type'))
                        ->icon('heroicon-o-tag')
                        ->color('gray')
                        ->visible(fn (SeoProject $record): bool => array_key_exists('project_type', $record->getAttributes())
                            && SeoAccessControl::canChangeContentProjectType($record)
                            && ! $record->isProjectArchived()
                            && ! $record->isArchive()
                            && ! $record->isDraftPlanning())
                        ->modalHeading(fn (SeoProject $record): string => __('seo-content-ai::filament.projects.change_plan_type_heading', ['name' => (string) $record->name]))
                        ->modalDescription(__('seo-content-ai::filament.projects.change_plan_type_help'))
                        ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.change_plan_type'))
                        ->form(fn (SeoProject $record): array => [
                            Forms\Components\Radio::make('project_type')
                                ->label(__('seo-content-ai::filament.projects.plan_type'))
                                ->options(SeoProject::projectTypeOptions())
                                ->default($record->projectType())
                                ->required(),
                        ])
                        ->action(function (SeoProject $record, array $data): void {
                            $siteId = (int) ($record->site_id ?? 0);
                            $result = app(ContentProjectCommandBus::class)->dispatch(
                                new ChangeContentProjectTypeCommand((int) $record->getKey(), (string) ($data['project_type'] ?? '')),
                                ActorContext::user(auth()->id() !== null ? (int) auth()->id() : null, $siteId > 0 ? $siteId : null),
                            );
                            app(ContentProjectActionResultNotifier::class)->send($result, allowSuccessToast: true);
                        }),
                    Tables\Actions\Action::make('archive_project')
                        ->label(__('seo-content-ai::filament.projects.archive_project'))
                        ->icon('heroicon-o-archive-box')
                        ->color('warning')
                        ->visible(fn (SeoProject $record): bool => SeoAccessControl::canArchiveContentProjects()
                            && ! $record->isProjectArchived()
                            && ! $record->isArchive()
                            && ! $record->isDraftPlanning())
                        ->disabled(function (SeoProject $record): bool {
                            $gate = app(ArchiveContentProjectService::class)->archiveGate($record);

                            return ! $gate['can_archive'];
                        })
                        ->tooltip(function (SeoProject $record): ?string {
                            $gate = app(ArchiveContentProjectService::class)->archiveGate($record);

                            return $gate['can_archive'] ? null : (string) ($gate['blocked_reason'] ?? '');
                        })
                        ->modalHeading(fn (SeoProject $record): string => __('seo-content-ai::filament.projects.archive_project_heading_named', [
                            'name' => (string) $record->name,
                        ]))
                        ->modalDescription(function (SeoProject $record): HtmlString {
                            $summary = app(ArchiveContentProjectService::class)->buildSummary($record);
                            $gate = app(ArchiveContentProjectService::class)->archiveGate($record);

                            return new HtmlString(view('seo-content-ai::filament.resources.seo-project-resource.partials.archive-project-modal-summary', [
                                'summary' => $summary,
                                'gate' => $gate,
                            ])->render());
                        })
                        ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.archive_project_submit'))
                        ->form(function (SeoProject $record): array {
                            $gate = app(ArchiveContentProjectService::class)->archiveGate($record);
                            $fields = [
                                Forms\Components\Textarea::make('note')
                                    ->label(__('seo-content-ai::filament.projects.archive_note'))
                                    ->placeholder(__('seo-content-ai::filament.projects.archive_note_placeholder'))
                                    ->rows(2)
                                    ->maxLength(500),
                            ];

                            if ($gate['requires_waiting_publish_confirm']) {
                                $fields[] = Forms\Components\Checkbox::make('confirm_waiting_publish')
                                    ->label(__('seo-content-ai::filament.projects.archive_waiting_publish_confirm', [
                                        'count' => $gate['waiting_publish'],
                                    ]))
                                    ->rule('accepted')
                                    ->required();
                            }

                            if ($gate['requires_hidden_stale_runs_confirm']) {
                                $fields[] = Forms\Components\Checkbox::make('confirm_hidden_stale_runs')
                                    ->label(__('seo-content-ai::filament.projects.archive_hidden_stale_runs_confirm', [
                                        'count' => $gate['hidden_stale_runs'],
                                    ]))
                                    ->rule('accepted')
                                    ->required();
                            }

                            return $fields;
                        })
                        ->action(function (SeoProject $record, array $data): void {
                            try {
                                abort_unless(static::canAccessArchiveProjectAction($record), 403);

                                $siteId = (int) ($record->site_id ?? 0);

                                $result = app(ContentProjectCommandBus::class)->dispatch(
                                    new ArchiveContentProjectCommand(
                                        (int) $record->getKey(),
                                        isset($data['note']) ? (string) $data['note'] : null,
                                        (bool) ($data['confirm_waiting_publish'] ?? false),
                                        confirmHiddenStaleRuns: (bool) ($data['confirm_hidden_stale_runs'] ?? false),
                                    ),
                                    ActorContext::user(
                                        auth()->id() !== null ? (int) auth()->id() : null,
                                        $siteId > 0 ? $siteId : null,
                                    ),
                                );

                                if ($result->success) {
                                    Notification::make()
                                        ->title(__('seo-content-ai::filament.projects.archive_completed'))
                                        ->body(__('seo-content-ai::filament.projects.archive_completed_project_body', [
                                            'name' => (string) ($record->name ?? ''),
                                            'count' => (int) ($result->metadata['affected_count'] ?? 1),
                                        ]))
                                        ->success()
                                        ->send();
                                } else {
                                    app(ContentProjectActionResultNotifier::class)->send($result);
                                }
                            } catch (\Throwable $exception) {
                                RuntimeLogger::report($exception, [
                                    'endpoint' => 'content_project.archive',
                                    'project_id' => (int) $record->getKey(),
                                ]);

                                Notification::make()
                                    ->title(__('seo-content-ai::filament.projects.archive_failed'))
                                    ->body(static::archiveFailureMessage($exception))
                                    ->danger()
                                    ->send();
                            }
                        }),
                    // Deprecated entry point — ẩn; giữ để diagnose/tests cũ không gãy tên action.
                    Tables\Actions\Action::make('archive_project_articles')
                        ->label(__('seo-content-ai::filament.projects.archive_project'))
                        ->icon('heroicon-o-archive-box')
                        ->visible(false)
                        ->action(fn (): null => null),
                    Tables\Actions\DeleteAction::make()
                        ->visible(fn (SeoProject $record): bool => static::canDelete($record) && ! $record->isProjectArchived())
                        ->requiresConfirmation()
                        ->modalHeading(__('seo-content-ai::filament.projects.delete_heading'))
                        ->modalDescription(__('seo-content-ai::filament.projects.delete_description'))
                        ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.delete_submit'))
                        ->successNotification(null)
                        ->using(function (SeoProject $record): bool {
                            try {
                                $result = app(SeoProjectTaskMoveService::class)->deleteProject($record);
                                $restored = (int) ($result['restored'] ?? 0);

                                Notification::make()
                                    ->title(__('seo-content-ai::filament.projects.delete_completed'))
                                    ->body($restored > 0
                                        ? __('seo-content-ai::filament.projects.delete_restored_to_draft_body', [
                                            'count' => $restored,
                                        ])
                                        : __('seo-content-ai::filament.projects.delete_completed_body'))
                                    ->success()
                                    ->send();

                                return true;
                            } catch (ValidationException $exception) {
                                Notification::make()
                                    ->title(__('seo-content-ai::filament.projects.delete_blocked', [
                                        'name' => (string) $record->name,
                                    ]))
                                    ->body($exception->validator->errors()->first() ?: $exception->getMessage())
                                    ->danger()
                                    ->send();

                                throw $exception;
                            } catch (\Throwable $exception) {
                                RuntimeLogger::report($exception, ['project_id' => (int) $record->getKey()]);

                                Notification::make()
                                    ->title(__('seo-content-ai::filament.projects.delete_failed'))
                                    ->body($exception->getMessage())
                                    ->danger()
                                    ->send();

                                throw $exception;
                            }
                        }),
                ])
                    ->icon('heroicon-m-ellipsis-vertical')
                    ->tooltip(__('seo-content-ai::filament.projects.more_actions'))
                    ->button()
                    ->color('gray')
                    ->visible(fn (SeoProject $record): bool => static::hasListOverflowActions($record)),
                Tables\Actions\ViewAction::make()
                    ->visible(fn (SeoProject $record): bool => static::canView($record)
                        && (! static::canEdit($record) || $record->isProjectArchived()))
                    ->url(fn (SeoProject $record): string => static::projectRecordUrl($record)),
                // No list "Edit" — that label implied metadata edit but historically
                // routed to the items workspace via projectRecordUrl(). Use name/row click.
            ])
            // No bulk select / bulk delete — row actions only.
            ->bulkActions([]);
    }

    public static function getEloquentQuery(): Builder
    {
        // List hiện cả project đã archive (click → archive preview). Vault riêng vẫn giữ.
        // Staff/assign vẫn lọc active ở ContentProjectStaffAvailabilityService.
        $query = static::applyProjectTenantScope(
            parent::getEloquentQuery()
                ->with(['user', 'site', 'currentArchive'])
                ->withCount([
                    'tasks as active_tasks_count' => static fn (Builder $sub): Builder => $sub->active(),
                    'tasks as active_generated_count' => static fn (Builder $sub): Builder => $sub->activeGenerated(),
                    'tasks as active_pending_count' => static fn (Builder $sub): Builder => $sub->activeNeverGenerated(),
                    'tasks as active_failed_count' => static fn (Builder $sub): Builder => $sub
                        ->active()
                        ->where('status', SeoProjectTask::STATUS_FAILED),
                    'tasks as active_articles_count' => static fn (Builder $sub): Builder => $sub
                        ->active()
                        ->whereNotNull('article_id')
                        ->where('article_id', '>', 0),
                ]),
        );

        ContentProjectGlobalLegacyArchive::excludeFromProjectAlias($query, (new SeoProject)->getTable());

        return $query;
    }

    /**
     * Detail/edit/preview route binding: tenant isolation only.
     * Global Domain must not hide Draft (null site_id) or cross-site item projects.
     */
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return static::applyProjectTenantScope(
            parent::getEloquentQuery()->with(['user', 'site']),
        );
    }

    /**
     * Account/writer isolation. Does not read Global Domain / globalSiteId().
     */
    public static function applyProjectTenantScope(Builder $query): Builder
    {
        if (SeoAccessControl::isContentManager()) {
            return $query->where('user_id', (int) auth()->id());
        }

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            return SeoAccessControl::applyAccessibleSiteScopeAllowingUnassigned($query);
        }

        return $query;
    }

    /**
     * Filament core resolveRecordRouteBinding() dùng getEloquentQuery() (có global site scope).
     * Wire vào getRecordRouteBindingEloquentQuery() để mở project khác domain đang chọn.
     */
    public static function resolveRecordRouteBinding(int|string $key): ?Model
    {
        return app(static::getModel())
            ->resolveRouteBindingQuery(
                static::getRecordRouteBindingEloquentQuery(),
                $key,
                static::getRecordRouteKeyName(),
            )
            ->first();
    }

    /**
     * @deprecated Projects are domain-neutral. Kept as a no-op so leftover callers cannot reintroduce global site filtering.
     */
    public static function applyGlobalSiteScopeToProjectQuery(Builder $query): Builder
    {
        return $query;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeProjectSiteId(array $data, ?SeoProject $record = null): array
    {
        if (! empty($data['site_id'])) {
            $data['site_id'] = (int) $data['site_id'];

            return $data;
        }

        // Existing project: never fall back to global Domain Context — that is UI only.
        if ($record instanceof SeoProject && (int) ($record->site_id ?? 0) > 0) {
            $data['site_id'] = (int) $record->site_id;

            return $data;
        }

        return $data;
    }

    public static function monthlyProjectExistsForSiteMonth(
        int $siteId,
        string $month,
        ?int $ignoreProjectId = null,
    ): bool {
        if ($siteId <= 0 || $month === '') {
            return false;
        }

        $monthStart = Carbon::parse($month)->startOfMonth()->format('Y-m-d');

        $query = SeoProject::query()
            ->where('site_id', $siteId)
            ->whereDate('month', $monthStart)
            ->where(function (Builder $builder): void {
                $builder
                    ->where('kind', SeoProject::KIND_MONTHLY)
                    ->orWhereNull('kind');
            });

        if ($ignoreProjectId !== null && $ignoreProjectId > 0) {
            $query->whereKeyNot($ignoreProjectId);
        }

        return $query->exists();
    }

    public static function getRelations(): array
    {
        // Operations table lives on ViewSeoProject (canonical). Edit = settings form only.
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSeoProjects::route('/'),
            'create' => Pages\CreateSeoProject::route('/create'),
            // Tab dự án đã lưu trữ + legacy bài lẻ. Preview: archive/{archive}/preview
            'archive' => Pages\ContentProjectArchive::route('/archive'),
            'archive-preview' => Pages\ContentProjectArchivePreview::route('/archive/{archive}/preview'),
            // Legacy run URLs — pages redirect to project workspace (ADR-004 UI cutover).
            'run-history' => Pages\ListSeoProjectRuns::route('/{record}/runs'),
            'view-run-step' => Pages\ViewSeoProjectRunStep::route('/runs/{run}/items/{article}'),
            'view-run' => Pages\ViewSeoProjectRun::route('/runs/{run}'),
            'publishing-queue' => Pages\ContentProjectPublishingQueue::route('/{record}/publishing-queue'),
            'progress' => Pages\ViewSeoProjectProgress::route('/{record}/progress'),
            'domain-month' => Pages\ViewDomainMonthlyProject::route('/domain/{site}/month/{month}'),
            'view' => Pages\ViewSeoProject::route('/{record}'),
            'edit' => Pages\EditSeoProject::route('/{record}/edit'),
        ];
    }

    /**
     * Independent Publishing Queue hub (top-level page) scoped to a project.
     * The nested `content-projects/{id}/publishing-queue` route redirects here (compat).
     */
    public static function getPublishingQueueUrl(SeoProject $project): string
    {
        return PublishingQueueHub::getUrl(['projectId' => (int) $project->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function getDomainMonthlyVirtualUrl(int $siteId, string $planningMonth, array $query = []): string
    {
        $month = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext::normalize($planningMonth);
        $url = static::getUrl('domain-month', [
            'site' => max(1, $siteId),
            'month' => $month,
        ]);
        if ($query === []) {
            return $url;
        }

        $filtered = [];
        foreach ($query as $key => $value) {
            if (! is_string($key) || $key === '') {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $filtered[$key] = $value;
            }
        }

        return $filtered === [] ? $url : $url.'?'.http_build_query($filtered);
    }

    /**
     * Canonical Content Project entry — Progress page (run queue).
     * Details/ops table remains at getDetailsUrl().
     */
    public static function getProjectWorkspaceUrl(SeoProject $project): string
    {
        if (SeoAccessControl::isContentManager() || ! SeoAccessControl::canAccessContentProjectRun($project)) {
            return static::getDetailsUrl($project);
        }

        return static::getProgressUrl($project);
    }

    public static function getProgressUrl(SeoProject $project): string
    {
        return static::getUrl('progress', ['record' => $project]);
    }

    public static function getDetailsUrl(SeoProject $project): string
    {
        return static::getUrl('view', ['record' => $project]);
    }

    /** @deprecated Use getProjectWorkspaceUrl — Run History UI removed. */
    public static function getRunHistoryUrl(SeoProject $project): string
    {
        return static::getProjectWorkspaceUrl($project);
    }

    /**
     * Dev-only Test generate UI — fail-closed outside local/testing + debug.
     */
    public static function allowsDevTestGenerateUi(): bool
    {
        if (app()->environment('production')) {
            return false;
        }

        return app()->hasDebugModeEnabled()
            && app()->environment(['local', 'testing']);
    }

    public static function workspaceTabQueryValue(string $tabKey): string
    {
        return self::PROJECT_WORKSPACE_TABS_ID.'-'.$tabKey.'-tab';
    }

    public static function projectArchivesUrl(SeoProject $project): string
    {
        return static::getUrl('archive');
    }

    public static function archivesCountFor(SeoProject $project): int
    {
        $siteId = (int) ($project->site_id ?? 0);
        if ($siteId <= 0) {
            return 0;
        }

        return app(ArticleCompletedArchiveQueryService::class)
            ->queryForSites([$siteId])
            ->count();
    }

    public static function formatTaskTimestamp(mixed $value): string
    {
        return SystemDateTime::formatDateTime($value) ?? '—';
    }

    /**
     * @deprecated Project-level archive action removed from UI (archive quyết định ở cấp bài viết
     * qua ArticleReviewService). Giữ hàm + visible(false) để các page header (Edit/View/ListRuns)
     * không cần sửa từng nơi, và SeoProjectArchiveService::archiveProject vẫn còn cho diagnose/tests.
     */
    public static function makeArchiveProjectPageAction(SeoProject $project): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('archive_project_articles')
            ->label(__('seo-content-ai::filament.projects.archive_project'))
            ->icon('heroicon-o-archive-box')
            ->color('warning')
            ->visible(false)
            ->modalHeading(__('seo-content-ai::filament.projects.archive_project_heading'))
            ->modalDescription(__('seo-content-ai::filament.projects.archive_project_description'))
            ->modalSubmitActionLabel(__('seo-content-ai::filament.projects.archive_project_submit'))
            ->form([
                Forms\Components\Textarea::make('note')
                    ->label(__('seo-content-ai::filament.projects.archive_note'))
                    ->placeholder(__('seo-content-ai::filament.projects.archive_note_placeholder'))
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($project): void {
                try {
                    $result = app(SeoProjectArchiveService::class)
                        ->archiveProject(
                            $project,
                            (int) auth()->id(),
                            isset($data['note']) ? (string) $data['note'] : null,
                        );

                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.archive_completed'))
                        ->body(__('seo-content-ai::filament.projects.archive_completed_body', $result))
                        ->success()
                        ->send();
                } catch (\Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.archive_failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    public static function getLatestRunUrl(SeoProject $project): ?string
    {
        // Do not deep-link into legacy run detail — stay on project items workspace.
        return static::getProjectWorkspaceUrl($project);
    }

    public static function canGeneratePendingItems(SeoProject $project): bool
    {
        if ($project->isDraftPlanning()) {
            return false;
        }

        if (! SeoAccessControl::canAccessContentProjectRun($project)) {
            return false;
        }

        $lock = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::class);
        // Fail-closed: unavailable ≠ unlocked.
        if (! $lock->canAttemptAcquire()) {
            return false;
        }

        return app(ContentProjectProjectGenerationGate::class)
            ->forGenerateWorkingItems($project)
            ->enabled;
    }

    public static function canTestRun(SeoProject $project): bool
    {
        if ($project->isDraftPlanning()) {
            return false;
        }

        if (! SeoAccessControl::canAccessContentProjectRun($project)) {
            return false;
        }

        $lock = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::class);
        if (! $lock->canAttemptAcquire()) {
            return false;
        }

        return app(ContentProjectProjectGenerationGate::class)
            ->forTestRun($project)
            ->enabled;
    }

    public static function generatePendingDisabledReason(SeoProject $project): ?string
    {
        if (static::canGeneratePendingItems($project)) {
            return null;
        }

        $inspect = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::class)->inspect();
        $state = (string) ($inspect['state'] ?? '');
        if ($state === \Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::STATE_UNAVAILABLE) {
            return \Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::UNAVAILABLE_MESSAGE;
        }
        if ($state === \Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::STATE_HELD) {
            $holder = is_array($inspect['holder'] ?? null) ? $inspect['holder'] : [];

            return \Omnichannel\Addons\ContentProjects\Services\ContentProject\GlobalMonthly\GlobalGenerationLock::BUSY_MESSAGE
                .' ('.((string) ($holder['label'] ?? '')).')';
        }

        return static::projectActionDisabledMessage(
            app(ContentProjectProjectGenerationGate::class)->forGenerateWorkingItems($project),
        );
    }

    public static function testRunDisabledReason(SeoProject $project): ?string
    {
        if (static::canTestRun($project)) {
            return null;
        }

        return static::projectActionDisabledMessage(
            app(ContentProjectProjectGenerationGate::class)->forTestRun($project),
        );
    }

    public static function projectActionDisabledMessage(ContentProjectProjectActionDecision $decision): string
    {
        return match ($decision->reasonCode) {
            ContentProjectProjectActionDecision::REASON_ARCHIVED => __('seo-content-ai::filament.projects.generate_pending_disabled_archived'),
            ContentProjectProjectActionDecision::REASON_BULK_ACTIVE => __('seo-content-ai::filament.projects.generate_pending_disabled_bulk_active'),
            ContentProjectProjectActionDecision::REASON_TEST_ACTIVE => __('seo-content-ai::filament.projects.test_run_disabled_active'),
            ContentProjectProjectActionDecision::REASON_NO_ASSIGNEE => __('seo-content-ai::filament.projects.generate_pending_disabled_no_assignee'),
            default => __('seo-content-ai::filament.projects.generate_pending_disabled_no_eligible'),
        };
    }

    /**
     * Start generate via CommandBus (handler creates run, prepares queue, starts RunEngine once).
     *
     * @param  array<string, mixed>|null  $settings
     */
    public static function startGeneratePendingItems(SeoProject $project, string $mode, ?array $settings = null): SeoProjectRun
    {
        $settings = is_array($settings) ? $settings : [];
        $settings['use_php_engine'] = true;

        return static::createProjectWorkflowRun($project, $mode, $settings);
    }

    /**
     * @param  (\Closure(): array<string, mixed>)|null  $launchSettings
     *         Optional page-level launch settings resolver (e.g. generate_post_images from ViewSeoProject).
     * @param  (\Closure(): string)|null  $labelResolver
     */
    public static function makeGeneratePendingItemsAction(
        SeoProject $project,
        ?\Closure $launchSettings = null,
        string $actionName = 'generate_pending_items',
        ?\Closure $labelResolver = null,
        string $icon = 'heroicon-o-play',
        string $color = 'success',
    ): \Filament\Actions\Action {
        return \Filament\Actions\Action::make($actionName)
            ->label($labelResolver ?? fn (): string => (string) __('seo-content-ai::filament.projects.generate_working_items'))
            ->icon($icon)
            ->color($color)
            ->visible(fn (): bool => SeoAccessControl::canAccessContentProjectRun($project)
                && ! $project->isDraftPlanning())
            // Never use silent disabled clicks in overflow menus — gate inside action + tooltip.
            ->disabled(fn (): bool => ! static::canGeneratePendingItems($project))
            ->tooltip(fn (): ?string => static::generatePendingDisabledReason($project))
            // Direct dispatch — no dry-run / confirmation modal. Planner stays server-side only.
            ->action(function (?\Livewire\Component $livewire = null) use ($project, $launchSettings): void {
                try {
                    if (! static::canGeneratePendingItems($project)) {
                        Notification::make()
                            ->title(__('seo-content-ai::filament.projects.run_failed'))
                            ->body((string) (static::generatePendingDisabledReason($project)
                                ?? __('seo-content-ai::filament.projects.generate_pending_disabled_no_eligible')))
                            ->warning()
                            ->send();

                        return;
                    }

                    $bulkConflict = app(ContentProjectProjectGenerationGate::class)->forGenerateWorkingItems($project);
                    if (! $bulkConflict->enabled) {
                        Notification::make()
                            ->title(__('seo-content-ai::filament.projects.run_failed'))
                            ->body(static::projectActionDisabledMessage($bulkConflict))
                            ->warning()
                            ->send();

                        return;
                    }

                    // Visit list = planned tasks in order (JIT skips ineligible). Soft-exclude improve.
                    $taskIds = $project->tasks()
                        ->planned()
                        ->orderBy('target_date')
                        ->orderBy('id')
                        ->pluck('id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->all();
                    $typesById = \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()
                        ->whereIn('id', $taskIds)
                        ->pluck('type', 'id')
                        ->all();
                    $taskIds = \Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectImproveManualOnlyGenerationGuard::filterItemIds(
                        $taskIds,
                        $typesById,
                        false,
                    )['eligible_ids'];

                    if ($taskIds === []) {
                        Notification::make()
                            ->title(__('seo-content-ai::filament.projects.run_failed'))
                            ->body(__('seo-content-ai::filament.projects.generate_pending_disabled_no_eligible'))
                            ->warning()
                            ->send();

                        return;
                    }

                    $extra = is_callable($launchSettings) ? (array) $launchSettings() : [];

                    $runSettings = [
                        'generate_post_images' => (bool) ($extra['generate_post_images'] ?? false),
                        'use_php_engine' => true,
                        'task_ids' => $taskIds,
                        'lazy_bulk' => true,
                    ];

                    $costKey = \Omnichannel\Addons\AiPrompt\Support\AiCostPolicy::SETTING_KEY;
                    if (array_key_exists($costKey, $extra)) {
                        $runSettings[$costKey] = \Omnichannel\Addons\AiPrompt\Support\AiCostPolicy::tryFromMixed(
                            $extra[$costKey],
                        )->value;
                    }

                    static::startGeneratePendingItems(
                        $project,
                        SeoProjectRun::MODE_FULL,
                        $runSettings,
                    );

                    SeoConnectionContext::applyUrlDefaults();

                    $count = count($taskIds);
                    if ($livewire instanceof \Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ViewSeoProjectProgress) {
                        $livewire->notifyProjectRuntimeChanged();
                    } elseif ($livewire instanceof \Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ViewSeoProject) {
                        // Same-URL redirect does not remorph — reload runtime SSOT + kick poll.
                        $livewire->notifyProjectRuntimeChanged();
                    } elseif ($livewire instanceof \Livewire\Component) {
                        $livewire->dispatch('project-runtime-changed');
                    }

                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.run_started'))
                        ->body(__('seo-content-ai::filament.projects.generate_pending_started_body', [
                            'count' => $count,
                        ]))
                        ->success()
                        ->send();
                } catch (\InvalidArgumentException $exception) {
                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.run_failed'))
                        ->body($exception->getMessage())
                        ->warning()
                        ->send();
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.run_failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Primary header control: run bulk generation with the selected article generation mode.
     *
     * @param  (\Closure(): array<string, mixed>)|null  $launchSettings
     * @param  (\Closure(): string)|null  $modeLabelResolver
     */
    public static function makeCreateWithAiAction(
        SeoProject $project,
        ?\Closure $launchSettings = null,
        ?\Closure $modeLabelResolver = null,
    ): \Filament\Actions\Action {
        return static::makeGeneratePendingItemsAction(
            $project,
            $launchSettings,
            'create_with_ai',
            function () use ($modeLabelResolver): string {
                $base = (string) __('seo-content-ai::filament.projects.create_with_ai');
                $mode = is_callable($modeLabelResolver) ? trim((string) $modeLabelResolver()) : '';

                return $mode !== '' ? $base.' · '.$mode : $base;
            },
            'heroicon-o-sparkles',
            'primary',
        )->extraAttributes([
            'class' => 'cp-create-with-ai-primary',
            'data-cp-split-primary' => '1',
        ]);
    }

    /**
     * Mode dropdown only — does not start generation.
     *
     * @param  (\Closure(string): void)  $setMode
     * @param  (\Closure(): string)  $currentMode
     */
    public static function makeCreateWithAiModeGroup(
        SeoProject $project,
        \Closure $setMode,
        \Closure $currentMode,
        ?\Closure $disabled = null,
    ): \Filament\Actions\ActionGroup {
        $visible = fn (): bool => SeoAccessControl::canAccessContentProjectRun($project)
            && ! $project->isDraftPlanning();

        $itemDisabled = $disabled !== null
            ? fn (): bool => (bool) $disabled()
            : fn (): bool => false;

        $modeOptions = \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::modeOptions();

        return \Filament\Actions\ActionGroup::make([
            \Filament\Actions\Action::make('create_with_ai_mode_auto')
                ->label(fn (): string => $modeOptions['auto_cost']['label'])
                ->icon(fn (): ?string => \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::normalizeMode(($currentMode)()) === 'auto_cost' ? 'heroicon-o-check' : 'heroicon-o-sparkles')
                ->extraAttributes([
                    'title' => $modeOptions['auto_cost']['description'],
                ])
                ->action(function () use ($setMode): void {
                    $setMode('auto_cost');
                })
                ->disabled($itemDisabled)
                ->visible($visible),
            \Filament\Actions\Action::make('create_with_ai_mode_free')
                ->label(fn (): string => $modeOptions['free_only']['label'])
                ->icon(fn (): ?string => \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::normalizeMode(($currentMode)()) === 'free_only' ? 'heroicon-o-check' : 'heroicon-o-gift')
                ->extraAttributes([
                    'title' => $modeOptions['free_only']['description'],
                ])
                ->action(function () use ($setMode): void {
                    $setMode('free_only');
                })
                ->disabled($itemDisabled)
                ->visible($visible),
            \Filament\Actions\Action::make('create_with_ai_mode_fast')
                ->label(fn (): string => $modeOptions['default']['label'])
                ->icon(fn (): ?string => \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::normalizeMode(($currentMode)()) === 'default' ? 'heroicon-o-check' : 'heroicon-o-bolt')
                ->extraAttributes([
                    'title' => $modeOptions['default']['description'],
                ])
                ->action(function () use ($setMode): void {
                    $setMode('default');
                })
                ->disabled($itemDisabled)
                ->visible($visible),
        ])
            ->label((string) __('seo-content-ai::filament.projects.create_with_ai_mode_menu'))
            ->icon('heroicon-m-chevron-down')
            ->hiddenLabel()
            ->button()
            ->color('primary')
            ->tooltip(fn (): string => (string) __('seo-content-ai::filament.projects.create_with_ai_mode_menu'))
            ->dropdownPlacement('bottom-end')
            ->visible($visible)
            ->extraAttributes([
                'class' => 'cp-create-with-ai-mode',
                'data-cp-split-trigger' => '1',
                'aria-label' => (string) __('seo-content-ai::filament.projects.create_with_ai_mode_menu'),
                // Filament button sets wire:loading.attr=disabled with no wire:target.
                // That disables this trigger during unrelated Livewire polls (lazyRefreshOps);
                // a native disabled <button> neither fires nor bubbles click.
                'wire:loading.attr' => false,
            ]);
    }

    public static function generatePendingPreviewHtml(SeoProject $project): HtmlString
    {
        $preview = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemGenerationClassifier::class)
            ->preview($project);

        $runDecisions = $preview->runDecisions();
        $lines = [
            __('seo-content-ai::filament.projects.generate_pending_preview_total', ['count' => $preview->totalItems]),
            __('seo-content-ai::filament.projects.generate_pending_preview_run', ['count' => count($runDecisions)]),
            __('seo-content-ai::filament.projects.generate_pending_preview_skip', ['count' => count($preview->skipDecisions())]),
            __('seo-content-ai::filament.projects.generate_pending_preview_anomaly', ['count' => count($preview->anomalyDecisions())]),
        ];

        if ($preview->failClosed) {
            $lines[] = __('seo-content-ai::filament.projects.generate_pending_fail_closed');
        }

        $hasFailedRunnable = false;
        foreach ($runDecisions as $decision) {
            if ($decision->reason === 'failed_without_output') {
                $hasFailedRunnable = true;
                break;
            }
        }
        if ($hasFailedRunnable) {
            $lines[] = __('seo-content-ai::filament.projects.generate_pending_preview_resume_note');
        }

        // List items that Will run (not skips) — Needs Review / In Review stay in Skipped.
        $runSample = array_slice($runDecisions, 0, 12);
        foreach ($runSample as $decision) {
            $label = '#'.$decision->taskId.' — '.$decision->reason;
            if ($decision->reason === 'failed_without_output') {
                $label .= ' → '.__('seo-content-ai::filament.projects.item_action_resume_failed_step');
            }
            if ($decision->keyword) {
                $label .= ' ('.$decision->keyword.')';
            }
            $lines[] = $label;
        }
        if (count($runDecisions) > count($runSample)) {
            $lines[] = __('seo-content-ai::filament.projects.generate_pending_preview_more', [
                'count' => count($runDecisions) - count($runSample),
            ]);
        }

        $html = '<ul class="list-disc pl-5 space-y-1">';
        foreach ($lines as $line) {
            $html .= '<li>'.e((string) $line).'</li>';
        }
        $html .= '</ul>';

        return new HtmlString($html);
    }

    /**
     * @param  (\Closure(): array<string, mixed>)|null  $launchSettings
     */
    public static function makeDevTestGeneratePendingItemsAction(
        SeoProject $project,
        ?\Closure $launchSettings = null,
    ): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('test_generate_pending_items')
            ->label(__('seo-content-ai::filament.projects.test_run_workflow'))
            ->icon('heroicon-o-beaker')
            ->color('warning')
            ->visible(fn (): bool => static::allowsDevTestGenerateUi()
                && SeoAccessControl::canAccessContentProjectRun($project)
                && ! $project->isDraftPlanning())
            ->disabled(fn (): bool => ! static::canTestRun($project))
            ->tooltip(fn (): ?string => static::testRunDisabledReason($project))
            ->modalHeading(__('seo-content-ai::filament.projects.test_run_workflow_heading', [
                'limit' => SeoProjectWorkflowRunService::TEST_RUN_LIMIT,
            ]))
            ->modalDescription(fn () => static::runWorkflowModalDescription(
                $project,
                SeoProjectWorkflowRunService::TEST_RUN_LIMIT,
            ))
            ->requiresConfirmation()
            ->action(function () use ($project, $launchSettings): void {
                try {
                    $gate = app(ContentProjectProjectGenerationGate::class)->forTestRun($project);
                    if (! $gate->enabled) {
                        Notification::make()
                            ->title(__('seo-content-ai::filament.projects.run_failed'))
                            ->body(static::projectActionDisabledMessage($gate))
                            ->danger()
                            ->send();

                        return;
                    }

                    $extra = is_callable($launchSettings) ? (array) $launchSettings() : [];
                    static::startGeneratePendingItems(
                        $project,
                        SeoProjectRun::MODE_TEST,
                        [
                            'generate_post_images' => (bool) ($extra['generate_post_images'] ?? false),
                            'use_php_engine' => true,
                            'task_ids' => array_slice($gate->eligibleTaskIds, 0, SeoProjectWorkflowRunService::TEST_RUN_LIMIT),
                        ],
                    );

                    $startedCount = count(array_slice($gate->eligibleTaskIds, 0, SeoProjectWorkflowRunService::TEST_RUN_LIMIT));
                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.run_started'))
                        ->body(__('seo-content-ai::filament.projects.generate_pending_started_body', [
                            'count' => $startedCount,
                        ]))
                        ->success()
                        ->send();
                } catch (\Throwable $exception) {
                    Notification::make()
                        ->title(__('seo-content-ai::filament.projects.run_failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Manager-only canonical test run with immutable Outline/Writing definitions.
     */
    public static function makeScopedPromptTestRunAction(SeoProject $project): \Filament\Actions\Action
    {
        return \Filament\Actions\Action::make('scoped_prompt_test_run')
            ->label('Scoped Prompt test run')
            ->icon('heroicon-o-beaker')
            ->color('warning')
            ->visible(fn (): bool => SeoAccessControl::canManageContentProjectWorkflow()
                && ! $project->isDraftPlanning()
                && ! $project->isProjectArchived())
            ->modalHeading('Canonical pipeline · scoped Prompt Definitions')
            ->modalDescription('Runs one isolated project item. The selected immutable versions are snapshotted before dispatch; active Prompt Definitions are not changed.')
            ->form([
                Forms\Components\Select::make('task_id')
                    ->label('Isolated project item')
                    ->options(fn (): array => SeoProjectTask::query()
                        ->where('project_id', (int) $project->getKey())
                        ->planned()
                        ->whereNull('article_id')
                        ->orderBy('target_date')
                        ->orderBy('id')
                        ->get(['id', 'title', 'keyword'])
                        ->mapWithKeys(static fn (SeoProjectTask $task): array => [
                            (int) $task->id => sprintf(
                                '#%d · %s',
                                (int) $task->id,
                                trim((string) ($task->title ?: $task->keyword)) ?: 'Untitled item',
                            ),
                        ])
                        ->all())
                    ->searchable()
                    ->required(),
                Forms\Components\Select::make(\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT)
                    ->label('Outline Definition version')
                    ->options(fn (): array => static::scopedPromptVersionOptions('outline'))
                    ->searchable()
                    ->live()
                    ->required(),
                Forms\Components\Select::make(\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT)
                    ->label('Writing Definition version')
                    ->options(fn (): array => static::scopedPromptVersionOptions('writing'))
                    ->searchable()
                    ->live()
                    ->required(),
                Forms\Components\Placeholder::make('scoped_prompt_snapshot_preview')
                    ->label('Immutable run snapshot')
                    ->content(function (Get $get): string {
                        $outlineId = (int) $get(\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT);
                        $writingId = (int) $get(\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT);
                        if ($outlineId <= 0 || $writingId <= 0) {
                            return 'Select both versions to preview their IDs and SHA-256 hashes before dispatch.';
                        }

                        try {
                            $snapshot = app(\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::class)
                                ->snapshotFromInput([
                                    \Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT => $outlineId,
                                    \Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT => $writingId,
                                ]);

                            return sprintf(
                                "Outline #%d · %s\nWriting #%d · %s",
                                (int) ($snapshot['outline']['prompt_version_id'] ?? 0),
                                (string) ($snapshot['outline']['content_sha256'] ?? ''),
                                (int) ($snapshot['writing']['prompt_version_id'] ?? 0),
                                (string) ($snapshot['writing']['content_sha256'] ?? ''),
                            );
                        } catch (\Throwable $exception) {
                            return $exception->getMessage();
                        }
                    }),
            ])
            ->requiresConfirmation()
            ->action(function (array $data) use ($project): void {
                $taskId = (int) ($data['task_id'] ?? 0);
                $task = SeoProjectTask::query()
                    ->where('project_id', (int) $project->getKey())
                    ->planned()
                    ->whereKey($taskId)
                    ->whereNull('article_id')
                    ->first();
                if (! $task instanceof SeoProjectTask) {
                    throw ValidationException::withMessages([
                        'task_id' => 'The selected item is no longer isolated or available.',
                    ]);
                }

                $run = static::startGeneratePendingItems($project, SeoProjectRun::MODE_TEST, [
                    'use_php_engine' => true,
                    'task_ids' => [$taskId],
                    \Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT => (int) ($data[\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT] ?? 0),
                    \Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT => (int) ($data[\Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT] ?? 0),
                ]);

                Notification::make()
                    ->title('Scoped Prompt run started')
                    ->body(sprintf('Run #%d · item #%d', (int) $run->id, $taskId))
                    ->success()
                    ->send();
            });
    }

    /** @return array<int, string> */
    public static function scopedPromptVersionOptions(string $scope): array
    {
        $hooks = $scope === 'outline'
            ? ['article.outline.generate', 'article.outline.structure.generate']
            : ['article.content.generate'];

        return \Omnichannel\Addons\AiPrompt\Models\PromptVersion::query()
            ->whereIn('hook_key', $hooks)
            ->orderByDesc('id')
            ->get(['id', 'prompt_id', 'version_label', 'markdown_content'])
            ->mapWithKeys(static fn (\Omnichannel\Addons\AiPrompt\Models\PromptVersion $version): array => [
                (int) $version->id => sprintf(
                    '#%d · Prompt #%d · %s · %s',
                    (int) $version->id,
                    (int) $version->prompt_id,
                    trim((string) ($version->version_label ?? '')) ?: 'unlabeled',
                    hash('sha256', (string) ($version->markdown_content ?? '')),
                ),
            ])
            ->all();
    }

    public static function runWorkflowModalDescription(SeoProject $project, ?int $pendingLimit = null): HtmlString
    {
        $base = $pendingLimit !== null
            ? __('seo-content-ai::filament.projects.test_run_workflow_description', [
                'limit' => $pendingLimit,
            ])
            : __('seo-content-ai::filament.projects.run_workflow_description');

        $warnings = app(SeoProjectRunPreflightService::class)
            ->formatWarningsForModal($project, $pendingLimit);

        return new HtmlString('<p>'.e($base).'</p>'.$warnings->toHtml());
    }

    public static function createProjectWorkflowRun(SeoProject $project, string $mode, ?array $settings = null): SeoProjectRun
    {
        $itemRefs = [];
        $runSettings = [];
        if (is_array($settings)) {
            if (isset($settings['task_ids']) && is_array($settings['task_ids'])) {
                $itemRefs = array_values($settings['task_ids']);
            }
            $runSettings = $settings;
            unset($runSettings['task_ids'], $runSettings['technical_confirm_full_rerun']);
        }

        $result = app(ContentProjectCommandBus::class)->dispatch(
            new GenerateProjectItemsCommand(
                (int) $project->getKey(),
                $itemRefs,
                $mode,
                false, // technicalConfirmFullRerun deprecated — ignored by handler
                $runSettings,
            ),
            ActorContext::user(
                auth()->id() !== null ? (int) auth()->id() : null,
                (int) ($project->site_id ?? 0) ?: null,
            ),
        );

        if (! $result->success) {
            throw new \RuntimeException($result->message);
        }

        $executionRef = ContentProjectPublicRef::resolvePrimaryExecutionRef($result->metadata ?? []);
        if (! is_string($executionRef) || $executionRef === '') {
            throw new \RuntimeException('Generate command did not return execution_ref.');
        }

        $runId = ContentProjectPublicRef::decodeExecution($executionRef);
        $run = SeoProjectRun::query()->find($runId);
        if (! $run instanceof SeoProjectRun) {
            throw new \RuntimeException('Workflow run not found after generate command.');
        }

        return $run;
    }

    public static function dispatchProjectWorkflowRun(SeoProject $project, string $mode): mixed
    {
        try {
            $run = static::startGeneratePendingItems($project, $mode, ['use_php_engine' => true]);
            $settings = is_array($run->settings) ? $run->settings : [];
            $taskIds = is_array($settings['task_ids'] ?? null) ? $settings['task_ids'] : [];
            $count = count($taskIds);

            Notification::make()
                ->title(__('seo-content-ai::filament.projects.run_started'))
                ->body(__('seo-content-ai::filament.projects.generate_pending_started_body', [
                    'count' => $count,
                ]))
                ->success()
                ->send();

            return redirect(static::getProjectWorkspaceUrl($project));
        } catch (\InvalidArgumentException $exception) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.run_failed'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        } catch (\Throwable $exception) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.run_failed'))
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return null;
        }
    }

    /** @var array<string, array<int, string>> per-request memo of swap candidates */
    private static array $changeWriterSwapCandidateMemo = [];

    /**
     * Same-month swap candidates of $writerId for $record (memoized per request — used by several closures).
     *
     * @return array<int, string>
     */
    public static function changeWriterSwapCandidates(SeoProject $record, int $writerId): array
    {
        if ($writerId <= 0) {
            return [];
        }

        $key = (int) $record->getKey().':'.$writerId;

        return static::$changeWriterSwapCandidateMemo[$key]
            ??= app(ChangeContentProjectWriterService::class)->swapCandidateOptions($record, $writerId);
    }

    /**
     * Writer / checkbox changed: 1 candidate → auto-select (no selector); 0 or 2+ → operator decides.
     */
    public static function syncChangeWriterSwapTarget(SeoProject $record, Get $get, callable $set): void
    {
        $set('swap_project_id', null);
        $set('swap_target_id', null);

        $writerId = (int) ($get('new_writer_id') ?? 0);
        if (! (bool) $get('swap_writers') || $writerId <= 0) {
            return;
        }

        $candidates = static::changeWriterSwapCandidates($record, $writerId);
        if (count($candidates) === 1) {
            $set('swap_target_id', (int) array_key_first($candidates));
        }
    }

    /**
     * Change Writer swap preview: both assignments after confirmation.
     */
    public static function changeWriterSwapPreview(SeoProject $record, int $swapProjectId): HtmlString
    {
        $swapProject = $swapProjectId > 0 ? SeoProject::query()->with('user')->find($swapProjectId) : null;
        if (! $swapProject instanceof SeoProject) {
            return new HtmlString('—');
        }

        $service = app(ChangeContentProjectWriterService::class);
        $writerA = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment::displayLabel($record);
        $writerB = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectWriterAssignment::displayLabel($swapProject);

        $row = static fn (string $project, string $from, string $to): string => '<div class="flex flex-col gap-0.5">'
            .'<span class="font-medium text-gray-950 dark:text-white">'.e($project).'</span>'
            .'<span class="text-sm text-gray-600 dark:text-gray-400">'.e($from).' → <span class="font-medium text-primary-600 dark:text-primary-400">'.e($to).'</span></span>'
            .'</div>';

        return new HtmlString('<div class="flex flex-col gap-3">'
            .$row($service->swapProjectLabel($record), $writerA, $writerB)
            .$row($service->swapProjectLabel($swapProject), $writerB, $writerA)
            .'</div>');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function dispatchChangeWriterSwap(SeoProject $record, array $data): void
    {
        $swapProjectId = (int) ($data['swap_target_id'] ?? 0);
        $actorId = auth()->id() !== null ? (int) auth()->id() : null;

        // Swap targets may live on another domain: site access is enforced per project in the handler.
        $result = app(ContentProjectCommandBus::class)->dispatch(
            new ChangeContentProjectWriterCommand(
                (int) $record->getKey(),
                (int) ($data['new_writer_id'] ?? 0),
                $swapProjectId, // 0 stays a (rejected) swap — never silently degrade to a single change.
                (int) ($data['expected_current_writer_id'] ?? ($record->user_id ?? 0)),
            ),
            ActorContext::user($actorId, null),
        );

        if ($result->success) {
            $swapName = (string) (SeoProject::query()->whereKey($swapProjectId)->value('name') ?? '');
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.change_writer_swap_completed'))
                ->body(__('seo-content-ai::filament.projects.change_writer_swap_completed_body', [
                    'name' => (string) $record->name,
                    'swap_name' => $swapName,
                ]))
                ->success()
                ->send();

            return;
        }

        app(ContentProjectActionResultNotifier::class)->send($result, allowSuccessToast: true);
    }

    /**
     * @return array<int, string>
     */
    public static function userSelectOptions(): array
    {
        $grouped = static::groupedWriterSelectOptions();
        $flat = [];

        foreach ($grouped as $options) {
            if (! is_array($options)) {
                continue;
            }
            foreach ($options as $id => $label) {
                $flat[(int) $id] = (string) $label;
            }
        }

        return $flat;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function groupedWriterSelectOptions(?string $month = null): array
    {
        $service = app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectStaffAvailabilityService::class);
        $grouped = $service->groupedSelectOptions($month);

        if ($grouped['unassigned'] !== []) {
            return [
                (string) __('seo-content-ai::filament.projects.eligible_staff_heading') => $grouped['unassigned'],
            ];
        }

        return ['' => static::legacyUserSelectOptions()];
    }

    /**
     * @return array<int, string>
     */
    public static function legacyUserSelectOptions(): array
    {
        $query = User::query()
            ->where('status', User::STATUS_NORMAL)
            ->where(function (Builder $users): void {
                $users->where('is_system', false)->orWhereNull('is_system');
            });
        $query = app(\App\Core\Permissions\SeoRoleAssignment::class)
            ->constrainQueryToRoles($query, [User::SEO_ROLE_CONTENT_MANAGER]);

        $ownerId = SeoAccessControl::accountOwnerId() ?? (int) auth()->id();
        $query->where(function (Builder $users) use ($ownerId): void {
            $users->whereKey($ownerId)->orWhere('parent_id', $ownerId);
        });

        return $query
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->mapWithKeys(static fn (User $user): array => [
                (int) $user->id => static::formatUserSelectLabel($user),
            ])
            ->all();
    }

    public static function formatUserSelectLabel(User $user): string
    {
        return app(\Omnichannel\Addons\ContentProjects\Services\ContentProjectStaffAvailabilityService::class)
            ->formatLabel($user);
    }

    /**
     * @return array<string, string> title => label
     */
    public static function searchArticlesForRewriteTitle(string $search, ?int $siteId): array
    {
        $search = trim($search);

        $query = ArticleResource::getEloquentQuery()
            ->with(['site', 'articleMetas']);

        if ($siteId !== null && $siteId > 0) {
            $query->where('site_id', $siteId);
        }

        if ($search !== '') {
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $search);

            $query->where(function (Builder $inner) use ($search, $escaped): void {
                \App\Support\Database\AccentInsensitiveLike::where($inner, 'title', '%'.$escaped.'%');

                if (ctype_digit($search)) {
                    $inner->orWhere('id', (int) $search);
                }
            });
        }

        $options = $query
            ->orderByDesc('updated_at')
            ->limit($search === '' ? 20 : 50)
            ->get()
            ->mapWithKeys(function (SeoArticle $article): array {
                $title = trim((string) $article->title);

                if ($title === '') {
                    return [];
                }

                return [$title => static::formatRewriteArticleOptionLabel($article)];
            })
            ->all();

        if ($search !== '' && ! array_key_exists($search, $options)) {
            $options = [
                $search => __('seo-content-ai::filament.projects.rewrite_article_use_typed_title', [
                    'title' => $search,
                ]),
            ] + $options;
        }

        return $options;
    }

    public static function formatRewriteArticleOptionLabel(SeoArticle $article): string
    {
        $domain = trim((string) ($article->site?->domain ?? ''));

        $permalink = '';
        if ($article->relationLoaded('articleMetas')) {
            $meta = $article->articleMetas->firstWhere('meta_key', 'wp_permalink');
            $permalink = trim((string) ($meta?->meta_value ?? ''));
        }

        $base = sprintf(
            '#%d · %s (%s)',
            $article->id,
            (string) $article->title,
            $domain !== '' ? $domain : '—',
        );

        if ($permalink !== '') {
            return $base.' — '.$permalink;
        }

        return $base;
    }

    public static function rewriteArticleWpLinkHelper(mixed $title, ?int $siteId = null): ?HtmlString
    {
        if (! is_string($title) || trim($title) === '') {
            return null;
        }

        $permalink = static::resolveArticlePermalinkByTitle(trim($title), $siteId);

        if ($permalink === null) {
            return null;
        }

        $url = e($permalink);

        return new HtmlString(
            '<a href="'.$url.'" target="_blank" rel="noopener noreferrer" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-400">View WP article</a>'
        );
    }

    public static function resolveArticlePermalinkByTitle(string $title, ?int $siteId = null): ?string
    {
        $query = SeoArticle::query()->with('articleMetas')
            ->where('title', $title);

        if ($siteId !== null && $siteId > 0) {
            $query->where('site_id', $siteId);
        }

        $article = $query->orderByDesc('updated_at')->first();

        if ($article === null) {
            return null;
        }

        $meta = $article->articleMetas->firstWhere('meta_key', 'wp_permalink');

        $permalink = trim((string) ($meta?->meta_value ?? ''));

        return $permalink !== '' ? $permalink : null;
    }

    public static function resolveRepeaterSiteId(Get $get): ?int
    {
        foreach (['../../site_id', '../site_id', 'site_id'] as $path) {
            $siteId = $get($path);

            if ($siteId !== null && $siteId !== '') {
                return (int) $siteId;
            }
        }

        // Domain Context / ?domain=all is UI-only and must not pick cross-site articles.
        return null;
    }

    /**
     * @return array<string, string>
     */
    public static function postTypeSelectOptions(): array
    {
        return [
            SeoProjectTask::POST_TYPE_POST => __('seo-content-ai::filament.article_list.post_type_post'),
            SeoProjectTask::POST_TYPE_PRODUCT => __('seo-content-ai::filament.article_list.post_type_product'),
            SeoProjectTask::POST_TYPE_CATEGORY => __('seo-content-ai::filament.article_list.post_type_category'),
            SeoProjectTask::POST_TYPE_PRODUCT_CATEGORY => __('seo-content-ai::filament.article_list.post_type_product_category'),
        ];
    }

    public static function siteSelectOptions(): array
    {
        $query = Site::query()->orderBy('domain');

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $query->where('user_id', SeoAccessControl::accountSiteOwnerId());
        }

        return $query->pluck('domain', 'id')->all();
    }

    public static function appendKeywordsToFormState(Get $get, Set $set, string $rawText): void
    {
        $month = $get('month');
        if (! $month) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.select_month_first'))
                ->warning()
                ->send();

            return;
        }

        $keywords = app(SeoProjectKeywordListParser::class)->parse($rawText);
        if ($keywords === []) {
            Notification::make()
                ->title(__('seo-content-ai::filament.projects.no_valid_keywords'))
                ->warning()
                ->send();

            return;
        }

        $merged = app(SeoProjectKeywordListParser::class)->appendKeywordsToTasks(
            is_array($get('tasks_data')) ? $get('tasks_data') : [],
            $keywords,
        );

        $set('tasks_data', $merged);

        Notification::make()
            ->title(__('seo-content-ai::filament.projects.added_keywords', ['count' => count($keywords)]))
            ->success()
            ->send();
    }

    public static function canAddTaskRowToForm(Get $get, ?SeoProject $record = null): bool
    {
        return true;
    }

    public static function addTaskRowTooltip(Get $get, ?SeoProject $record = null): ?string
    {
        return null;
    }
}
