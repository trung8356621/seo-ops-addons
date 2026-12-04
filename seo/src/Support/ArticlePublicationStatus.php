<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Support;

use Omnichannel\Addons\Content\Models\SeoArticle;

/**
 * Canonical publication status for read projections (V2.5).
 *
 * WordPress sync stores `publish`, the editor stores `published`; both mean the same business state.
 * Projections expose `status` (canonical) next to `stored_status` (raw value). No data is migrated.
 */
final class ArticlePublicationStatus
{
    public const PUBLISHED = 'published';

    public static function canonical(?string $stored): string
    {
        $value = strtolower(trim((string) $stored));
        if ($value === '') {
            return 'unknown';
        }

        return in_array($value, SeoArticle::PUBLISHED_STATUSES, true) ? self::PUBLISHED : $value;
    }

    public static function isPublished(?string $stored): bool
    {
        return self::canonical($stored) === self::PUBLISHED;
    }

    /**
     * Stored values that match a requested status filter (canonical or raw).
     *
     * @return list<string>
     */
    public static function storedValuesFor(string $requested): array
    {
        $requested = strtolower(trim($requested));

        return in_array($requested, SeoArticle::PUBLISHED_STATUSES, true) ? SeoArticle::PUBLISHED_STATUSES : [$requested];
    }
}
