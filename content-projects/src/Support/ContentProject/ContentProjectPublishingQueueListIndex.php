<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Illuminate\Support\Facades\DB;

/**
 * Batch list KPIs "Publishing Queue" and "Đã xuất bản" of a Content Project.
 *
 * Membership is the existing business state ({@see SeoProjectTask::scopeInPublishingQueue()},
 * i.e. publishing_queued_at set on a planned item). "Return to Content Project" clears it,
 * which moves the item back to the working set counted by {@see ContentProjectEditorialListIndex};
 * these indexes and the working set are therefore disjoint.
 *
 * Inside the queue, an article is either:
 *  - published — publisher success stamp (publish_published_at) while queued, the same evidence
 *    the Publishing Queue classifier uses for its "published" state
 *    ({@see ContentProjectPublishedEvidence::fromRow()} without observed status), or
 *  - queue — still in the publishing lifecycle (unscheduled, scheduled, sending, retrying,
 *    failed, needs attention).
 *
 * Counts distinct articles, never publish attempts: one article linked to several queued items
 * of the same project counts once, and counts as published if any of those items is published
 * (so the two columns never count the same article). A queued item with no article (not
 * expected) counts as one item. One grouped query for any number of projects.
 */
final class ContentProjectPublishingQueueListIndex
{
    /**
     * Unpublished items still in the publishing lifecycle (list column "Publishing Queue").
     *
     * @param  list<int>  $projectIds
     * @return array<int, int>
     */
    public static function countsByProject(array $projectIds): array
    {
        return array_map(
            static fn (array $row): int => $row['queue'],
            self::splitCountsByProject($projectIds),
        );
    }

    /**
     * Confirmed published items (list column "Đã xuất bản").
     *
     * @param  list<int>  $projectIds
     * @return array<int, int>
     */
    public static function publishedCountsByProject(array $projectIds): array
    {
        return array_map(
            static fn (array $row): int => $row['published'],
            self::splitCountsByProject($projectIds),
        );
    }

    /**
     * @param  list<int>  $projectIds
     * @return array<int, array{queue: int, published: int}>
     */
    public static function splitCountsByProject(array $projectIds): array
    {
        $projectIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $projectIds),
            static fn (int $id): bool => $id > 0,
        )));
        $counts = array_fill_keys($projectIds, ['queue' => 0, 'published' => 0]);
        if ($projectIds === []) {
            return $counts;
        }

        // One row per (project, article); orphan items keep their own key (-task id).
        $perArticle = SeoProjectTask::query()
            ->whereIn('project_id', $projectIds)
            ->planned()
            ->inPublishingQueue()
            ->toBase()
            ->select('project_id')
            ->selectRaw('CASE WHEN article_id > 0 THEN article_id ELSE -id END AS article_key')
            ->selectRaw('MAX(CASE WHEN publish_published_at IS NOT NULL THEN 1 ELSE 0 END) AS is_published')
            ->groupBy('project_id')
            ->groupByRaw('CASE WHEN article_id > 0 THEN article_id ELSE -id END');

        $rows = DB::connection('omi_seo_ai')
            ->query()
            ->fromSub($perArticle, 'per_article')
            ->select('project_id')
            ->selectRaw('SUM(CASE WHEN is_published = 1 THEN 1 ELSE 0 END) AS published_count')
            ->selectRaw('SUM(CASE WHEN is_published = 1 THEN 0 ELSE 1 END) AS queue_count')
            ->groupBy('project_id')
            ->get();

        foreach ($rows as $row) {
            $projectId = (int) $row->project_id;
            if (! array_key_exists($projectId, $counts)) {
                continue;
            }
            $counts[$projectId] = [
                'queue' => (int) $row->queue_count,
                'published' => (int) $row->published_count,
            ];
        }

        return $counts;
    }
}
