<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Support;

/**
 * Shared anchor phrase quality lists (moved verbatim from InternalLinkV2Suggester, behaviour unchanged).
 *
 * - isGenericAnchor(): the Internal Link V2 rule (needs 2 distinctive tokens of >= 3 chars, or one >= 10 chars).
 * - isGenericPhrase(): only the explicit generic list + "no content token"; used by Semantic Tag discovery,
 *   where short Vietnamese compounds ("túi da", "in lụa") must stay linkable.
 */
final class AnchorPhraseQuality
{
    /** @var list<string> */
    public const GENERIC_ANCHORS = [
        'doanh nghiệp',
        'chất liệu',
        'liên hệ ngay',
        'sản phẩm',
        'khách hàng',
        'liên hệ',
        'xem thêm',
        'tại đây',
        'công ty',
        'dịch vụ',
    ];

    /** @var list<string> */
    public const STOP_TOKENS = [
        'và', 'của', 'cho', 'với', 'các', 'những', 'một', 'này', 'trong', 'để', 'là', 'có',
        'được', 'khi', 'từ', 'theo', 'về', 'trên', 'dưới', 'ngay', 'hơn', 'rất', 'the', 'and', 'for',
    ];

    public static function isGenericAnchor(string $anchor): bool
    {
        $normalized = mb_strtolower(trim($anchor));
        if ($normalized === '' || in_array($normalized, self::GENERIC_ANCHORS, true)) {
            return true;
        }
        $tokens = self::distinctiveTokens($normalized);
        if (count($tokens) >= 2) {
            return false;
        }
        if (count($tokens) === 1 && mb_strlen($tokens[0]) >= 10) {
            return false;
        }

        return true;
    }

    public static function isGenericPhrase(string $phrase): bool
    {
        $normalized = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $phrase)));
        if ($normalized === '' || in_array($normalized, self::GENERIC_ANCHORS, true)) {
            return true;
        }
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($parts as $part) {
            if (! in_array($part, self::STOP_TOKENS, true) && preg_match('/\p{L}/u', $part) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public static function distinctiveTokens(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text)) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            if ($part === '' || mb_strlen($part) < 3 || in_array($part, self::STOP_TOKENS, true)) {
                continue;
            }
            if (in_array($part, self::GENERIC_ANCHORS, true)) {
                continue;
            }
            $tokens[] = $part;
        }

        return array_values(array_unique($tokens));
    }
}
