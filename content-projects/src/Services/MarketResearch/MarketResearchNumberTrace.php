<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

/**
 * Numbers a finding states that the sources it cites do not carry. Same reading of numbers as the Desktop check
 * (desktop-agent src/main/market-research/contract.js traceNumbers): dates, years and counts up to 12 are ignored,
 * ±1% and a ratio written as a percentage match. A figure the Agent calculated (a total, a share) is not in any
 * source either, so this is only ever a warning: it never refuses a report or changes a finding. Pure.
 */
final class MarketResearchNumberTrace
{
    /**
     * @param  array<string, array{findings?: list<array<string, mixed>>}>  $sections
     * @param  array<string, mixed>  $evidence  source ref => whatever is stored of that source
     * @return list<array{finding: string, numbers: list<string>}>
     */
    public static function check(array $sections, array $evidence): array
    {
        $findings = [];
        foreach ($sections as $section => $body) {
            foreach ((array) ($body['findings'] ?? []) as $f) {
                $findings[$section.'/'.$f['key']] = $f;
            }
        }
        $known = [];
        $out = [];
        foreach ($findings as $key => $f) {
            $stated = ($f['claim_type'] ?? null) === 'missing_evidence' ? [] : self::stated((string) ($f['statement'] ?? ''));
            if ($stated === []) {
                continue;
            }
            $pool = [];
            foreach (self::sourcesOf($key, $findings) as $ref) {
                $known[$ref] ??= self::numbers($evidence[$ref] ?? null);
                $pool += $known[$ref];
            }
            $missing = array_keys(array_filter($stated, static fn (float $v): bool => ! self::traced($v, $pool)));
            if ($missing !== []) {
                $out[] = ['finding' => $key, 'numbers' => array_map('strval', $missing)];
            }
        }

        return $out;
    }

    /**
     * Sources behind a finding, through the findings it builds on (another finding is never a source itself).
     *
     * @param  array<string, array<string, mixed>>  $findings
     * @return list<string>
     */
    private static function sourcesOf(string $key, array $findings): array
    {
        $seen = [$key => true];
        $queue = [$key];
        $sources = [];
        while (($k = array_shift($queue)) !== null) {
            foreach ((array) ($findings[$k]['evidence_refs'] ?? []) as $ref) {
                $ref = (string) $ref;
                if (! str_contains($ref, '/')) {
                    $sources[$ref] = true;
                } elseif (! isset($seen[$ref]) && isset($findings[$ref])) {
                    $seen[$ref] = true;
                    $queue[] = $ref;
                }
            }
        }

        return array_map('strval', array_keys($sources));
    }

    /** @return array<array-key, float> number as written => value */
    private static function stated(string $text): array
    {
        $text = (string) preg_replace(['~https?://\S+~u', '/\b\d{4}-\d{2}-\d{2}\b/', '/\b(19|20)\d{2}\b/', '/\b(?:HTTP|status|mã)\s*\d{3}\b/iu'], ' ', $text);
        preg_match_all('/\d+(?:[.,]\d+)*(?:\s?%)?/u', $text, $m);
        $out = [];
        foreach ($m[0] as $raw) {
            $percent = str_ends_with($raw, '%');
            $v = self::parse(rtrim($raw, "% \t"));
            if ($v !== null && ($percent || $v > 12 || floor($v) !== $v)) {
                $out[$raw] = $v;
            }
        }

        return $out;
    }

    private static function parse(string $raw): ?float
    {
        $s = preg_match('/^\d{1,3}([.,]\d{3})+$/', $raw) === 1 ? str_replace(['.', ','], '', $raw) : str_replace(',', '.', $raw);

        return is_numeric($s) ? (float) $s : null;
    }

    /** @return array<string, float> every number in a stored value, without its sign */
    private static function numbers(mixed $value): array
    {
        $out = [];
        $stack = [$value];
        while ($stack !== []) {
            $v = array_pop($stack);
            if (is_array($v)) {
                array_push($stack, ...array_values($v));
            } elseif (is_int($v) || is_float($v)) {
                $out[(string) abs($v)] = (float) abs($v);
            } elseif (is_string($v) && preg_match_all('/\d+(?:[.,]\d+)*/', $v, $m) > 0) {
                foreach ($m[0] as $raw) {
                    if (($n = self::parse($raw)) !== null) {
                        $out[(string) $n] = $n;
                    }
                }
            }
        }

        return $out;
    }

    /** @param array<string, float> $pool */
    private static function traced(float $value, array $pool): bool
    {
        foreach ($pool as $k) {
            if (round($k, 2) === round($value, 2) || ($k != 0.0 && abs($k - $value) / $k <= 0.01) || round($k * 100, 2) === round($value, 2)) {
                return true;
            }
        }

        return false;
    }
}
