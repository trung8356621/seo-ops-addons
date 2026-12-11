<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Batch list KPIs "Publishing Queue" and "Đã xuất bản" of a Content Project.
 *
 * "Đã xuất bản" = every article of the project that is actually published, whatever path
 * published it (Publishing Queue, direct/rewrite update, legacy) —
 * {@see ContentProjectPublishedStatistics::isPublished()} in SQL:
 *  - the observed WordPress status (wordpress_article_links.observed_post_status) wins when
 *    present: only `publish` counts (`future` = scheduled, not live yet; draft/missing/... no);
 *  - without an observed status, the publisher success stamp (publish_published_at) counts only
 *    while the item is still in the Publishing Queue. Queue history alone is never evidence.
 *
 * "Publishing Queue" = articles handed to the queue ({@see SeoProjectTask::scopeInPublishingQueue()})
 * whose queue run has not succeeded yet (no publisher success stamp) and that are not published.
 * A successful queue run whose post WordPress no longer shows as published (e.g. moved back to
 * draft) is history, not pending work: it is in neither column.
 *
 * Disjoint: an article counts once (distinct per project, published if any of its items is
 * published) and never in both columns. The editorial columns exclude the same published
 * articles ({@see ContentProjectEditorialListIndex}). One grouped query for any number of projects.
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

        $hasLinks = self::hasObservedStatus();
        $publishedExpr = $hasLinks
            ? "CASE WHEN LOWER(COALESCE(l.observed_post_status, '')) = 'publish' THEN 1"
                ." WHEN COALESCE(l.observed_post_status, '') <> '' THEN 0"
                .' WHEN t.publishing_queued_at IS NOT NULL AND t.publish_published_at IS NOT NULL THEN 1 ELSE 0 END'
            : 'CASE WHEN t.publishing_queued_at IS NOT NULL AND t.publish_published_at IS NOT NULL THEN 1 ELSE 0 END';

        // One row per (project, article); orphan items keep their own key (-task id).
        $perArticle = DB::connection('omi_seo_ai')->table('seo_project_tasks as t')
            ->whereIn('t.project_id', $projectIds)
            ->whereNull('t.archived_at')
            ->whereNull('t.deleted_at')
            ->where('t.status', '!=', SeoProjectTask::STATUS_CANCELLED)
            ->when($hasLinks, static fn ($q) => $q->leftJoin(
                'wordpress_article_links as l',
                'l.article_id',
                '=',
                't.article_id',
            ))
            ->select('t.project_id')
            ->selectRaw('CASE WHEN t.article_id > 0 THEN t.article_id ELSE -t.id END AS article_key')
            ->selectRaw('MAX('.$publishedExpr.') AS is_published')
            // Pending queue work: handed off and the queue run has not succeeded yet.
            ->selectRaw('MAX(CASE WHEN t.publishing_queued_at IS NOT NULL AND t.publish_published_at IS NULL THEN 1 ELSE 0 END) AS is_queued')
            ->groupBy('t.project_id')
            ->groupByRaw('CASE WHEN t.article_id > 0 THEN t.article_id ELSE -t.id END');

        $rows = DB::connection('omi_seo_ai')
            ->query()
            ->fromSub($perArticle, 'per_article')
            ->select('project_id')
            ->selectRaw('SUM(CASE WHEN is_published = 1 THEN 1 ELSE 0 END) AS published_count')
            ->selectRaw('SUM(CASE WHEN is_published = 0 AND is_queued = 1 THEN 1 ELSE 0 END) AS queue_count')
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

    /**
     * Article ids among the given ones observed as published (`publish`) on WordPress — the
     * evidence for working-set items (never queued). Keeps the editorial columns disjoint
     * from "Đã xuất bản".
     *
     * @param  list<int>  $articleIds
     * @return array<int, true>
     */
    public static function observedPublishedArticleIds(array $articleIds): array
    {
        $articleIds = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $articleIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($articleIds === [] || ! self::hasObservedStatus()) {
            return [];
        }

        $live = [];
        foreach (array_chunk($articleIds, 1000) as $chunk) {
            $ids = DB::connection('omi_seo_ai')->table('wordpress_article_links')
                ->whereIn('article_id', $chunk)
                ->whereRaw("LOWER(COALESCE(observed_post_status, '')) = 'publish'")
                ->pluck('article_id');
            foreach ($ids as $id) {
                $live[(int) $id] = true;
            }
        }

        return $live;
    }

    private static function hasObservedStatus(): bool
    {
        try {
            $schema = Schema::connection('omi_seo_ai');

            return $schema->hasTable('wordpress_article_links')
                && $schema->hasColumn('wordpress_article_links', 'observed_post_status');
        } catch (\Throwable) {
            return false;
        }
    }
}
