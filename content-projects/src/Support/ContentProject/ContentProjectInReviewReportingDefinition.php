<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

/**
 * Editorial status "Đã biên tập" — thin adapter over {@see ContentProjectEditorialStatus}.
 *
 * Matches only when an approval saved in Article Editor (or the Content Project approve
 * path) is valid for the current project job. Content Manager Save and Publishing Queue
 * membership are NOT approval. Repeated approvals never count an item twice.
 */
final class ContentProjectInReviewReportingDefinition
{
    public const FILTER = 'in_review_reporting';

    /**
     * @param  array<string, mixed>  $row
     */
    public static function matches(array $row): bool
    {
        return ContentProjectEditorialStatus::resolve($row) === ContentProjectEditorialStatus::EDITED;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function inPublishingQueue(array $row): bool
    {
        if (! empty($row['in_publishing_queue'])) {
            return true;
        }

        return trim((string) ($row['publishing_queued_at'] ?? '')) !== '';
    }
}
