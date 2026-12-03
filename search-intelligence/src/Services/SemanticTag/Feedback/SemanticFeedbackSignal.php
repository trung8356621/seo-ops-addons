<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback;

/**
 * Behavioral feedback taxonomy (V1). A signal is a STATE of one article towards one learning object, not a
 * click counter: the article's contribution is replaced by its latest state, so repeated clicks, retries and
 * undo never inflate statistics.
 *
 * Kinds (learning objects):
 * - tag_context   (subject = tag label key)                      Tag fits the topic of the source article.
 * - tag_phrase    (subject = tag label key, object = phrase key)  Phrase belongs to the tag.
 * - anchor_target (subject = anchor phrase key, object = target article id)  Target fits the anchor + context.
 *
 * Contribution weights per state (positive / negative, each in [0, 1] per article):
 * - tag_context:   dismissed 0/1.0 · custom 0.7/0 · linked 1.0/0
 * - tag_phrase:    pos 0.6/0 · neg 0/0.6 · linked 1.0/0
 * - anchor_target: linked 1.0/0 · replaced 0/0.3 (preference, not "wrong") · removed 0/0.15 (weak;
 *                  0/0 when the same article had confirmed that link: the editor withdrew it)
 * - none: no contribution (undo / restore). Not acting, not clicking, not choosing is never a signal.
 *
 * Server-verified "linked" (Save ACK + confirm gate) is never downgraded by a later client positive / neutral
 * state; an explicit client negative still replaces it.
 */
final class SemanticFeedbackSignal
{
    public const KIND_TAG_CONTEXT = 'tag_context';

    public const KIND_TAG_PHRASE = 'tag_phrase';

    public const KIND_ANCHOR_TARGET = 'anchor_target';

    public const KINDS = [self::KIND_TAG_CONTEXT, self::KIND_TAG_PHRASE, self::KIND_ANCHOR_TARGET];

    public const STATE_NONE = 'none';

    public const STATE_LINKED = 'linked';

    /** @var array<string, array<string, array{0: float, 1: float}>> kind => state => [positive, negative] */
    private const WEIGHTS = [
        self::KIND_TAG_CONTEXT => [
            'dismissed' => [0.0, 1.0],
            'custom' => [0.7, 0.0],
            'linked' => [1.0, 0.0],
            'none' => [0.0, 0.0],
        ],
        self::KIND_TAG_PHRASE => [
            'pos' => [0.6, 0.0],
            'neg' => [0.0, 0.6],
            'linked' => [1.0, 0.0],
            'none' => [0.0, 0.0],
        ],
        self::KIND_ANCHOR_TARGET => [
            'linked' => [1.0, 0.0],
            'replaced' => [0.0, 0.3],
            'removed' => [0.0, 0.15],
            'none' => [0.0, 0.0],
        ],
    ];

    private const NEGATIVE_STATES = ['dismissed', 'neg', 'replaced', 'removed'];

    public static function valid(string $kind, string $state): bool
    {
        return isset(self::WEIGHTS[$kind][$state]);
    }

    /**
     * Next contribution for (kind, incoming state) given the article's current state.
     *
     * @return array{state: string, positive: float, negative: float}|null  null = keep the current one
     */
    public static function resolve(string $kind, string $incoming, ?string $current): ?array
    {
        if (! self::valid($kind, $incoming)) {
            return null;
        }
        if ($current === self::STATE_LINKED && ! in_array($incoming, self::NEGATIVE_STATES, true) && $incoming !== self::STATE_LINKED) {
            return null; // server-verified link outranks client positive / neutral states
        }
        [$pos, $neg] = self::WEIGHTS[$kind][$incoming];
        if ($kind === self::KIND_ANCHOR_TARGET && $incoming === 'removed' && $current === self::STATE_LINKED) {
            [$pos, $neg] = [0.0, 0.0]; // withdrawn: the same article confirmed it before
        }

        return ['state' => $incoming, 'positive' => $pos, 'negative' => $neg];
    }
}
