<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\GscIntelligence\Collection;

use Illuminate\Support\Facades\DB;

/**
 * Resume points for GSC collection: one row per site, dataset, day and search type.
 * next_start_row is advanced only after the page was written, so a crash re-reads at most one page (idempotent upsert).
 */
final class GscCollectionCheckpointStore
{
    public const TABLE = 'seo_gsc_collection_checkpoints';

    public function get(int $siteId, string $dataset, string $day, string $searchType = 'web'): ?object
    {
        return DB::connection('omi_seo_ai')->table(self::TABLE)
            ->where('site_id', $siteId)->where('dataset', $dataset)
            ->where('metric_date', $day)->where('search_type', $searchType)
            ->first();
    }

    /** @return array<string, object> keyed by Y-m-d */
    public function forRange(int $siteId, string $dataset, string $from, string $to, string $searchType = 'web'): array
    {
        $out = [];
        $rows = DB::connection('omi_seo_ai')->table(self::TABLE)
            ->where('site_id', $siteId)->where('dataset', $dataset)->where('search_type', $searchType)
            ->whereBetween('metric_date', [$from, $to])
            ->get();
        foreach ($rows as $row) {
            $out[substr((string) $row->metric_date, 0, 10)] = $row;
        }

        return $out;
    }

    /** @param array<string, mixed> $fields */
    public function save(int $siteId, int $propertyId, string $dataset, string $day, array $fields, string $searchType = 'web'): void
    {
        $now = now();
        $key = ['site_id' => $siteId, 'dataset' => $dataset, 'metric_date' => $day, 'search_type' => $searchType];
        $existing = $this->get($siteId, $dataset, $day, $searchType);
        if ($existing === null) {
            DB::connection('omi_seo_ai')->table(self::TABLE)->insert($key + [
                'property_id' => $propertyId,
                'row_limit' => GscPaginatedCollector::ROW_LIMIT,
                'created_at' => $now,
                'updated_at' => $now,
            ] + $fields);

            return;
        }
        DB::connection('omi_seo_ai')->table(self::TABLE)->where('id', $existing->id)->update($fields + [
            'property_id' => $propertyId,
            'updated_at' => $now,
        ]);
    }
}
