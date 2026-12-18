<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Distinguishes unsynced dates, synced-empty dates, errors, and measured zeros.
 * Does not invent Query × Page from separate query and page tables.
 */
final class PlanningGscCoverage
{
    public const DATA_LAG_DAYS = 2;

    public const WINDOW_MONTHS = 12;

    /**
     * @return array{start: string, end: string, complete_end: string}
     */
    public static function rollingWindow(?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $completeEnd = $today->modify('-'.self::DATA_LAG_DAYS.' days');
        $start = $completeEnd->modify('-'.self::WINDOW_MONTHS.' months')->modify('+1 day');

        return [
            'start' => $start->format('Y-m-d'),
            'end' => $completeEnd->format('Y-m-d'),
            'complete_end' => $completeEnd->format('Y-m-d'),
        ];
    }

    /**
     * @return list<string> YYYY-MM covering the rolling window
     */
    public static function monthKeys(string $start, string $end): array
    {
        return PlanningMath::monthsBetween(substr($start, 0, 7), substr($end, 0, 7));
    }

    /**
     * @param  list<string>  $presentDates  dates that have at least one daily fact row
     * @param  list<string>  $syncedEmptyDates  dates the sync recorded as empty (no rows)
     * @return array<string, mixed>
     */
    public static function summarize(
        string $start,
        string $end,
        array $presentDates,
        array $syncedEmptyDates,
        bool $snapshotOnly,
        ?string $error,
        bool $blank,
    ): array {
        $present = array_fill_keys($presentDates, true);
        $empty = array_fill_keys($syncedEmptyDates, true);
        $missing = [];
        $zero = [];
        $cursor = new \DateTimeImmutable($start);
        $last = new \DateTimeImmutable($end);
        $expected = 0;
        while ($cursor <= $last) {
            $day = $cursor->format('Y-m-d');
            $expected++;
            if (isset($present[$day])) {
                $cursor = $cursor->modify('+1 day');
                continue;
            }
            if (isset($empty[$day])) {
                $zero[] = $day;
            } else {
                $missing[] = $day;
            }
            $cursor = $cursor->modify('+1 day');
        }

        $status = 'ready';
        if ($blank) {
            $status = 'blank';
        } elseif ($error !== null && $error !== '') {
            $status = 'error';
        } elseif ($snapshotOnly) {
            $status = 'snapshot_only';
        } elseif ($missing !== [] && $presentDates === [] && $zero === []) {
            $status = 'unsynced';
        } elseif ($missing !== []) {
            $status = 'partial';
        } elseif (count($presentDates) + count($zero) < $expected) {
            $status = 'short';
        }

        return [
            'status' => $status,
            'expected_days' => $expected,
            'present_days' => count($presentDates),
            'synced_empty_days' => count($zero),
            'missing_days' => count($missing),
            'missing_sample' => array_slice($missing, 0, 40),
            'missing_months' => array_values(array_unique(array_map(static fn (string $day): string => substr($day, 0, 7), $missing))),
            'coverage_ratio' => $expected > 0 ? round((count($presentDates) + count($zero)) / $expected, 4) : 0,
            'short_of_twelve_months' => $missing !== [] || count($presentDates) + count($zero) < $expected,
            'snapshot_only' => $snapshotOnly,
            'error' => $error,
            'blank' => $blank,
        ];
    }
}
