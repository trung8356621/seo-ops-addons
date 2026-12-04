<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

/**
 * Editorial status "Cần biên tập" — thin adapter over {@see ContentProjectEditorialStatus}.
 *
 * Generated successfully for the current project job AND no valid approval for that job.
 * Not per-viewer "unread" state, not Content Manager Save: one item, one editorial status.
 * Filter key `recently_completed` kept for query-string compatibility.
 */
final class ContentProjectRecentlyCompletedDefinition
{
    public const FILTER = 'recently_completed';

    /**
     * @param  array<string, mixed>  $row
     */
    public static function matches(array $row): bool
    {
        return ContentProjectEditorialStatus::resolve($row) === ContentProjectEditorialStatus::NEEDS_EDITING;
    }

    public static function parseTimestamp(mixed $value): ?\Carbon\CarbonInterface
    {
        if ($value instanceof \Carbon\CarbonInterface) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return \Carbon\Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function sortNewestFirst(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            $aAt = self::parseTimestamp($a['generation_completed_at'] ?? null);
            $bAt = self::parseTimestamp($b['generation_completed_at'] ?? null);
            if ($aAt === null && $bAt === null) {
                return ((int) ($b['task_id'] ?? 0)) <=> ((int) ($a['task_id'] ?? 0));
            }
            if ($aAt === null) {
                return 1;
            }
            if ($bAt === null) {
                return -1;
            }
            $cmp = $bAt <=> $aAt;
            if ($cmp !== 0) {
                return $cmp;
            }

            return ((int) ($b['task_id'] ?? 0)) <=> ((int) ($a['task_id'] ?? 0));
        });

        return $rows;
    }
}
