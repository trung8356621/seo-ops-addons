<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

/**
 * BLR-only output token budget, sized from the actual repair payload (the model returns each
 * block's full repaired text) plus headroom for providers that count reasoning tokens against
 * max_tokens. Passed per call as `max_output`; global executor defaults are untouched.
 */
final class LanguageRepairOutputBudget
{
    public const CAP = 8192;

    /** Reasoning models (e.g. nemotron *-lightning) spent 2048 tokens before any content in Canary A. */
    public const REASONING_HEADROOM = 3072;

    /** Conservative Vietnamese-with-diacritics density for OpenRouter-family tokenizers. */
    private const CHARS_PER_TOKEN = 2.5;

    private const PER_ITEM_JSON_OVERHEAD = 48;

    /** @param list<array{text: string}> $items */
    public static function forItems(array $items): int
    {
        $chars = 0;
        foreach ($items as $item) {
            $chars += mb_strlen((string) $item['text']);
        }
        $payload = (int) ceil(($chars / self::CHARS_PER_TOKEN) * 1.2) + count($items) * self::PER_ITEM_JSON_OVERHEAD;

        return min(self::CAP, self::REASONING_HEADROOM + $payload);
    }
}
