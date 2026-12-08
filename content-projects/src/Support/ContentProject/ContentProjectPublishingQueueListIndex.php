<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;

/**
 * Batch list KPI "Publishing Queue" — items of a Content Project handed to Publishing Queue.
 *
 * Membership is the existing business state ({@see SeoProjectTask::scopeInPublishingQueue()},
 * i.e. publishing_queued_at set on a planned item). It stays set through scheduling,
 * publishing and skip, so published / finished queue items are still counted here; only
 * "Return to Content Project" clears it, which moves the item back to the working set
 * counted by {@see ContentProjectEditorialListIndex}. The two indexes are therefore
 * disjoint (whereNull vs whereNotNull on the same column).
 *
 * Counts distinct articles, never publish attempts or other queue records: one article
 * linked to several queued items of the same project counts once; a queued item with no
 * article (not expected) counts as one item. One grouped query for any number of projects.
 */
final class ContentProjectPublishingQueueListIndex
{
    /**
     * @param  list<int>  $projectIds
     * @return array<int, int>
     */
    public static function countsByProject(array $projectIds): array
    {
        $projectIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $projectIds),
            static fn (int $id): bool => $id > 0,
        )));
        $counts = array_fill_keys($projectIds, 0);
        if ($projectIds === []) {
            return $counts;
        }

        $rows = SeoProjectTask::query()
            ->whereIn('project_id', $projectIds)
            ->planned()
            ->inPublishingQueue()
            ->toBase()
            ->select('project_id')
            ->selectRaw('COUNT(DISTINCT CASE WHEN article_id > 0 THEN article_id END) AS article_count')
            ->selectRaw('SUM(CASE WHEN article_id IS NULL OR article_id <= 0 THEN 1 ELSE 0 END) AS orphan_count')
            ->groupBy('project_id')
            ->get();

        foreach ($rows as $row) {
            $projectId = (int) $row->project_id;
            if (! array_key_exists($projectId, $counts)) {
                continue;
            }
            $counts[$projectId] = (int) $row->article_count + (int) $row->orphan_count;
        }

        return $counts;
    }
}
