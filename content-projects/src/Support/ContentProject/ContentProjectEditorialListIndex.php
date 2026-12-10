<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Batch list KPIs for editorial mode — Normal / Cần biên tập / Đã biên tập.
 *
 * Same scope and same resolver as Project Detail summary cards + filters:
 * every item of the Content Project working set (items handed to Publishing Queue are a
 * separate compartment and never counted here),
 * each resolved by {@see ContentProjectEditorialStatus} through
 * {@see ContentProjectEditorialEvidenceLoader}. Counts are disjoint and sum to the
 * working-set total (Content Manager presentation: planning-only tasks excluded,
 * exactly like the Content Manager detail list), minus canonically published articles, which
 * the list counts in "Đã xuất bản" only.
 */
final class ContentProjectEditorialListIndex
{
    /**
     * @param  list<int>  $projectIds
     * @return array<int, array{normal: int, needs_review: int, review: int}>
     */
    public static function countsByProject(array $projectIds, int $viewerId, bool $contentManagerPresentation): array
    {
        $projectIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $projectIds),
            static fn (int $id): bool => $id > 0,
        )));
        $empty = ['normal' => 0, 'needs_review' => 0, 'review' => 0];
        $counts = array_fill_keys($projectIds, $empty);
        if ($projectIds === []) {
            return $counts;
        }

        $tasks = SeoProjectTask::query()
            ->whereIn('project_id', $projectIds)
            ->planned()
            ->inContentProjectWorkingSet()
            ->get(['id', 'project_id', 'status', 'type', 'article_id'])
            ->all();
        if ($contentManagerPresentation) {
            $tasks = array_values(array_filter(
                $tasks,
                static fn (SeoProjectTask $task): bool => ! SeoProjectTask::isUngeneratedPlanStatus(
                    (string) $task->status,
                    (string) ($task->type ?? ''),
                    (int) ($task->article_id ?? 0),
                ),
            ));
        }
        // Canonically published articles (observed live on WordPress — direct/rewrite/legacy
        // publishes stay in the working set) are counted in "Đã xuất bản" only, never here.
        $published = ContentProjectPublishingQueueListIndex::observedLiveArticleIds(
            array_map(static fn (SeoProjectTask $task): int => (int) ($task->article_id ?? 0), $tasks),
        );
        if ($published !== []) {
            $tasks = array_values(array_filter(
                $tasks,
                static fn (SeoProjectTask $task): bool => ! isset($published[(int) ($task->article_id ?? 0)]),
            ));
        }
        if ($tasks === []) {
            return $counts;
        }

        $evidence = ContentProjectEditorialEvidenceLoader::forTaskIds(
            array_map(static fn (SeoProjectTask $task): int => (int) $task->id, $tasks),
        );

        foreach ($tasks as $task) {
            $projectId = (int) $task->project_id;
            $status = $evidence[(int) $task->id]['editorial_status'] ?? ContentProjectEditorialStatus::NORMAL;
            $key = match ($status) {
                ContentProjectEditorialStatus::EDITED => 'review',
                ContentProjectEditorialStatus::NEEDS_EDITING => 'needs_review',
                default => 'normal',
            };
            $counts[$projectId][$key]++;
        }

        return $counts;
    }
}
