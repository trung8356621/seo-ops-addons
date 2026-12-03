<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support\Vocabulary;

/**
 * Business Context evidence from the site's Domain Link List (2026-12-03). Separate from — and stricter than —
 * VocabularyRelevanceFilter (which stays unchanged for Relevant entities): a link is evidence only when it is a
 * meaningful phrase match, never because one token / syllable recurs somewhere ("vali kéo" vs "khóa kéo").
 *
 * A link phrase is kept when:
 *  1. the whole phrase occurs contiguously in the Focus keyword, the Title or the Outline (intact phrase —
 *     lets complementary services in, e.g. "in ấn logo" when the Outline really talks about it); or
 *  2. one of its adjacent word pairs occurs contiguously in the Focus keyword or Title, and that pair is
 *     specific to this link list (not shared by >= 30% of links, e.g. "xưởng may") — unless the whole phrase
 *     is made only of the list's generic words (the site's core offering wording).
 * Anything less certain is dropped. Industry-agnostic: no product or vertical lists.
 */
final class BusinessEvidenceFilter
{
    private const GENERIC_SHARE = 0.3;

    private const MIN_GENERIC_DF = 3;

    /**
     * @param  list<string>  $candidates  Domain Link List phrases
     * @return list<string>
     */
    public function filter(array $candidates, string $focus, string $title, string $outline): array
    {
        $topic = array_values(array_filter([self::words($focus), self::words($title)]));
        $outlineWords = self::words($outline);
        if ($topic === [] && $outlineWords === []) {
            return [];
        }

        $phrases = [];
        $tokenDf = [];
        $pairDf = [];
        foreach ($candidates as $candidate) {
            $words = self::words((string) $candidate);
            if (count($words) < 2) {
                continue;
            }
            $phrases[] = [(string) $candidate, $words];
            foreach (array_unique($words) as $w) {
                $tokenDf[$w] = ($tokenDf[$w] ?? 0) + 1;
            }
            foreach (array_unique(self::pairs($words)) as $p) {
                $pairDf[$p] = ($pairDf[$p] ?? 0) + 1;
            }
        }
        $generic = max(self::MIN_GENERIC_DF, (int) ceil(self::GENERIC_SHARE * count($phrases)));

        $topicPairs = [];
        foreach ($topic as $words) {
            foreach (self::pairs($words) as $p) {
                $topicPairs[$p] = true;
            }
        }

        $out = [];
        foreach ($phrases as [$candidate, $words]) {
            $intact = false;
            foreach ([...$topic, $outlineWords] as $haystack) {
                if (self::containsSequence($haystack, $words)) {
                    $intact = true;
                    break;
                }
            }
            if ($intact) {
                $out[] = $candidate;

                continue;
            }

            $allGeneric = array_filter($words, static fn (string $w): bool => ($tokenDf[$w] ?? 0) < $generic) === [];
            foreach (self::pairs($words) as $p) {
                if (isset($topicPairs[$p]) && (($pairDf[$p] ?? 0) < $generic || $allGeneric)) {
                    $out[] = $candidate;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Ordered words (lowercase NFC, letters/digits); function words kept so adjacency stays real.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $text = mb_strtolower(VocabularyPhraseKey::nfc($text));

        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [], static fn (string $w): bool => $w !== ''));
    }

    /**
     * Adjacent pairs that carry meaning: both words are content words (not function words / single chars).
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function pairs(array $words): array
    {
        $content = array_fill_keys(VocabularyRelevanceFilter::tokens(implode(' ', $words)), true);
        $out = [];
        for ($i = 0, $n = count($words) - 1; $i < $n; $i++) {
            if (isset($content[$words[$i]], $content[$words[$i + 1]])) {
                $out[] = $words[$i].' '.$words[$i + 1];
            }
        }

        return $out;
    }

    /**
     * @param  list<string>  $haystack
     * @param  list<string>  $needle
     */
    private static function containsSequence(array $haystack, array $needle): bool
    {
        $n = count($needle);
        for ($i = 0, $max = count($haystack) - $n; $i <= $max; $i++) {
            if (array_slice($haystack, $i, $n) === $needle) {
                return true;
            }
        }

        return false;
    }
}
