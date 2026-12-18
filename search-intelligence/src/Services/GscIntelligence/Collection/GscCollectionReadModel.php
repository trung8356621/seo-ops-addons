<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only data contract for dashboards: Website Performance totals and query-coverage state per site.
 * Grouped SQL only; no row is loaded into PHP beyond one row per site/day.
 */
final class GscCollectionReadModel
{
    /** Months whose date×query rows reached 95% of the legacy single-request limit (25000). */
    public const LEGACY_ROW_LIMIT = 25000;

    public const LEGACY_CAP_WARNING = 23750;

    public function available(): bool
    {
        $schema = Schema::connection('omi_seo_ai');

        return $schema->hasTable('seo_gsc_site_daily_performance') && $schema->hasTable('seo_gsc_collection_checkpoints');
    }

    /**
     * @param  list<int>  $siteIds
     * @return array{available: bool, sites: array<int, array<string, mixed>>}
     */
    public function summary(array $siteIds, string $start, string $end): array
    {
        if ($siteIds === [] || ! $this->available()) {
            return ['available' => false, 'sites' => []];
        }
        $expected = (int) ((new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days) + 1;
        $sites = [];
        foreach ($siteIds as $siteId) {
            $sites[(int) $siteId] = [
                'site_id' => (int) $siteId,
                'performance' => [
                    'days_expected' => $expected, 'days_complete' => 0, 'complete' => false,
                    'clicks' => 0, 'impressions' => 0, 'ctr' => null, 'position' => null, 'monthly' => [],
                ],
                'query' => [
                    'days_expected' => $expected, 'days_paginated' => 0, 'days_failed' => 0, 'days_in_progress' => 0,
                    'pages' => 0, 'rows_fetched' => 0, 'legacy_capped_months' => [], 'status' => 'legacy_unverified',
                ],
            ];
        }

        $perf = DB::connection('omi_seo_ai')->table('seo_gsc_site_daily_performance')
            ->whereIn('site_id', $siteIds)
            ->whereBetween('metric_date', [$start, $end])
            ->selectRaw('site_id, metric_date, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(position * impressions) AS pos_w')
            ->groupBy('site_id', 'metric_date')
            ->get();
        $posWeight = [];
        foreach ($perf as $row) {
            $id = (int) $row->site_id;
            $month = substr((string) $row->metric_date, 0, 7);
            $sites[$id]['performance']['clicks'] += (int) $row->clicks;
            $sites[$id]['performance']['impressions'] += (int) $row->impressions;
            $posWeight[$id] = ($posWeight[$id] ?? 0.0) + (float) ($row->pos_w ?? 0);
            $m = $sites[$id]['performance']['monthly'][$month] ?? ['clicks' => 0, 'impressions' => 0];
            $m['clicks'] += (int) $row->clicks;
            $m['impressions'] += (int) $row->impressions;
            $sites[$id]['performance']['monthly'][$month] = $m;
        }

        $cps = DB::connection('omi_seo_ai')->table('seo_gsc_collection_checkpoints')
            ->whereIn('site_id', $siteIds)
            ->whereBetween('metric_date', [$start, $end])
            ->selectRaw('site_id, dataset, status, COUNT(*) AS days, SUM(pages_fetched) AS pages, SUM(rows_fetched) AS rows_fetched')
            ->groupBy('site_id', 'dataset', 'status')
            ->get();
        foreach ($cps as $row) {
            $id = (int) $row->site_id;
            if ($row->dataset === GscPaginatedCollector::DATASET_PERFORMANCE && $row->status === 'complete') {
                $sites[$id]['performance']['days_complete'] += (int) $row->days;
            }
            if ($row->dataset === GscPaginatedCollector::DATASET_QUERY) {
                $key = match ((string) $row->status) {
                    'complete' => 'days_paginated',
                    'failed' => 'days_failed',
                    default => 'days_in_progress',
                };
                $sites[$id]['query'][$key] += (int) $row->days;
                $sites[$id]['query']['pages'] += (int) $row->pages;
                $sites[$id]['query']['rows_fetched'] += (int) $row->rows_fetched;
            }
        }

        // Legacy months near the single-request cap, unless every in-window day of that month has since been paginated.
        // The cap applied to the whole calendar month, so the first (partial) month is counted from its 1st day:
        // the old request returned the early days first, which is exactly what cut the in-window tail.
        $monthRows = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
            ->whereIn('site_id', $siteIds)
            ->whereBetween('metric_date', [substr($start, 0, 7).'-01', $end])
            ->selectRaw('site_id, metric_date, COUNT(*) AS n')
            ->groupBy('site_id', 'metric_date')
            ->get();
        $rowsByMonth = [];
        foreach ($monthRows as $row) {
            $rowsByMonth[(int) $row->site_id][substr((string) $row->metric_date, 0, 7)] = ($rowsByMonth[(int) $row->site_id][substr((string) $row->metric_date, 0, 7)] ?? 0) + (int) $row->n;
        }
        $paginatedByMonth = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_gsc_collection_checkpoints')
            ->whereIn('site_id', $siteIds)->where('dataset', GscPaginatedCollector::DATASET_QUERY)->where('status', 'complete')
            ->whereBetween('metric_date', [$start, $end])
            ->get(['site_id', 'metric_date']) as $row) {
            $paginatedByMonth[(int) $row->site_id][substr((string) $row->metric_date, 0, 7)] = ($paginatedByMonth[(int) $row->site_id][substr((string) $row->metric_date, 0, 7)] ?? 0) + 1;
        }

        foreach ($sites as $id => $site) {
            $p = $site['performance'];
            $sites[$id]['performance']['complete'] = $p['days_complete'] >= $p['days_expected'];
            $sites[$id]['performance']['ctr'] = $p['impressions'] > 0 ? round($p['clicks'] / $p['impressions'] * 100, 2) : null;
            $sites[$id]['performance']['position'] = $p['impressions'] > 0 ? round(($posWeight[$id] ?? 0) / $p['impressions'], 2) : null;
            ksort($sites[$id]['performance']['monthly']);

            $capped = [];
            foreach ($rowsByMonth[$id] ?? [] as $month => $n) {
                if ($n < self::LEGACY_CAP_WARNING) {
                    continue;
                }
                $monthStart = max($start, $month.'-01');
                $monthEnd = min($end, (new \DateTimeImmutable($month.'-01'))->modify('last day of this month')->format('Y-m-d'));
                $daysInWindow = (int) ((new \DateTimeImmutable($monthStart))->diff(new \DateTimeImmutable($monthEnd))->days) + 1;
                if (($paginatedByMonth[$id][$month] ?? 0) < $daysInWindow) {
                    $capped[] = $month;
                }
            }
            sort($capped);
            $q = $sites[$id]['query'];
            $sites[$id]['query']['legacy_capped_months'] = $capped;
            $sites[$id]['query']['status'] = match (true) {
                $q['days_failed'] > 0 => 'failed_days',
                $q['days_paginated'] >= $q['days_expected'] => 'paginated',
                $capped !== [] => 'legacy_capped',
                $q['days_paginated'] > 0 || $q['days_in_progress'] > 0 => 'partially_paginated',
                default => 'legacy_unverified',
            };
        }

        return ['available' => true, 'sites' => $sites];
    }
}
