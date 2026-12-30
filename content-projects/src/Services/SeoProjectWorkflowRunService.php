<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;

use Omnichannel\Addons\ContentProjects\Enums\ContentProjectErrorCode;
use Omnichannel\Addons\ContentProjects\Enums\SeoProjectRunAction;
use Omnichannel\Addons\ContentProjects\Enums\SeoProjectRunItemStatus;
use Omnichannel\Addons\ContentProjects\Enums\SeoProjectTaskEventType;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRunItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\AiPrompt\Models\SeoTask;
use Omnichannel\Addons\AiPrompt\Services\PromptResultLinkService;
use Omnichannel\Addons\AiPrompt\Services\ScopedPromptDefinitionResolver;
use Omnichannel\Addons\AiPrompt\Services\TaskTestInputResolver;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use Omnichannel\Addons\Content\Services\ArticleEditorReadinessService;
use Omnichannel\Addons\ContentProjects\Services\WorkflowRoles\WorkflowExecutionSnapshotBuilder;
use Omnichannel\Addons\ContentProjects\Support\ContentProjectRunSettings;
use Omnichannel\Addons\ContentProjects\Support\WorkflowExecutionTrace;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\ContentProjects\Support\SeoProjectRunErrorFormatter;
use App\Support\RuntimeLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class SeoProjectWorkflowRunService
{
    public const TEST_RUN_LIMIT = 1;

    public function __construct(
        private readonly TaskTestInputResolver $inputResolver,
        private readonly CreateArticlesFromTaskService $articleRunner,
        private readonly SeoProjectRunErrorFormatter $errorFormatter,
        private readonly PromptResultLinkService $promptResultLinks,
        private readonly SeoProjectArticleOwnerSyncService $articleOwnerSync,
        private readonly ArticleEditorReadinessService $editorReadiness,
        private readonly ContentProject\ContentProjectTaskArticleBinder $taskArticleBinder,
        private readonly SeoProjectRunItemService $runItemService,
        private readonly SeoProjectTaskEventRecorder $eventRecorder,
        private readonly \Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPostRunPipeline $postRunPipeline,
        private readonly \Omnichannel\Addons\ContentProjects\Services\RunEngine\ContentProjectTaskExecutionService $taskExecution,
        private readonly ScopedPromptDefinitionResolver $scopedPrompts,
    ) {}

    public function startRun(SeoProject $project, string $mode, ?array $settings = null): SeoProjectRun
    {
        if ($project->archived_at !== null || $project->isArchive()) {
            throw new \RuntimeException(__('seo-content-ai::filament.projects.archive_blocked_generate'));
        }

        $settings = is_array($settings) ? $settings : [];
        $hasScopedPromptRequest = (int) ($settings[ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT] ?? 0) > 0
            || (int) ($settings[ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT] ?? 0) > 0;
        if ($hasScopedPromptRequest) {
            if (! SeoAccessControl::canManageContentProjectWorkflow()) {
                throw new \Illuminate\Auth\Access\AuthorizationException(
                    'Bạn không có quyền chọn Prompt Definition riêng cho run.',
                );
            }
            $settings[ScopedPromptDefinitionResolver::SNAPSHOT_KEY] = $this->scopedPrompts->snapshotFromInput($settings);
        }
        // Snapshot article generation mode at run start (immutable mid-run).
        if (! array_key_exists(\Omnichannel\Addons\AiPrompt\Support\AiCostPolicy::SETTING_KEY, $settings)) {
            $settings = array_merge(
                \Omnichannel\Addons\AiPrompt\Support\ArticleGenerationModePreference::launchSettingsForUserId(
                    (int) (auth()->id() ?? 0) ?: null,
                ),
                $settings,
            );
        }

        // Keep task_ids / rerun* — fromArray()->toArray() alone strips them and
        // prepareRunQueue then expands to all pending project items.
        $snapshot = ContentProjectRunSettings::snapshotForRun($settings);
        $workflowSnap = $this->capturePublishWorkflowSnapshot();
        if ($workflowSnap !== null) {
            $snapshot['workflow_execution_snapshot'] = $workflowSnap;
        }

        // Queue/system Global Batch advances have no HTTP auth — inherit initiator from settings.
        // Never persist user_id=0 (breaks queue Auth::login + panelOwnerId fallback).
        $initiatorUserId = (int) auth()->id();
        if ($initiatorUserId <= 0) {
            $initiatorUserId = (int) ($settings['initiator_user_id'] ?? $snapshot['initiator_user_id'] ?? 0);
        }
        if ($initiatorUserId <= 0) {
            $projectOwnerId = (int) ($project->user_id ?? 0);
            if ($projectOwnerId > 0) {
                $initiatorUserId = $projectOwnerId;
            }
        }
        if ($initiatorUserId <= 0) {
            throw new \RuntimeException(
                'Refuse to start project run with user_id=0 — initiator_user_id / auth / project owner required.',
            );
        }

        $run = SeoProjectRun::query()->create([
            'project_id' => (int) $project->id,
            'user_id' => $initiatorUserId,
            'mode' => $mode === SeoProjectRun::MODE_TEST ? SeoProjectRun::MODE_TEST : SeoProjectRun::MODE_FULL,
            'status' => SeoProjectRun::STATUS_RUNNING,
            'total' => 0,
            'succeeded' => 0,
            'failed' => 0,
            'items' => null,
            'settings' => $snapshot,
            'started_at' => now(),
        ]);

        app(\Omnichannel\Addons\Agent\Automation\BusinessHook\Support\BusinessHookEmitter::class)
            ->runStarted($run);

        return $run;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function capturePublishWorkflowSnapshot(): ?array
    {
        try {
            $taskId = app(SeoCreateArticleSettingsService::class)->getPublishArticleTaskId();
            if ($taskId === null || $taskId <= 0) {
                return null;
            }
            $task = SeoTask::query()->find($taskId);
            if (! $task instanceof SeoTask) {
                return null;
            }

            return app(WorkflowExecutionSnapshotBuilder::class)->fromTask($task)->toArray();
        } catch (\Throwable) {
            return null;
        }
    }

    public function updateRunSettings(SeoProjectRun $run, array $settings): SeoProjectRun
    {
        $existing = is_array($run->settings) ? $run->settings : [];
        if (array_key_exists(ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT, $settings)
            || array_key_exists(ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT, $settings)
            || (isset($settings[ScopedPromptDefinitionResolver::SNAPSHOT_KEY])
                && $settings[ScopedPromptDefinitionResolver::SNAPSHOT_KEY] !== ($existing[ScopedPromptDefinitionResolver::SNAPSHOT_KEY] ?? null))
        ) {
            throw new \LogicException('Scoped Prompt Definitions are immutable after run creation.');
        }
        $snapshot = ContentProjectRunSettings::snapshotForRun(array_merge($existing, $settings));
        $run->update(['settings' => $snapshot]);

        return $run->fresh() ?? $run;
    }

    public function prepareRunQueue(SeoProject $project, SeoProjectRun $run, ?int $limit = null): SeoProjectRun
    {
        $project->loadMissing('site');

        $settings = is_array($run->settings) ? $run->settings : [];
        $isRerun = (bool) ($settings['rerun'] ?? false);
        $lazyBulk = (bool) ($settings['lazy_bulk'] ?? false);
        $explicitIds = [];
        if (isset($settings['task_ids']) && is_array($settings['task_ids'])) {
            $explicitIds = array_values(array_filter(array_map(
                static fn (mixed $id): int => (int) $id,
                $settings['task_ids'],
            ), static fn (int $id): bool => $id > 0));
        }

        if ($lazyBulk) {
            // Membership snapshot only — do not authorize via classifier; JIT decides later.
            if ($explicitIds === []) {
                throw new \InvalidArgumentException(__('seo-content-ai::filament.projects.run_items_empty'));
            }
            if ($limit !== null && $limit > 0) {
                $explicitIds = array_slice($explicitIds, 0, $limit);
            }
            $tasks = $project->tasks()
                ->planned()
                ->whereIn('id', $explicitIds)
                ->orderBy('target_date')
                ->orderBy('id')
                ->get();
            // Preserve launch order when ids were pre-ordered.
            $byId = $tasks->keyBy(static fn (SeoProjectTask $t): int => (int) $t->getKey());
            $ordered = [];
            foreach ($explicitIds as $id) {
                $task = $byId->get((int) $id);
                if ($task instanceof SeoProjectTask) {
                    $ordered[] = $task;
                }
            }
            $tasks = collect($ordered);
        } elseif ($isRerun) {
            if ($explicitIds === []) {
                throw new \InvalidArgumentException(
                    'Rerun requires explicit item selection — entire-project rerun blocked.',
                );
            }
            $query = $project->tasks()
                ->planned()
                ->whereIn('id', $explicitIds)
                ->where('type', '!=', SeoProjectTask::TYPE_IMPROVE)
                ->orderBy('target_date')
                ->orderBy('id');
            $tasks = $query->get();
        } elseif ($explicitIds !== []) {
            // Explicit generate selection — never expand to other pending items.
            $preview = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemGenerationClassifier::class)
                ->preview($project);
            $allowed = array_flip($preview->runnableTaskIds());
            $runnableIds = array_values(array_filter(
                $explicitIds,
                static fn (int $id): bool => isset($allowed[$id]),
            ));
            if ($runnableIds === []) {
                throw new \InvalidArgumentException(__('seo-content-ai::filament.projects.run_items_empty'));
            }
            if ($limit !== null && $limit > 0) {
                $runnableIds = array_slice($runnableIds, 0, $limit);
            }
            $tasks = $project->tasks()
                ->planned()
                ->whereIn('id', $runnableIds)
                ->orderBy('target_date')
                ->orderBy('id')
                ->get();
        } else {
            $preview = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemGenerationClassifier::class)
                ->preview($project);

            if ($preview->runCount() <= 0) {
                throw new \InvalidArgumentException(__('seo-content-ai::filament.projects.run_items_empty'));
            }

            // technical_confirm_full_rerun deprecated — whole-project visit allowed; JIT skips unsafe items.
            $runnableIds = $preview->runnableTaskIds();

            if ($runnableIds === []) {
                throw new \InvalidArgumentException(__('seo-content-ai::filament.projects.run_items_empty'));
            }

            if ($limit !== null && $limit > 0) {
                $runnableIds = array_slice($runnableIds, 0, $limit);
            }

            $tasks = $project->tasks()
                ->planned()
                ->whereIn('id', $runnableIds)
                ->orderBy('target_date')
                ->orderBy('id')
                ->get();
        }

        if ($tasks->isEmpty()) {
            throw new \InvalidArgumentException(__('seo-content-ai::filament.projects.run_items_empty'));
        }

        foreach ($tasks as $task) {
            if (! $task instanceof SeoProjectTask) {
                continue;
            }

            if ($lazyBulk) {
                // Run-item pending = not yet visited by bulk. Do NOT mutate task lifecycle.
                $this->runItemService->seedBulkMembership($run, $project, $task);
            } else {
                $this->runItemService->prepareOperation($run, $project, $task);
            }
        }

        $run = $this->runItemService->syncMirrorAndCounters($run, false);

        if ($tasks->count() === 0) {
            return $this->completeRunQueue($run);
        }

        return $run;
    }

    private function pendingAiTasksInBatch(SeoProject $project, ?int $limit): int
    {
        $query = $project->tasks()
            ->where('status', SeoProjectTask::STATUS_PENDING)
            ->planned()
            ->orderBy('target_date')
            ->orderBy('id');

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        return (int) $query->count();
    }

    /**
     * Seed toàn bộ task trong batch vào run.items (pending/manual) để UI không mất hàng giữa chừng.
     *
     * @return list<array<string, mixed>>
     */
    private function seedPlannedItems(SeoProject $project, int $projectSiteId, ?int $limit = null): array
    {
        $query = $project->tasks()
            ->where('status', SeoProjectTask::STATUS_PENDING)
            ->orderBy('target_date')
            ->orderBy('id');

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        return $query
            ->get()
            ->map(fn (SeoProjectTask $task): array => $this->buildPendingItemRow($task))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPendingItemRow(SeoProjectTask $task): array
    {
        return [
            'task_id' => (int) $task->id,
            'type' => (string) $task->type,
            'source_content' => (string) $task->source_content,
            'keyword' => $task->keyword,
            'title' => $task->title,
            'secondary_description' => $task->secondary_description,
            'post_type' => SeoProjectTask::isNewArticleType($task->type)
                ? SeoProjectTask::normalizePostType($task->post_type)
                : null,
            'loai_san_pham' => SeoProjectTask::isNewArticleType($task->type)
                && SeoProjectTask::normalizePostType($task->post_type) === SeoProjectTask::POST_TYPE_PRODUCT
                    ? (string) ($task->loai_san_pham ?? '')
                    : null,
            'gallery_description' => SeoProjectTask::isNewArticleType($task->type)
                && SeoProjectTask::normalizePostType($task->post_type) === SeoProjectTask::POST_TYPE_PRODUCT
                    ? (string) ($task->description ?? '')
                    : null,
            'target_date' => $task->target_date?->format('Y-m-d'),
            'rewrite_mode' => in_array(SeoProjectTask::normalizeType($task->type), [
                SeoProjectTask::TYPE_REWRITE,
                SeoProjectTask::TYPE_IMPROVE,
            ], true)
                ? SeoProjectTask::REWRITE_MODE_CONTENT
                : null,
            'rewrite_notes' => in_array(SeoProjectTask::normalizeType($task->type), [
                SeoProjectTask::TYPE_REWRITE,
                SeoProjectTask::TYPE_IMPROVE,
            ], true)
                ? $task->rewrite_notes
                : null,
            'status' => 'pending',
            'article_id' => null,
            'article_edit_url' => null,
            'message' => '',
            'steps' => [],
        ];
    }

    /**
     * Reconcile JSON mirror từ seo_project_run_items.
     * Không tạo task mới. Không tạo article. Không fuzzy identity.
     */
    public function reconcileMissingCompletedItems(SeoProjectRun $run): SeoProjectRun
    {
        return $this->runItemService->syncMirrorAndCounters($run, false);
    }

    public function completeRunQueue(SeoProjectRun $run): SeoProjectRun
    {
        $run = $this->runItemService->syncMirrorAndCounters($run, true);
        $run->loadMissing('project');

        $project = $run->project;
        if (! $project instanceof SeoProject) {
            app(\Omnichannel\Addons\Agent\Automation\BusinessHook\Support\BusinessHookEmitter::class)
                ->runCompleted($run);

            return $run;
        }

        // Do NOT call SeoProjectRunConsolidationService::maybeConsolidate here.
        // That legacy consolidator relinks historical success rows onto the just-finished
        // keeper run and can overwrite a fresh failed/pending Writing item with an old
        // success snapshot (false-success + polluted counters). Consolidation remains
        // available via explicit repair/CLI paths only.
        $result = $run;
        app(\Omnichannel\Addons\Agent\Automation\BusinessHook\Support\BusinessHookEmitter::class)
            ->runCompleted($result);

        try {
            app(\Omnichannel\Addons\Seo\Services\Notifications\Publishers\GenerationBatchNotificationPublisher::class)
                ->notifyRunCompleted($project, $result, (int) ($result->user_id ?? 0) ?: null);

            $succeeded = (int) ($result->succeeded ?? 0);
            if ($succeeded > 0) {
                $reviewerId = (int) ($project->user_id ?? 0);
                if ($reviewerId > 0) {
                    app(\Omnichannel\Addons\Seo\Services\Notifications\Publishers\ReviewAssignmentNotificationPublisher::class)
                        ->notifyItemsAssigned(
                            $project,
                            $reviewerId,
                            $succeeded,
                            (int) ($result->user_id ?? 0) ?: null,
                        );
                }
            }
        } catch (\Throwable $notificationError) {
            RuntimeLogger::warning('seo.operational_notification.generation_batch_hook_failed', [
                'run_id' => (int) $result->getKey(),
                'error' => $notificationError->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * Đánh dấu run completed + cập nhật counter từ run items, không consolidate.
     */
    public function markRunCompletedQuietly(SeoProjectRun $run): SeoProjectRun
    {
        $run->refresh();

        return $this->runItemService->syncMirrorAndCounters($run, true);
    }

    public function execute(SeoProject $project, SeoProjectRun $run, ?int $limit = null): SeoProjectRun
    {
        @set_time_limit(0);

        $project->loadMissing('site');
        $projectSiteId = (int) ($project->site_id ?? 0);

        $query = $project->tasks()
            ->where('status', SeoProjectTask::STATUS_PENDING)
            ->orderBy('target_date')
            ->orderBy('id');

        if ($limit !== null && $limit > 0) {
            $query->limit($limit);
        }

        $tasks = $query->get();
        $items = [];

        foreach ($tasks as $task) {
            /** @var SeoProjectTask $task */
            $items[] = $this->taskExecution->executeLoadedTask(
                $project,
                $run,
                $task,
                $projectSiteId,
                forceRetry: false,
            )->toLegacyItemRow();
        }

        return $this->finalizeRun($run, $items);
    }

    public function ensureFailedTasksQueued(SeoProjectRun $run): void
    {
        $run->loadMissing('project.site');
        $project = $run->project;
        if (! $project instanceof SeoProject) {
            return;
        }

        // Phase 3A: không tạo task copy. Reset task failed → pending trên task gốc + run item.
        $failedItems = SeoProjectRunItem::query()
            ->where('run_id', (int) $run->id)
            ->where('status', SeoProjectRunItemStatus::Failed->value)
            ->get();

        foreach ($failedItems as $runItem) {
            if (! $runItem instanceof SeoProjectRunItem) {
                continue;
            }

            $taskId = (int) ($runItem->task_id ?? 0);
            if ($taskId <= 0) {
                continue;
            }

            $task = SeoProjectTask::query()
                ->where('project_id', (int) $project->id)
                ->whereKey($taskId)
                ->first();

            if (! $task instanceof SeoProjectTask) {
                continue;
            }

            if ((string) $task->status === SeoProjectTask::STATUS_FAILED) {
                SeoProjectTask::query()->whereKey($taskId)->update([
                    'status' => SeoProjectTask::STATUS_PENDING,
                ]);
            }

            if ((string) $runItem->status === SeoProjectRunItemStatus::Failed->value) {
                $runItem->fill([
                    'status' => SeoProjectRunItemStatus::Pending->value,
                    'error_code' => null,
                    'error_message' => null,
                    'finished_at' => null,
                ]);
                $runItem->save();
            }
        }

        $this->runItemService->mirrorJsonSafely($run);
    }

    /**
     * @return array<string, mixed>
     */
    public function retryTask(SeoProjectRun $run, int $taskId, bool $markCompleted = true, ?int $forcedArticleId = null): array
    {
        // Thin adapter — business execution owns ContentProjectTaskExecutionService.
        return $this->taskExecution->execute(
            $run,
            $taskId,
            markCompleted: $markCompleted,
            forcedArticleId: $forcedArticleId,
            forceRetry: true,
        )->toLegacyItemRow();
    }

    /**
     * @return array<string, mixed>
     */
    public function markTaskFixed(SeoProjectRun $run, int $taskId, ?int $articleId = null): array
    {
        $run->loadMissing('project.site');
        $project = $run->project;
        if (! $project instanceof SeoProject) {
            throw new \InvalidArgumentException('Không tìm thấy dự án của lần run này.');
        }

        $task = SeoProjectTask::query()
            ->where('project_id', (int) $project->id)
            ->whereKey($taskId)
            ->first();

        if (! $task instanceof SeoProjectTask) {
            throw new \InvalidArgumentException('Không tìm thấy hạng mục #'.$taskId.' trong kết quả run.');
        }

        $action = $this->runItemService->resolveAction($task);
        $runItem = $this->runItemService->findByLogicalOperation((int) $run->id, $taskId, $action->value)
            ?? $this->runItemService->prepareOperation($run, $project, $task);

        $resolvedArticleId = $articleId ?: (int) ($runItem->article_id ?? 0) ?: (int) ($task->article_id ?? 0);
        $taskSiteId = (int) ($task->site_id ?? $project->site_id ?? 0);
        $articleQuery = SeoArticle::query()->whereKey($resolvedArticleId);
        if ($taskSiteId > 0) {
            $articleQuery->where('site_id', $taskSiteId);
        }
        $articleExists = $resolvedArticleId > 0 && $articleQuery->exists();

        if (! $articleExists) {
            throw new \InvalidArgumentException('Không tìm thấy bài viết đã sửa để đánh dấu hoàn thành.');
        }

        $this->markTaskCompleted($task, $resolvedArticleId);
        $this->storeArticleRunMeta($resolvedArticleId, $run, $task);

        $this->runItemService->markSuccess(
            $runItem,
            $resolvedArticleId,
            'Đã sửa lỗi thủ công.',
        );

        $this->runItemService->syncMirrorAndCounters($run, false);

        return [
            'task_id' => $taskId,
            'retry_task_id' => $taskId,
            'action' => $action->value,
            'status' => 'success',
            'article_id' => $resolvedArticleId,
            'article_edit_url' => ArticleResource::getUrl('edit', ['record' => $resolvedArticleId], isAbsolute: false),
            'message' => 'Đã sửa lỗi thủ công.',
            'manual_fixed' => true,
            'run_item_id' => (int) $runItem->id,
        ];
    }

    /**
     * Claim → workflow provider → persist for one task.
     * Public only for ContentProjectTaskExecutionService (Phase 1.7).
     * Do not call from UI / Engine / Job directly.
     *
     * @return array<string, mixed>
     */
    public function runTaskPipeline(
        SeoProject $project,
        SeoProjectRun $run,
        SeoProjectTask $task,
        int $projectSiteId,
        bool $forceRetry = false,
    ): array
    {
        return $this->runOneTask($project, $run, $task, $projectSiteId, $forceRetry);
    }

    /**
     * @return array<string, mixed>
     */
    private function runOneTask(
        SeoProject $project,
        SeoProjectRun $run,
        SeoProjectTask $task,
        int $projectSiteId,
        bool $forceRetry = false,
    ): array
    {
        $preservePublished = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectRerunEligibilityGuard::class)
            ->isPublishedLifecycle($task);
        $publishedSnapshot = $preservePublished ? [
            'task_status' => (string) $task->status,
            'publish_queue_status' => (string) ($task->publish_queue_status ?? 'none'),
            'publish_published_at' => $task->publish_published_at,
        ] : null;
        $revision = null;
        if ($preservePublished) {
            $articleId = (int) ($task->article_id ?? 0);
            $article = $articleId > 0 ? SeoArticle::query()->find($articleId) : null;
            if ($article instanceof SeoArticle) {
                $revision = app(SeoArticleRevisionService::class)->captureAfterSave(
                    $article,
                    (string) ($article->title ?? ''),
                    (string) ($article->content ?? ''),
                    [],
                    auth()->id() !== null ? (int) auth()->id() : null,
                    force: true,
                );
            }
        }

        $action = $this->runItemService->resolveAction($task);

        $claim = $this->runItemService->claimForExecution(
            $run,
            (int) $task->id,
            $action,
            forceRetry: $forceRetry,
        );
        $runItem = $claim['run_item'];
        $task = $claim['task'] ?? $task;

        if ($claim['outcome'] === 'already_processing') {
            return [
                'task_id' => (int) ($task?->id ?? 0),
                'retry_task_id' => (int) ($task?->id ?? 0),
                'action' => $action->value,
                'status' => 'pending',
                'message' => (string) ($claim['message'] ?? 'Operation đang processing.'),
                'error_code' => $claim['error_code'],
                'article_id' => $claim['article_id'],
                'steps' => [],
            ];
        }

        if ($claim['outcome'] === 'already_processed' || $claim['outcome'] === 'skipped') {
            $claimArticleId = (int) ($claim['article_id'] ?? 0);
            if ($task instanceof SeoProjectTask
                && $claimArticleId > 0
                && SeoProjectTask::normalizeType((string) $task->type) === SeoProjectTask::TYPE_CREATE
                && ! $this->articleHasGeneratedBody($claimArticleId)
            ) {
                $this->markTaskFailed($task, $claimArticleId, [
                    'run_id' => (int) $run->id,
                    'run_item_id' => (int) $runItem->id,
                    'error_code' => ContentProjectErrorCode::ExternalWorkflowFailed->value,
                ]);
                if ($runItem instanceof SeoProjectRunItem) {
                    $this->runItemService->markFailed(
                        $runItem,
                        ContentProjectErrorCode::ExternalWorkflowFailed,
                        'Existing draft article has no generated content; retry generation.',
                        articleId: $claimArticleId,
                    );
                    $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskFailed, (string) $task->status, SeoProjectTask::STATUS_FAILED, $run, $runItem);

                    return $this->finalizeFailedJson($run, $task, $runItem, [
                        'message' => 'Existing draft article has no generated content; retry generation.',
                        'error_detail' => 'Existing draft article has no generated content; retry generation.',
                        'error_class' => null,
                        'error_trace' => null,
                        'failed_step' => null,
                    ]);
                }
            }

            if ($task instanceof SeoProjectTask && $claimArticleId > 0) {
                $this->markTaskCompleted($task, $claimArticleId);
            }
            $this->runItemService->syncMirrorAndCounters($run, false);
            if ($task instanceof SeoProjectTask && $runItem instanceof SeoProjectRunItem) {
                return app(\Omnichannel\Addons\ContentProjects\Support\ProjectRunItemLegacyJsonPresenter::class)
                    ->present($runItem->fresh() ?? $runItem, $task->fresh() ?? $task);
            }

            return [
                'task_id' => (int) ($task?->id ?? 0),
                'retry_task_id' => (int) ($task?->id ?? 0),
                'status' => 'success',
                'message' => (string) ($claim['message'] ?? 'Already processed.'),
                'article_id' => $claim['article_id'],
                'steps' => [],
            ];
        }

        if ($claim['outcome'] === 'failed' || ! $task instanceof SeoProjectTask || ! $runItem instanceof SeoProjectRunItem) {
            $this->runItemService->syncMirrorAndCounters($run, false);

            return [
                'task_id' => (int) ($task?->id ?? $runItem?->task_id ?? 0),
                'retry_task_id' => (int) ($task?->id ?? $runItem?->task_id ?? 0),
                'status' => 'failed',
                'message' => (string) ($claim['message'] ?? 'Claim failed.'),
                'error_code' => $claim['error_code'],
                'error_detail' => (string) ($claim['message'] ?? ''),
                'article_id' => $claim['article_id'],
                'steps' => [],
            ];
        }

        $taskSiteId = (int) ($task->site_id ?? $projectSiteId);
        if ($taskSiteId <= 0) {
            $this->markTaskFailed($task, null, [
                'run_id' => (int) $run->id,
                'run_item_id' => (int) $runItem->id,
                'error_code' => ContentProjectErrorCode::ExternalWorkflowFailed->value,
            ]);
            $this->runItemService->markFailed(
                $runItem,
                ContentProjectErrorCode::ExternalWorkflowFailed,
                'Item #'.$task->id.' thiếu site_id/domain.',
            );
            $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskFailed, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_FAILED, $run, $runItem);

            return $this->finalizeFailedJson($run, $task, $runItem, $this->errorFormatter->fromPlainDetail(
                'Item #'.$task->id.' thiếu site_id/domain.',
            ));
        }

        // Scope articles by item domain — never require project.site_id for domain-neutral projects.
        $scope = $this->articleScopeForProject($taskSiteId);

        $runSettings = is_array($run->settings) ? $run->settings : [];
        $scopedDefinitions = is_array($runSettings[ScopedPromptDefinitionResolver::SNAPSHOT_KEY] ?? null)
            ? $runSettings[ScopedPromptDefinitionResolver::SNAPSHOT_KEY]
            : null;
        if ($scopedDefinitions !== null && (int) ($task->article_id ?? 0) > 0) {
            throw new \RuntimeException(
                'Scoped Prompt Definition runs require an isolated project item without an existing Article.',
            );
        }
        $fromStepRaw = $runSettings['rerun_from_step'] ?? null;
        $fromStep = \Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep::tryFromMixed($fromStepRaw);
        $includeDownstream = (bool) ($runSettings['rerun_include_downstream'] ?? false);
        $cleanRestart = $fromStep === null || (bool) ($runSettings['rerun'] ?? false);
        $freshKeywordOverride = trim((string) ($runSettings['generation_keyword_override'] ?? ''));
        $isFreshKeywordRestart = \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectFreshKeywordRestart::isRunSettings($runSettings)
            && $freshKeywordOverride !== '';

        try {
            if ($isFreshKeywordRestart) {
                $context = $this->inputResolver->resolveFreshKeywordRestartForProjectTask(
                    $task,
                    $freshKeywordOverride,
                    $scope,
                );
            } else {
                $context = $this->inputResolver->resolveForProjectTask(
                    $task,
                    $scope,
                    cleanRestart: $cleanRestart,
                );

                if ($cleanRestart && $fromStep === null && (bool) ($runSettings['rerun'] ?? false)) {
                    $variables = $context->variables;
                    $variables['rerun_scope'] = 'full';
                    $variables['force_ai_regenerate'] = 'true';
                    $context = $context->withVariables($variables);
                }
            }

            try {
                $context = app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectRewriteKeywordCanonicalizer::class)
                    ->canonicalize($task, $context);
                $type = SeoProjectTask::normalizeType((string) ($task->type ?? ''));
                $context = $context->withVariables(
                    \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder::stamp(
                        $context->variables,
                        $type,
                        $task,
                    ),
                );
            } catch (\RuntimeException $exception) {
                if ($exception->getMessage() === \Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectRewriteKeywordCanonicalizer::ERROR_MESSAGE) {
                    $this->markTaskFailed($task, null, [
                        'run_id' => (int) $run->id,
                        'run_item_id' => (int) $runItem->id,
                        'error_code' => ContentProjectErrorCode::ExternalWorkflowFailed->value,
                    ]);
                    $this->runItemService->markFailed(
                        $runItem,
                        ContentProjectErrorCode::ExternalWorkflowFailed,
                        $exception->getMessage(),
                    );
                    $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskFailed, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_FAILED, $run, $runItem);

                    return $this->finalizeFailedJson($run, $task, $runItem, $this->errorFormatter->fromPlainDetail(
                        $exception->getMessage(),
                    ));
                }

                throw $exception;
            }

            Log::info('seo.project_run.task.start', [
                'run_id' => (int) $run->id,
                'task_id' => (int) $task->id,
                'task_type' => (string) $task->type,
                'article_id' => (int) ($task->article_id ?? 0),
                'run_item_id' => (int) $runItem->id,
                'attempt' => (int) $runItem->attempt,
                'rerun_from_step' => $fromStep?->value,
            ]);

            // Stamp run/attempt into workflow variables BEFORE AI so PromptResults link into this run.
            $costPolicy = (string) ($runSettings[\Omnichannel\Addons\AiPrompt\Support\AiCostPolicy::SETTING_KEY] ?? 'default');
            $aiGenMode = (string) ($runSettings['ai_generation_mode'] ?? match ($costPolicy) {
                'free_only' => 'free_only',
                'auto_cost' => 'auto_cost',
                default => 'normal',
            });
            $itemGenMode = (string) ($task->generation_mode_override ?? $runSettings['_item_generation_mode'] ?? match ($costPolicy) {
                'free_only' => 'free_only',
                'auto_cost' => '',
                default => 'paid_preferred',
            });

            $runVariables = [
                'run_id' => (string) (int) $run->id,
                'project_run_id' => (string) (int) $run->id,
                'run_item_id' => (string) (int) $runItem->id,
                'project_task_id' => (string) (int) $task->id,
                '_seo_project_task_id' => (string) (int) $task->id,
                'task_id' => (string) (int) $task->id,
                'attempt' => (string) (int) ($runItem->attempt ?? 1),
                'project_id' => (string) (int) ($task->project_id ?? $run->project_id ?? 0),
                'ai_cost_policy' => $costPolicy,
                'ai_generation_mode' => $aiGenMode,
                '_item_generation_mode' => $itemGenMode,
            ];
            if ($scopedDefinitions !== null) {
                $runVariables[ScopedPromptDefinitionResolver::SNAPSHOT_KEY] = $scopedDefinitions;
            }
            $context = $context->withVariables(array_merge($context->variables, $runVariables));
            $context = $this->bindPartialSplitResumeState($context, $runSettings, $fromStep);
            if ((int) ($task->article_id ?? 0) > 0) {
                $this->storeArticleRunMeta((int) $task->article_id, $run, $task);
            }

            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent((int) ($task->article_id ?? 0), 'content_project_run');

            if ($fromStep instanceof \Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep) {
                $result = $this->articleRunner->runRerunFromStepForContext(
                    $context,
                    $taskSiteId,
                    $fromStep,
                    $includeDownstream,
                );
            } else {
                $result = $this->articleRunner->runPublishWorkflowForContext($context, $taskSiteId);
            }
            $result = $this->guardRewriteSuccessRequiresWriting($task, $result);
            $steps = is_array($result['steps'] ?? null) ? $result['steps'] : [];
            $stepStats = $this->summarizeStepStats($steps);
            $ranAt = now();

            if (\Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::isPausedResult($result)) {
                $articleId = (int) ($result['article_id'] ?? 0);
                if ($articleId <= 0) {
                    $articleId = (int) ($task->article_id ?? 0);
                }
                if ($articleId > 0) {
                    $this->runItemService->bindArticleAfterExternal(
                        $task,
                        $runItem,
                        $articleId,
                        (int) $run->id,
                        created: false,
                    );
                    $task->refresh();
                }

                $message = (string) ($result['message'] ?? 'Waiting for review');
                $this->runItemService->markPaused(
                    $runItem,
                    $message,
                    $articleId > 0 ? $articleId : null,
                    [
                        ...$this->buildWorkflowOutputSnapshot($steps),
                        'pause_reason' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::PAUSE_REASON,
                        'awaiting_review' => true,
                        'outline_checkpoint_hash' => $result['outline_checkpoint_hash'] ?? null,
                    ],
                );

                // Ensure pause fields survive even if CreateArticles path lacked a project task id.
                \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::markWaitingReview($task);

                $this->runItemService->syncMirrorAndCounters($run, false);
                $freshItem = $runItem->fresh() ?? $runItem;

                return app(\Omnichannel\Addons\ContentProjects\Support\ProjectRunItemLegacyJsonPresenter::class)
                    ->present($freshItem, $task->fresh() ?? $task, [
                        'step_stats' => $stepStats,
                        'awaiting_review' => true,
                        'pause_reason' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::PAUSE_REASON,
                    ]);
            }

            if ($result['success']) {
                $persistStatus = strtolower(trim((string) ($result['persist_status'] ?? '')));
                // AI Writing persist bumps articles.updated_at. Comparing the pre-dispatch
                // snapshot after a successful applied write is a false "human edit" conflict.
                $humanConflict = $persistStatus === 'applied'
                    ? null
                    : $this->rewriteHumanEditConflictMessage($run, $task);
                if ($humanConflict !== null) {
                    $this->runItemService->markSkipped(
                        $runItem,
                        $humanConflict,
                        (int) ($task->article_id ?? 0) ?: null,
                    );
                    // Do not mark task failed/completed — preserve human lifecycle.
                    return [
                        'task_id' => (int) $task->id,
                        'retry_task_id' => (int) $task->id,
                        'status' => 'skipped',
                        'message' => $humanConflict,
                        'error_code' => 'rewrite_human_edit_conflict',
                        'article_id' => (int) ($task->article_id ?? 0) ?: null,
                        'steps' => $steps,
                    ];
                }

                $articleId = (int) ($result['article_id'] ?? 0);

                if ($articleId > 0) {
                    $bind = $this->runItemService->bindArticleAfterExternal(
                        $task,
                        $runItem,
                        $articleId,
                        (int) $run->id,
                        created: true,
                    );
                    $task->refresh();
                    $runItem->refresh();

                    if (! $bind['ok']) {
                        $errorCode = ContentProjectErrorCode::tryFrom((string) $bind['error_code'])
                            ?? ContentProjectErrorCode::ArticleRelationConflict;
                        if ($preservePublished) {
                            $this->restorePublishedLifecycle($task, $publishedSnapshot, $revision);
                        }
                        $this->markTaskFailed($task, (int) ($task->article_id ?? 0) ?: null, [
                            'run_id' => (int) $run->id,
                            'run_item_id' => (int) $runItem->id,
                            'error_code' => $errorCode->value,
                        ]);
                        $this->runItemService->markFailed(
                            $runItem,
                            $errorCode,
                            (string) $bind['message'],
                            articleId: $articleId,
                        );
                        $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskFailed, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_FAILED, $run, $runItem);

                        return $this->finalizeFailedJson($run, $task, $runItem, [
                            'message' => (string) $bind['message'],
                            'error_detail' => (string) $bind['message'],
                            'error_class' => null,
                            'error_trace' => null,
                            'failed_step' => null,
                        ]);
                    }
                }

                $message = $this->formatRunResultMessage((string) $result['message'], $ranAt, $stepStats);
                $isIgnoredStale = $persistStatus === 'ignored_stale';
                $lengthWarning = $this->lengthWarningFromWorkflowResult($result);
                if ($lengthWarning !== null && ! $isIgnoredStale) {
                    $message = $lengthWarning['warning_message'];
                }

                // ignored_stale: terminal, retain history, ZERO ancillary post-run mutations that
                // could overwrite newer manual content (focus/FAQ/meta via postRunPipeline).
                if (
                    ! $isIgnoredStale
                    && $articleId > 0
                    && SeoProjectTask::normalizeType($task->type) !== SeoProjectTask::TYPE_IMPROVE
                ) {
                    $article = SeoArticle::query()->find($articleId);
                    if ($article instanceof SeoArticle) {
                        $pipelineResult = $this->postRunPipeline->apply($task, $run, $article, $runItem);
                        $message = rtrim($message, '.').($pipelineResult['message_suffix'] ?? '');
                    }
                }

                if ($isIgnoredStale) {
                    $message = trim((string) ($result['message'] ?? '')) !== ''
                        ? (string) $result['message']
                        : 'Bỏ qua kết quả AI cũ — bài đã thay đổi sau khi sinh.';
                }

                if ($preservePublished) {
                    $this->restorePublishedLifecycle($task, $publishedSnapshot, null);
                    if (! $isIgnoredStale) {
                        $this->markPublishedRerunDirty($task, $articleId > 0 ? $articleId : (int) ($task->article_id ?? 0));
                    }
                }

                if ($isFreshKeywordRestart && ! $isIgnoredStale) {
                    \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectFreshKeywordRestart::commitCanonicalKeyword(
                        $task,
                        $freshKeywordOverride,
                        $articleId > 0 ? $articleId : (int) ($task->article_id ?? 0),
                    );
                    $task->refresh();
                }

                $this->markTaskCompleted($task, $articleId > 0 ? $articleId : (int) ($task->article_id ?? 0));

                $this->runItemService->markSuccess(
                    $runItem,
                    $articleId > 0 ? $articleId : null,
                    $message,
                    [
                        ...$this->buildWorkflowOutputSnapshot($steps),
                        'persist_status' => $persistStatus !== '' ? $persistStatus : 'applied',
                        ...($lengthWarning ?? []),
                    ],
                );

                $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskCompleted, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_COMPLETED, $run, $runItem);

                $readiness = null;
                if ($articleId > 0) {
                    try {
                        $this->storeArticleRunMeta($articleId, $run, $task);
                        $this->promptResultLinks->linkFromWorkflowSteps(
                            steps: $steps,
                            articleId: $articleId,
                            runId: (int) $run->id,
                            taskId: (int) $task->id,
                        );
                        $article = SeoArticle::query()->find($articleId);
                        if ($article instanceof SeoArticle) {
                            $readiness = $this->editorReadiness->queueAfterWorkflowRun($article, (int) $run->id);
                        }
                    } catch (\Throwable $sideEffectException) {
                        Log::warning('seo.project_run.task.post_success_side_effect', [
                            'run_id' => (int) $run->id,
                            'task_id' => (int) $task->id,
                            'article_id' => $articleId,
                            'error' => $sideEffectException->getMessage(),
                        ]);
                    }
                    if (! $isIgnoredStale) {
                        $this->recordRelease($articleId, $run, $task);
                    }
                }

                $this->runItemService->syncMirrorAndCounters($run, false);
                $freshItem = $runItem->fresh() ?? $runItem;
                $row = app(\Omnichannel\Addons\ContentProjects\Support\ProjectRunItemLegacyJsonPresenter::class)
                    ->present($freshItem, $task->fresh() ?? $task, [
                        'step_stats' => $stepStats,
                    ]);

                if ($readiness !== null) {
                    $row['article_editor_ready'] = $readiness->isReady;
                    $row['article_editor_preparing_message'] = $this->editorReadiness->userMessage($readiness);
                }

                return $row;
            }

            $failedArticleId = (int) ($result['article_id'] ?? 0);
            if ($failedArticleId <= 0) {
                $failedArticleId = (int) ($task->article_id ?? 0);
            }
            if ($failedArticleId > 0) {
                $this->runItemService->bindArticleAfterExternal(
                    $task,
                    $runItem,
                    $failedArticleId,
                    (int) $run->id,
                    created: false,
                );
                $task->refresh();
            }

            if ($preservePublished) {
                $this->restorePublishedLifecycle($task, $publishedSnapshot, $revision);
            }
            $this->markTaskFailed($task, $failedArticleId > 0 ? $failedArticleId : null, [
                'run_id' => (int) $run->id,
                'run_item_id' => (int) $runItem->id,
                'error_code' => ContentProjectErrorCode::ExternalWorkflowFailed->value,
            ]);
            $failedStep = is_array($result['failed_step'] ?? null) ? $result['failed_step'] : null;
            $error = $this->errorFormatter->fromWorkflowFailure((string) $result['message'], $failedStep);

            $this->runItemService->markFailed(
                $runItem,
                ContentProjectErrorCode::ExternalWorkflowFailed,
                $error['error_detail'] ?? $error['message'],
                $error['message'],
                $this->buildWorkflowOutputSnapshot($steps),
                $failedArticleId > 0 ? $failedArticleId : null,
            );
            $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskFailed, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_FAILED, $run, $runItem);

            try {
                if (is_array($failedStep)) {
                    $enriched = $failedStep;
                    foreach ($this->promptSteps($steps) as $stepRow) {
                        if (! is_array($stepRow) || (string) ($stepRow['status'] ?? '') !== 'failed') {
                            continue;
                        }
                        foreach (['failure_category', 'prompt_id', 'hook', 'hook_key', 'error_code'] as $key) {
                            if (! isset($enriched[$key]) && isset($stepRow[$key])) {
                                $enriched[$key] = $stepRow[$key];
                            }
                        }
                        break;
                    }
                    app(\Omnichannel\Addons\Seo\Services\Notifications\Publishers\PromptContractNotificationPublisher::class)
                        ->notifyFromFailedStep(
                            $project,
                            $enriched,
                            (int) $run->id,
                            (int) $task->id,
                        );
                }
            } catch (\Throwable $notificationError) {
                RuntimeLogger::warning('seo.operational_notification.prompt_contract_hook_failed', [
                    'run_id' => (int) $run->id,
                    'task_id' => (int) $task->id,
                    'error' => $notificationError->getMessage(),
                ]);
            }

            if ($failedArticleId > 0) {
                $this->storeArticleRunMeta($failedArticleId, $run, $task);
                $this->promptResultLinks->linkFromWorkflowSteps(
                    steps: $steps,
                    articleId: $failedArticleId,
                    runId: (int) $run->id,
                    taskId: (int) $task->id,
                    source: 'workflow_run_failed',
                );
            }

            return $this->finalizeFailedJson($run, $task, $runItem, $error, $stepStats);
        } catch (\Throwable $exception) {
            Log::error('seo.project_run.task.exception', [
                'run_id' => (int) $run->id,
                'task_id' => (int) $task->id,
                'error' => $exception->getMessage(),
                'class' => $exception::class,
            ]);

            $keptArticleId = (int) ($task->article_id ?? 0);
            if ($preservePublished) {
                $this->restorePublishedLifecycle($task, $publishedSnapshot, $revision);
            }
            $this->markTaskFailed($task, $keptArticleId > 0 ? $keptArticleId : null, [
                'run_id' => (int) $run->id,
                'run_item_id' => (int) $runItem->id,
                'error_code' => ContentProjectErrorCode::ExternalWorkflowFailed->value,
            ]);
            $error = $this->errorFormatter->fromThrowable($exception);
            $this->runItemService->markFailed(
                $runItem,
                ContentProjectErrorCode::ExternalWorkflowFailed,
                $error['error_detail'] ?? $error['message'],
                $error['message'],
                articleId: $keptArticleId > 0 ? $keptArticleId : null,
            );
            $this->safeTaskEvent($task, SeoProjectTaskEventType::TaskFailed, SeoProjectTask::STATUS_WRITING, SeoProjectTask::STATUS_FAILED, $run, $runItem);

            return $this->finalizeFailedJson($run, $task, $runItem, $error);
        }
    }

    /**
     * @deprecated Phase 3A — không tạo task copy. Trả về task gốc.
     */
    private function enqueueFailedTaskOnce(SeoProject $project, SeoProjectTask $failedTask): int
    {
        if ((string) $failedTask->status === SeoProjectTask::STATUS_FAILED) {
            SeoProjectTask::query()->whereKey((int) $failedTask->id)->update([
                'status' => SeoProjectTask::STATUS_PENDING,
            ]);
        }

        return (int) $failedTask->id;
    }

    /**
     * @deprecated Phase 3A — không reconstruct task từ JSON.
     *
     * @param  array<string, mixed>  $item
     */
    private function createRetryTaskFromItem(SeoProject $project, array $item): SeoProjectTask
    {
        $taskId = (int) ($item['task_id'] ?? 0);
        $task = $taskId > 0
            ? SeoProjectTask::query()
                ->where('project_id', (int) $project->id)
                ->whereKey($taskId)
                ->first()
            : null;

        if ($task instanceof SeoProjectTask) {
            return $task;
        }

        throw new \InvalidArgumentException(
            ContentProjectErrorCode::TaskNotFound->value.': không reconstruct task từ JSON.',
        );
    }

    /**
     * @param  array<string, mixed>  $error
     * @param  array<string, mixed>|null  $stepStats
     * @return array<string, mixed>
     */
    private function finalizeFailedJson(
        SeoProjectRun $run,
        SeoProjectTask $task,
        SeoProjectRunItem $runItem,
        array $error,
        ?array $stepStats = null,
    ): array {
        $this->runItemService->syncMirrorAndCounters($run, false);
        $row = app(\Omnichannel\Addons\ContentProjects\Support\ProjectRunItemLegacyJsonPresenter::class)
            ->present($runItem->fresh() ?? $runItem, $task->fresh() ?? $task);
        $row['retry_task_id'] = (int) $task->id;
        $row['error_detail'] = $error['error_detail'] ?? ($error['message'] ?? '');
        if ($stepStats !== null) {
            $row['step_stats'] = $stepStats;
        }

        return $row;
    }

    private function safeTaskEvent(
        SeoProjectTask $task,
        SeoProjectTaskEventType $event,
        ?string $from,
        ?string $to,
        SeoProjectRun $run,
        SeoProjectRunItem $runItem,
    ): void {
        try {
            $this->eventRecorder->record(
                task: $task,
                event: $event,
                fromStatus: $from,
                toStatus: $to,
                payload: [
                    'run_item_id' => (int) $runItem->id,
                    'action' => (string) $runItem->action,
                    'attempt' => (int) $runItem->attempt,
                    'article_id' => $runItem->article_id,
                    'error_code' => $runItem->error_code,
                ],
                runId: (int) $run->id,
                createdBy: auth()->id() !== null ? (int) auth()->id() : null,
            );
        } catch (\Throwable $exception) {
            Log::warning('seo.project_run.event_failed', [
                'task_id' => (int) $task->id,
                'event' => $event->value,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function matchingTaskQuery(SeoProject $project, array $item): HasMany
    {
        $type = (string) ($item['type'] ?? SeoProjectTask::TYPE_CREATE);
        $source = trim((string) ($item['source_content'] ?? ''));

        $query = $project->tasks()
            ->where('type', $type)
            ->where('source_content', $source);

        if (SeoProjectTask::isNewArticleType($type)) {
            $query->where(
                'post_type',
                SeoProjectTask::normalizePostType($item['post_type'] ?? null),
            );
        }

        return $query;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function finalizeRun(SeoProjectRun $run, array $items): SeoProjectRun
    {
        return $this->persistRunItems($run, $items, true);
    }

    /**
     * Dual-write: counters từ run items; JSON mirror sau (compatibility).
     * $items chỉ còn dùng làm hint merge legacy — nguồn chuẩn là seo_project_run_items.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function persistRunItems(SeoProjectRun $run, array $items, bool $markCompleted): SeoProjectRun
    {
        // Prefer structured table; ignore incoming JSON as source of truth.
        unset($items);

        return $this->runItemService->syncMirrorAndCounters($run, $markCompleted);
    }

    /**
     * @param  list<array<string, mixed>>  $dbItems
     * @param  list<array<string, mixed>>  $incoming
     * @return list<array<string, mixed>>
     */
    private function mergeRunItemsByTaskId(array $dbItems, array $incoming): array
    {
        /** @var array<int, array<string, mixed>> $byTaskId */
        $byTaskId = [];
        /** @var list<int|array<string, mixed>> $order */
        $order = [];
        /** @var array<int, true> $seenTaskIds */
        $seenTaskIds = [];

        foreach (array_merge($dbItems, $incoming) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $taskId = (int) ($item['task_id'] ?? 0);
            if ($taskId <= 0) {
                $order[] = $item;
                continue;
            }

            if (! isset($seenTaskIds[$taskId])) {
                $seenTaskIds[$taskId] = true;
                $order[] = $taskId;
                $byTaskId[$taskId] = $item;
                continue;
            }

            $byTaskId[$taskId] = $this->preferRicherRunItem($byTaskId[$taskId], $item);
        }

        $merged = [];
        foreach ($order as $entry) {
            if (is_int($entry)) {
                $merged[] = $byTaskId[$entry];
                continue;
            }
            $merged[] = $entry;
        }

        return array_values($merged);
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function preferRicherRunItem(array $a, array $b): array
    {
        $score = static function (array $item): int {
            return match ((string) ($item['status'] ?? '')) {
                'success' => 300,
                'failed' => 200,
                'manual' => 100,
                'pending' => 50,
                default => 0,
            };
        };

        if ($score($b) !== $score($a)) {
            return $score($b) > $score($a) ? $b : $a;
        }

        // Cùng rank: ưu tiên bản có article_id / message mới hơn.
        $aArticle = (int) ($a['article_id'] ?? 0);
        $bArticle = (int) ($b['article_id'] ?? 0);
        if ($bArticle > 0 && $aArticle <= 0) {
            return $b;
        }
        if ($aArticle > 0 && $bArticle <= 0) {
            return $a;
        }

        return $b;
    }

    /**
     * @return null|callable(Builder): void
     */
    private function articleScopeForProject(int $projectSiteId): ?callable
    {
        return function (Builder $builder) use ($projectSiteId): void {
            if (SeoAccessControl::shouldScopeToAccountOwner()) {
                SeoAccessControl::applyAccessibleSiteScope($builder);
            }

            if ($projectSiteId > 0) {
                $builder->where('site_id', $projectSiteId);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildImproveManualItemRow(SeoProjectTask $task, int $projectSiteId): array
    {
        $taskSiteId = (int) ($task->site_id ?? $projectSiteId);
        $articleId = $this->resolveArticleIdForTask($task, $taskSiteId > 0 ? $taskSiteId : $projectSiteId);
        $message = $articleId > 0
            ? __('seo-content-ai::filament.projects.run_item_manual_hint')
            : __('seo-content-ai::filament.projects.run_item_manual_no_article');

        return [
            'task_id' => (int) $task->id,
            'type' => SeoProjectTask::TYPE_IMPROVE,
            'source_content' => (string) $task->source_content,
            'post_type' => null,
            'loai_san_pham' => null,
            'gallery_description' => null,
            'target_date' => $task->target_date?->format('Y-m-d'),
            'status' => 'manual',
            'article_id' => $articleId > 0 ? $articleId : null,
            'article_edit_url' => $articleId > 0
                ? ArticleResource::getUrl('edit', ['record' => $articleId], isAbsolute: false)
                : null,
            'message' => $message,
            'steps' => [],
        ];
    }

    private function resolveArticleIdForTask(SeoProjectTask $task, int $siteId): int
    {
        $articleId = (int) ($task->article_id ?? 0);
        if ($articleId > 0) {
            return $articleId;
        }

        $title = trim((string) $task->source_content);
        if ($title === '') {
            return 0;
        }

        $scope = $this->articleScopeForProject($siteId);
        $query = SeoArticle::query();
        if (is_callable($scope)) {
            $scope($query);
        }

        $resolved = (int) ($query
            ->where('title', $title)
            ->orderByDesc('id')
            ->value('id') ?? 0);

        return $resolved > 0 ? $resolved : 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildItemRow(
        SeoProjectTask $task,
        bool $success,
        ?int $articleId,
        string $message,
        array $steps = [],
        mixed $ranAt = null,
    ): array {
        $lastRunAt = $ranAt instanceof \DateTimeInterface
            ? $ranAt->format('Y-m-d H:i:s')
            : (is_string($ranAt) && trim($ranAt) !== '' ? trim($ranAt) : now()->format('Y-m-d H:i:s'));

        return [
            'task_id' => (int) $task->id,
            'type' => (string) $task->type,
            'source_content' => (string) $task->source_content,
            'post_type' => SeoProjectTask::isNewArticleType($task->type)
                ? SeoProjectTask::normalizePostType($task->post_type)
                : null,
            'loai_san_pham' => SeoProjectTask::isNewArticleType($task->type)
                && SeoProjectTask::normalizePostType($task->post_type) === SeoProjectTask::POST_TYPE_PRODUCT
                    ? (string) ($task->loai_san_pham ?? '')
                    : null,
            'gallery_description' => SeoProjectTask::isNewArticleType($task->type)
                && SeoProjectTask::normalizePostType($task->post_type) === SeoProjectTask::POST_TYPE_PRODUCT
                    ? (string) ($task->description ?? '')
                    : null,
            'target_date' => $task->target_date?->format('Y-m-d'),
            'last_run_at' => $lastRunAt,
            'status' => $success ? 'success' : 'failed',
            'article_id' => $articleId,
            'article_edit_url' => $articleId > 0 && $this->editorReadiness->isReady($articleId)
                ? ArticleResource::getUrl('edit', ['record' => $articleId], isAbsolute: false)
                : null,
            'article_editor_ready' => $articleId > 0 ? $this->editorReadiness->isReady($articleId) : true,
            'message' => $message,
            'steps' => $steps,
        ];
    }

    /**
     * @param  array{
     *     message: string,
     *     error_detail: string,
     *     error_class: ?string,
     *     error_trace: ?string,
     *     failed_step: ?array{title: string, prompt_name: string, message: string}
     * }  $error
     * @return array<string, mixed>
     */
    private function buildFailedItemRow(
        SeoProjectTask $task,
        ?int $articleId,
        array $error,
        array $steps = [],
        mixed $ranAt = null,
    ): array {
        $row = $this->buildItemRow($task, false, $articleId, $error['message'], $steps, $ranAt);

        $row['error_detail'] = $error['error_detail'];

        if (filled($error['error_class'] ?? null)) {
            $row['error_class'] = $error['error_class'];
        }

        if (filled($error['error_trace'] ?? null)) {
            $row['error_trace'] = $error['error_trace'];
        }

        if (is_array($error['failed_step'] ?? null)) {
            $row['failed_step'] = $error['failed_step'];
        }

        return $row;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{completed: int, skipped: int, failed: int, total: int}
     */
    private function summarizeStepStats(array $steps): array
    {
        $completed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $status = (string) ($step['status'] ?? '');
            match ($status) {
                'completed' => $completed++,
                'skipped' => $skipped++,
                'failed' => $failed++,
                default => null,
            };
        }

        return [
            'completed' => $completed,
            'skipped' => $skipped,
            'failed' => $failed,
            'total' => $completed + $skipped + $failed,
        ];
    }

    /**
     * @param  array{completed: int, skipped: int, failed: int, total: int}  $stepStats
     */
    private function formatRunResultMessage(string $baseMessage, \DateTimeInterface $ranAt, array $stepStats): string
    {
        $base = trim($baseMessage);
        if ($base === '') {
            $base = 'Đã chạy quy trình và tạo/cập nhật bài.';
        }

        return sprintf(
            '%s · Chạy lúc %s · AI xong %d / bỏ qua %d / lỗi %d.',
            $base,
            $ranAt->format('d/m/Y H:i:s'),
            (int) ($stepStats['completed'] ?? 0),
            (int) ($stepStats['skipped'] ?? 0),
            (int) ($stepStats['failed'] ?? 0),
        );
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array{
     *     warning_code: string,
     *     warning_message: string,
     *     actual_words: int,
     *     target_words: int,
     *     hard_floor_words: int,
     *     length_validation_result: string,
     *     outcome: string
     * }|null
     */
    private function lengthWarningFromWorkflowResult(array $result): ?array
    {
        $length = is_array($result['length_validation'] ?? null) ? $result['length_validation'] : $result;
        if (! \Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator::isWarningResult($length)) {
            return null;
        }

        $actual = (int) ($length['actual_words'] ?? $length['actual_word_count'] ?? 0);
        $target = (int) ($length['target_words'] ?? $length['target_article_length'] ?? 0);
        $floor = (int) ($length['hard_floor_words'] ?? $length['minimum_acceptable_words'] ?? 0);
        $message = trim((string) ($length['warning_message'] ?? $result['warning_message'] ?? ''));
        if ($message === '') {
            $message = \Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator::warningMessage($actual, $target);
        }

        return [
            'warning_code' => (string) ($length['warning_code'] ?? \Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator::WARNING_BELOW_TARGET),
            'warning_message' => $message,
            'actual_words' => $actual,
            'target_words' => $target,
            'hard_floor_words' => $floor,
            'length_validation_result' => (string) ($length['length_validation_result'] ?? \Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator::RESULT_ACCEPTED_WITH_WARNING),
            'outcome' => (string) ($length['outcome'] ?? \Omnichannel\Addons\Content\Support\ArticleGenerationLengthValidator::OUTCOME_SUCCESS_WITH_WARNING),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function promptSteps(mixed $steps): array
    {
        if (! is_array($steps)) {
            return [];
        }

        return collect($steps)
            ->filter(fn (mixed $step): bool => is_array($step) && ($step['type'] ?? '') === 'prompt')
            ->values()
            ->all();
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array{steps: list<array<string, mixed>>, execution_trace: list<array<string, mixed>>, step_stats: array{completed: int, skipped: int, failed: int, total: int}}
     */
    private function buildWorkflowOutputSnapshot(array $steps): array
    {
        return [
            'steps' => $this->promptSteps($steps),
            'execution_trace' => WorkflowExecutionTrace::fromSteps($steps),
            'step_stats' => $this->summarizeStepStats($steps),
        ];
    }

    private function markTaskWriting(SeoProjectTask $task): void
    {
        $existingArticleId = (int) ($task->article_id ?? 0);

        $this->persistTaskState(
            $task,
            SeoProjectTask::STATUS_WRITING,
            $existingArticleId > 0 ? $existingArticleId : null,
        );
    }

    /**
     * Keep WordPress publish evidence after rerun. Never restore generation task_status —
     * that made Published+Pending look like a silent no-op.
     *
     * @param  array{task_status: string, publish_queue_status: string, publish_published_at: mixed}|null  $snapshot
     */
    private function restorePublishedLifecycle(
        SeoProjectTask $task,
        ?array $snapshot,
        ?\Omnichannel\Addons\Content\Models\SeoArticleRevision $revision,
    ): void {
        if ($revision instanceof \Omnichannel\Addons\Content\Models\SeoArticleRevision) {
            $articleId = (int) ($task->article_id ?? 0);
            $article = $articleId > 0 ? SeoArticle::query()->find($articleId) : null;
            if ($article instanceof SeoArticle) {
                app(SeoArticleRevisionService::class)->restoreRevisionToArticle($article, $revision);
            }
        }

        if ($snapshot === null) {
            return;
        }

        $publishedAt = $snapshot['publish_published_at'] ?? null;
        if ($publishedAt === null || $publishedAt === '') {
            return;
        }

        SeoProjectTask::query()->whereKey((int) $task->id)->update([
            'publish_published_at' => $publishedAt,
        ]);
        $task->refresh();
    }

    private function markPublishedRerunDirty(SeoProjectTask $task, int $articleId): void
    {
        unset($task);
        if ($articleId <= 0) {
            return;
        }

        $article = SeoArticle::query()->find($articleId);
        if (! $article instanceof SeoArticle) {
            return;
        }

        app(\Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService::class)
            ->markLocalEditPending($article);
    }

    private function markTaskFailed(SeoProjectTask $task, ?int $articleId = null, array $failureContext = []): void
    {
        $wasAlreadyFailed = (string) ($task->status ?? '') === SeoProjectTask::STATUS_FAILED;
        $resolvedArticleId = $articleId !== null && $articleId > 0
            ? $articleId
            : (((int) ($task->article_id ?? 0) > 0) ? (int) $task->article_id : null);

        $this->persistTaskState($task, SeoProjectTask::STATUS_FAILED, $resolvedArticleId);

        if ($wasAlreadyFailed) {
            return;
        }

        $payloadContext = array_filter([
            'run_id' => (int) ($failureContext['run_id'] ?? 0) ?: null,
            'run_item_id' => (int) ($failureContext['run_item_id'] ?? 0) ?: null,
            'error_code' => trim((string) ($failureContext['error_code'] ?? '')) !== ''
                ? (string) $failureContext['error_code']
                : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== 0);

        app(\Omnichannel\Addons\Agent\Automation\BusinessHook\Support\BusinessHookEmitter::class)
            ->taskFailed($task->fresh() ?? $task, $payloadContext);
    }

    private function markTaskCompleted(SeoProjectTask $task, int $articleId): void
    {
        $task->loadMissing('project');
        $this->taskArticleBinder->markCompleted(
            $task,
            $articleId,
            auth()->id() !== null ? (int) auth()->id() : null,
            (int) ($task->site_id ?? $task->project?->site_id ?? 0),
            'content_project_run',
        );
    }

    private function articleHasGeneratedBody(int $articleId): bool
    {
        if ($articleId <= 0) {
            return false;
        }

        $article = SeoArticle::query()->find($articleId);
        if (! $article instanceof SeoArticle) {
            return false;
        }

        $body = (string) ($article->getAttribute('body') ?? $article->getAttribute('content') ?? '');

        return trim($body) !== '';
    }

    private function persistTaskState(SeoProjectTask $task, string $status, ?int $articleId): void
    {
        $payload = [
            'status' => $status,
            'article_id' => $articleId,
        ];

        if ($articleId !== null && $articleId > 0 && $task->connected_at === null) {
            $payload['connected_at'] = now();
        }

        if ($status === SeoProjectTask::STATUS_COMPLETED && $task->completed_at === null) {
            $payload['completed_at'] = now();
        }

        SeoProjectTask::query()->whereKey($task->id)->update($payload);

        $task->refresh();
    }

    private function releaseArticleLinkFromOtherTasks(int $articleId, int $keepTaskId): void
    {
        if ($articleId <= 0) {
            return;
        }

        SeoProjectTask::query()
            ->where('article_id', $articleId)
            ->whereKeyNot($keepTaskId)
            ->update(['article_id' => null]);
    }

    /**
     * Resume partial SPLIT: inject prior sectioned_free_state so completed sections are reused.
     * Explicit «Chạy lại từ Viết bài» must NOT set resume_partial_split.
     *
     * @param  array<string, mixed>  $runSettings
     */
    private function bindPartialSplitResumeState(
        \Omnichannel\Addons\ContentProjects\Support\TaskTestContext $context,
        array $runSettings,
        ?\Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep $fromStep,
    ): \Omnichannel\Addons\ContentProjects\Support\TaskTestContext {
        if (empty($runSettings['resume_partial_split'])) {
            return $context;
        }
        if ($fromStep !== \Omnichannel\Addons\ContentProjects\Enums\ContentProjectRerunFromStep::Article) {
            return $context;
        }
        if (! class_exists(\Omnichannel\Addons\AiPrompt\Services\SplitExecutionProgressResolver::class)
            || ! class_exists(\Omnichannel\Addons\AiPrompt\Models\PromptResult::class)) {
            return $context;
        }

        $priorRunItemId = (int) ($runSettings['resume_prior_run_item_id'] ?? 0);
        $parent = null;
        if ($priorRunItemId > 0) {
            $priorItem = SeoProjectRunItem::query()->find($priorRunItemId);
            if ($priorItem instanceof SeoProjectRunItem) {
                $parent = (new \Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectFailedStepResumeResolver(
                    app(\Omnichannel\Addons\ContentProjects\Services\Workflow\ArtifactReusePolicy::class),
                ))->resolveFailedOrchestratorResult($priorItem);
            }
        }

        if (! $parent instanceof \Omnichannel\Addons\AiPrompt\Models\PromptResult) {
            return $context;
        }

        $bag = (new \Omnichannel\Addons\AiPrompt\Services\SplitExecutionProgressResolver())
            ->resumeBagFromFailedParent($parent);
        if ($bag === null) {
            return $context;
        }

        $variables = $context->variables;
        $variables['_sectioned_free_state'] = $bag['state'];
        if (! empty($bag['rerun_section_id'])) {
            $variables['_sectioned_free_rerun_section_id'] = $bag['rerun_section_id'];
        }
        $variables['resume_partial_split'] = true;
        if (isset($bag['progress'])) {
            $variables['resume_split_progress'] = $bag['progress']->toArray();
        }

        return $context->withVariables($variables);
    }

    /**
     * A Rewrite run reports content generation only when Writing produced a persist outcome
     * (applied / ignored_stale). A "success" without it (e.g. an Outline-only graph run) would
     * mark the task Generated while the article still holds the original body.
     *
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function guardRewriteSuccessRequiresWriting(SeoProjectTask $task, array $result): array
    {
        if (($result['success'] ?? false) !== true
            || \Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOutlineReviewCheckpoint::isPausedResult($result)
            || SeoProjectTask::normalizeType((string) ($task->type ?? '')) !== SeoProjectTask::TYPE_REWRITE
        ) {
            return $result;
        }

        $persistStatus = strtolower(trim((string) ($result['persist_status'] ?? '')));
        if (in_array($persistStatus, ['applied', 'ignored_stale'], true)) {
            return $result;
        }

        $message = 'Rewrite: Writing was not executed — article body was not regenerated.';
        Log::warning('seo.project_run.rewrite_writing_not_executed', [
            'task_id' => (int) $task->id,
            'article_id' => (int) ($task->article_id ?? 0),
            'persist_status' => $persistStatus,
        ]);

        return array_merge($result, [
            'success' => false,
            'message' => $message,
            'error_code' => 'rewrite_writing_not_executed',
            'failed_step' => [
                'title' => 'Writing',
                'prompt_name' => '',
                'message' => $message,
            ],
        ]);
    }

    /**
     * Rewrite write-safety: if human saved while AI ran, abort success path.
     */
    private function rewriteHumanEditConflictMessage(SeoProjectRun $run, SeoProjectTask $task): ?string
    {
        if (SeoProjectTask::normalizeType((string) ($task->type ?? '')) !== SeoProjectTask::TYPE_REWRITE) {
            return null;
        }

        $settings = is_array($run->settings) ? $run->settings : [];
        $engine = is_array($settings[\Omnichannel\Addons\ContentProjects\Services\RunEngine\ContentProjectRunEngine::SETTINGS_ENGINE_KEY] ?? null)
            ? $settings[\Omnichannel\Addons\ContentProjects\Services\RunEngine\ContentProjectRunEngine::SETTINGS_ENGINE_KEY]
            : [];
        $active = is_array($engine['active_dispatch'] ?? null) ? $engine['active_dispatch'] : [];
        $snapshot = trim((string) ($active['article_updated_at_snapshot'] ?? ''));
        if ($snapshot === '') {
            return null;
        }

        $articleId = (int) ($task->article_id ?? 0);
        if ($articleId <= 0) {
            return null;
        }

        $article = SeoArticle::query()->find($articleId);
        if (! $article instanceof SeoArticle || $article->updated_at === null) {
            return null;
        }

        $current = $article->updated_at->toIso8601String();
        if ($current === $snapshot) {
            return null;
        }

        RuntimeLogger::warning('content_project.rewrite_human_edit_conflict', [
            'run_id' => (int) $run->id,
            'task_id' => (int) $task->id,
            'article_id' => $articleId,
            'snapshot' => $snapshot,
            'current' => $current,
        ]);

        return 'Skipped: rewrite aborted — article changed by human while AI was running.';
    }

    /** What the API wrote, with its origin read back from the results of this run. */
    private function recordRelease(int $articleId, SeoProjectRun $run, SeoProjectTask $task): void
    {
        $origin = [];
        $raw = [];
        try {
            $ids = DB::connection('omi_seo_ai')->table('seo_prompt_result_links')
                ->where('article_id', $articleId)->where('project_run_id', (int) $run->id)->pluck('prompt_result_id')->all();
            foreach (\Omnichannel\Addons\AiPrompt\Models\PromptResult::query()->whereIn('id', $ids)->where('status', 'completed')->orderBy('id')->get() as $r) {
                $route = \Omnichannel\Addons\AiPrompt\Models\PromptResultRoutingAttempt::query()->where('prompt_result_id', $r->id)->where('attempted', true)->orderByDesc('sequence')->first();
                $step = (string) (($r->input_snapshot['hook_key'] ?? null) ?: ($r->stage ?: 'step'));
                $origin['steps'][] = array_filter([
                    'step' => $step, 'provider' => $route?->provider, 'model' => $route?->provider_model,
                    'prompt_sha256' => $r->compiled_prompt_hash, 'prompt_result_id' => (int) $r->id,
                ]);
                $raw[] = ['step' => $step, 'prompt_result_id' => (int) $r->id, 'output' => (string) $r->output_text]
                    + (str_contains($step, 'article.content') ? $this->promptOf($r) : []);
            }
            // The step that wrote the article speaks for the release.
            $writing = collect($origin['steps'] ?? [])->last(static fn (array $s): bool => str_contains($s['step'], 'article.content'));
            $origin += array_intersect_key($writing ?? [], array_flip(['provider', 'model', 'prompt_sha256']));
        } catch (\Throwable $e) {
            // The release then says that its origin is incomplete.
            Log::warning('article_release.api_origin_unreadable', ['article_id' => $articleId, 'run_id' => (int) $run->id, 'error' => $e->getMessage()]);
        }
        app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($articleId, \Omnichannel\Addons\Content\Models\SeoArticleRelease::AI_WRITE, null, [
            'channel' => 'api', 'run_id' => (int) $run->id, 'task_id' => (int) $task->id,
        ] + $origin, $raw ?: null);
    }

    /**
     * The prompt that wrote the article: archiving a project removes the results it could be read from later. A text
     * that no longer has the hash of what was sent is not kept.
     *
     * @return array{prompt?: string}
     */
    private function promptOf(\Omnichannel\Addons\AiPrompt\Models\PromptResult $result): array
    {
        $kept = trim((string) ($result->input_snapshot['compiled_prompt'] ?? ''));
        if ($kept !== '') {
            return ['prompt' => $kept];
        }
        try {
            $again = app(\Omnichannel\Addons\AiPrompt\Services\PromptReconstructor::class)->reconstruct($result);

            return $again['matches_stored_hash'] === true ? ['prompt' => $again['prompt']] : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function storeArticleRunMeta(int $articleId, SeoProjectRun $run, SeoProjectTask $task): void
    {
        $article = SeoArticle::query()->find($articleId);
        if (! $article instanceof SeoArticle) {
            return;
        }

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'content_project_run'],
            [
                'meta_value' => json_encode([
                    'run_id' => (int) $run->id,
                    'project_id' => (int) $run->project_id,
                    'task_id' => (int) $task->id,
                    'ran_at' => now()->toIso8601String(),
                ], JSON_UNESCAPED_UNICODE),
            ],
        );

        app(ProductArticleMetaWriter::class)->store($article, $task);
    }
}
