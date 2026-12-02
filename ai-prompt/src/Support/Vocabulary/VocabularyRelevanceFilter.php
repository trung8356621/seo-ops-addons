<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support\Vocabulary;

/**
 * Task 1B.2 — lexical topic relevance for site-wide candidates (Domain Link List entities) inside
 * Vocabulary only. No Semantic call: tokens of the article context (Focus, Title, Outline headings,
 * retrieved Vocabulary) decide. Tokens keep Vietnamese diacritics ("may" ≠ "mây").
 *
 * Generic tokens are those shared by many of the candidates themselves (e.g. "xưởng", "may" in a list
 * of "Xưởng May …" links); a candidate is relevant when one of its specific tokens appears in the
 * context, or — when it only has generic tokens — when all of them do. Undecidable → not relevant.
 */
final class VocabularyRelevanceFilter
{
    /** Same closed-class list as the Semantic Service lexical guard (vi). */
    private const FUNCTION_WORDS = [
        'và', 'của', 'cho', 'các', 'những', 'là', 'có', 'được', 'với', 'tại', 'theo', 'khi', 'để', 'từ', 'trong',
        'như', 'này', 'một', 'nên', 'nào', 'gì', 'hay', 'hoặc', 'về', 'đến', 'ra', 'vào', 'lên', 'xuống', 'thì',
        'mà', 'nhưng', 'nếu', 'vì', 'bởi', 'do', 'đã', 'đang', 'sẽ', 'rất', 'hơn', 'nhất', 'cũng', 'không', 'chưa',
        'đều', 'mỗi', 'mọi', 'bao', 'nhiêu', 'sao', 'ai', 'đâu', 'thế', 'kia', 'đó', 'ấy', 'cái', 'chiếc', 'con',
        'người', 'việc', 'sự', 'cách', 'loại', 'top', 'bạn',
        'the', 'a', 'an', 'of', 'and', 'or', 'for', 'to', 'in', 'on', 'with', 'by',
    ];

    /** A token present in at least this share of the candidates (and in ≥ 2 of them) is generic. */
    private const GENERIC_SHARE = 0.3;

    /**
     * @param  list<string>  $candidates
     * @return list<string> relevant candidates, original order
     */
    public function filter(array $candidates, string $context): array
    {
        $contextTokens = array_fill_keys(self::tokens($context), true);
        if ($contextTokens === [] || $candidates === []) {
            return [];
        }

        $tokenized = [];
        $df = [];
        foreach ($candidates as $candidate) {
            $tokens = array_values(array_unique(self::tokens($candidate)));
            $tokenized[] = [$candidate, $tokens];
            foreach ($tokens as $token) {
                $df[$token] = ($df[$token] ?? 0) + 1;
            }
        }
        $threshold = max(2, (int) ceil(self::GENERIC_SHARE * count($candidates)));

        $out = [];
        foreach ($tokenized as [$candidate, $tokens]) {
            if ($tokens === []) {
                continue;
            }
            $specific = array_values(array_filter($tokens, static fn (string $t): bool => ($df[$t] ?? 0) < $threshold));
            $pool = $specific !== [] ? $specific : $tokens;
            $hits = array_filter($pool, static fn (string $t): bool => isset($contextTokens[$t]));
            $relevant = $specific !== [] ? $hits !== [] : count($hits) === count($pool);
            if ($relevant) {
                $out[] = $candidate;
            }
        }

        return $out;
    }

    /**
     * NFC, lowercase, split on non letter/digit, drop function words, 1-char and numeric tokens.
     *
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower(VocabularyPhraseKey::nfc($text));
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [];
        $stop = array_fill_keys(self::FUNCTION_WORDS, true);

        return array_values(array_filter(
            $parts,
            static fn (string $t): bool => mb_strlen($t) > 1 && ! ctype_digit($t) && ! isset($stop[$t]),
        ));
    }
}
