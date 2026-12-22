<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

/**
 * Auto Allow of Keyword Foundation proposals (Chuyển Topic, Cách ly): the single rule used when the Agent proposes
 * (SiteFoundationService::propose) and when proposals stored before the rule existed are evaluated (autoAllow).
 *
 * Ordinary proposals are allowed by the system. Only special cases and real conflicts go to the Owner. Pure: the
 * caller reads the facts, this class never touches the database.
 */
final class FoundationAutoAllowPolicy
{
    public const VERSION = 'kf.auto_allow.v2';

    public const MIN_CONFIDENCE = 0.5;

    /** Why a proposal needs the Owner. */
    public const EXCEPTIONS = [
        'doubt' => 'Nghi vấn: Agent không xác định được nghĩa hoặc phạm vi của Keyword.',
        'reopened' => 'Owner đã mở lại để tự xem.',
        'live_seo_target' => 'Xung đột: đề xuất Cách ly Keyword đang là SEO target của một bài.',
        'locked_topic' => 'Xung đột: Keyword đang khóa hoặc gắn tay ở Topic khác (Apply từ chối chuyển khi còn khóa).',
        'low_confidence' => 'Agent tự báo độ tin cậy dưới 50%, hoặc đề xuất Cách ly mà không báo độ tin cậy.',
        'legacy_new_topic' => 'Đề xuất Topic mới của phiên bản cũ.',
    ];

    /**
     * @param  array<string, mixed>  $p  stored proposal
     * @param  array{semantic_flags?: list<string>, live_target?: bool, locked_topic?: bool, reopened?: bool}  $facts
     * @return string|null  exception code, or null when the proposal is allowed automatically
     */
    public static function exception(string $decision, array $p, array $facts = []): ?string
    {
        if (is_array($p['doubt'] ?? null) && ! is_array($p['doubt']['resolution'] ?? null)) {
            return 'doubt';
        }
        if (($facts['reopened'] ?? false) === true) {
            return 'reopened';
        }
        $quarantine = $decision === 'quarantine';
        if (! $quarantine && ! FoundationReviewModel::isTopicRef($p['topic_ref'] ?? null)) {
            return 'legacy_new_topic';
        }
        if ($quarantine && ($facts['live_target'] ?? false) === true) {
            return 'live_seo_target';
        }
        if (! $quarantine && ($facts['locked_topic'] ?? false) === true) {
            return 'locked_topic';
        }
        if ($quarantine && ($facts['semantic_flags'] ?? []) !== []) {
            return null; // Semantic Engine and Agent agree: confidence is not needed
        }
        $confidence = $p['confidence'] ?? null;
        if (! is_numeric($confidence)) {
            // A missing number is not a conflict: an ordinary Topic assignment is allowed. Removing a Keyword from growth
            // (Cách ly) without any stated certainty still needs the Owner.
            return $quarantine ? 'low_confidence' : null;
        }

        return (float) $confidence >= self::MIN_CONFIDENCE ? null : 'low_confidence';
    }

    /**
     * The Owner already decided the same proposal for the same phrase in an earlier run: reuse that decision.
     *
     * @param  array<string, mixed>  $p  new proposal
     * @param  array{state: string, decision: ?string, proposal: array<string, mixed>}|null  $prior  latest Owner-decided row
     * @return string|null  approved | rejected, or null when the earlier decision is about something else
     */
    public static function inheritedState(string $decision, array $p, ?array $prior): ?string
    {
        if ($prior === null || ! in_array($prior['proposal']['decision_source'] ?? null, ['owner', 'inherited'], true)) {
            return null;
        }
        $same = $decision === 'quarantine'
            ? $prior['decision'] === 'quarantine'
            : $prior['decision'] !== 'quarantine' && isset($p['topic_ref']) && ($prior['proposal']['topic_ref'] ?? null) === $p['topic_ref'];
        if (! $same) {
            return null;
        }

        return match ($prior['state']) {
            'rejected' => 'rejected',
            'approved', 'applied' => 'approved',
            default => null,
        };
    }
}
