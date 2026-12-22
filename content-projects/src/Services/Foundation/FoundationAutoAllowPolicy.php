<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

/**
 * Auto Allow of Keyword Foundation proposals (Chuyển Topic, Cách ly): the single rule used when the Agent proposes
 * (SiteFoundationService::propose) and when proposals stored before the rule existed are evaluated (autoAllow).
 *
 * Ordinary proposals are allowed by the system once the semantic check supports them. What the evidence does not
 * settle goes back to the Agent once; what the Agent cannot settle either is parked (kept as it is, not used, with the
 * reason), not handed to the Owner. Only special cases and real conflicts go to the Owner. Pure: the caller reads the
 * facts, this class never touches the database.
 */
final class FoundationAutoAllowPolicy
{
    public const VERSION = 'kf.auto_allow.v4';

    public const MIN_CONFIDENCE = 0.5;

    /** Doubts that only say "I could not tell": the Agent compares again with the data at hand before anything else. */
    public const AGENT_DOUBTS = ['unclear_meaning', 'semantic_unresolved'];

    /** Why a Keyword is parked: no change, not used for growth, nobody has to act. */
    public const PARKED = [
        'semantic_unresolved' => 'Agent đã đối chiếu dữ liệu hiện có nhưng chưa xác định được nghĩa.',
        'low_confidence' => 'Agent đã xem lại nhưng vẫn báo độ tin cậy dưới 50%, hoặc Cách ly mà không báo độ tin cậy.',
        'not_supported' => 'Agent đã xem lại nhưng lựa chọn vẫn trái với Keyword hoặc trang.',
    ];

    /** Why a proposal needs the Owner. */
    public const EXCEPTIONS = [
        'doubt' => 'Nghi vấn: Keyword hợp với nhiều nhóm hoặc phạm vi kinh doanh khác nhau.',
        'reopened' => 'Owner đã mở lại để tự xem.',
        'live_seo_target' => 'Xung đột: đề xuất Cách ly Keyword đang là SEO target của một bài.',
        'locked_topic' => 'Xung đột: Keyword đang khóa hoặc gắn tay ở Topic khác (Apply từ chối chuyển khi còn khóa).',
        'page_topic_conflict' => 'Xung đột: trang đang SEO thuộc Topic khác, Agent đã xem lại và vẫn đề nghị chuyển.',
        'legacy_new_topic' => 'Đề xuất Topic mới của phiên bản cũ.',
    ];

    /**
     * @param  array<string, mixed>  $p  stored proposal
     * @param  array{semantic_flags?: list<string>, live_target?: bool, locked_topic?: bool, reopened?: bool, semantic?: ?array<string, mixed>}  $facts
     * @return array{outcome: string, code: ?string}  auto | corrected | agent | parked | owner
     */
    public static function outcome(string $decision, array $p, array $facts = []): array
    {
        $code = self::exception($decision, $p, $facts);
        $check = $facts['semantic'] ?? null;
        $reviewed = is_array($p['semantic_review'] ?? null);
        if ($code === 'doubt' && in_array($p['doubt']['reason'] ?? null, self::AGENT_DOUBTS, true)) {
            if (($facts['reopened'] ?? false) === true) {
                return ['outcome' => 'owner', 'code' => 'reopened'];
            }

            return $reviewed ? ['outcome' => 'parked', 'code' => 'semantic_unresolved'] : ['outcome' => 'agent', 'code' => 'unclear_meaning'];
        }
        // A conflict stays the Owner's, except when the Quarantine only rests on a damaged text: that is not a conflict yet.
        if ($code !== null && $code !== 'low_confidence' && ! ($code === 'live_seo_target' && ! $reviewed && ($check['codes'] ?? []) === ['text_error_not_junk'])) {
            return ['outcome' => 'owner', 'code' => $code];
        }
        if ($reviewed && in_array('page_already_in_topic', $check['codes'] ?? [], true)) {
            return ['outcome' => 'owner', 'code' => 'page_topic_conflict'];
        }
        if ($reviewed) {
            if ($code !== null) {
                return ['outcome' => 'parked', 'code' => $code];
            }

            return array_intersect($check['codes'] ?? [], FoundationSemanticCheck::NOT_ANSWERED_BY_REVIEW) !== []
                ? ['outcome' => 'parked', 'code' => 'not_supported'] : ['outcome' => 'auto', 'code' => null];
        }
        if (($check['verdict'] ?? null) === 'corrected') {
            return ['outcome' => 'corrected', 'code' => null];
        }
        if (($check['verdict'] ?? null) === 'agent') {
            return ['outcome' => 'agent', 'code' => $check['codes'][0] ?? null];
        }

        return $code === null ? ['outcome' => 'auto', 'code' => null] : ['outcome' => 'agent', 'code' => $code];
    }

    /**
     * @param  array<string, mixed>  $p  stored proposal
     * @param  array{semantic_flags?: list<string>, live_target?: bool, locked_topic?: bool, reopened?: bool}  $facts
     * @return string|null  exception code, or null when nothing speaks against the proposal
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
