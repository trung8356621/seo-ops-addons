<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Support;

/**
 * Publish Integrity: decides whether a Content Project publish may be confirmed.
 *
 * A publish is confirmed only when WordPress itself reports `publish` (real response or a live
 * observe) AND the content that had to be delivered is known to be on WordPress. A synthetic
 * "skipped" editor-sync response is never evidence on its own.
 */
final class WordPressPublishDeliveryEvidence
{
    public const REASON_CONFIRMED = 'confirmed';

    /** Editor-sync skipped with no local body and no proof SEO-OPS content ever reached WP. */
    public const REASON_CONTENT_MISSING = 'wp_publish_content_missing';

    /** WordPress answered, but the post is not `publish` (draft, pending, future, private, trash, missing). */
    public const REASON_NOT_PUBLISHED = 'wp_publish_not_confirmed';

    /** No WordPress status available (observe failed / timed out). */
    public const REASON_OBSERVE_FAILED = 'wp_publish_observe_failed';

    public const SOURCE_WP_RESPONSE = 'wp_response';

    public const SOURCE_WP_OBSERVE = 'wp_observe';

    public const SOURCE_SKIP = 'editor_sync_skip';

    /** Skip reasons that mean the payload already matches what WordPress holds. */
    public const CONTENT_MATCH_SKIP_REASONS = ['fingerprint_match', 'body_content_match'];

    /** Skip reasons that mean local data is missing/incomplete (nothing was compared with WP). */
    public const INCOMPLETE_SKIP_REASONS = ['no_local_unsynced_body'];

    /**
     * @return list<string>
     */
    public static function rejectionCodes(): array
    {
        return [self::REASON_CONTENT_MISSING, self::REASON_NOT_PUBLISHED, self::REASON_OBSERVE_FAILED];
    }

    public static function isSyntheticResponse(?array $response): bool
    {
        return is_array($response) && (($response['skipped'] ?? false) === true || ($response['synthetic'] ?? false) === true);
    }

    /**
     * @param  array<string, mixed>|null  $wpResponse  Real or synthetic editor-sync decoded body; null = caller has none.
     * @param  bool  $publishedContentKnown  SEO-OPS delivered the current content earlier (remembered published hash).
     * @param  callable(): array<string, mixed>  $observe  Live WP observe: ['ok' => bool, 'observed_post_status' => string].
     * @return array{confirmed: bool, reason: string, wp_status: string|null, source: string, skip_reason: string|null}
     */
    public static function evaluate(?array $wpResponse, bool $publishedContentKnown, callable $observe): array
    {
        $skipReason = null;

        if (is_array($wpResponse) && ! self::isSyntheticResponse($wpResponse)) {
            $status = strtolower(trim((string) ($wpResponse['status'] ?? $wpResponse['post_status'] ?? '')));
            if ($status !== '') {
                return self::fromStatus($status, self::SOURCE_WP_RESPONSE, null);
            }
        } elseif (self::isSyntheticResponse($wpResponse)) {
            $skipReason = trim((string) ($wpResponse['skip_reason'] ?? '')) ?: 'unknown';
            $contentOnWp = in_array($skipReason, self::CONTENT_MATCH_SKIP_REASONS, true) || $publishedContentKnown;
            if (! $contentOnWp) {
                return [
                    'confirmed' => false,
                    'reason' => self::REASON_CONTENT_MISSING,
                    'wp_status' => null,
                    'source' => self::SOURCE_SKIP,
                    'skip_reason' => $skipReason,
                ];
            }
        }

        $observed = $observe();
        if (! ($observed['ok'] ?? false)) {
            return [
                'confirmed' => false,
                'reason' => self::REASON_OBSERVE_FAILED,
                'wp_status' => null,
                'source' => self::SOURCE_WP_OBSERVE,
                'skip_reason' => $skipReason,
            ];
        }

        return self::fromStatus((string) ($observed['observed_post_status'] ?? ''), self::SOURCE_WP_OBSERVE, $skipReason);
    }

    /**
     * @return array{confirmed: bool, reason: string, wp_status: string|null, source: string, skip_reason: string|null}
     */
    private static function fromStatus(string $status, string $source, ?string $skipReason): array
    {
        $normalized = ObservedWordPressPostStatus::normalize($status);

        return [
            'confirmed' => $normalized === ObservedWordPressPostStatus::PUBLISH,
            'reason' => $normalized === ObservedWordPressPostStatus::PUBLISH ? self::REASON_CONFIRMED : self::REASON_NOT_PUBLISHED,
            'wp_status' => $normalized,
            'source' => $source,
            'skip_reason' => $skipReason,
        ];
    }
}
