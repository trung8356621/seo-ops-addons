<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use Omnichannel\Addons\Content\Support\ArticleLanguageCode;

/** Detects unexpected Unicode scripts without rewriting generated content. */
final class UnexpectedUnicodeScriptDetector
{
    /** @var array<string, string> */
    private const SCRIPT_PATTERNS = [
        'han' => '\\p{Han}',
        'hiragana' => '\\p{Hiragana}',
        'katakana' => '\\p{Katakana}',
        'hangul' => '\\p{Hangul}',
        'cyrillic' => '\\p{Cyrillic}',
        'arabic' => '\\p{Arabic}',
        'thai' => '\\p{Thai}',
        'hebrew' => '\\p{Hebrew}',
        'greek' => '\\p{Greek}',
        'armenian' => '\\p{Armenian}',
        'georgian' => '\\p{Georgian}',
        'devanagari' => '\\p{Devanagari}',
        'bengali' => '\\p{Bengali}',
        'gurmukhi' => '\\p{Gurmukhi}',
        'gujarati' => '\\p{Gujarati}',
        'oriya' => '\\p{Oriya}',
        'tamil' => '\\p{Tamil}',
        'telugu' => '\\p{Telugu}',
        'kannada' => '\\p{Kannada}',
        'malayalam' => '\\p{Malayalam}',
        'sinhala' => '\\p{Sinhala}',
        'khmer' => '\\p{Khmer}',
        'lao' => '\\p{Lao}',
        'myanmar' => '\\p{Myanmar}',
        'ethiopic' => '\\p{Ethiopic}',
    ];

    /**
     * Scripts whose single letters are routine technical symbols in any language
     * (π, Ω, μ, α, β, Δ, λ …). A lone character is kept; longer runs are still flagged.
     *
     * @var list<string>
     */
    private const SYMBOL_SCRIPTS = ['greek'];

