<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject;

use Omnichannel\Addons\ContentProjects\Enums\ContentProjectItemAction;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Support\ArticleBodyWordCounter;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleReview;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRunItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\SeoAuditCheckIndexUrl;
use Omnichannel\Addons\ContentProjects\Services\RunEngine\ContentProjectRunEngine;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectArticleRuntimeStatus;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectGenerationKeyword;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectFailedOpsDefinition;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectFailureTypeMapper;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectInReviewReportingDefinition;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectLifecycle;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialEvidenceLoader;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialStatus;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishedDefinition;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishedStatistics;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishingQueueListIndex;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOpsStateClassifier;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishedEvidence;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectRecentlyCompletedDefinition;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectRunItemEvidenceIndex;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemOpsEvidencePresenter;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectScheduledDefinition;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectStatusBadgePresenter;
use Omnichannel\Addons\ContentProjects\Support\RunEngine\ContentProjectRunEngineFeature;
use Omnichannel\Addons\ContentProjects\Support\RunEngine\ContentProjectRunRecoverableState;
use Omnichannel\Addons\ContentProjects\Support\RunEngine\ContentProjectTransientAiRetryPolicy;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SitePlanning\SitePlanningActiveUnitAggregator;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext;
use Omnichannel\Addons\Publishing\Support\PublishingQueue\PublishingQueueHandoffEligibility;
use Omnichannel\Addons\Seo\Support\DomainContextResolver;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use App\Models\User;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Canonical Project Items operations read-model (generation + review + publishing).
 */
final class ContentProjectItemOperationsReadModel
{
    public function __construct(
        private readonly ContentProjectLifecycle $lifecycle,
        private readonly ArticleWordPressSyncFlagService $syncFlags,
        private readonly ContentProjectExecutionStalenessPolicy $staleness,
        private readonly ContentProjectGenerationRecoveryService $generationRecovery,
        private readonly ContentProjectGenerationReadStateStore $generationReadStates,
        private readonly ContentProjectItemGenerationClassifier $generationClassifier,
        private readonly ContentProjectExistingArticleReconciler $existingArticleReconciler,
        private readonly ContentProjectGenerationCapabilityResolver $generationCapability,
        private readonly ContentProjectArticleRuntimeStatusResolver $runtimeStatus,
        private readonly ContentProjectItemAiModeReadModel $aiModes,
    ) {}

