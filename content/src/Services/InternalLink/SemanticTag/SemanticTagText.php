<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\InternalLink\SemanticTag;

use Normalizer;
use Omnichannel\Addons\SearchFoundation\Support\KeywordPhraseMatcher;

/**
 * Text primitives shared by Semantic Tag extraction, occurrence counting and confirm checks.
 *
 * key() = NFC + KeywordPhraseMatcher::normalize (same rule as the Editor JS normalizePhraseForMatch),
 * so server counts and the JS matcher agree on what a phrase is. Diacritics are always preserved.
 */
final class SemanticTagText
{
    /**
     * Minimal RAKE delimiters: pure function words that rarely sit inside Vietnamese compounds.
     * Deliberately excludes không / cần / trong / sau / người … ("vải không dệt", "vali cần kéo", "trong suốt").
     *
     * @var list<string>
     */
    public const STOP_RAKE = [
        'và', 'của', 'cho', 'với', 'các', 'những', 'này', 'để', 'là', 'thì', 'mà', 'cũng', 'đã', 'sẽ', 'đang', 'bị',
        'vì', 'nếu', 'như', 'rằng', 'hay', 'hoặc', 'rất', 'quá', 'lắm', 'bạn', 'chúng', 'tôi', 'họ', 'nó', 'đó', 'đây',
        'ấy', 'gì', 'nào', 'hãy', 'nhé', 'ạ', 'rồi', 'khi', 'theo', 'về', 'được', 'có',
        'the', 'and', 'for', 'of', 'to', 'in', 'a', 'an', 'or', 'with',
    ];

    /** @var list<string> */
    public const BOILERPLATE_TOKENS = [
        'https', 'http', 'www', 'com', 'vn', 'zalo', 'gmail', 'email', 'hotline', 'facebook', 'website', 'fanpage',
    ];

    /** Segment delimiters: n-grams never cross these. */
    public const PUNCT = '/[.,;:!?()\[\]"“”…\/|–—+*=&%#@<>{}]+|\s-\s/u';

    private const URL = '~(?:https?://|www\.)\S+|[\w.+-]+@[\w-]+(?:\.[\w-]+)+~iu';

    private const PHONE = '/(?:\+?\d[\d .\-]{6,}\d)/u';

    /** @var array<string, true>|null */
    private static ?array $stop = null;

    /** @var array<string, true>|null */
    private static ?array $boiler = null;

    public static function nfc(string $text): string
    {
        if ($text !== '' && class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($text, Normalizer::FORM_C);
            if (is_string($normalized)) {
                return $normalized;
            }
        }

        return $text;
    }

    public static function key(string $text): string
    {
        return KeywordPhraseMatcher::normalize(self::nfc($text));
    }

    /**
     * @return list<string>
     */
    public static function tokens(string $text): array
    {
        $key = self::key($text);

        return $key === '' ? [] : explode(' ', $key);
    }

    /**
     * Raw text -> boilerplate-free token segments (URL / e-mail / phone removed, punctuation splits).
     *
     * @return list<list<string>>
     */
    public static function segments(string $text): array
    {
        $text = (string) preg_replace(self::URL, ' | ', self::nfc($text));
        $text = (string) preg_replace(self::PHONE, ' | ', $text);
        $out = [];
        foreach (preg_split(self::PUNCT, $text) ?: [] as $piece) {
            $tokens = self::tokens($piece);
            if ($tokens === [] || self::isBoilerplate($tokens)) {
                continue;
            }
            $out[] = $tokens;
        }

        return $out;
    }

    /**
     * @param  list<string>  $tokens
     */
    public static function isBoilerplate(array $tokens): bool
    {
        self::$boiler ??= array_fill_keys(self::BOILERPLATE_TOKENS, true);
        foreach ($tokens as $token) {
            if (isset(self::$boiler[$token])) {
                return true;
            }
            if (ctype_digit($token) && strlen($token) >= 7) {
                return true;
            }
        }

        return false;
    }

    /**
     * RAKE-like runs between STOP_RAKE delimiters.
     *
     * @param  list<string>  $tokens
     * @return list<list<string>>
     */
    public static function runs(array $tokens): array
    {
        self::$stop ??= array_fill_keys(self::STOP_RAKE, true);
        $out = [];
        $cur = [];
        foreach ($tokens as $token) {
            if (isset(self::$stop[$token])) {
                if ($cur !== []) {
                    $out[] = $cur;
                }
                $cur = [];

                continue;
            }
            $cur[] = $token;
        }
        if ($cur !== []) {
            $out[] = $cur;
        }

        return $out;
    }

    /**
     * Count token-boundary occurrences of $needleKey in $haystackKey (both key()-normalized).
     */
    public static function countIn(string $haystackKey, string $needleKey): int
    {
        if ($needleKey === '' || $haystackKey === '') {
            return 0;
        }

        // Non-overlapping, token-bounded (the JS matcher also resumes after each hit).
        return (int) preg_match_all('/(?<![^ ])'.preg_quote($needleKey, '/').'(?![^ ])/u', $haystackKey);
    }

    public static function allDigits(string $key): bool
    {
        foreach (explode(' ', $key) as $token) {
            if (! ctype_digit($token)) {
                return false;
            }
        }

        return true;
    }

    public static function ref(string $key): string
    {
        return 'c:'.substr(sha1($key), 0, 16);
    }
}