    /**
     * @param  list<string>  $allowedContextTexts
     * @param  list<string>  $protectedTerms
     * @return list<array{script: string, token: string, char_count: int, byte_offset: int, sample: string, confidence: string}>
     */
    public function detect(
        string $text,
        string $targetLanguage,
        array $allowedContextTexts = [],
        array $protectedTerms = [],
    ): array {
        $language = ArticleLanguageCode::normalize($targetLanguage);
        $allowedScripts = $this->allowedScripts($language);
        $allowedChars = $this->allowedForeignCharacters($allowedContextTexts);
        $protected = $this->protectedRanges($text);
        // PCRE2 \p{Script} matches Script_Extensions: shared marks (e.g. the danda "।") belong to several
        // scripts. Characters valid in the target language are never foreign, and each character is
        // reported by the first script that claims it.
        $targetClass = implode('', array_map(
            static fn (string $script): string => self::SCRIPT_PATTERNS[$script],
            array_values(array_filter($allowedScripts, static fn (string $script): bool => isset(self::SCRIPT_PATTERNS[$script]))),
        ));
        $claimed = [];
        $issues = [];

        foreach (self::SCRIPT_PATTERNS as $script => $unicodeClass) {
            if (in_array($script, $allowedScripts, true)) {
                continue;
            }
            if (preg_match_all('/['.$unicodeClass.']+/u', $text, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }
            foreach ($matches[0] ?? [] as [$rawToken, $rawOffset]) {
                $token = (string) $rawToken;
                $offset = (int) $rawOffset;
                if ($token === '' || $this->insideRanges($offset, strlen($token), $protected)) {
                    continue;
                }

                $unexpected = '';
                $cursor = $offset;
                foreach (preg_split('//u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
                    $position = $cursor;
                    $cursor += strlen($character);
                    if (isset($allowedChars[$character]) || isset($claimed[$position])) {
                        continue;
                    }
                    if ($targetClass !== '' && preg_match('/['.$targetClass.']/u', $character) === 1) {
                        continue;
                    }
                    $claimed[$position] = true;
                    $unexpected .= $character;
                }
                if ($unexpected === '' || $this->isProtectedEntity($text, $token, $offset, $protectedTerms)) {
                    continue;
                }
                if (in_array($script, self::SYMBOL_SCRIPTS, true) && mb_strlen($unexpected) === 1) {
                    continue;
                }

                $issues[] = [
                    'script' => $script,
                    'token' => $unexpected,
                    'char_count' => mb_strlen($unexpected),
                    'byte_offset' => $offset,
                    'sample' => $this->sampleAround($text, $offset, strlen($token)),
                    // A single unexpected character such as "変 hình" remains actionable.
                    'confidence' => 'high',
                ];
            }
        }

        usort($issues, static fn (array $left, array $right): int => $left['byte_offset'] <=> $right['byte_offset']);

        return $issues;
    }

    /** @return list<string> */
    private function allowedScripts(string $language): array
    {
        return match ($language) {
            'zh' => ['han'],
            'ja' => ['han', 'hiragana', 'katakana'],
            'ko' => ['han', 'hangul'],
            'ru', 'uk', 'bg', 'sr' => ['cyrillic'],
            'ar', 'fa' => ['arabic'],
            'th' => ['thai'],
            'he', 'yi' => ['hebrew'],
            'el' => ['greek'],
            'hy' => ['armenian'],
            'ka' => ['georgian'],
            'hi', 'mr', 'ne', 'sa' => ['devanagari'],
            'bn', 'as' => ['bengali'],
            'pa' => ['gurmukhi'],
            'gu' => ['gujarati'],
            'or' => ['oriya'],
            'ta' => ['tamil'],
            'te' => ['telugu'],
            'kn' => ['kannada'],
            'ml' => ['malayalam'],
            'si' => ['sinhala'],
            'km' => ['khmer'],
            'lo' => ['lao'],
            'my' => ['myanmar'],
            'am', 'ti' => ['ethiopic'],
            default => [],
        };
    }

    /** @param list<string> $texts @return array<string, true> */
    private function allowedForeignCharacters(array $texts): array
    {
        $allowed = [];
        foreach ($texts as $text) {
            if (! is_string($text) || $text === '') {
                continue;
            }
            if (preg_match_all('/['.implode('', self::SCRIPT_PATTERNS).']/u', $text, $matches) === false) {
                continue;
            }
            foreach ($matches[0] ?? [] as $character) {
                $allowed[(string) $character] = true;
            }
        }

        return $allowed;
    }

    /** @return list<array{start: int, end: int}> */
    private function protectedRanges(string $text): array
    {
        $pattern = '/(?:https?:\/\/[^\s<>"\']+|www\.[^\s<>"\']+|[\w.+-]+@[\w.-]+\.\w+|`[^`\r\n]+`|\b[A-Z0-9][A-Z0-9._+\/-]{2,}\b)/u';
        preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

        return array_map(
            static fn (array $match): array => [
                'start' => (int) $match[1],
                'end' => (int) $match[1] + strlen((string) $match[0]),
            ],
            $matches[0] ?? [],
        );
    }

    /** @param list<array{start: int, end: int}> $ranges */
    private function insideRanges(int $offset, int $length, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if ($offset >= $range['start'] && ($offset + $length) <= $range['end']) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $protectedTerms */
    private function isProtectedEntity(string $text, string $token, int $offset, array $protectedTerms): bool
    {
        foreach ($protectedTerms as $term) {
            if (is_string($term) && $term !== '' && mb_stripos($term, $token) !== false) {
                return true;
            }
        }

        $before = substr($text, max(0, $offset - 48), min(48, $offset));

        return preg_match('/\b[A-Z][A-Za-z0-9+\-]{1,24}\s*$/u', $before) === 1
            && mb_strlen($token) <= 6;
    }

    private function sampleAround(string $text, int $byteOffset, int $byteLength): string
    {
        $characterOffset = mb_strlen(substr($text, 0, $byteOffset));
        $characterLength = mb_strlen(substr($text, $byteOffset, $byteLength));
        $sample = mb_substr($text, max(0, $characterOffset - 48), $characterLength + 96);
        $sample = preg_replace('/\s+/u', ' ', trim($sample)) ?? trim($sample);

        return mb_strlen($sample) > 180 ? mb_substr($sample, 0, 180).'…' : $sample;
    }
}