    /**
     * @param  array{
     *     search?: string,
     *     type?: string,
     *     generation?: string,
     *     lifecycle?: string,
     *     queue?: string,
     *     scheduled?: string,
     *     failed_only?: bool,
     *     page?: int,
     *     per_page?: int,
     *     reconcile_stale?: bool,
     *     viewer_user_id?: int,
     * }  $filters
     * @return array{
     *     project_id: int,
     *     stats: array<string, int>,
     *     last_execution_at: string|null,
     *     last_execution_status: string|null,
     *     rows: list<array<string, mixed>>,
     *     paginator: LengthAwarePaginator,
     * }
     */
    public function forProject(SeoProject $project, array $filters = []): array
    {
        $projectId = (int) $project->getKey();
        if (($filters['reconcile_stale'] ?? true) === true) {
            // Once per HTTP request — page visit reconciles without auto-starting generation.
            $guardKey = 'seo.cp.stale_gen_reconciled.'.$projectId;
            if (! app()->bound($guardKey)) {
                $this->generationRecovery->reconcileProject($project);
                app()->instance($guardKey, true);
            }
        }

        $articleRepairKey = 'seo.cp.existing_article_reconciled.'.$projectId;
        if (! app()->bound($articleRepairKey)) {
            $this->existingArticleReconciler->reconcileProjectMissingLinks($project);
            app()->instance($articleRepairKey, true);
        }

        $viewerUserId = max(0, (int) ($filters['viewer_user_id'] ?? 0));

        // Content Project working set only. Publishing Queue is a separate compartment with its
        // own screen: items handed off (publishing_queued_at set) never appear in this list,
        // under any filter, editorial ones included. Editorial status itself stays queue-blind.
        // Single exception: the canonical "Published" filter (target of the Projects list
        // "Đã xuất bản" count) lists every published article of the project, so finished
        // Publishing Queue items are loaded too — for that list only, never for the stats.
        $publishedView = trim((string) ($filters['workflow'] ?? '')) === ContentProjectPublishedDefinition::FILTER;
        $tasks = SeoProjectTask::query()
            ->where('project_id', $projectId)
            ->planned()
            ->when(
                $publishedView,
                static fn ($q) => $q->active(),
                static fn ($q) => $q->inContentProjectWorkingSet(),
            )
            ->with([
                'article.articleMetas' => static fn ($q) => $q->whereIn('meta_key', [
                    'wp_featured_image_url',
                    'wp_permalink',
                    ArticleKeywordDistinctCounter::META_KEY,
                    ArticleWordPressSyncFlagService::META_LOCAL_EDIT_PENDING,
                    ArticleWordPressSyncFlagService::META_LOCAL_CONTENT_HASH,
                    ArticleWordPressSyncFlagService::META_PUBLISHED_CONTENT_HASH,
                    \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_CONTENT_TYPE,
                    \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_WP_POST_TYPE,
                    \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_WP_IS_TERM,
                ]),
                'article.wordpressLink',
                'itemOrigin',
                'site:id,domain',
            ])
            ->orderBy('id')
            ->get();

        $taskIds = $tasks->map(static fn (SeoProjectTask $t): int => (int) $t->id)->all();
        $latestRun = SeoProjectRun::query()
            ->where('project_id', $projectId)
            ->orderByDesc('id')
            ->first();
        $activeDispatch = null;
        if ($latestRun instanceof SeoProjectRun) {
            $settings = is_array($latestRun->settings) ? $latestRun->settings : [];
            $engine = is_array($settings[ContentProjectRunEngine::SETTINGS_ENGINE_KEY] ?? null)
                ? $settings[ContentProjectRunEngine::SETTINGS_ENGINE_KEY]
                : [];
            $activeDispatch = is_array($engine['active_dispatch'] ?? null) ? $engine['active_dispatch'] : null;
        }

        $evidence = $this->runItemEvidenceByTaskIds(
            $taskIds,
            $activeDispatch,
            $latestRun instanceof SeoProjectRun ? (int) $latestRun->id : null,
        );
        $latestExecutionByTask = $evidence['latest_execution_by_task'];
        $currentMembershipByTask = $evidence['current_membership_by_task'];

        $viewedByTask = $this->generationReadStates->viewedCompletedAtByItemIds(
            $viewerUserId,
            $projectId,
            $taskIds,
        );
        $preview = $this->generationClassifier->preview($project);
        $generatePendingRunnable = array_fill_keys($preview->runnableTaskIds(), true);
        $keywordDirtyByTask = [];
        foreach ($preview->decisions as $decision) {
            if ($decision->reason === ContentProjectGenerationKeyword::REASON_DIRTY) {
                $keywordDirtyByTask[$decision->taskId] = true;
            }
        }

        $runtimeContext = $this->runtimeRunContext($latestRun, $currentMembershipByTask);
        if ((int) ($runtimeContext['processing_count'] ?? 0) > 1
            && is_array($runtimeContext['active_dispatch'] ?? null)
        ) {
            // Once per request — the ops page polls this read-model every few seconds.
            $inconsistentKey = 'seo.cp.runtime_inconsistent_logged.'.$projectId;
            if (! app()->bound($inconsistentKey)) {
                ContentProjectArticleRuntimeStatusResolver::logInconsistentEvidence($runtimeContext);
                app()->instance($inconsistentKey, true);
            }
        }

        $articleIds = $tasks
            ->map(static fn (SeoProjectTask $t): int => (int) ($t->article_id ?? 0))
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        $latestReviewByArticle = $this->latestHumanReviewsByArticleIds($articleIds);
        $editorialByTask = ContentProjectEditorialEvidenceLoader::forTaskIds($taskIds);

        $rows = [];
        $index = 0;
        foreach ($tasks as $task) {
            if (! $task instanceof SeoProjectTask) {
                continue;
            }
            $index++;
            $tid = (int) $task->id;
            $viewed = $viewedByTask[$tid] ?? null;
            $articleId = (int) ($task->article_id ?? 0);
            $row = $this->mapRow(
                $project,
                $task,
                $index,
                $latestExecutionByTask[$tid] ?? null,
                $currentMembershipByTask[$tid] ?? null,
                $viewed?->toIso8601String(),
                isset($generatePendingRunnable[$tid]),
                isset($keywordDirtyByTask[$tid]),
                $runtimeContext,
                $editorialByTask[$tid] ?? null,
            );
            $latestReview = $articleId > 0 ? ($latestReviewByArticle[$articleId] ?? null) : null;
            if (is_array($latestReview)) {
                $row['latest_review_note'] = $latestReview['note'];
                $row['latest_reviewer_name'] = $latestReview['reviewer_name'];
                $row['latest_review_at'] = $latestReview['created_at'];
                $row['latest_review_at_relative'] = $latestReview['created_at_relative'];
            } else {
                $row['latest_review_note'] = null;
                $row['latest_reviewer_name'] = null;
                $row['latest_review_at'] = null;
                $row['latest_review_at_relative'] = null;
            }
            // Single project assignee → do not repeat CM name next to the note.
            $row['hide_review_reviewer_name'] = (int) ($project->user_id ?? 0) > 0;
            $rows[] = $row;
        }

        $allRows = $rows;
        if ($publishedView) {
            $queuedTaskIds = [];
            foreach ($tasks as $task) {
                if ($task instanceof SeoProjectTask && ($task->getAttributes()['publishing_queued_at'] ?? null) !== null) {
                    $queuedTaskIds[(int) $task->id] = true;
                }
            }
            // Stats / counters stay working-set only.
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => ! isset($queuedTaskIds[(int) ($row['task_id'] ?? 0)]),
            ));
        }

        $contentManager = $this->viewerIsContentManager($viewerUserId);
        $operationalRows = self::contentManagerOperationalRows($rows);
        $planningSummary = ContentProjectOpsStateClassifier::countSummary($rows);
        $stats = $planningSummary;
        if ($contentManager) {
            $generated = (int) ($planningSummary['generated'] ?? 0);
            $stats = ContentProjectOpsStateClassifier::countSummary($operationalRows);
            $stats['generated'] = $generated;
        }
        $stats += self::runtimeSummary($rows, $latestRun);
        $stats['runtime_revision'] = self::runtimeRevisionFingerprint($rows, $runtimeContext);

        // Badge SoT (B): project total INCLUDES items handed to Publishing Queue.
        $workingSetCount = count($rows);
        $publishingQueueCount = SeoProjectTask::query()
            ->where('project_id', $projectId)
            ->planned()
            ->inPublishingQueue()
            ->count();
        $stats['working_set'] = $workingSetCount;
        // Detail badge = whole hand-off: distinct articles handed to the Publishing Queue
        // (published there or not). "Đã xuất bản" uses the project-wide canonical definition
        // of the Projects list column (direct/rewrite/legacy publishes included).
        $stats['publishing_queue'] = (int) SeoProjectTask::query()
            ->where('project_id', $projectId)
            ->planned()
            ->inPublishingQueue()
            ->toBase()
            ->selectRaw('COUNT(DISTINCT CASE WHEN article_id > 0 THEN article_id ELSE -id END) AS handoff')
            ->value('handoff');
        $stats['publishing_queue_published'] = ContentProjectPublishingQueueListIndex::publishedCountsByProject([$projectId])[$projectId] ?? 0;
        $stats['total_items'] = $workingSetCount + $publishingQueueCount;

        // Editorial counters: one status per item over the list scope (working set; Content
        // Manager: planning-only tasks excluded). Disjoint; sum = list scope size; identical
        // to the editorial filters below. Publishing Queue items are never counted here.
        $listRows = $contentManager ? $operationalRows : $rows;
        $stats = self::applyEditorialCounts($stats, $listRows);
        $filterSource = $publishedView
            ? ($contentManager ? self::contentManagerOperationalRows($allRows) : $allRows)
            : $listRows;
        $filtered = $this->applyFilters(collect($filterSource), $filters);
        $generationFilter = trim((string) ($filters['generation'] ?? ''));
        if ($generationFilter === ContentProjectRecentlyCompletedDefinition::FILTER) {
            $filtered = collect(
                ContentProjectRecentlyCompletedDefinition::sortNewestFirst($filtered->values()->all()),
            );
        }

        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 30)));
        $page = max(1, (int) ($filters['page'] ?? LengthAwarePaginator::resolveCurrentPage()));
        $total = $filtered->count();
        $slice = $this->aiModes->apply($filtered->forPage($page, $perPage)->values()->all());

        $paginator = new LengthAwarePaginator(
            $slice,
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ],
        );

        return [
            'project_id' => $projectId,
            'stats' => $stats,
            'last_execution_at' => $latestRun?->finished_at?->format('d/m/Y H:i')
                ?? $latestRun?->started_at?->format('d/m/Y H:i'),
            'last_execution_status' => $latestRun !== null ? (string) $latestRun->status : null,
            'run_terminal_reason' => $runtimeContext['run_terminal_reason'] ?? null,
            'run_recoverable_reason' => $runtimeContext['run_recoverable_reason'] ?? null,
            'run_is_recoverable' => (bool) ($runtimeContext['run_is_recoverable'] ?? false),
            'active_runtime' => self::activeRuntimeRow($rows),
            'should_poll_runtime' => (bool) ($stats['should_poll_runtime'] ?? false),
            'rows' => $slice,
            'paginator' => $paginator,
        ];
    }

    /**
     * Domain × planning_month virtual project ops — same task scope as Monthly Planning matrix
     * ({@see SitePlanningActiveUnitAggregator::forSiteMonth()} with excludeGlobalLegacy).
     * No working-set filter; rows mapped against each task's real project.
     *
     * @param  array<string, mixed>  $filters  Same shape as {@see forProject()}; `editor_return_url` optional.
     * @return array<string, mixed>
     */
    public function forSiteMonth(int $siteId, string $planningMonth, array $filters = []): array
    {
        $month = ContentProjectMonthContext::normalize($planningMonth);
        $scope = app(SitePlanningActiveUnitAggregator::class)->forSiteMonth($siteId, $month, true);
        $planningTotal = (int) ($scope['planned'] ?? 0);
        $taskIds = is_array($scope['task_ids'] ?? null) ? $scope['task_ids'] : [];

        $viewerUserId = max(0, (int) ($filters['viewer_user_id'] ?? 0));
        $editorReturnUrl = trim((string) ($filters['editor_return_url'] ?? ''));

        if ($taskIds === []) {
            $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 30)));
            $page = max(1, (int) ($filters['page'] ?? LengthAwarePaginator::resolveCurrentPage()));
            $paginator = new LengthAwarePaginator([], 0, $perPage, $page, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ]);
            $stats = self::normalizeSummaryStats([
                'planning_total' => 0,
                'total_items' => 0,
                'working_set' => 0,
                'publishing_queue' => 0,
                'normal' => 0,
            ]);

            return [
                'site_id' => $siteId,
                'planning_month' => $month,
                'planning_total' => 0,
                'stats' => $stats,
                'last_execution_at' => null,
                'last_execution_status' => null,
                'run_terminal_reason' => null,
                'run_recoverable_reason' => null,
                'run_is_recoverable' => false,
                'active_runtime' => null,
                'should_poll_runtime' => false,
                'rows' => [],
                'paginator' => $paginator,
            ];
        }

        $tasks = SeoProjectTask::query()
            ->whereIn('id', $taskIds)
            ->where('site_id', $siteId)
            ->with([
                'project.user',
                'project.site',
                'article.articleMetas' => static fn ($q) => $q->whereIn('meta_key', [
                    'wp_featured_image_url',
                    'wp_permalink',
                    ArticleKeywordDistinctCounter::META_KEY,
                    ArticleWordPressSyncFlagService::META_LOCAL_EDIT_PENDING,
                    ArticleWordPressSyncFlagService::META_LOCAL_CONTENT_HASH,
                    ArticleWordPressSyncFlagService::META_PUBLISHED_CONTENT_HASH,
                    \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_CONTENT_TYPE,
                    \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_WP_POST_TYPE,
                    \Omnichannel\Addons\Content\Support\ArticleContentClassification::META_WP_IS_TERM,
                ]),
                'article.wordpressLink',
                'itemOrigin',
                'site:id,domain',
            ])
            ->orderBy('id')
            ->get();

        $rows = [];
        $index = 0;
        foreach ($tasks->groupBy('project_id') as $projectTasks) {
            /** @var SeoProject|null $project */
            $project = $projectTasks->first()?->project;
            if (! $project instanceof SeoProject) {
                continue;
            }

            $projectId = (int) $project->getKey();
            $projectTaskIds = $projectTasks
                ->map(static fn (SeoProjectTask $t): int => (int) $t->id)
                ->all();

            $latestRun = SeoProjectRun::query()
                ->where('project_id', $projectId)
                ->orderByDesc('id')
                ->first();
            $activeDispatch = null;
            if ($latestRun instanceof SeoProjectRun) {
                $settings = is_array($latestRun->settings) ? $latestRun->settings : [];
                $engine = is_array($settings[ContentProjectRunEngine::SETTINGS_ENGINE_KEY] ?? null)
                    ? $settings[ContentProjectRunEngine::SETTINGS_ENGINE_KEY]
                    : [];
                $activeDispatch = is_array($engine['active_dispatch'] ?? null) ? $engine['active_dispatch'] : null;
            }

            $evidence = $this->runItemEvidenceByTaskIds(
                $projectTaskIds,
                $activeDispatch,
                $latestRun instanceof SeoProjectRun ? (int) $latestRun->id : null,
            );
            $latestExecutionByTask = $evidence['latest_execution_by_task'];
            $currentMembershipByTask = $evidence['current_membership_by_task'];

            $viewedByTask = $this->generationReadStates->viewedCompletedAtByItemIds(
                $viewerUserId,
                $projectId,
                $projectTaskIds,
            );
            $preview = $this->generationClassifier->preview($project);
            $generatePendingRunnable = array_fill_keys($preview->runnableTaskIds(), true);
            $keywordDirtyByTask = [];
            foreach ($preview->decisions as $decision) {
                if ($decision->reason === ContentProjectGenerationKeyword::REASON_DIRTY) {
                    $keywordDirtyByTask[$decision->taskId] = true;
                }
            }

            $runtimeContext = $this->runtimeRunContext($latestRun, $currentMembershipByTask);

            $articleIds = $projectTasks
                ->map(static fn (SeoProjectTask $t): int => (int) ($t->article_id ?? 0))
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();
            $latestReviewByArticle = $this->latestHumanReviewsByArticleIds($articleIds);
            $editorialByTask = ContentProjectEditorialEvidenceLoader::forTaskIds($projectTaskIds);

            foreach ($projectTasks as $task) {
                if (! $task instanceof SeoProjectTask) {
                    continue;
                }
                $index++;
                $tid = (int) $task->id;
                $viewed = $viewedByTask[$tid] ?? null;
                $articleId = (int) ($task->article_id ?? 0);
                $row = $this->mapRow(
                    $project,
                    $task,
                    $index,
                    $latestExecutionByTask[$tid] ?? null,
                    $currentMembershipByTask[$tid] ?? null,
                    $viewed?->toIso8601String(),
                    isset($generatePendingRunnable[$tid]),
                    isset($keywordDirtyByTask[$tid]),
                    $runtimeContext,
                    $editorialByTask[$tid] ?? null,
                );

                $latestReview = $articleId > 0 ? ($latestReviewByArticle[$articleId] ?? null) : null;
                if (is_array($latestReview)) {
                    $row['latest_review_note'] = $latestReview['note'];
                    $row['latest_reviewer_name'] = $latestReview['reviewer_name'];
                    $row['latest_review_at'] = $latestReview['created_at'];
                    $row['latest_review_at_relative'] = $latestReview['created_at_relative'];
                }
                $row['hide_review_reviewer_name'] = (int) ($project->user_id ?? 0) > 0;
                $row['project_id'] = $projectId;
                $row['project_name'] = (string) ($project->name ?? '');
                $row['project_url'] = \Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource::getUrl('view', ['record' => $projectId]);
                $row['writer_name'] = (string) ($project->user?->name ?? '—');

                if ($editorReturnUrl !== '' && is_string($row['article_edit_url'] ?? null)) {
                    $row['article_edit_url'] = $this->appendReturnUrl((string) $row['article_edit_url'], $editorReturnUrl);
                }

                $rows[] = $row;
            }
        }

        usort($rows, static fn (array $a, array $b): int => ((int) ($a['task_id'] ?? 0)) <=> ((int) ($b['task_id'] ?? 0)));

        $publishingQueueCount = SeoProjectTask::query()
            ->whereIn('id', $taskIds)
            ->whereNotNull('publishing_queued_at')
            ->count();

        $contentManager = $this->viewerIsContentManager($viewerUserId);
        $operationalRows = self::contentManagerOperationalRows($rows);
        $planningSummary = ContentProjectOpsStateClassifier::countSummary($rows);
        $stats = $planningSummary;
        if ($contentManager) {
            $generated = (int) ($planningSummary['generated'] ?? 0);
            $stats = ContentProjectOpsStateClassifier::countSummary($operationalRows);
            $stats['generated'] = $generated;
        }
        $stats += self::runtimeSummary($rows, null);
        $stats['runtime_revision'] = 'virtual:'.$siteId.':'.$month;
        $stats['planning_total'] = $planningTotal;
        $stats['total_items'] = $planningTotal;
        $stats['working_set'] = $planningTotal;
        $stats['publishing_queue'] = $publishingQueueCount;
        $listRows = $contentManager ? $operationalRows : $rows;
        $stats = self::applyEditorialCounts($stats, $listRows);
        $filtered = $this->applyFilters(collect($listRows), $filters);
        $generationFilter = trim((string) ($filters['generation'] ?? ''));
        if ($generationFilter === ContentProjectRecentlyCompletedDefinition::FILTER) {
            $filtered = collect(
                ContentProjectRecentlyCompletedDefinition::sortNewestFirst($filtered->values()->all()),
            );
        }

        $perPage = max(10, min(100, (int) ($filters['per_page'] ?? 30)));
        $page = max(1, (int) ($filters['page'] ?? LengthAwarePaginator::resolveCurrentPage()));
        $total = $filtered->count();
        $slice = $this->aiModes->apply($filtered->forPage($page, $perPage)->values()->all());

        $paginator = new LengthAwarePaginator(
            $slice,
            $total,
            $perPage,
            $page,
            [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => request()->query(),
            ],
        );

        return [
            'site_id' => $siteId,
            'planning_month' => $month,
            'planning_total' => $planningTotal,
            'stats' => $stats,
            'last_execution_at' => null,
            'last_execution_status' => null,
            'run_terminal_reason' => null,
            'run_recoverable_reason' => null,
            'run_is_recoverable' => false,
            'active_runtime' => self::activeRuntimeRow($rows),
            'should_poll_runtime' => (bool) ($stats['should_poll_runtime'] ?? false),
            'rows' => $slice,
            'paginator' => $paginator,
        ];
    }

    private function appendReturnUrl(string $url, string $returnUrl): string
    {
        $fragment = '';
        $base = $url;
        if (str_contains($url, '#')) {
            [$base, $fragment] = explode('#', $url, 2);
        }

        $query = [];
        if (str_contains($base, '?')) {
            [$base, $queryString] = explode('?', $base, 2);
            parse_str($queryString, $query);
        }

        $query['cp_return'] = $returnUrl;

        $built = $base.'?'.http_build_query($query);

        return $fragment !== '' ? $built.'#'.$fragment : $built;
    }

    /**
     * Run-scoped runtime evidence shared by every row of the page.
     *
     * @param  array<int, array<string, mixed>>  $currentMembershipByTask
     * @return array<string, mixed>
     */
    private function runtimeRunContext(?SeoProjectRun $latestRun, array $currentMembershipByTask): array
    {
        if (! $latestRun instanceof SeoProjectRun) {
            return [
                'run_id' => null,
                'run_status' => null,
                'active_dispatch' => null,
                'ai_transient_retry' => null,
                'stop_requested_at' => null,
                'final_status' => null,
                'processing_count' => 0,
                'has_dispatch_tracking' => false,
                'run_is_recoverable' => false,
                'run_recoverable_reason' => null,
                'run_terminal_reason' => null,
            ];
        }

        $runId = (int) $latestRun->id;
        $settings = is_array($latestRun->settings) ? $latestRun->settings : [];
        $engine = is_array($settings[ContentProjectRunEngine::SETTINGS_ENGINE_KEY] ?? null)
            ? $settings[ContentProjectRunEngine::SETTINGS_ENGINE_KEY]
            : [];
        $activeDispatch = is_array($engine['active_dispatch'] ?? null) ? $engine['active_dispatch'] : null;
        $aiRetry = is_array($engine[ContentProjectTransientAiRetryPolicy::SETTINGS_KEY] ?? null)
            ? $engine[ContentProjectTransientAiRetryPolicy::SETTINGS_KEY]
            : null;
        $recoverableReason = ContentProjectRunRecoverableState::reasonFromEngine($engine);
        $terminalReason = ContentProjectRunRecoverableState::userVisibleMessage($engine);
        if ($terminalReason === null) {
            $stop = trim((string) ($engine['stop_reason'] ?? ''));
            $terminalReason = $stop !== '' ? $stop : null;
        }

        $processingCount = 0;
        foreach ($currentMembershipByTask as $item) {
            if (! is_array($item) || (int) ($item['run_id'] ?? 0) !== $runId) {
                continue;
            }
            if (strtolower(trim((string) ($item['status'] ?? ''))) === 'processing') {
                $processingCount++;
            }
        }

        return [
            'run_id' => $runId,
            'run_status' => (string) $latestRun->status,
            'active_dispatch' => $activeDispatch,
            'ai_transient_retry' => $aiRetry,
            'stop_requested_at' => is_string($engine['stop_requested_at'] ?? null)
                ? (string) $engine['stop_requested_at']
                : null,
            'final_status' => is_string($engine['final_status'] ?? null)
                ? (string) $engine['final_status']
                : null,
            'processing_count' => $processingCount,
            'has_dispatch_tracking' => ContentProjectRunEngineFeature::hasPhpEngineSignals($engine),
            'run_is_recoverable' => ContentProjectRunRecoverableState::isRecoverableRun($latestRun),
            'run_recoverable_reason' => $recoverableReason,
            'run_terminal_reason' => $terminalReason,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    private static function runtimeSummary(array $rows, ?SeoProjectRun $latestRun): array
    {
        $active = 0;
        $waiting = 0;
        $stuck = 0;
        foreach ($rows as $row) {
            $state = (string) ($row['runtime_status']['state'] ?? '');
            match ($state) {
                ContentProjectArticleRuntimeStatus::STATE_ACTIVELY_PROCESSING => $active++,
                ContentProjectArticleRuntimeStatus::STATE_QUEUED,
                ContentProjectArticleRuntimeStatus::STATE_WAITING_AI_RETRY => $waiting++,
                ContentProjectArticleRuntimeStatus::STATE_STALE_PROCESSING,
                ContentProjectArticleRuntimeStatus::STATE_INCONSISTENT_PROCESSING => $stuck++,
                default => null,
            };
        }

        $runLive = $latestRun instanceof SeoProjectRun && ! in_array((string) $latestRun->status, [
            SeoProjectRun::STATUS_COMPLETED,
            SeoProjectRun::STATUS_CANCELLED,
            SeoProjectRun::STATUS_FAILED,
        ], true);

        return [
            'runtime_active' => $active,
            'runtime_waiting' => $waiting,
            'runtime_stuck' => $stuck,
            'should_poll_runtime' => (int) ($active > 0 || $waiting > 0 || $stuck > 0 || $runLive),
        ];
    }

    /**
     * Compact persisted-runtime fingerprint so lazy remorph fires on step progression
     * even when aggregate counters (running/pending) stay unchanged.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $runtimeContext
     */
    private static function runtimeRevisionFingerprint(array $rows, array $runtimeContext): string
    {
        $dispatch = is_array($runtimeContext['active_dispatch'] ?? null)
            ? $runtimeContext['active_dispatch']
            : null;
        $parts = [
            'run_id:'.(string) ($runtimeContext['run_id'] ?? ''),
            'run_status:'.(string) ($runtimeContext['run_status'] ?? ''),
            'stop_requested_at:'.(string) ($runtimeContext['stop_requested_at'] ?? ''),
            'final_status:'.(string) ($runtimeContext['final_status'] ?? ''),
            'dispatch:'.implode('|', [
                (string) ($dispatch['run_item_id'] ?? ''),
                (string) ($dispatch['task_id'] ?? ''),
                (string) ($dispatch['current_step'] ?? ''),
                (string) ($dispatch['last_heartbeat_at'] ?? $dispatch['dispatched_at'] ?? $dispatch['updated_at'] ?? ''),
            ]),
        ];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $runtimeStatus = is_array($row['runtime_status'] ?? null) ? $row['runtime_status'] : [];
            $parts[] = implode(':', [
                (string) ((int) ($row['task_id'] ?? 0)),
                (string) ((int) ($row['runtime_run_id'] ?? $runtimeContext['run_id'] ?? 0)),
                (string) ((int) ($row['runtime_run_item_id'] ?? 0)),
                (string) ($row['execution_status'] ?? ''),
                (string) ($row['current_step'] ?? $runtimeStatus['step_label'] ?? ''),
                (string) ((int) ($row['runtime_attempt'] ?? $runtimeStatus['attempt'] ?? 0)),
                (string) ($row['runtime_state'] ?? $runtimeStatus['state'] ?? ''),
            ]);
        }

        sort($parts);

        return hash('xxh128', implode("\n", $parts));
    }

    /**
     * Compact header indicator — only when exactly one row is provably running.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private static function activeRuntimeRow(array $rows): ?array
    {
        $found = null;
        foreach ($rows as $row) {
            if (empty($row['runtime_status']['is_active'])) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = [
                'task_id' => (int) ($row['task_id'] ?? 0),
                'title' => (string) ($row['primary_label'] ?? ''),
                'label' => (string) ($row['runtime_status']['label'] ?? ''),
                'step_label' => $row['runtime_status']['step_label'] ?? null,
                'detail' => $row['runtime_status']['detail'] ?? null,
                'time_label' => $row['runtime_status']['time_label'] ?? null,
            ];
        }

        return $found;
    }

    /**
     * Lightweight ops summary for lazy refresh (no table rows).
     *
     * @return array{
     *     pending: int,
     *     needs_review: int,
     *     failed: int,
     *     review: int,
     *     approved: int,
     *     scheduled: int,
     *     published: int,
     *     running: int,
     * }
     */
    public function summaryForProject(SeoProject $project, int $viewerUserId): array
    {
        $payload = $this->forProject($project, [
            'viewer_user_id' => $viewerUserId,
            'reconcile_stale' => false,
            'per_page' => 1,
            'page' => 1,
        ]);

        return self::normalizeSummaryStats($payload['stats'] ?? []);
    }

    /**
     * @param  array<string, mixed>  $stats
     * @return array{
     *     total_items: int,
     *     working_set: int,
     *     publishing_queue: int,
     *     normal: int,
     *     draft: int,
     *     pending: int,
     *     needs_review: int,
     *     failed: int,
     *     review: int,
     *     approved: int,
     *     scheduled: int,
     *     published: int,
     *     running: int,
     *     runtime_active: int,
     *     runtime_waiting: int,
     *     runtime_stuck: int,
     *     should_poll_runtime: int,
     *     runtime_revision: string,
     * }
     */
    public static function normalizeSummaryStats(array $stats): array
    {
        $needsReview = (int) ($stats['recently_completed'] ?? $stats['needs_review'] ?? $stats['ai_inbox'] ?? 0);
        $workingSet = (int) ($stats['working_set'] ?? $stats['normal'] ?? $stats['total_items'] ?? 0);

        return [
            // Project-wide badge SoT — includes items handed to Publishing Queue.
            'total_items' => (int) ($stats['total_items'] ?? 0),
            // Content Project working set (publishing_queued_at IS NULL) — Normal card.
            'working_set' => $workingSet,
            'publishing_queue' => (int) ($stats['publishing_queue'] ?? 0),
            'normal' => (int) ($stats['normal'] ?? $workingSet),
            'draft' => (int) ($stats['draft'] ?? 0),
            'pending' => (int) ($stats['pending'] ?? 0),
            'needs_review' => $needsReview,
            'failed' => (int) ($stats['failed'] ?? 0),
            'review' => (int) ($stats['waiting_review'] ?? $stats['review'] ?? 0),
            'approved' => (int) ($stats['approved'] ?? 0),
            'scheduled' => (int) ($stats['waiting_publish'] ?? $stats['scheduled'] ?? 0),
            'published' => (int) ($stats['published'] ?? 0),
            'running' => (int) ($stats['running'] ?? $stats['pending'] ?? 0),
            // Runtime truth (dispatch-backed) — drives spinner + live polling, not the cards.
            'runtime_active' => (int) ($stats['runtime_active'] ?? 0),
            'runtime_waiting' => (int) ($stats['runtime_waiting'] ?? 0),
            'runtime_stuck' => (int) ($stats['runtime_stuck'] ?? 0),
            'should_poll_runtime' => (int) ($stats['should_poll_runtime'] ?? 0),
            // Persisted runtime progression fingerprint — remorph even when counters are flat.
            'runtime_revision' => (string) ($stats['runtime_revision'] ?? ''),
        ];
    }

    /**
     * Unread successful completions for mark-all — same definition as summary card.
     *
     * @return array<int, \Carbon\CarbonInterface> project_item_id => generation_completed_at
     */
    public function unreadSuccessfulCompletions(SeoProject $project, int $viewerUserId): array
    {
        $payload = $this->forProject($project, [
            'viewer_user_id' => $viewerUserId,
            'generation' => ContentProjectRecentlyCompletedDefinition::FILTER,
            'reconcile_stale' => false,
            'per_page' => 10000,
            'page' => 1,
        ]);

        $map = [];
        foreach ($payload['rows'] as $row) {
            $tid = (int) ($row['task_id'] ?? 0);
            $completed = ContentProjectRecentlyCompletedDefinition::parseTimestamp(
                $row['generation_completed_at'] ?? null,
            );
            if ($tid > 0 && $completed !== null && ! empty($row['is_recently_completed'])) {
                $map[$tid] = $completed;
            }
        }

        return $map;
    }

    /**
     * Editorial counters from {@see ContentProjectEditorialStatus} — never from workflow buckets.
     *
     * @param  array<string, mixed>  $stats
     * @param  list<array<string, mixed>>  $scopeRows
     * @return array<string, mixed>
     */
    private static function applyEditorialCounts(array $stats, array $scopeRows): array
    {
        // Same rule as the Projects list: published articles are counted in "Đã xuất bản" only,
        // never in Normal / Cần biên tập / Đã biên tập (the editorial filters exclude them too).
        $scopeRows = array_values(array_filter(
            $scopeRows,
            static fn (array $row): bool => ! ContentProjectPublishedStatistics::isPublished($row),
        ));
        $editorial = ContentProjectEditorialStatus::count($scopeRows);
        $stats['editorial_scope'] = count($scopeRows);
        $stats['normal'] = $editorial[ContentProjectEditorialStatus::NORMAL];
        $stats['recently_completed'] = $editorial[ContentProjectEditorialStatus::NEEDS_EDITING];
        $stats['waiting_review'] = $editorial[ContentProjectEditorialStatus::EDITED];

        return $stats;
    }

    /**
     * Same predicate as the Content Manager item list: planning-only tasks stay out.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function contentManagerOperationalRows(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => ! SeoProjectTask::isUngeneratedPlanStatus(
                (string) ($row['task_status'] ?? ''),
                (string) ($row['type'] ?? ''),
                $row['article_id'] ?? 0,
            ),
        ));
    }

    private function viewerIsContentManager(int $viewerUserId): bool
    {
        $authUser = auth()->user();
        $authId = $authUser instanceof User ? (int) $authUser->getKey() : 0;
        if ($authUser instanceof User && ($viewerUserId <= 0 || $viewerUserId === $authId)) {
            // Same gate as the 3-card ops page, including View As Content Manager.
            return SeoAccessControl::usesContentManagerOpsPresentation();
        }

        if ($viewerUserId <= 0) {
            return false;
        }

        $user = User::query()->find($viewerUserId);

        return $user instanceof User
            && SeoAccessControl::roleForUser($user) === SeoAccessControl::ROLE_CONTENT_MANAGER;
    }

    /**
     * @param  array<string, mixed>|null  $latestExecution  Real execution attempt (not membership-only)
     * @param  array<string, mixed>|null  $currentMembership  Current bulk run_item for this task (may be unvisited)
     * @param  array<string, mixed>  $runtimeContext
     * @return array<string, mixed>
     */
    private function mapRow(
        SeoProject $project,
        SeoProjectTask $task,
        int $index,
        ?array $latestExecution,
        ?array $currentMembership = null,
        ?string $viewedGenerationCompletedAt = null,
        bool $isGeneratePendingRunnable = false,
        bool $isGenerationKeywordDirty = false,
        array $runtimeContext = [],
        ?array $editorial = null,
    ): array {
        $tid = (int) $task->id;
        $article = $task->article;
        $staleEval = $this->staleness->evaluateTask($task);
        $isStaleGeneration = (bool) ($staleEval['stale'] ?? false);
        $type = SeoProjectTask::normalizeType($task->type);
        $articleId = (int) ($task->article_id ?? 0);

        // Historical / lifecycle fields — never use unvisited lazy-bulk membership.
        $exec = $latestExecution;
        $presented = ContentProjectItemOpsEvidencePresenter::present(
            (string) ($task->status ?? ''),
            $latestExecution,
            $currentMembership,
            $runtimeContext + [
                'legacy_fresh_execution' => (bool) ($staleEval['has_fresh_active_execution'] ?? false),
                'waiting_outline_review' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::isWaitingReview($task),
            ],
            $isStaleGeneration,
            $this->runtimeStatus,
            $type,
            $articleId,
            $type === SeoProjectTask::TYPE_IMPROVE,
        );
        /** @var ContentProjectArticleRuntimeStatus $runtime */
        $runtime = $presented['runtime'];
        $runtimeItem = $presented['runtime_item'];
        $runtimeArray = $presented['runtime_status'];
        $isGenuineRunning = $runtime->isActive;
        $genStatus = (string) $presented['generation_status'];

        $execStatusRaw = strtolower(trim((string) ($exec['status'] ?? '')));
        $runError = trim((string) ($exec['error_message'] ?? ''));
        if (in_array($execStatusRaw, ['success', 'completed', 'skipped', 'manual'], true)) {
            $runError = '';
        }
        if ($runError === '' && in_array($execStatusRaw, ['failed', 'error', 'cancelled', 'stopped', 'timeout'], true)) {
            // `message` also carries non-error runtime notes (deferred AI retry) — only
            // promote it to an error on a terminal failure.
            $runError = trim((string) ($exec['message'] ?? ''));
        }
        $state = $this->lifecycle->resolveState(
            $task,
            $article instanceof SeoArticle ? $article : null,
            [
                'run_item_status' => $exec['status'] ?? null,
                'run_item_error' => $runError !== '' ? $runError : null,
                'stale_generation' => $isStaleGeneration,
                'execution_running' => (bool) ($staleEval['has_fresh_active_execution'] ?? false),
            ],
        );
        $phase = $state->lifecycleState;

        $keywordOriginal = ContentProjectGenerationKeyword::originalKeyword($task);
        $keywordEffective = ContentProjectGenerationKeyword::effective($task);
        $hasKeywordOverride = ContentProjectGenerationKeyword::hasOverride($task);
        $keyword = $keywordOriginal;
        $title = trim((string) ($task->title ?? ''));
        if ($articleId <= 0 || ! ($article instanceof SeoArticle)) {
            $title = '';
        } elseif ($title === '') {
            $title = trim((string) ($article->title ?? ''));
        }
        $source = trim((string) ($task->source_content ?? ''));
        if ($keyword === '' && $source !== '' && $type !== SeoProjectTask::TYPE_IMPROVE) {
            $keyword = $source;
            if ($keywordOriginal === '') {
                $keywordOriginal = $source;
            }
            if ($keywordEffective === '') {
                $keywordEffective = $source;
            }
        }

        $primary = $title !== '' ? $title : ($keywordEffective !== '' ? $keywordEffective : ($keyword !== '' ? $keyword : '#'.$tid));
        $articleEmptyLabel = $articleId <= 0 || ! ($article instanceof SeoArticle)
            ? 'Chưa có bài viết'
            : null;

        $thumbnailUrl = null;
        if ($article instanceof SeoArticle && $article->relationLoaded('articleMetas')) {
            $thumbnailUrl = trim((string) (
                $article->articleMetas->firstWhere('meta_key', 'wp_featured_image_url')?->meta_value ?? ''
            ));
            $thumbnailUrl = $thumbnailUrl !== '' ? $thumbnailUrl : null;
        }

        $dispatch = is_array($runtimeContext['active_dispatch'] ?? null)
            ? $runtimeContext['active_dispatch']
            : null;
        $isCurrentDispatchedItem = $runtimeItem !== null
            && ContentProjectRunItemEvidenceIndex::matchesActiveDispatch($runtimeItem, $dispatch);
        $runtimeStatusEarly = strtolower((string) ($runtimeItem['status'] ?? ''));
        $latestAttemptQueued = $isCurrentDispatchedItem
            && in_array($runtimeStatusEarly, ['pending', 'processing'], true);

        $message = $state->currentError ?? '';
        if ($latestAttemptQueued) {
            // Current claimed/queued item only — hide stale failed message on THAT row.
            $message = '';
        }
        if ($message === '' && $state->currentErrorSource->value === 'publish' && $task->last_publish_error !== null) {
            $message = (string) $task->last_publish_error;
        }

        $queueStatus = (string) ($task->publish_queue_status ?? 'none');
        if ($queueStatus === '') {
            $queueStatus = 'none';
        }

        $observedPostStatus = ContentProjectPublishedEvidence::resolveObservedPostStatus(
            $article instanceof SeoArticle ? $article : null,
        );
        $hasUnpublishedChanges = $article instanceof SeoArticle
            && $this->syncFlags->hasUnpublishedChanges($article);

        $lastActivityCarbon = $this->resolveLastActivity($task, $article, $exec);
        $hasResumableCheckpoint = false;
        $generationRecoveryAction = ContentProjectGenerationRecoveryDecision::ACTION_NONE;
        $generationRecoveryReason = '';
        $resumableFromStep = null;
        try {
            $capability = $this->generationCapability->decide($project, $task, [
                'recover_stale' => false,
                'persist_article_repair' => false,
            ]);
            $generationRecoveryAction = $capability->action;
            $generationRecoveryReason = $capability->reason;
            $resumableFromStep = $capability->resumableFromStep;
            $hasResumableCheckpoint = $capability->showResume();
            $taskArticleId = (int) ($task->article_id ?? 0);
            if (
                $taskArticleId > 0
                && $capability->existingArticleId !== null
                && $capability->existingArticleId > 0
                && (int) $capability->existingArticleId === $taskArticleId
            ) {
                $articleId = $taskArticleId;
                if (! $article instanceof SeoArticle || (int) $article->id !== $articleId) {
                    $article = SeoArticle::query()->find($articleId);
                    if ($article instanceof SeoArticle) {
                        $task->setRelation('article', $article);
                    }
                }
            }
            // Capability "active" is a sticky hint only — the runtime resolver owns
            // is_genuinely_running so pending/queued rows never paint as running.
        } catch (\Throwable) {
            // Fail open to legacy failed-exec heuristic only for resume hint.
            $hasResumableCheckpoint = ! $isGenuineRunning
                && ! $isStaleGeneration
                && $exec !== null
                && in_array(strtolower((string) ($exec['status'] ?? '')), ['failed', 'cancelled', 'stopped', 'timeout'], true)
                && trim((string) ($exec['action'] ?? '')) !== '';
            $generationRecoveryAction = $hasResumableCheckpoint
                ? ContentProjectGenerationRecoveryDecision::ACTION_RESUME
                : ContentProjectGenerationRecoveryDecision::ACTION_NONE;
        }

        $displayGenStatus = $isStaleGeneration ? SeoProjectTask::STATUS_FAILED : $genStatus;
        $displayPhase = $phase;

        $queueBadge = ContentProjectStatusBadgePresenter::queue($queueStatus);

        if ($isStaleGeneration && ($message === '' || $message === null)) {
            $message = ContentProjectGenerationRecoveryService::RECOVERY_MESSAGE;
        }

        $generationCompletedAt = null;
        $execStatusForInbox = strtolower((string) ($exec['status'] ?? ''));
        if (in_array($execStatusForInbox, ['success', 'completed'], true)
            && ! empty($exec['finished_at_iso'])
        ) {
            $generationCompletedAt = (string) $exec['finished_at_iso'];
        }

        $rowBase = [
            'generation_status' => $displayGenStatus,
            'execution_status' => $exec['status'] ?? null,
            'runtime_status' => $runtimeArray,
            'is_genuinely_running' => $isGenuineRunning,
            'generation_completed_at' => $generationCompletedAt,
            'viewed_generation_completed_at' => $viewedGenerationCompletedAt,
            'review_status' => $article instanceof SeoArticle
                ? strtolower(trim((string) ($article->review_status ?? '')))
                : '',
            'content_manager_reviewed_at' => $task->content_manager_reviewed_at?->toIso8601String(),
            'is_content_manager_reviewed' => $task->content_manager_reviewed_at !== null,
            'lifecycle' => $displayPhase->value,
            'is_scheduled' => $task->scheduled_publish_at !== null,
            'scheduled_raw' => $task->scheduled_publish_at?->toIso8601String(),
            'queue_status' => $queueStatus,
            'publish_published_at' => $task->publish_published_at?->toIso8601String(),
            'observed_post_status' => $observedPostStatus,
            'has_unpublished_changes' => $hasUnpublishedChanges,
            'has_published_revision' => $state->hasPublishedRevision,
            'is_generation_stale' => $isStaleGeneration,
            'can_generate' => in_array(ContentProjectItemAction::Generate, $state->availableActions, true)
                && ! $task->isGenerationBlocked(),
            'message' => is_string($message) ? $message : '',
            'current_error_source' => $state->currentErrorSource->value,
            // forProject() rows always come from scopeInContentProjectWorkingSet() — kept explicit
            // for eligibility computation and to stay a stable contract for consumers.
            'article_id' => $articleId > 0 ? $articleId : 0,
            'type' => $type,
            'is_improve' => $type === SeoProjectTask::TYPE_IMPROVE,
            'publishing_queued_at' => $task->publishing_queued_at?->toIso8601String(),
            'in_publishing_queue' => $task->publishing_queued_at !== null,
            'generation_blocked' => $task->isGenerationBlocked(),
            'generation_blocked_at' => $task->generation_blocked_at?->toIso8601String(),
            'review_checkpoint_enabled' => (bool) ($task->review_checkpoint_enabled ?? false),
            'waiting_outline_review' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::isWaitingReview($task),
            'generation_block_reason' => $task->generation_block_reason !== null
                ? (string) $task->generation_block_reason
                : null,
            // Editorial status SoT — same loader/resolver as Project listing + Agent.
            'task_status' => (string) ($task->status ?? ''),
            'task_created_at' => $editorial['task_created_at'] ?? $task->created_at?->toIso8601String(),
            'approval_at' => $editorial['approval_at'] ?? null,
            'editorial_status' => $editorial['editorial_status'] ?? null,
        ];
        $classified = ContentProjectOpsStateClassifier::classify($rowBase);
        // Generation badge SoT comes from partitioned evidence presenter (not membership-as-exec).
        $genBadge = $presented['generation_badge'];
        $workflowBadge = ContentProjectStatusBadgePresenter::workflow($classified['workflow_key']);
        $reportingBadge = ContentProjectStatusBadgePresenter::reporting($classified['reporting_key']);

        return [
            'index' => $index,
            'task_id' => $tid,
            'task_status' => (string) ($task->status ?? ''),
            'type' => $type,
            'type_label' => match ($type) {
                SeoProjectTask::TYPE_REWRITE => 'rewrite',
                SeoProjectTask::TYPE_IMPROVE => 'improve',
                default => 'new',
            },
            // Effective post_type: Create=planned task; Rewrite/Improve=Article-resolved.
            'post_type' => $this->effectivePostType($task, $article instanceof SeoArticle ? $article : null),
            'primary_label' => $primary,
            'article_empty_label' => $articleEmptyLabel,
            'thumbnail_url' => $thumbnailUrl,
            'has_featured_image' => $thumbnailUrl !== null,
            'keyword' => $keywordEffective !== '' ? $keywordEffective : ($keyword !== '' ? $keyword : '—'),
            'keyword_original' => $keywordOriginal !== '' ? $keywordOriginal : ($keyword !== '' ? $keyword : '—'),
            'keyword_effective' => $keywordEffective !== '' ? $keywordEffective : '—',
            'has_keyword_override' => $hasKeywordOverride,
            'generation_keyword_dirty' => $isGenerationKeywordDirty,
            'can_edit_keyword_override' => $type !== SeoProjectTask::TYPE_IMPROVE && ! $task->isGenerationBlocked(),
            'title' => $title !== '' ? $title : '—',
            'domain' => $this->resolveItemDomain($task),
            'site_id' => (int) ($task->site_id ?? 0) ?: null,
            'suggestion_reason' => $this->resolveSuggestionReason($task),
            'article_id' => $articleId > 0 ? $articleId : null,
            'article_missing' => $articleId > 0 && ! ($article instanceof SeoArticle),
            'stale_missing_article' => SeoProjectTask::isNewArticleType($type)
                && $articleId > 0
                && ! ($article instanceof SeoArticle),
            'article_edit_url' => ($articleId > 0 && $article instanceof SeoArticle)
                ? ArticleResource::getUrl('edit', ['record' => $articleId])
                : null,
            'article_ai_history_url' => ($articleId > 0 && $article instanceof SeoArticle)
                ? app(DomainContextResolver::class)->appendSiteToUrl(
                    ArticleResource::getUrl('prompts', ['record' => $articleId]),
                    (int) ($task->site_id ?? 0) > 0 ? (int) $task->site_id : null,
                )
                : null,
            'article_public_url' => $this->resolveArticlePublicUrl($article),
            'check_index_url' => SeoAuditCheckIndexUrl::forCanonicalUrl($this->resolveArticlePublicUrl($article)),
            'suggestion_source' => $this->resolveSuggestionSource($task),
            'suggestion_source_label' => $this->resolveSuggestionSourceLabel($task),
            'planner_run_id' => ($task->relationLoaded('itemOrigin') && $task->itemOrigin)
                ? ((int) ($task->itemOrigin->planner_run_id ?? 0) ?: null)
                : null,
            'can_skip_seo_audit' => $articleId > 0
                && $article instanceof SeoArticle
                && $this->resolveSuggestionSource($task) === SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT,
            'project_is_draft' => $project->isDraftPlanning(),
            'article_slug' => $article instanceof SeoArticle ? (string) ($article->slug ?? '') : '',
            'generation_status' => $displayGenStatus,
            'execution_status' => $exec['status'] ?? null,
            'current_step' => $this->resolveCurrentStep($runtimeItem, $runtimeContext, $runtime),
            'runtime_run_id' => isset($runtimeItem['run_id'])
                ? (int) $runtimeItem['run_id']
                : (isset($runtimeContext['run_id']) ? (int) $runtimeContext['run_id'] : null),
            'runtime_run_item_id' => isset($runtimeItem['id']) ? (int) $runtimeItem['id'] : null,
            'runtime_attempt' => isset($runtimeItem['attempt'])
                ? (int) $runtimeItem['attempt']
                : ($runtime->attempt !== null ? (int) $runtime->attempt : null),
            'runtime_status' => $runtimeArray,
            'runtime_state' => $runtime->state,
            'runtime_label' => $runtime->label,
            'runtime_detail' => $runtime->detail,
            'runtime_time_label' => $runtime->timeLabel,
            'runtime_warning' => $runtime->warning,
            'lifecycle' => $displayPhase->value,
            'workflow_key' => $classified['workflow_key'],
            'generation_key' => $classified['generation_key'],
            'summary_bucket' => $classified['summary_bucket'],
            'reporting_key' => $classified['reporting_key'],
            'failure_type' => $classified['failure_type'],
            'review_status' => $rowBase['review_status'],
            'queue_status' => $queueStatus,
            'item_state' => $state->toArray(),
            'current_error_source' => $state->currentErrorSource->value,
            'available_actions' => array_map(
                static fn ($a): string => $a->value,
                $state->availableActions,
            ),
            'scheduled_at' => $task->scheduled_publish_at?->format('d/m/Y H:i'),
            'scheduled_raw' => $task->scheduled_publish_at?->toIso8601String(),
            'is_scheduled' => $task->scheduled_publish_at !== null,
            'publish_published_at' => $rowBase['publish_published_at'],
            'message' => $message !== '' ? $message : null,
            'last_activity' => $this->resolveDisplayLastActivity($runtime, $lastActivityCarbon),
            'last_activity_relative' => $lastActivityCarbon?->diffForHumans() ?? '—',
            'last_activity_full' => $lastActivityCarbon?->format('d/m/Y H:i:s'),
            'last_run_at' => $exec['finished_at'] ?? $exec['started_at'] ?? null,
            'generation_completed_at' => $generationCompletedAt,
            'viewed_generation_completed_at' => $viewedGenerationCompletedAt,
            'content_manager_reviewed_at' => $rowBase['content_manager_reviewed_at'],
            'content_manager_reviewed_by' => $task->content_manager_reviewed_by !== null
                ? (int) $task->content_manager_reviewed_by
                : null,
            'is_content_manager_reviewed' => (bool) ($rowBase['is_content_manager_reviewed'] ?? false),
            'is_recently_completed' => $classified['is_needs_review'],
            'is_in_review_reporting' => $classified['is_in_review_reporting'],
            'editorial_status' => $classified['editorial_status'],
            'approval_at' => $rowBase['approval_at'],
            'task_created_at' => $rowBase['task_created_at'],
            'show_reporting_chip' => $classified['show_reporting_chip'],
            'can_generate' => (bool) $rowBase['can_generate'],
            'is_generate_pending_runnable' => $isGeneratePendingRunnable,
            'can_regen' => $articleId > 0
                && $type !== SeoProjectTask::TYPE_IMPROVE
                && ! $task->isGenerationBlocked()
                && in_array(ContentProjectItemAction::Rerun, $state->availableActions, true),
            'can_run_again' => $generationRecoveryAction === ContentProjectGenerationRecoveryDecision::ACTION_RERUN
                || $generationRecoveryAction === ContentProjectGenerationRecoveryDecision::ACTION_GENERATE,
            'is_generation_stale' => $isStaleGeneration,
            'is_genuinely_running' => $isGenuineRunning,
            'is_activity_processing' => $runtime->showSpinner,
            'has_resumable_checkpoint' => $hasResumableCheckpoint,
            'generation_recovery_action' => $generationRecoveryAction,
            'generation_recovery_reason' => $generationRecoveryReason,
            'existing_article_link' => match ($generationRecoveryAction) {
                ContentProjectGenerationRecoveryDecision::ACTION_SELECT_EXISTING_ARTICLE => match ($generationRecoveryReason) {
                    'existing_article_ambiguous' => 'ambiguous',
                    'article_owned_by_active_task' => 'conflict',
                    default => 'unlinked',
                },
                default => ($articleId > 0 ? 'linked' : null),
            },
            'resumable_from_step' => $resumableFromStep,
            'is_improve' => $type === SeoProjectTask::TYPE_IMPROVE,
            'generation_blocked' => (bool) ($rowBase['generation_blocked'] ?? false),
            'generation_blocked_at' => $rowBase['generation_blocked_at'] ?? null,
            'generation_block_reason' => $rowBase['generation_block_reason'] ?? null,
            'review_checkpoint_enabled' => (bool) ($rowBase['review_checkpoint_enabled'] ?? false),
            'waiting_outline_review' => (bool) ($rowBase['waiting_outline_review'] ?? false),
            'generation_badge' => $genBadge,
            'lifecycle_badge' => $workflowBadge,
            'workflow_badge' => $workflowBadge,
            'reporting_badge' => $reportingBadge,
            'queue_badge' => $queueBadge,
            'has_unpublished_changes' => $hasUnpublishedChanges,
            'observed_post_status' => $observedPostStatus,
            'in_publishing_queue' => $rowBase['in_publishing_queue'],
            'can_send_to_publishing_queue' => PublishingQueueHandoffEligibility::canSend($rowBase),
            'keywords_count' => $this->distinctKeywordCount($article),
            // Saved article body only — never unsaved generate output / AI history.
            'word_count' => $article instanceof SeoArticle
                ? ArticleBodyWordCounter::countOrNull(
                    $article->body !== null ? (string) $article->body : null,
                )
                : null,
            'latest_review_note' => null,
            'latest_reviewer_name' => null,
            'latest_review_at' => null,
            'latest_review_at_relative' => null,
        ];
    }

    /**
     * Latest human approval/review note per article (skips synthetic ensureApproved:* notes).
     *
     * @param  list<int>  $articleIds
     * @return array<int, array{note: string, reviewer_name: string|null, created_at: string|null, created_at_relative: string|null}>
     */
    private function latestHumanReviewsByArticleIds(array $articleIds): array
    {
        if ($articleIds === []) {
            return [];
        }

        if (! Schema::connection('omi_seo_ai')->hasTable('seo_article_reviews')) {
            return [];
        }

        /** @var Collection<int, SeoArticleReview> $reviews */
        $reviews = SeoArticleReview::query()
            ->whereIn('article_id', $articleIds)
            ->whereNotNull('note')
            ->where('note', '!=', '')
            ->with('reviewer:id,name')
            ->orderByDesc('id')
            ->get();

        $out = [];
        foreach ($reviews as $review) {
            if (! $review instanceof SeoArticleReview) {
                continue;
            }
            $articleId = (int) ($review->article_id ?? 0);
            if ($articleId <= 0 || isset($out[$articleId])) {
                continue;
            }
            $note = trim((string) ($review->note ?? ''));
            if ($note === '' || str_starts_with($note, 'ensureApproved:')) {
                continue;
            }
            $createdAt = $review->created_at;
            $out[$articleId] = [
                'note' => $note,
                'reviewer_name' => $review->reviewer?->name !== null
                    ? (string) $review->reviewer->name
                    : null,
                'created_at' => $createdAt?->toIso8601String(),
                'created_at_relative' => $createdAt?->diffForHumans(),
            ];
        }

        return $out;
    }

    /**
     * Live dispatch step wins for the row that owns the reservation; otherwise the
     * run-item action is the best available hint.
     *
     * @param  array<string, mixed>|null  $exec
     * @param  array<string, mixed>  $runtimeContext
     */
    private function resolveCurrentStep(
        ?array $exec,
        array $runtimeContext,
        ContentProjectArticleRuntimeStatus $runtime,
    ): ?string {
        if ($runtime->stepLabel !== null) {
            return $runtime->stepLabel;
        }

        $dispatch = is_array($runtimeContext['active_dispatch'] ?? null)
            ? $runtimeContext['active_dispatch']
            : null;
        $execId = (int) ($exec['id'] ?? 0);
        if ($dispatch !== null && $execId > 0 && (int) ($dispatch['run_item_id'] ?? 0) === $execId) {
            $step = trim((string) ($dispatch['current_step'] ?? ''));
            if ($step !== '') {
                return $step;
            }
        }

        $action = trim((string) ($exec['action'] ?? ''));

        return $action !== '' ? $action : null;
    }

    /**
     * Distinct vocabulary keywords from eager-loaded `seo_article_keywords` meta.
     * Missing meta or missing article → 0. Does not read article body.
     */
    private function distinctKeywordCount(mixed $article): int
    {
        if (! $article instanceof SeoArticle || ! $article->relationLoaded('articleMetas')) {
            return 0;
        }

        $raw = $article->articleMetas->firstWhere('meta_key', ArticleKeywordDistinctCounter::META_KEY)?->meta_value;

        return ArticleKeywordDistinctCounter::count($raw);
    }

    /**
     * Effective display post_type (Create=planned; Rewrite/Improve=Article).
     * Empty/unresolvable → null (UI shows —). No title/URL guessing.
     */
    private function effectivePostType(SeoProjectTask $task, ?SeoArticle $article): ?string
    {
        return app(ContentProjectTaskPostTypeRecheckService::class)
            ->resolveEffectiveForDisplay($task, $article);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function applyFilters(Collection $rows, array $filters): Collection
    {
        $search = strtolower(trim((string) ($filters['search'] ?? '')));
        $type = trim((string) ($filters['type'] ?? ''));
        $generation = trim((string) ($filters['generation'] ?? ''));
        $lifecycle = trim((string) ($filters['lifecycle'] ?? ''));
        $reporting = trim((string) ($filters['reporting'] ?? ''));
        $workflow = trim((string) ($filters['workflow'] ?? ''));
        $failureType = strtolower(trim((string) ($filters['failure_type'] ?? '')));
        $queue = trim((string) ($filters['queue'] ?? ''));
        $scheduled = trim((string) ($filters['scheduled'] ?? ''));
        $failedOnly = (bool) ($filters['failed_only'] ?? false);

        return $rows->filter(static function (array $row) use (
            $search,
            $type,
            $generation,
            $lifecycle,
            $reporting,
            $workflow,
            $failureType,
            $queue,
            $scheduled,
            $failedOnly
        ): bool {
            if ($search !== '') {
                $hay = strtolower(implode(' ', [
                    (string) $row['primary_label'],
                    (string) $row['keyword'],
                    (string) ($row['keyword_original'] ?? ''),
                    (string) ($row['keyword_effective'] ?? ''),
                    (string) $row['title'],
                    (string) ($row['article_slug'] ?? ''),
                    (string) $row['task_id'],
                    (string) ($row['article_id'] ?? ''),
                    (string) ($row['project_name'] ?? ''),
                    (string) ($row['writer_name'] ?? ''),
                ]));
                if (! str_contains($hay, $search)) {
                    return false;
                }
            }

            if ($type !== '' && (string) $row['type'] !== $type) {
                return false;
            }

            if ($workflow !== '' && $workflow !== 'all'
                && ! ContentProjectOpsStateClassifier::matchesSummaryFilter($row, $workflow)
            ) {
                return false;
            }

            if ($generation !== '') {
                if (in_array($generation, [
                    ContentProjectRecentlyCompletedDefinition::FILTER,
                    ContentProjectInReviewReportingDefinition::FILTER,
                    'needs_review',
                    'in_review',
                    'draft',
                ], true)) {
                    if (! ContentProjectOpsStateClassifier::matchesSummaryFilter($row, $generation)) {
                        return false;
                    }
                } else {
                    $classifiedGen = (string) ($row['generation_key'] ?? '');
                    $ok = match ($generation) {
                        'pending' => $classifiedGen === 'pending',
                        // "Running" filter keeps meaning "live AI work" — queued/waiting rows
                        // are still in flight even though their badge is no longer "Đang chạy".
                        'running' => in_array($classifiedGen, ['running', 'queued', 'waiting_ai'], true),
                        'success', 'generated' => $classifiedGen === 'generated',
                        'failed' => $classifiedGen === 'failed',
                        default => (string) ($row['generation_status'] ?? '') === $generation,
                    };
                    if (! $ok) {
                        return false;
                    }
                }
            }

            if ($lifecycle !== '') {
                $wanted = array_filter(array_map('trim', explode(',', $lifecycle)));
                if ($wanted === []) {
                    return true;
                }
                $matched = false;
                foreach ($wanted as $w) {
                    if (in_array($w, [
                        'draft',
                        'pending',
                        'approved',
                        'waiting_publish',
                        'scheduled',
                        'published',
                        'failed',
                    ], true)) {
                        $filterKey = $w === 'scheduled' ? 'waiting_publish' : $w;
                        if (ContentProjectOpsStateClassifier::matchesSummaryFilter($row, $filterKey)) {
                            $matched = true;
                            break;
                        }
                        continue;
                    }
                    $workflowKey = (string) ($row['workflow_key'] ?? '');
                    $life = (string) ($row['lifecycle'] ?? '');
                    if ($w === $workflowKey || $w === $life || ($w === 'draft' && $workflowKey === 'draft')) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    return false;
                }
            }

            if ($reporting !== ''
                && ! ContentProjectOpsStateClassifier::matchesSummaryFilter($row, $reporting)
            ) {
                return false;
            }

            if ($queue !== '' && (string) $row['queue_status'] !== $queue) {
                return false;
            }

            if ($scheduled === 'yes' && ! ContentProjectScheduledDefinition::matches($row)) {
                return false;
            }
            if ($scheduled === 'no' && ContentProjectScheduledDefinition::matches($row)) {
                return false;
            }

            if ($failedOnly && ! ContentProjectFailedOpsDefinition::matches($row)) {
                return false;
            }

            if ($failureType !== ''
                && ContentProjectFailedOpsDefinition::matches($row)
                && ContentProjectFailureTypeMapper::resolve($row) !== $failureType
            ) {
                return false;
            }

            if ($failureType !== '' && ! ContentProjectFailedOpsDefinition::matches($row)) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * @param  array<string, mixed>|null  $exec
     */
    private function resolveLastActivity(SeoProjectTask $task, mixed $article, ?array $exec): ?Carbon
    {
        $candidates = [];
        if ($article instanceof SeoArticle) {
            foreach ([$article->last_manual_saved_at, $article->wordpressLink?->last_synced_at, $article->updated_at] as $dt) {
                if ($dt !== null) {
                    $candidates[] = Carbon::parse($dt);
                }
            }
        }
        if ($task->updated_at !== null) {
            $candidates[] = Carbon::parse($task->updated_at);
        }
        foreach (['finished_at', 'started_at'] as $key) {
            if (! empty($exec[$key])) {
                try {
                    $candidates[] = Carbon::createFromFormat('d/m/Y H:i', (string) $exec[$key]);
                } catch (\Throwable) {
                    try {
                        $candidates[] = Carbon::parse((string) $exec[$key]);
                    } catch (\Throwable) {
                    }
                }
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static fn (Carbon $a, Carbon $b): int => $b <=> $a);

        return $candidates[0];
    }

    /**
     * Runtime time labels (waiting worker / processing elapsed) only for the claimed item.
     * Membership-only pending must keep the task/article Last Activity timestamp.
     */
    private function resolveDisplayLastActivity(
        ContentProjectArticleRuntimeStatus $runtime,
        ?Carbon $lastActivityCarbon,
    ): string {
        $preferRuntime = in_array($runtime->state, [
            ContentProjectArticleRuntimeStatus::STATE_ACTIVELY_PROCESSING,
            ContentProjectArticleRuntimeStatus::STATE_QUEUED,
            ContentProjectArticleRuntimeStatus::STATE_WAITING_AI_RETRY,
            ContentProjectArticleRuntimeStatus::STATE_STALE_PROCESSING,
            ContentProjectArticleRuntimeStatus::STATE_INCONSISTENT_PROCESSING,
        ], true);

        if ($preferRuntime && is_string($runtime->timeLabel) && trim($runtime->timeLabel) !== '') {
            return $runtime->timeLabel;
        }

        return $lastActivityCarbon?->diffForHumans() ?? '—';
    }

    /**
     * Load run-items and split latest REAL execution vs current bulk membership.
     *
     * @param  list<int>  $taskIds
     * @param  array<string, mixed>|null  $activeDispatch
     * @return array{
     *     latest_execution_by_task: array<int, array<string, mixed>>,
     *     current_membership_by_task: array<int, array<string, mixed>>,
     * }
     */
    private function runItemEvidenceByTaskIds(
        array $taskIds,
        ?array $activeDispatch,
        ?int $currentRunId,
    ): array {
        if ($taskIds === [] || ! Schema::connection('omi_seo_ai')->hasTable('seo_project_run_items')) {
            return [
                'latest_execution_by_task' => [],
                'current_membership_by_task' => [],
            ];
        }

        $items = SeoProjectRunItem::query()
            ->whereIn('task_id', $taskIds)
            ->orderByDesc('id')
            ->get([
                'id', 'task_id', 'run_id', 'status', 'action', 'attempt', 'message',
                'error_message', 'started_at', 'finished_at',
                'output_snapshot->warning_code as snapshot_warning_code',
                'output_snapshot->warning_message as snapshot_warning_message',
                'output_snapshot->actual_words as snapshot_actual_words',
                'output_snapshot->target_words as snapshot_target_words',
            ]);

        $runIds = [];
        foreach ($items as $item) {
            $runId = (int) $item->run_id;
            if ($runId > 0) {
                $runIds[$runId] = true;
            }
        }

        $lazyBulkByRunId = [];
        if ($runIds !== [] && Schema::connection('omi_seo_ai')->hasTable('seo_project_runs')) {
            $runs = SeoProjectRun::query()
                ->whereIn('id', array_keys($runIds))
                ->get(['id', 'settings']);
            foreach ($runs as $run) {
                $settings = is_array($run->settings) ? $run->settings : [];
                $lazyBulkByRunId[(int) $run->id] = (bool) ($settings['lazy_bulk'] ?? false);
            }
        }

        $rows = [];
        foreach ($items as $item) {
            $tid = (int) $item->task_id;
            if ($tid <= 0) {
                continue;
            }
            $runId = (int) $item->run_id;
            $status = (string) ($item->status ?? '');
            $errorMessage = $item->error_message !== null ? (string) $item->error_message : null;
            // Success rows must not surface stale failure text in Ops UI.
            if (in_array(strtolower($status), ['success', 'completed', 'skipped', 'manual'], true)) {
                $errorMessage = null;
            }
            $warningCode = trim((string) ($item->snapshot_warning_code ?? ''));
            $rows[] = [
                'id' => (int) $item->id,
                'task_id' => $tid,
                'run_id' => $runId,
                'status' => $status,
                'action' => $item->action !== null ? (string) $item->action : null,
                'attempt' => (int) ($item->attempt ?? 0),
                'error_message' => $errorMessage,
                'message' => $item->message !== null ? (string) $item->message : null,
                'started_at' => $item->started_at?->format('d/m/Y H:i'),
                'started_at_iso' => $item->started_at?->toIso8601String(),
                'finished_at' => $item->finished_at?->format('d/m/Y H:i'),
                'finished_at_iso' => $item->finished_at?->toIso8601String(),
                'lazy_bulk' => (bool) ($lazyBulkByRunId[$runId] ?? false),
                'warning_code' => $warningCode !== '' ? $warningCode : null,
                'warning_message' => $item->snapshot_warning_message !== null
                    ? (string) $item->snapshot_warning_message
                    : null,
                'actual_words' => $item->snapshot_actual_words !== null
                    ? (int) $item->snapshot_actual_words
                    : null,
                'target_words' => $item->snapshot_target_words !== null
                    ? (int) $item->snapshot_target_words
                    : null,
            ];
        }

        return ContentProjectRunItemEvidenceIndex::partition($rows, $activeDispatch, $currentRunId);
    }

    private function resolveArticlePublicUrl(?SeoArticle $article): ?string
    {
        if (! $article instanceof SeoArticle) {
            return null;
        }

        if ($article->relationLoaded('articleMetas')) {
            $permalink = trim((string) ($article->articleMetas->firstWhere('meta_key', 'wp_permalink')?->meta_value ?? ''));
            if ($permalink !== '') {
                return $permalink;
            }
        }

        return null;
    }

    private function resolveSuggestionReason(SeoProjectTask $task): ?string
    {
        if ($this->resolveSuggestionSource($task) !== SeoContentProjectItemOrigin::SOURCE_AI_NEW_CONTENT) {
            return null;
        }
        $reason = trim((string) ($task->description ?? ''));
        if ($reason === '') {
            return null;
        }
        if (mb_strlen($reason) > 120) {
            return mb_substr($reason, 0, 117).'…';
        }

        return $reason;
    }

    private function resolveItemDomain(SeoProjectTask $task): string
    {
        $siteId = (int) ($task->site_id ?? 0);
        if ($siteId <= 0) {
            $article = $task->relationLoaded('article') ? $task->article : null;
            if ($article instanceof SeoArticle) {
                $siteId = (int) ($article->site_id ?? 0);
            }
        }
        if ($siteId <= 0) {
            return '—';
        }

        $site = $task->relationLoaded('site') ? $task->site : null;
        if ($site instanceof \App\Models\Site) {
            $domain = trim((string) ($site->domain ?? ''));

            return $domain !== '' ? $domain : '—';
        }

        $domain = trim((string) (\App\Models\Site::query()->whereKey($siteId)->value('domain') ?? ''));

        return $domain !== '' ? $domain : '—';
    }

    private function resolveSuggestionSource(SeoProjectTask $task): string
    {
        $origin = $task->relationLoaded('itemOrigin') ? $task->itemOrigin : null;
        if ($origin instanceof SeoContentProjectItemOrigin) {
            return (string) ($origin->source_type ?: SeoContentProjectItemOrigin::SOURCE_MANUAL);
        }

        return SeoContentProjectItemOrigin::SOURCE_MANUAL;
    }

    private function resolveSuggestionSourceLabel(SeoProjectTask $task): string
    {
        $source = $this->resolveSuggestionSource($task);
        $type = strtolower(trim((string) ($task->type ?? '')));

        return match ($source) {
            SeoContentProjectItemOrigin::SOURCE_SEO_AUDIT => match ($type) {
                SeoProjectTask::TYPE_REWRITE => 'Rewrite · SEO Audit',
                SeoProjectTask::TYPE_IMPROVE => 'Improve · SEO Audit',
                default => 'SEO Audit',
            },
            SeoContentProjectItemOrigin::SOURCE_AI_NEW_CONTENT => 'Create · AI Suggestion',
            default => match ($type) {
                SeoProjectTask::TYPE_CREATE => 'Create · Manual',
                SeoProjectTask::TYPE_REWRITE => 'Rewrite · Manual',
                SeoProjectTask::TYPE_IMPROVE => 'Improve · Manual',
                default => 'Manual',
            },
        };
    }
}
