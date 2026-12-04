<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Batch projection of the Content Project "Cần biên tập" card.
 *
 * Agent outstanding work calls this. Status comes from
 * {@see ContentProjectEditorialEvidenceLoader} + {@see ContentProjectEditorialStatus},
 * the same pair Project listing and Project detail use.
 */
final class ContentProjectNeedsEditingIndex
{
    /**
     * @param  array<string, mixed>|null  $latestExecution
     * @return array<string, mixed>
     */
    public static function evidenceRow(
        string $taskStatus,
        ?array $latestExecution,
        ?string $contentManagerReviewedAt,
        ?string $articleReviewStatus,
        ?string $observedPostStatus,
        ?string $viewedGenerationCompletedAt,
        ?string $publishQueueStatus = null,
        ?string $publishPublishedAt = null,
        ?string $publishingQueuedAt = null,
        int $articleId = 0,
        ?string $approvalAt = null,
        ?string $taskCreatedAt = null,
    ): array {
        $presented = ContentProjectItemOpsEvidencePresenter::present(
            $taskStatus,
            $latestExecution,
            null,
            [],
        );
        $executionStatus = strtolower(trim((string) ($presented['execution_status'] ?? '')));
        $finishedAt = $latestExecution['finished_at'] ?? $latestExecution['finished_at_iso'] ?? null;
        $finishedAt = $finishedAt instanceof \DateTimeInterface
            ? $finishedAt->format('Y-m-d H:i:s')
            : (is_string($finishedAt) ? trim($finishedAt) : '');
        $reviewedAt = trim((string) $contentManagerReviewedAt);

        return [
            'generation_status' => $presented['generation_status'],
            'execution_status' => $executionStatus,
            'generation_completed_at' => in_array($executionStatus, ['success', 'completed'], true) && $finishedAt !== ''
                ? $finishedAt
                : null,
            'is_genuinely_running' => (bool) ($presented['is_genuinely_running'] ?? false),
            'is_content_manager_reviewed' => $reviewedAt !== '',
            'content_manager_reviewed_at' => $reviewedAt,
            'review_status' => $articleReviewStatus,
            'observed_post_status' => $observedPostStatus,
            'viewed_generation_completed_at' => $viewedGenerationCompletedAt,
            'queue_status' => $publishQueueStatus ?? 'none',
            'publish_published_at' => $publishPublishedAt,
            'publishing_queued_at' => $publishingQueuedAt,
            'has_published_revision' => false,
            // Editorial resolver inputs (ContentProjectEditorialStatus).
            'task_status' => $taskStatus,
            'article_id' => $articleId,
            'approval_at' => $approvalAt,
            'task_created_at' => $taskCreatedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function isOutstanding(array $row): bool
    {
        $status = strtolower(trim((string) ($row['task_status'] ?? '')));
        if (in_array($status, [
            SeoProjectTask::STATUS_ARCHIVED,
            SeoProjectTask::STATUS_CANCELLED,
        ], true)) {
            return false;
        }

        return ContentProjectRecentlyCompletedDefinition::matches($row);
    }

    /**
     * Tasks whose editorial status is "Cần biên tập" ({@see ContentProjectEditorialStatus}),
     * resolved through the same loader as Project listing and Project detail.
     *
     * @param  list<SeoProjectTask>  $tasks
     * @param  list<int>  $projectIds
     * @return list<int>
     */
    public static function taskIds(array $tasks, int $viewerId, array $projectIds): array
    {
        $open = array_fill_keys($projectIds, true);
        $candidates = [];
        foreach ($tasks as $task) {
            $projectId = (int) $task->project_id;
            $status = (string) $task->status;
            if (! isset($open[$projectId]) || ! in_array($status, [SeoProjectTask::STATUS_COMPLETED, SeoProjectTask::STATUS_REVIEWING], true)) {
                continue;
            }
            $candidates[(int) $task->id] = $task;
        }
        if ($candidates === []) {
            return [];
        }

        $evidence = ContentProjectEditorialEvidenceLoader::forTaskIds(array_keys($candidates));
        $ids = [];
        foreach (array_keys($candidates) as $taskId) {
            $row = $evidence[$taskId] ?? null;
            if (is_array($row) && self::isOutstanding($row)) {
                $ids[] = $taskId;
            }
        }

        return $ids;
    }

    /**
     * One task/evidence batch for the projects on the current list query.
     *
     * @param  list<int>  $projectIds
     * @return array<int, int>
     */
    public static function countsByProject(array $projectIds, int $viewerId): array
    {
        $projectIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $projectIds),
            static fn (int $id): bool => $id > 0,
        )));
        $counts = array_fill_keys($projectIds, 0);
        if ($projectIds === []) {
            return $counts;
        }

        $tasks = SeoProjectTask::query()
            ->active()
            ->whereIn('project_id', $projectIds)
            ->where('status', '!=', SeoProjectTask::STATUS_ARCHIVED)
            ->get([
                'id',
                'project_id',
                'status',
                'type',
                'article_id',
                'content_manager_reviewed_at',
                'publish_queue_status',
                'publish_published_at',
                'publishing_queued_at',
            ])
            ->all();
        $outstanding = array_fill_keys(self::taskIds($tasks, $viewerId, $projectIds), true);
        foreach ($tasks as $task) {
            if (! isset($outstanding[(int) $task->id])) {
                continue;
            }
            $projectId = (int) $task->project_id;
            $counts[$projectId] = ($counts[$projectId] ?? 0) + 1;
        }

        return $counts;
    }
}
