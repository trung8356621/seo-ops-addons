<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

/**
 * Does a finding go beyond its evidence? PHP side of the Desktop rule engine (desktop-agent src/shared/claim-quality.js);
 * both read the same claim-rules.json and give the same codes. A signal asks the Agent to re-read the finding: it is
 * only ever a warning and never rejects a report, changes a finding or asks the Owner anything. Pure.
 */
final class MarketResearchClaimDiscipline
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /** @return array<string, mixed> */
    public static function data(): array
    {
        return self::$data ??= json_decode((string) file_get_contents(__DIR__.'/claim-rules.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    public static function principles(): array
    {
        return self::data()['principles'];
    }

    /**
     * @param  array<string, array{findings?: list<array<string, mixed>>}>  $sections
     * @param  iterable<array<string, mixed>>  $sources
     * @return array<string, list<string>>  "section/key" => rule codes (findings without a signal are absent)
     */
    public static function check(array $sections, iterable $sources): array
    {
        $byRef = $findings = [];
        foreach ($sources as $s) {
            $byRef[(string) ($s['ref'] ?? '')] = $s;
        }
        foreach ($sections as $section => $body) {
            foreach ((array) ($body['findings'] ?? []) as $f) {
                if (is_array($f) && ($f['key'] ?? '') !== '' && empty($f['withdrawn'])) {
                    $findings[$section.'/'.$f['key']] = ['section' => $section] + $f;
                }
            }
        }
        $out = [];
        foreach ($findings as $key => $f) {
            $codes = self::codes($f, $byRef, $findings);
            if ($codes !== []) {
                $out[$key] = $codes;
            }
        }

        return $out;
    }

    public static function label(string $code): string
    {
        foreach (self::data()['rules'] as $r) {
            if ($r['code'] === $code) {
                return $r['label'].'. '.$r['fix'];
            }
        }

        return $code;
    }

    /** @return list<string> */
    private static function codes(array $f, array $sources, array $findings): array
    {
        if (($f['claim_type'] ?? null) === 'missing_evidence') {
            return []; // states a gap: never an over-claim
        }
        $text = (string) ($f['statement'] ?? '');
        $text = class_exists(\Normalizer::class) ? (\Normalizer::normalize($text, \Normalizer::FORM_C) ?: $text) : $text;
        $refs = array_map('strval', (array) ($f['evidence_refs'] ?? []));
        $external = [];
        $internal = 0;
        $seen = [];
        self::walk($refs, $sources, $findings, $seen, $external, $internal);
        $gscSeason = false;
        foreach ($refs as $r) {
            if (str_starts_with($r, 'seasonality/') && isset($findings[$r])) {
                $ext = [];
                $n = 0;
                $s = [];
                self::walk([$r], $sources, $findings, $s, $ext, $n);
                $gscSeason = $gscSeason || $ext === [];
            }
        }
        $searchOnly = $external !== [] && $internal === 0 && array_filter($external, static fn (?array $s): bool => ! self::isSearchPage($s)) === [];
        $limited = self::match((string) self::data()['limiter'], $text);
        $out = [];
        foreach (self::data()['rules'] as $r) {
            if ((isset($r['sections']) && ! in_array($f['section'], $r['sections'], true))
                || (isset($r['claim_types']) && ! in_array($f['claim_type'] ?? null, $r['claim_types'], true))
                || (isset($r['confidence']) && ! in_array($f['confidence'] ?? null, $r['confidence'], true))
                || (! empty($r['skip_internal_only']) && $external === [])
                || (($r['evidence'] ?? null) === 'internal_only' && $external !== [] && ! $gscSeason)
                || (($r['evidence'] ?? null) === 'search_page_only' && ! $searchOnly)) {
                continue;
            }
            // With scope "sentence" a limit counts only in the sentence that makes the claim.
            $parts = ($r['scope'] ?? null) === 'sentence' ? (preg_split('/(?<=[.;!?])\s+/u', $text) ?: [$text]) : [$text];
            foreach ($parts as $part) {
                if (self::says($r, $part, count($parts) === 1 ? $limited : self::match((string) self::data()['limiter'], $part))) {
                    $out[] = $r['code'];
                    break;
                }
            }
        }

        return $out;
    }

    private static function says(array $rule, string $text, bool $limited): bool
    {
        $patterns = $rule['all'] ?? [];
        foreach ($patterns as $p) {
            if (! self::match($p, $text)) {
                return false;
            }
        }

        return $patterns === [] || ! (($limited && empty($rule['ignore_limiter'])) || (isset($rule['unless']) && self::match($rule['unless'], $text)));
    }

    private static function walk(array $refs, array $sources, array $findings, array &$seen, array &$external, int &$internal): void
    {
        foreach ($refs as $r) {
            if (isset($seen[$r])) {
                continue;
            }
            $seen[$r] = true;
            if (str_contains($r, '/')) {
                if (isset($findings[$r])) {
                    self::walk(array_map('strval', (array) ($findings[$r]['evidence_refs'] ?? [])), $sources, $findings, $seen, $external, $internal);
                }

                continue;
            }
            $s = $sources[$r] ?? $sources[(string) preg_replace('/#\d+$/', '', $r)] ?? null;
            if ($s !== null ? in_array($s['source_type'] ?? null, MarketResearchContract::INTERNAL_SOURCE_TYPES, true) : str_starts_with($r, 'SYS-')) {
                $internal++;
            } else {
                $external[] = $s;
            }
        }
    }

    private static function isSearchPage(?array $s): bool
    {
        if ($s === null) {
            return false;
        }
        if (str_contains((string) ($s['tool'] ?? ''), 'search')) {
            return true;
        }
        $u = parse_url((string) ($s['url'] ?? ''));
        $host = strtolower((string) ($u['host'] ?? ''));

        return preg_match('/(^|\.)duckduckgo\.com$/', $host) === 1
            || (preg_match('/(^|\.)(google|bing)\.[a-z.]+$/', $host) === 1 && str_starts_with((string) ($u['path'] ?? ''), '/search'));
    }

    private static function match(string $pattern, string $text): bool
    {
        return preg_match('~'.$pattern.'~iu', $text) === 1;
    }
}
