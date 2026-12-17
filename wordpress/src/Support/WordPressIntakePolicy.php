<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Support;

/**
 * WP Intake (WordPress → SEO-OPS), one rule for full sync, delta sync, push-sync and Site Sync v3.
 *
 * - Only WordPress `publish` content creates a new SEO-OPS Article or updates its content.
 * - Draft / Pending / Future / Private never create an Article. An already-mapped Article keeps
 *   its data and history; only the real WP status is recorded (and drift is flagged).
 * - A missing WP status is `unknown` — never inferred as draft or publish.
 * - Taxonomy terms have no post status and are always eligible.
 * - Held items are not deletions: callers must still mark them as seen.
 */
final class WordPressIntakePolicy
{
    /**
     * @param  array<string, mixed>  $item
     */
    public static function wpStatus(array $item, bool $isTerm): string
    {
        if ($isTerm) {
            return ObservedWordPressPostStatus::PUBLISH;
        }

        $raw = strtolower(trim((string) ($item['status'] ?? $item['post_status'] ?? '')));

        return match ($raw) {
            'publish', 'published' => ObservedWordPressPostStatus::PUBLISH,
            'draft', 'auto-draft' => ObservedWordPressPostStatus::DRAFT,
            'pending' => ObservedWordPressPostStatus::PENDING,
            'future', 'scheduled' => ObservedWordPressPostStatus::FUTURE,
            'private' => ObservedWordPressPostStatus::PRIVATE,
            'trash', 'trashed' => ObservedWordPressPostStatus::TRASH,
            default => ObservedWordPressPostStatus::UNKNOWN,
        };
    }

    public static function mayCreateArticle(string $wpStatus): bool
    {
        return $wpStatus === ObservedWordPressPostStatus::PUBLISH;
    }

    public static function mayApplyContent(string $wpStatus): bool
    {
        return $wpStatus === ObservedWordPressPostStatus::PUBLISH;
    }
}
