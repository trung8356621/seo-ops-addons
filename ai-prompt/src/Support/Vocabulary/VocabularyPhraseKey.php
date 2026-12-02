<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support\Vocabulary;

/**
 * Task 1B.2 duplicate keys. Diacritics are never removed: Vietnamese phrases that only differ by
 * tone/vowel marks ("túi may" / "túi mây") are different phrases.
 */
final class VocabularyPhraseKey
{
    public static function nfc(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (is_string($normalized)) {
                return $normalized;
            }
        }

        return $text;
    }

    /** Exact duplicate: Unicode NFC + lowercase + collapsed whitespace. */
    public static function exact(string $phrase): string
    {
        $phrase = mb_strtolower(self::nfc($phrase));

        return trim(preg_replace('/\s+/u', ' ', $phrase) ?? $phrase);
    }

    /**
     * Near duplicate: the exact key with punctuation/symbols removed ("túi - giữ nhiệt",
     * "Túi xách (Handbag)" vs "túi xách handbag"). Word order and diacritics are kept.
     */
    public static function near(string $phrase): string
    {
        $key = preg_replace('/[^\p{L}\p{N}]+/u', ' ', self::exact($phrase)) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $key) ?? $key);
    }
}
