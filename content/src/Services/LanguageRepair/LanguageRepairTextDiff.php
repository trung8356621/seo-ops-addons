<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

/**
 * Token-level diff between a block's source text and its repaired text, restricted to
 * "repair windows" around contaminated words. Anything the model changed outside those
 * windows is a rejection, so meaning, facts, brands and terminology elsewhere are untouched.
 */
final class LanguageRepairTextDiff
{
    /** Word tokens on each side of a contaminated word that the model may also adjust. */
    public const WINDOW_WORDS = 1;

    public const MAX_INSERT_CHARS_PER_EDIT = 80;

    /**
     * @param  list<string>  $foreignChars  characters reported by the detector for this block
     * @return array{ok: bool, code: string|null, edits: list<array{start: int, end: int, replacement: string, old: string}>}
     */
    public function edits(string $source, string $repaired, array $foreignChars): array
    {
        $src = $this->tokenize($source);
        $dst = $this->tokenize($repaired);
        if ($src === [] || $dst === []) {
            return ['ok' => false, 'code' => 'empty_text', 'edits' => []];
        }

        $foreignSet = array_fill_keys($foreignChars, true);
        $windows = $this->windows($src, $foreignSet);
        if ($windows === []) {
            return ['ok' => false, 'code' => 'no_foreign_token_in_source', 'edits' => []];
        }

        $hunks = $this->hunks(array_column($src, 'text'), array_column($dst, 'text'));
        if ($hunks === []) {
            return ['ok' => false, 'code' => 'unchanged', 'edits' => []];
        }

        $edits = [];
        foreach ($hunks as [$srcFrom, $srcTo, $dstFrom, $dstTo]) {
            if (! $this->insideWindow($srcFrom, $srcTo, $windows)) {
                return ['ok' => false, 'code' => 'edit_outside_repair_window', 'edits' => []];
            }
            $replacement = implode('', array_column(array_slice($dst, $dstFrom, $dstTo - $dstFrom), 'text'));
            if (mb_strlen($replacement) > self::MAX_INSERT_CHARS_PER_EDIT) {
                return ['ok' => false, 'code' => 'edit_too_large', 'edits' => []];
            }
            $start = $srcFrom < count($src) ? $src[$srcFrom]['offset'] : mb_strlen($source);
            $end = $srcTo > $srcFrom ? $src[$srcTo - 1]['offset'] + mb_strlen($src[$srcTo - 1]['text']) : $start;
            $edits[] = [
                'start' => $start,
                'end' => $end,
                'replacement' => $replacement,
                'old' => mb_substr($source, $start, $end - $start),
            ];
        }

        return ['ok' => true, 'code' => null, 'edits' => $edits];
    }

    /** @return list<array{text: string, offset: int, word: bool}> */
    private function tokenize(string $text): array
    {
        if (preg_match_all('/[\p{L}\p{M}\p{N}]+|\s+|./us', $text, $matches) === false) {
            return [];
        }
        $tokens = [];
        $offset = 0;
        foreach ($matches[0] as $token) {
            $tokens[] = [
                'text' => $token,
                'offset' => $offset,
                'word' => preg_match('/^[\p{L}\p{M}\p{N}]+$/u', $token) === 1,
            ];
            $offset += mb_strlen($token);
        }

        return $tokens;
    }

    /**
     * @param list<array{text: string, offset: int, word: bool}> $tokens
     * @param array<string, true> $foreignSet
     * @return list<array{0: int, 1: int}> inclusive-exclusive token ranges
     */
    private function windows(array $tokens, array $foreignSet): array
    {
        $windows = [];
        foreach ($tokens as $index => $token) {
            $bearing = false;
            foreach (preg_split('//u', $token['text'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
                if (isset($foreignSet[$character])) {
                    $bearing = true;
                    break;
                }
            }
            if (! $bearing) {
                continue;
            }
            $from = $index;
            for ($words = 0; $from > 0 && $words < self::WINDOW_WORDS;) {
                $from--;
                if ($tokens[$from]['word']) {
                    $words++;
                }
            }
            $to = $index + 1;
            for ($words = 0; $to < count($tokens) && $words < self::WINDOW_WORDS;) {
                if ($tokens[$to]['word']) {
                    $words++;
                }
                $to++;
            }
            // Punctuation right after the window (e.g. ",") may be adjusted with it.
            if ($to < count($tokens) && ! $tokens[$to]['word'] && trim($tokens[$to]['text']) !== '') {
                $to++;
            }
            $windows[] = [$from, $to];
        }

        return $windows;
    }

    /** @param list<array{0: int, 1: int}> $windows */
    private function insideWindow(int $from, int $to, array $windows): bool
    {
        foreach ($windows as [$wFrom, $wTo]) {
            if ($from >= $wFrom && $to <= $wTo) {
                return true;
            }
        }

        return false;
    }

    /**
     * LCS over tokens → list of [srcFrom, srcTo, dstFrom, dstTo] change hunks.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private function hunks(array $a, array $b): array
    {
        $prefix = 0;
        while ($prefix < count($a) && $prefix < count($b) && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while (
            $suffix < count($a) - $prefix
            && $suffix < count($b) - $prefix
            && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]
        ) {
            $suffix++;
        }
        $midA = array_slice($a, $prefix, count($a) - $prefix - $suffix);
        $midB = array_slice($b, $prefix, count($b) - $prefix - $suffix);
        if ($midA === [] && $midB === []) {
            return [];
        }

        $n = count($midA);
        $m = count($midB);
        if ($n * $m > 4_000_000) {
            return [[$prefix, $prefix + $n, $prefix, $prefix + $m]];
        }
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $midA[$i] === $midB[$j]
                    ? $lcs[$i + 1][$j + 1] + 1
                    : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $hunks = [];
        $i = 0;
        $j = 0;
        $open = null;
        while ($i < $n || $j < $m) {
            if ($i < $n && $j < $m && $midA[$i] === $midB[$j]) {
                if ($open !== null) {
                    $hunks[] = [$open[0] + $prefix, $i + $prefix, $open[1] + $prefix, $j + $prefix];
                    $open = null;
                }
                $i++;
                $j++;

                continue;
            }
            $open ??= [$i, $j];
            if ($j < $m && ($i >= $n || $lcs[$i][$j + 1] >= $lcs[$i + 1][$j])) {
                $j++;
            } else {
                $i++;
            }
        }
        if ($open !== null) {
            $hunks[] = [$open[0] + $prefix, $n + $prefix, $open[1] + $prefix, $m + $prefix];
        }

        return $hunks;
    }
}
