<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * Skill Retrieval V1 input engineering (variant B). Produces a routing-only representation of the
 * user message: lower case, collapsed spaces, SEO abbreviations expanded from the catalog lexicon.
 * The original message is never replaced: callers keep it for retrieval evidence, the answer model
 * and Native Agents. fold() strips Vietnamese diacritics for diacritic-insensitive matching.
 */
final class InputNormalizer
{
    /** @param array<string, string> $abbreviations whole-token abbreviation => expansion (folded keys) */
    public function __construct(private readonly array $abbreviations = []) {}

    public static function fold(string $text): string
    {
        $text = mb_strtolower($text);
        $map = [
            'à' => 'a', 'á' => 'a', 'ả' => 'a', 'ã' => 'a', 'ạ' => 'a', 'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a', 'ặ' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a', 'ậ' => 'a', 'è' => 'e', 'é' => 'e', 'ẻ' => 'e', 'ẽ' => 'e', 'ẹ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ể' => 'e', 'ễ' => 'e', 'ệ' => 'e', 'ì' => 'i', 'í' => 'i', 'ỉ' => 'i', 'ĩ' => 'i', 'ị' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ỏ' => 'o', 'õ' => 'o', 'ọ' => 'o', 'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ổ' => 'o', 'ỗ' => 'o', 'ộ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ở' => 'o', 'ỡ' => 'o', 'ợ' => 'o', 'ù' => 'u', 'ú' => 'u', 'ủ' => 'u', 'ũ' => 'u', 'ụ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ử' => 'u', 'ữ' => 'u', 'ự' => 'u', 'ỳ' => 'y', 'ý' => 'y', 'ỷ' => 'y', 'ỹ' => 'y', 'ỵ' => 'y',
            'đ' => 'd',
        ];
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }

        return strtr($text, $map);
    }

    /** Routing representation: lower case + abbreviation expansion (diacritics kept when present). */
    public function normalize(string $message): string
    {
        $text = mb_strtolower(trim($message));
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text;
        }
        $text = preg_replace('/[\s]+/u', ' ', $text) ?? $text;
        if ($this->abbreviations === []) {
            return $text;
        }
        $tokens = preg_split('/(\s+|[,.;:!?()\/"\'])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($tokens as $i => $token) {
            $key = self::fold($token);
            if ($key !== '' && isset($this->abbreviations[$key])) {
                $tokens[$i] = $this->abbreviations[$key];
            }
        }

        return trim(preg_replace('/\s+/u', ' ', implode('', $tokens)) ?? $text);
    }
}
