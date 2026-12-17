<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Integer allocation: largest remainder, stable tie-break by key then original order.
 */
final class PlanningMath
{
    /**
     * @param  array<string|int, float|int>  $weights  non-negative weights, need not sum to 100
     * @return array<string|int, int>
     */
    public static function allocate(int $total, array $weights): array
    {
        $keys = array_keys($weights);
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = 0;
        }
        if ($total <= 0 || $keys === []) {
            return $out;
        }

        $positive = [];
        $sum = 0.0;
        foreach ($weights as $key => $weight) {
            $w = max(0.0, (float) $weight);
            $positive[$key] = $w;
            $sum += $w;
        }
        if ($sum <= 0.0) {
            return $out;
        }

        $remainders = [];
        $assigned = 0;
        $order = 0;
        foreach ($positive as $key => $weight) {
            $exact = ($total * $weight) / $sum;
            $floor = (int) floor($exact);
            $out[$key] = $floor;
            $assigned += $floor;
            $remainders[] = ['key' => $key, 'rem' => $exact - $floor, 'order' => $order++];
        }

        usort($remainders, static function (array $a, array $b): int {
            if ($a['rem'] === $b['rem']) {
                $ka = (string) $a['key'];
                $kb = (string) $b['key'];
                if ($ka === $kb) {
                    return $a['order'] <=> $b['order'];
                }

                return $ka <=> $kb;
            }

            return $b['rem'] <=> $a['rem'];
        });

        $left = $total - $assigned;
        for ($i = 0; $i < $left; $i++) {
            $out[$remainders[$i]['key']]++;
        }

        return $out;
    }

    /**
     * @return list<string> YYYY-MM inclusive
     */
    public static function monthsBetween(string $start, string $end): array
    {
        if (preg_match('/^\d{4}-\d{2}$/', $start) !== 1 || preg_match('/^\d{4}-\d{2}$/', $end) !== 1) {
            return [];
        }
        $cursor = \DateTimeImmutable::createFromFormat('Y-m-d', $start.'-01');
        $last = \DateTimeImmutable::createFromFormat('Y-m-d', $end.'-01');
        if ($cursor === false || $last === false || $cursor > $last) {
            return [];
        }
        $months = [];
        while ($cursor <= $last) {
            $months[] = $cursor->format('Y-m');
            $cursor = $cursor->modify('+1 month');
        }

        return $months;
    }

    public static function ctr(int $clicks, int $impressions): ?float
    {
        if ($impressions <= 0) {
            return $impressions === 0 && $clicks === 0 ? 0.0 : null;
        }

        return round(($clicks / $impressions) * 100, 2);
    }

    /**
     * Impression-weighted average position. Rows with impressions <= 0 are ignored.
     *
     * @param  list<array{position?: float|int|null, impressions?: int}>  $rows
     */
    public static function weightedPosition(array $rows): ?float
    {
        $weight = 0;
        $sum = 0.0;
        foreach ($rows as $row) {
            $impr = (int) ($row['impressions'] ?? 0);
            $pos = $row['position'] ?? null;
            if ($impr <= 0 || $pos === null || (float) $pos <= 0) {
                continue;
            }
            $weight += $impr;
            $sum += ((float) $pos) * $impr;
        }

        return $weight > 0 ? round($sum / $weight, 2) : null;
    }
}
