<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Omnichannel\Addons\SearchIntelligence\Models\SeoGscProperty;
use Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\GscFactHashService;

/**
 * Bulk upsert of date×query rows into seo_gsc_daily_metrics, at most 1000 rows per statement.
 * data_hash is computed exactly like GscLegacySyncDailyFactsWriter, so rows collected before pagination are
 * updated in place (REPLACE values) instead of duplicated.
 */
final class GscQueryRowsBulkWriter
{
    public const TABLE = 'seo_gsc_daily_metrics';

    public function __construct(private readonly GscFactHashService $hash) {}

    /** @param list<array<string, mixed>> $apiRows GSC rows with keys [date, query] */
    public function write(SeoGscProperty $property, array $apiRows, string $sourceRef): int
    {
        $propertyRef = (string) $property->public_ref;
        $now = now();
        $byHash = [];
        foreach ($apiRows as $row) {
            $keys = is_array($row) ? ($row['keys'] ?? null) : null;
            if (! is_array($keys) || count($keys) < 2) {
                continue;
            }
            $date = trim((string) $keys[0]);
            $query = trim((string) $keys[1]);
            if ($date === '' || $query === '') {
                continue;
            }
            $normalized = Str::lower($query);
            $dataHash = $this->hash->dataHash($propertyRef, $date, $normalized, '', '', '', 'none');
            $clicks = (int) ($row['clicks'] ?? 0);
            $impressions = (int) ($row['impressions'] ?? 0);
            $position = isset($row['position']) ? (float) $row['position'] : null;
            if (isset($byHash[$dataHash])) {
                // Case variants of one query in the same page share a hash: combine them (one statement cannot touch a row twice).
                $prev = $byHash[$dataHash];
                $totalImpr = $prev['impressions'] + $impressions;
                $position = ($prev['position'] !== null && $position !== null && $totalImpr > 0)
                    ? (($prev['position'] * $prev['impressions']) + ($position * $impressions)) / $totalImpr
                    : ($prev['position'] ?? $position);
                $clicks += $prev['clicks'];
                $impressions = $totalImpr;
            }
            $byHash[$dataHash] = [
                'tenant_id' => null,
                'site_id' => (int) $property->site_id,
                'property_id' => (int) $property->id,
                'metric_date' => $date,
                'search_type' => 'web',
                'query' => mb_substr($query, 0, 500),
                'normalized_query' => mb_substr($normalized, 0, 500),
                'normalized_query_hash' => hash('sha256', $normalized),
                'page' => null,
                'normalized_page' => null,
                'normalized_page_hash' => null,
                'country' => null,
                'device' => null,
                'search_appearance' => null,
                'clicks' => $clicks,
                'impressions' => $impressions,
                'ctr' => $impressions > 0 ? round($clicks / $impressions, 6) : 0.0,
                'position' => $position !== null ? round($position, 3) : null,
                'source' => 'gsc_api',
                'source_ref' => mb_substr($sourceRef, 0, 128),
                'data_hash' => $dataHash,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($byHash === []) {
            return 0;
        }
        $written = 0;
        foreach (array_chunk(array_values($byHash), GscPaginatedCollector::WRITE_CHUNK) as $chunk) {
            DB::connection('omi_seo_ai')->table(self::TABLE)->upsert(
                $chunk,
                ['property_id', 'data_hash'],
                ['metric_date', 'query', 'normalized_query', 'normalized_query_hash', 'clicks', 'impressions', 'ctr', 'position', 'source', 'source_ref', 'updated_at'],
            );
            $written += count($chunk);
        }

        return $written;
    }

    /** @param list<array<string, mixed>> $apiRows GSC rows with keys [date] */
    public function writePerformance(SeoGscProperty $property, array $apiRows, string $sourceRef): int
    {
        $now = now();
        $rows = [];
        foreach ($apiRows as $row) {
            $date = trim((string) (is_array($row) ? ($row['keys'][0] ?? '') : ''));
            if ($date === '') {
                continue;
            }
            $rows[$date] = [
                'site_id' => (int) $property->site_id,
                'property_id' => (int) $property->id,
                'metric_date' => $date,
                'search_type' => 'web',
                'clicks' => (int) ($row['clicks'] ?? 0),
                'impressions' => (int) ($row['impressions'] ?? 0),
                'ctr' => isset($row['ctr']) ? round((float) $row['ctr'], 8) : null,
                'position' => isset($row['position']) ? round((float) $row['position'], 4) : null,
                'source' => 'gsc_api',
                'source_ref' => mb_substr($sourceRef, 0, 128),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk(array_values($rows), GscPaginatedCollector::WRITE_CHUNK) as $chunk) {
            DB::connection('omi_seo_ai')->table('seo_gsc_site_daily_performance')->upsert(
                $chunk,
                ['property_id', 'metric_date', 'search_type'],
                ['site_id', 'clicks', 'impressions', 'ctr', 'position', 'source', 'source_ref', 'updated_at'],
            );
        }

        return count($rows);
    }
}
