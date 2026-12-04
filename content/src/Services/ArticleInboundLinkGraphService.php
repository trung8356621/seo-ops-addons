<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services;

use Omnichannel\Addons\SearchFoundation\Models\SeoLinkMap;
use Omnichannel\Addons\Seo\Enums\SeoLinkMapStatus;
use Omnichannel\Addons\Seo\Enums\SeoLinkMapType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Internal-link graph helpers for Link Assistant orphan-page targets.
 * Orphan target = inbound internal count is 0 (keyword_id may be null).
 */
final class ArticleInboundLinkGraphService
{
    public const ORPHAN_SUGGESTION_LIMIT = 8;

    public static function isOrphan(int $inboundInternalCount): bool
    {
        return $inboundInternalCount === 0;
    }

    /**
     * Filter already-ranked internal suggestions to same-site orphan targets.
     * Does not dump the full site orphan set — only relevant suggestion candidates.
     *
     * @param  list<array<string, mixed>>  $internalSuggestions
     * @return list<array<string, mixed>>
     */
    public function pickOrphanSuggestions(array $internalSuggestions, int $currentArticleId, int $limit = self::ORPHAN_SUGGESTION_LIMIT): array
    {
        $candidateIds = [];
        foreach ($internalSuggestions as $row) {
            if (! is_array($row)) {
                continue;
            }
            $targetId = (int) ($row['target_article_id'] ?? 0);
            if ($targetId <= 0 || $targetId === $currentArticleId) {
                continue;
            }
            $candidateIds[$targetId] = true;
        }

        $orphanIds = $this->orphanTargetIdSet(array_keys($candidateIds));

        return self::selectOrphanRows($internalSuggestions, $currentArticleId, $orphanIds, $limit);
    }

    /**
     * @param  list<array<string, mixed>>  $internalSuggestions
     * @param  array<int, true>  $orphanIds
     * @return list<array<string, mixed>>
     */
    public static function selectOrphanRows(
        array $internalSuggestions,
        int $currentArticleId,
        array $orphanIds,
        int $limit = self::ORPHAN_SUGGESTION_LIMIT,
    ): array {
        $picked = [];
        $seen = [];
        foreach ($internalSuggestions as $row) {
            if (! is_array($row)) {
                continue;
            }
            $targetId = (int) ($row['target_article_id'] ?? 0);
            if ($targetId <= 0 || $targetId === $currentArticleId || isset($seen[$targetId])) {
                continue;
            }
            if (! isset($orphanIds[$targetId])) {
                continue;
            }
            $seen[$targetId] = true;
            $picked[] = $row;
            if (count($picked) >= $limit) {
                break;
            }
        }

        return $picked;
    }

