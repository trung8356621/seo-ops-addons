<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace;

use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectArticleMembership;
use App\Support\RuntimeLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Điều phối destroy AI Workspace sau khi snapshot Archive đã ghi.
 * Gọi trong transaction DB; disk/cache release sau commit.
 */
final class ContentProjectAiWorkspaceDestroyer
{
    private ?ContentProjectArticleMembership $membership = null;

    public function __construct(
        private readonly ContentProjectWorkspaceCleanupRegistry $registry,
        ?ContentProjectArticleMembership $membership = null,
    ) {
        $this->membership = $membership;
    }

    /**
     * Archive-time strong cleanup: merge article IDs from project tasks (+ optional extras).
     *
     * @param  list<int>  $additionalArticleIds
     * @return ContentProjectWorkspaceCleanupContext context sau khi clean (chứa disk/cache deferred)
     */
    public function destroyInTransaction(SeoProject $project, array $additionalArticleIds = []): ContentProjectWorkspaceCleanupContext
    {
        return $this->destroy(
            project: $project,
            articleIdsForArticleScopedCleanup: $additionalArticleIds,
            mergeArticleIdsFromProjectTasks: true,
        );
    }

    /**
     * Manual archived GC: project/run/task scope from archived project; article scope ONLY provided IDs.
     * Caller must ownership-filter article IDs before calling.
     *
     * @param  list<int>  $safeArticleIds
     */
    public function destroyManualGarbageCollection(SeoProject $project, array $safeArticleIds): ContentProjectWorkspaceCleanupContext
    {
        return $this->destroy(
            project: $project,
            articleIdsForArticleScopedCleanup: $safeArticleIds,
            mergeArticleIdsFromProjectTasks: false,
        );
    }

    /**
     * @param  list<int>  $articleIdsForArticleScopedCleanup
     */
    private function destroy(
        SeoProject $project,
        array $articleIdsForArticleScopedCleanup,
        bool $mergeArticleIdsFromProjectTasks,
    ): ContentProjectWorkspaceCleanupContext {
        $tasks = SeoProjectTask::withTrashed()
            ->where('project_id', (int) $project->getKey())
            ->get(['id', 'article_id']);

        $taskIds = $tasks
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        $articleIds = collect($articleIdsForArticleScopedCleanup)
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0);

        if ($mergeArticleIdsFromProjectTasks) {
            $articleIds = $articleIds->merge(
                $tasks
                    ->pluck('article_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->filter(static fn (int $id): bool => $id > 0),
            );
        }

        $articleIds = $this->filterArticleIdsForCleanup(
            $project,
            $articleIds->unique()->values()->all(),
        );

        $runIds = SeoProjectRun::query()
            ->where('project_id', (int) $project->getKey())
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        // Cleaning removes revisions, AI history and local pictures: the article must be in a release first, and where the
        // releases have a hole, that history is the only evidence left and stays. Releases themselves are never cleaned.
        // Results are also cleaned by task and run, so every article of the project is asked, not only the ones cleaned here.
        $keepHistoryOf = [];
        $projectArticleIds = $tasks->pluck('article_id')->map(static fn ($id): int => (int) $id)->filter(static fn (int $id): bool => $id > 0)->all();
        foreach (array_unique([...$articleIds, ...$projectArticleIds]) as $articleId) {
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($articleId, 'workspace_clean');
            if (! app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseState::class)->historyIsRedundant($articleId)) {
                $keepHistoryOf[] = $articleId;
            }
        }

        $context = new ContentProjectWorkspaceCleanupContext(
            project: $project,
            articleIds: $articleIds,
            taskIds: $taskIds,
            runIds: $runIds,
            keepHistoryOf: $keepHistoryOf,
        );
        $context->bumpStat('articles_history_kept', count($keepHistoryOf));

        foreach ($this->registry->all() as $cleaner) {
            $cleaner->clean($context);
        }

        RuntimeLogger::info('content_project_workspace_destroyed', [
            'project_id' => (int) $project->getKey(),
            'article_count' => count($articleIds),
            'task_count' => count($taskIds),
            'run_count' => count($runIds),
            'merge_article_ids_from_project_tasks' => $mergeArticleIdsFromProjectTasks,
            'cleaners' => $this->registry->keys(),
            'stats' => $context->stats(),
        ]);

        return $context;
    }

    /**
     * Article-scoped cleanup may touch this project or a free article.
     * An article already owned by a different active project is left intact.
     *
     * @param  list<int>  $articleIds
     * @return list<int>
     */
    private function filterArticleIdsForCleanup(SeoProject $project, array $articleIds): array
    {
        $projectId = (int) $project->getKey();
        $kept = [];

        foreach ($articleIds as $articleId) {
            if ($articleId <= 0) {
                continue;
            }

            $owner = $this->membership()->activeTaskForArticle($articleId);
            $ownerProjectId = $owner instanceof SeoProjectTask ? (int) $owner->project_id : 0;
            if ($ownerProjectId > 0 && $ownerProjectId !== $projectId) {
                continue;
            }

            $kept[] = $articleId;
        }

        return $kept;
    }

    private function membership(): ContentProjectArticleMembership
    {
        return $this->membership ??= app(ContentProjectArticleMembership::class);
    }

    /**
     * Best-effort sau commit — không throw để tránh nửa trạng thái DB đã commit.
     */
    public function releaseDeferredSideEffects(ContentProjectWorkspaceCleanupContext $context): void
    {
        foreach ($context->diskPathsToDelete() as $path) {
            try {
                if (Storage::disk('public')->exists($path)) {
                    Storage::disk('public')->delete($path);
                }
            } catch (Throwable $e) {
                RuntimeLogger::warning('content_project_workspace_disk_delete_failed', [
                    'project_id' => $context->projectId(),
                    'path' => $path,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        foreach ($context->cacheLockKeys() as $lockKey) {
            try {
                Cache::lock($lockKey, 1)->forceRelease();
            } catch (Throwable) {
                // lock store may not support forceRelease / key absent
            }
        }
    }
}
