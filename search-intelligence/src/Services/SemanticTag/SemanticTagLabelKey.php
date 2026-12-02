<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag;

use Normalizer;

/**
 * Natural key for a Semantic Tag label / phrase: NFC, lowercase, single spaces, diacritics preserved.
 * "Khóa  Kéo" and "khóa kéo" share a key; "khoa keo" does not (Vietnamese meaning differs).
 */
final class SemanticTagLabelKey
{
    public static function of(string $label): string
    {
        return mb_substr(mb_strtolower(self::label($label)), 0, 191);
    }

    public static function label(string $label): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $label));
        if ($text !== '' && class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($text, Normalizer::FORM_C);
            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        return mb_substr($text, 0, 191);
    }
}