    /**
     * @param  list<int>  $targetArticleIds
     * @return array<int, true>
     */
    public function orphanTargetIdSet(array $targetArticleIds): array
    {
        $ids = [];
        foreach ($targetArticleIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $inboundCounts = $this->inboundInternalCounts(array_values($ids));
        $orphans = [];
        foreach ($ids as $id) {
            if (self::isOrphan((int) ($inboundCounts[$id] ?? 0))) {
                $orphans[$id] = true;
            }
        }

        return $orphans;
    }

    /**
     * Link Assistant coverage: number of DISTINCT same-site source articles (not deleted) with an internal,
     * non-ignored link to each target. Several links from one article count once; a self link never counts.
     * `$excludeSourceId` (the article being edited) is left out, so inserting / removing a link in the editor
     * never shifts the count: whether THIS article links a target is decided from the live editor instead.
     *
     * `available` separates "0 inbound" from "no Internal Link data": false when the link-map table is missing,
     * the query fails, or the site has no link-map row at all (its link graph was never built). Counts are
     * then empty. null = nothing asked (no target id). A "0" counts only articles whose links were synced into
     * seo_link_maps. Four queries per call (+3 per 1000 ids), no per-target query.
     *
     * @param  list<int>  $targetArticleIds
     * @return array{available: bool|null, counts: array<int, int>}
     */
    public function distinctSourceCounts(int $siteId, array $targetArticleIds, ?int $excludeSourceId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $targetArticleIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return ['available' => null, 'counts' => []];
        }
        if ($siteId <= 0) {
            return ['available' => false, 'counts' => []];
        }
        try {
            $db = DB::connection('omi_seo_ai');
            if (! Schema::connection('omi_seo_ai')->hasTable('seo_link_maps')) {
                return ['available' => false, 'counts' => []];
            }
            $hasGraph = $db->table('seo_link_maps as l')
                ->join('articles as a', 'a.id', '=', 'l.source_article_id')
                ->where('a.site_id', $siteId)
                ->exists();
            if (! $hasGraph) {
                return ['available' => false, 'counts' => []];
            }
            // Sources per target. Many internal rows were stored with target_article_id NULL and only the URL in
            // target_external_url (unresolved at sync time): those count too when the URL is the target's
            // permalink (with or without the trailing slash).
            $sources = array_fill_keys($ids, []);
            $base = static fn () => $db->table('seo_link_maps as l')
                ->join('articles as a', 'a.id', '=', 'l.source_article_id')
                ->where('l.link_type', SeoLinkMapType::Internal->value)
                ->where('l.status', '!=', SeoLinkMapStatus::Ignored->value)
                ->when($excludeSourceId !== null, static fn ($q) => $q->where('l.source_article_id', '!=', $excludeSourceId))
                ->where('a.site_id', $siteId)
                ->whereNull('a.deleted_at')
                ->distinct();
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach ($base()->whereIn('l.target_article_id', $chunk)
                    ->get(['l.target_article_id as target_id', 'l.source_article_id as source_id']) as $row) {
                    $sources[(int) $row->target_id][(int) $row->source_id] = true;
                }
                $byUrl = [];
                foreach ($db->table('article_meta')->whereIn('article_id', $chunk)->where('meta_key', 'wp_permalink')
                    ->get(['article_id', 'meta_value']) as $m) {
                    $url = rtrim(trim((string) $m->meta_value), '/');
                    if ($url !== '') {
                        $byUrl[$url] = (int) $m->article_id;
                        $byUrl[$url.'/'] = (int) $m->article_id;
                    }
                }
                foreach (array_chunk(array_keys($byUrl), 1000) as $urls) {
                    foreach ($base()->whereNull('l.target_article_id')->whereIn('l.target_external_url', $urls)
                        ->get(['l.target_external_url as url', 'l.source_article_id as source_id']) as $row) {
                        $target = $byUrl[trim((string) $row->url)] ?? 0;
                        if ($target > 0) {
                            $sources[$target][(int) $row->source_id] = true;
                        }
                    }
                }
            }
            $counts = [];
            foreach ($sources as $target => $set) {
                unset($set[$target]); // a self link never counts
                $counts[$target] = count($set);
            }
        } catch (Throwable $e) {
            report($e);

            return ['available' => false, 'counts' => []];
        }

        return ['available' => true, 'counts' => $counts];
    }

    /**
     * @param  list<int>  $targetArticleIds
     * @return array<int, int> target_article_id => inbound internal count
     */
    public function inboundInternalCounts(array $targetArticleIds): array
    {
        if ($targetArticleIds === []) {
            return [];
        }

        try {
            if (! Schema::connection('omi_seo_ai')->hasTable('seo_link_maps')) {
                return [];
            }
        } catch (Throwable) {
            return [];
        }

        $internal = SeoLinkMapType::Internal->value;
        $ignored = SeoLinkMapStatus::Ignored->value;

        $rows = SeoLinkMap::query()
            ->whereIn('target_article_id', $targetArticleIds)
            ->where('link_type', $internal)
            ->where('status', '!=', $ignored)
            ->selectRaw('target_article_id, COUNT(*) as inbound_count')
            ->groupBy('target_article_id')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row->target_article_id] = (int) $row->inbound_count;
        }

        return $counts;
    }
}
