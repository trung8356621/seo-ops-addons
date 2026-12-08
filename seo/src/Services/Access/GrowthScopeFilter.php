<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services\Access;

use Omnichannel\Addons\SearchFoundation\Contracts\GrowthScopeProvider;

/**
 * V0.6 WP3 — applies the website's Growth scope to SEO Access reads at query level (D-125).
 *
 * Default scope = growth: quarantined keywords and articles excluded from growth (quarantined, or focus keyword
 * quarantined) are not returned and not counted. `data_scope=admin` returns everything (administrative totals);
 * `data_scope=remediation` returns only the excluded set. Without a bound provider every scope equals admin.
 */
final class GrowthScopeFilter
{
    public static function scope(array $filters): string
    {
        $s = (string) ($filters['data_scope'] ?? '');

        return in_array($s, [GrowthScopeProvider::ADMIN, GrowthScopeProvider::REMEDIATION], true) ? $s : GrowthScopeProvider::GROWTH;
    }

    public static function provider(): ?GrowthScopeProvider
    {
        if (! interface_exists(GrowthScopeProvider::class) || ! app()->bound(GrowthScopeProvider::class)) {
            return null;
        }
        try {
            return app(GrowthScopeProvider::class);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query */
    public static function keywords(mixed $query, int $siteId, string $scope, string $column = 'keywords.id'): void
    {
        $p = self::provider();
        if ($p === null || $scope === GrowthScopeProvider::ADMIN) {
            return;
        }
        $ids = $p->excludedKeywordIds($siteId);
        if ($scope === GrowthScopeProvider::REMEDIATION) {
            $query->whereIn($column, $ids === [] ? [0] : $ids);

            return;
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            $query->whereNotIn($column, $chunk);
        }
    }

    /** @param \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder $query */
    public static function articles(mixed $query, int $siteId, ?string $language, string $scope, string $column = 'id'): void
    {
        $p = self::provider();
        if ($p === null || $scope === GrowthScopeProvider::ADMIN) {
            return;
        }
        $ids = $p->excludedArticleIds($siteId, $language);
        if ($scope === GrowthScopeProvider::REMEDIATION) {
            $query->whereIn($column, $ids === [] ? [0] : $ids);

            return;
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            $query->whereNotIn($column, $chunk);
        }
    }

    /**
     * Drops list entries whose keyword/article ref is outside the scope (for reads not built from one query, e.g.
     * audit-ranked lists or topic DNA). Returns [filtered data, removed count].
     *
     * @return array{0: mixed, 1: int}
     */
    public static function prune(mixed $data, int $siteId, ?string $language, string $scope): array
    {
        $p = self::provider();
        if ($p === null || $scope !== GrowthScopeProvider::GROWTH || ! is_array($data)) {
            return [$data, 0];
        }
        $kw = array_fill_keys(array_map(static fn (int $id): string => 'keyword:'.$id, $p->excludedKeywordIds($siteId)), true);
        $art = array_fill_keys(array_map(static fn (int $id): string => 'article:'.$id, $p->excludedArticleIds($siteId, $language)), true);
        if ($kw === [] && $art === []) {
            return [$data, 0];
        }
        $removed = 0;
        $walk = static function (array $node) use (&$walk, $kw, $art, &$removed): array {
            $isList = array_is_list($node);
            $out = [];
            foreach ($node as $k => $v) {
                if (is_array($v)) {
                    $ref = null;
                    foreach (['keyword_ref', 'article_ref', 'ref'] as $f) {
                        if (isset($v[$f]) && is_string($v[$f])) {
                            $ref = $v[$f];
                            break;
                        }
                    }
                    if ($isList && $ref !== null && (isset($kw[$ref]) || isset($art[$ref]))) {
                        $removed++;

                        continue;
                    }
                    $v = $walk($v);
                } elseif ($isList && is_string($v) && (isset($kw[$v]) || isset($art[$v]))) {
                    $removed++;

                    continue;
                }
                $isList ? $out[] = $v : $out[$k] = $v;
            }

            return $out;
        };

        return [$walk($data), $removed];
    }

    /** @return array<string, mixed> */
    public static function meta(string $scope, int $removed = 0): array
    {
        return array_filter([
            'data_scope' => $scope,
            'note' => $scope === GrowthScopeProvider::GROWTH ? 'Growth scope: quarantined keywords and articles excluded from growth (focus keyword quarantined) are not listed or counted.' : null,
            'pruned' => $removed > 0 ? $removed : null,
        ], static fn ($v) => $v !== null);
    }
}
