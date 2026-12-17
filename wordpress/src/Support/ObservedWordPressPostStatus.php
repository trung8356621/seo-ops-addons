<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Support;

/**
 * WordPress-observed post status. Never mix with Laravel publish-queue workflow.
 */
final class ObservedWordPressPostStatus
{
    public const DRAFT = 'draft';

    public const PENDING = 'pending';

    public const FUTURE = 'future';

    public const PUBLISH = 'publish';

    public const TRASH = 'trash';

    public const MISSING = 'missing';

    public const PRIVATE = 'private';

    /** WordPress did not report a status — never inferred (WP Intake). */
    public const UNKNOWN = 'unknown';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return [
            self::DRAFT,
            self::PENDING,
            self::FUTURE,
            self::PUBLISH,
            self::TRASH,
            self::MISSING,
            self::PRIVATE,
            self::UNKNOWN,
        ];
    }

    public static function normalize(?string $status): string
    {
        $value = strtolower(trim((string) $status));
        if ($value === 'private') {
            return self::PRIVATE;
        }

        if ($value === '' || $value === 'auto-draft') {
            return $value === '' ? self::UNKNOWN : self::DRAFT;
        }

        return in_array($value, self::values(), true) ? $value : self::UNKNOWN;
    }

    /** Only WordPress `publish` counts as published for SEO-OPS (no WP Draft / Scheduled publishing). */
    public static function isPublished(?string $status): bool
    {
        return strtolower(trim((string) $status)) === self::PUBLISH;
    }

    public static function isLiveOnSite(string $status): bool
    {
        return in_array($status, [self::PUBLISH, self::FUTURE], true);
    }
}
