<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\ContentProject;

use Omnichannel\Addons\WordPress\Support\ObservedWordPressPostStatus;

/**
 * "Đã xuất bản thực tế" for statistics and list filters only (Projects list column, Project
 * detail editorial cards and Published filter).
 *
 * Built on the canonical evidence ({@see ContentProjectPublishedEvidence}) with one stricter
 * rule: when WordPress has been observed, only `publish` counts — `future` (scheduled, not
 * visible yet), draft, pending, private, trash and missing do not. Without an observed status
 * the canonical fallback applies (publisher success stamp while still in the Publishing Queue).
 *
 * Never used for item lifecycle, badges, action guards or Publishing Queue state: a successful
 * Publishing Queue run stays "published" in its own history even if WordPress is later draft.
 */
final class ContentProjectPublishedStatistics
{
    public const ACTUAL_STATUS = ObservedWordPressPostStatus::PUBLISH;

    /**
     * @param  array<string, mixed>  $row  observed_post_status + the keys of
     *                                      {@see ContentProjectPublishedDefinition::matches()}
     */
    public static function isPublished(array $row): bool
    {
        $observed = strtolower(trim((string) ($row['observed_post_status'] ?? '')));
        if ($observed !== '') {
            return $observed === self::ACTUAL_STATUS;
        }

        return ContentProjectPublishedDefinition::matches($row);
    }
}
