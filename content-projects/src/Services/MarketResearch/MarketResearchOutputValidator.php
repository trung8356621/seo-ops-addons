<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Carbon;

/**
 * Validates and normalizes market-research.agent-output.v1. Pure: no database, no network.
 *
 * Rules enforced (the evidence discipline the Owner relies on):
 *  - every required section present with ≥1 finding (absence must be stated as missing_evidence);
 *  - verified_fact cites ≥1 resolvable source carrying a retrieval date; non-internal sources need an http(s) URL;
 *  - inference cites evidence (source refs or "section/key" finding refs);
 *  - missing_evidence says what is missing;
 *  - finding keys unique per section; only cluster site_ids;
 *  - internal evidence (GSC, website, Industry Context) never proves a market-level fact: a verified_fact without
 *    site_ids needs an external source;
 *  - web/serp/tool evidence must come from a capability verified for this session (registered ≠ available);
 *  - secrets are rejected, not silently stored.
 */
final class MarketResearchOutputValidator
{
    public const SECRET_PATTERNS = [
        '/\bsk-(?:live|proj|ant)?-?[A-Za-z0-9_\-]{16,}/',
        '/\bya29\.[A-Za-z0-9_\-]{10,}/',
        '/\bAIza[0-9A-Za-z_\-]{30,}/',
        '/\bgh[pousr]_[A-Za-z0-9]{30,}/',
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
    ];

    /**
     * @param  array<string, mixed>  $output
     * @param  list<int>  $clusterSiteIds
     * @param  list<array<string, mixed>>  $extraSources  already-stored sources (imports, system) agents may cite
     * @param  list<string>|null  $verifiedCapabilities  capabilities verified for the session (null = not enforced)
     * @return array{ok: bool, issues: list<array{path: string, code: string, message: string}>, warnings: list<array{path: string, code: string, message: string}>, normalized: array<string, mixed>|null}
     */
    public function validate(array $output, string $sessionRef, array $clusterSiteIds, array $extraSources = [], ?array $verifiedCapabilities = null): array
    {
        $issues = [];
        $warnings = [];
        $add = static function (array &$list, string $path, string $code, string $message): void {
            $list[] = ['path' => $path, 'code' => $code, 'message' => $message];
        };

        if (($output['contract'] ?? null) !== MarketResearchContract::OUTPUT) {
            $add($issues, 'contract', 'contract_mismatch', 'contract must be '.MarketResearchContract::OUTPUT.'.');
        }
        if ((string) ($output['session_ref'] ?? '') !== $sessionRef) {
            $add($issues, 'session_ref', 'session_mismatch', 'session_ref does not match this session.');
        }
        $researchDate = $this->date($output['research_date'] ?? null);
        if ($researchDate === null) {
            $add($issues, 'research_date', 'research_date_required', 'research_date (YYYY-MM-DD) is required.');
        } elseif ($researchDate > now()->addDay()->toDateString()) {
            $add($issues, 'research_date', 'research_date_future', 'research_date cannot be in the future.');
        }
        $summary = trim((string) ($output['summary'] ?? ''));
        if ($summary === '') {
            $add($issues, 'summary', 'summary_required', 'summary is required.');
        }

        // Sources.
        $sources = [];
        $rawSources = is_array($output['sources'] ?? null) ? array_values($output['sources']) : [];
        if (count($rawSources) > MarketResearchContract::LIMITS['sources']) {
            $add($issues, 'sources', 'too_many_sources', 'At most '.MarketResearchContract::LIMITS['sources'].' sources.');
            $rawSources = array_slice($rawSources, 0, MarketResearchContract::LIMITS['sources']);
        }
        $reserved = array_flip(array_map(static fn (array $s): string => (string) ($s['ref'] ?? ''), $extraSources));
        foreach ($rawSources as $i => $s) {
            $path = 'sources['.$i.']';
            if (! is_array($s)) {
                $add($issues, $path, 'source_invalid', 'Source must be an object.');

                continue;
            }
            $ref = trim((string) ($s['ref'] ?? ''));
            $type = (string) ($s['source_type'] ?? '');
            if ($ref === '' || mb_strlen($ref) > 64) {
                $add($issues, $path.'.ref', 'source_ref_required', 'Source ref is required (≤64 chars).');

                continue;
            }
            if (isset($reserved[$ref])) {
                $add($issues, $path.'.ref', 'source_ref_reserved', 'Source ref '.$ref.' is a system/import source: cite it in evidence_refs without redefining it.');

                continue;
            }
            if (isset($sources[$ref])) {
                $add($issues, $path.'.ref', 'source_ref_duplicate', 'Duplicate source ref '.$ref.'.');

                continue;
            }
            if (! in_array($type, MarketResearchContract::SOURCE_TYPES, true)) {
                $add($issues, $path.'.source_type', 'source_type_invalid', 'Unknown source_type.');
            }
            $url = trim((string) ($s['url'] ?? ''));
            $internal = in_array($type, MarketResearchContract::INTERNAL_SOURCE_TYPES, true);
            if ($url !== '' && ! $this->httpUrl($url)) {
                $add($issues, $path.'.url', 'source_url_invalid', 'Source url must be http(s).');
                $url = '';
            }
            $retrieved = $this->dateTime($s['retrieved_at'] ?? null);
            $capability = isset($s['capability']) ? (string) $s['capability'] : null;
            if ($capability !== null && ! array_key_exists($capability, MarketResearchContract::CAPABILITIES)) {
                $add($issues, $path.'.capability', 'capability_invalid', 'Unknown capability '.$capability.'.');
                $capability = null;
            }
            if (in_array($type, MarketResearchContract::CAPABILITY_SOURCE_TYPES, true)) {
                if ($capability === null) {
                    $add($issues, $path.'.capability', 'source_capability_required', 'Source '.$ref.' ('.$type.') must name the capability that produced it.');
                } elseif ($verifiedCapabilities !== null && ! in_array($capability, $verifiedCapabilities, true)) {
                    $add($issues, $path.'.capability', 'capability_not_verified', 'Capability '.$capability.' was not verified for this session (probe it at claim).');
                }
            }
            if ($retrieved !== null && $researchDate !== null) {
                // Calendar days between the retrieval date (as written by the agent) and research_date; ±1 day tolerance for time zones.
                $lag = (int) round(Carbon::parse(substr($retrieved, 0, 10))->diffInDays(Carbon::parse($researchDate), false));
                if ($lag < -1) {
                    $add($issues, $path.'.retrieved_at', 'retrieved_after_research_date', 'retrieved_at is after research_date.');
                } elseif ($lag > MarketResearchContract::MAX_RETRIEVAL_LAG_DAYS) {
                    $add($warnings, $path.'.retrieved_at', 'retrieval_old', 'Source '.$ref.' was retrieved '.$lag.' days before research_date.');
                }
            }
            $sources[$ref] = [
                'ref' => $ref,
                'source_type' => $type,
                'capability' => $capability,
                'market' => isset($s['market']) ? mb_substr(trim((string) $s['market']), 0, 64) : null,
                'tool' => isset($s['tool']) ? mb_substr((string) $s['tool'], 0, 64) : null,
                'url' => $url !== '' ? mb_substr($url, 0, 2048) : null,
                'title' => isset($s['title']) ? mb_substr(trim((string) $s['title']), 0, 500) : null,
                'publisher' => isset($s['publisher']) ? mb_substr(trim((string) $s['publisher']), 0, 255) : null,
                'retrieved_at' => $retrieved,
                'published_at' => $this->date($s['published_at'] ?? null),
                'excerpt' => isset($s['excerpt']) ? mb_substr((string) $s['excerpt'], 0, MarketResearchContract::LIMITS['excerpt_chars']) : null,
                'internal' => $internal,
                // A source is citable for a verified fact when it is dated and locatable.
                'verifiable' => $retrieved !== null && ($internal || $url !== ''),
                'origin' => 'agent',
            ];
            if (! $internal && $url === '') {
                $add($warnings, $path, 'source_without_url', 'Source '.$ref.' has no URL; it cannot back a verified fact.');
            }
            if ($retrieved === null) {
                $add($warnings, $path, 'source_without_date', 'Source '.$ref.' has no retrieved_at; it cannot back a verified fact.');
            }
        }
        foreach ($extraSources as $s) {
            $ref = (string) ($s['ref'] ?? '');
            if ($ref !== '' && ! isset($sources[$ref])) {
                $sources[$ref] = $s + ['verifiable' => true];
            }
        }

        // Sections and findings.
        $sections = [];
        $rawSections = is_array($output['sections'] ?? null) ? $output['sections'] : [];
        foreach (array_keys($rawSections) as $unknown) {
            if (! array_key_exists((string) $unknown, MarketResearchContract::SECTIONS)) {
                $add($warnings, 'sections.'.$unknown, 'section_unknown', 'Unknown section ignored.');
            }
        }
        $total = 0;
        $siteSet = array_flip(array_map('intval', $clusterSiteIds));
        $findingRefs = [];
        foreach (MarketResearchContract::SECTIONS as $section => $label) {
            $raw = $rawSections[$section] ?? null;
            if (! is_array($raw) || ! is_array($raw['findings'] ?? null) || $raw['findings'] === []) {
                $add($issues, 'sections.'.$section, 'section_required', 'Section '.$section.' needs at least one finding (use missing_evidence when data is unavailable).');
                $sections[$section] = ['label' => $label, 'summary' => null, 'findings' => []];

                continue;
            }
            $findings = [];
            $list = array_values($raw['findings']);
            if (count($list) > MarketResearchContract::LIMITS['findings_per_section']) {
                $add($issues, 'sections.'.$section, 'too_many_findings', 'At most '.MarketResearchContract::LIMITS['findings_per_section'].' findings per section.');
                $list = array_slice($list, 0, MarketResearchContract::LIMITS['findings_per_section']);
            }
            foreach ($list as $i => $f) {
                $path = 'sections.'.$section.'.findings['.$i.']';
                if (! is_array($f)) {
                    $add($issues, $path, 'finding_invalid', 'Finding must be an object.');

                    continue;
                }
                $key = strtolower(trim((string) ($f['key'] ?? '')));
                if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,119}$/', $key) !== 1) {
                    $add($issues, $path.'.key', 'finding_key_invalid', 'key must match ^[a-z0-9][a-z0-9_.-]{0,119}$.');

                    continue;
                }
                if (isset($findings[$key])) {
                    $add($issues, $path.'.key', 'finding_key_duplicate', 'Duplicate key '.$key.' in '.$section.'.');

                    continue;
                }
                $statement = trim((string) ($f['statement'] ?? ''));
                if ($statement === '') {
                    $add($issues, $path.'.statement', 'statement_required', 'statement is required.');
                }
                if (mb_strlen($statement) > MarketResearchContract::LIMITS['statement_chars']) {
                    $add($issues, $path.'.statement', 'statement_too_long', 'statement is too long.');
                }
                $claim = (string) ($f['claim_type'] ?? '');
                if (! array_key_exists($claim, MarketResearchContract::CLAIM_TYPES)) {
                    $add($issues, $path.'.claim_type', 'claim_type_invalid', 'claim_type must be one of '.implode(', ', array_keys(MarketResearchContract::CLAIM_TYPES)).'.');
                }
                $confidence = isset($f['confidence']) ? (string) $f['confidence'] : null;
                if ($confidence !== null && ! in_array($confidence, MarketResearchContract::CONFIDENCE, true)) {
                    $add($issues, $path.'.confidence', 'confidence_invalid', 'confidence must be high|medium|low.');
                }
                $refs = array_values(array_unique(array_filter(array_map(static fn ($r): string => trim((string) $r), is_array($f['evidence_refs'] ?? null) ? $f['evidence_refs'] : []), static fn (string $r): bool => $r !== '')));
                $siteIds = array_values(array_unique(array_map('intval', is_array($f['site_ids'] ?? null) ? $f['site_ids'] : [])));
                foreach ($siteIds as $sid) {
                    if (! isset($siteSet[$sid])) {
                        $add($issues, $path.'.site_ids', 'site_outside_cluster', 'site_id '.$sid.' is not in this research cluster.');
                    }
                }
                $missing = is_array($f['missing'] ?? null) ? array_filter([
                    'what' => isset($f['missing']['what']) ? mb_substr(trim((string) $f['missing']['what']), 0, 500) : null,
                    'why' => isset($f['missing']['why']) ? mb_substr(trim((string) $f['missing']['why']), 0, 500) : null,
                    'how_to_obtain' => isset($f['missing']['how_to_obtain']) ? mb_substr(trim((string) $f['missing']['how_to_obtain']), 0, 500) : null,
                    'capability' => isset($f['missing']['capability']) && array_key_exists((string) $f['missing']['capability'], MarketResearchContract::CAPABILITIES) ? (string) $f['missing']['capability'] : null,
                ], static fn ($v): bool => $v !== null && $v !== '') : [];

                $findings[$key] = [
                    'key' => $key,
                    'statement' => mb_substr($statement, 0, MarketResearchContract::LIMITS['statement_chars']),
                    'claim_type' => $claim,
                    'confidence' => $confidence,
                    'evidence_refs' => $refs,
                    'site_ids' => $siteIds,
                    'missing' => $missing ?: null,
                    'data' => is_array($f['data'] ?? null) ? $f['data'] : null,
                    '_path' => $path,
                ];
                $findingRefs[$section.'/'.$key] = $claim;
                $total++;
            }
            $sections[$section] = [
                'label' => $label,
                'summary' => isset($raw['summary']) ? mb_substr(trim((string) $raw['summary']), 0, MarketResearchContract::LIMITS['summary_chars']) : null,
                'findings' => $findings,
            ];
        }
        if ($total > MarketResearchContract::LIMITS['findings']) {
            $add($issues, 'sections', 'too_many_findings', 'At most '.MarketResearchContract::LIMITS['findings'].' findings.');
        }

        // Evidence discipline (needs the full source + finding index).
        foreach ($sections as $section => $data) {
            foreach ($data['findings'] as $key => $f) {
                $path = $f['_path'];
                $sourceRefs = array_values(array_filter($f['evidence_refs'], static fn (string $r): bool => ! str_contains($r, '/')));
                $findingCites = array_values(array_filter($f['evidence_refs'], static fn (string $r): bool => str_contains($r, '/')));
                foreach ($sourceRefs as $r) {
                    if (! isset($sources[$r])) {
                        $add($issues, $path.'.evidence_refs', 'evidence_ref_unknown', 'Unknown source ref '.$r.'.');
                    }
                }
                foreach ($findingCites as $r) {
                    if (! isset($findingRefs[$r]) || $r === $section.'/'.$key) {
                        $add($issues, $path.'.evidence_refs', 'evidence_ref_unknown', 'Unknown finding ref '.$r.'.');
                    }
                }
                $known = array_values(array_filter($sourceRefs, static fn (string $r): bool => isset($sources[$r])));
                $internal = array_filter($known, static fn (string $r): bool => in_array($sources[$r]['source_type'] ?? '', MarketResearchContract::INTERNAL_SOURCE_TYPES, true));
                $external = array_diff($known, $internal);
                $sections[$section]['findings'][$key]['evidence_basis'] = $known === [] ? ($findingCites !== [] ? 'findings' : 'none') : ($internal === [] ? 'external' : ($external === [] ? 'internal' : 'mixed'));
                if ($f['claim_type'] === 'verified_fact') {
                    $verifiable = array_filter($sourceRefs, static fn (string $r): bool => ($sources[$r]['verifiable'] ?? false) === true);
                    if ($verifiable === []) {
                        $add($issues, $path, 'verified_fact_unsourced', 'verified_fact needs at least one dated source with a URL (or an internal gsc/website/industry_context source). Reclassify as inference/assumption otherwise.');
                    } elseif ($f['site_ids'] === [] && array_filter($verifiable, static fn (string $r): bool => ! in_array($sources[$r]['source_type'] ?? '', MarketResearchContract::INTERNAL_SOURCE_TYPES, true)) === []) {
                        $add($issues, $path, 'market_fact_internal_only', 'A market-level verified_fact (no site_ids) needs an external source; internal GSC/website data only verifies facts about the listed websites.');
                    }
                }
                $maxAge = MarketResearchContract::OBJECTIVES[$section]['max_source_age_days'] ?? null;
                if ($maxAge !== null && $researchDate !== null) {
                    foreach ($known as $r) {
                        $published = $sources[$r]['published_at'] ?? null;
                        if (is_string($published) && Carbon::parse($published)->addDays((int) $maxAge)->lessThan(Carbon::parse($researchDate))) {
                            $add($warnings, $path, 'source_outdated', 'Source '.$r.' was published '.$published.', older than '.$maxAge.' days for '.$section.'.');
                        }
                    }
                }
                if ($f['claim_type'] === 'inference' && $f['evidence_refs'] === []) {
                    $add($issues, $path, 'inference_without_basis', 'inference must cite the sources or findings it is drawn from.');
                }
                if ($f['claim_type'] === 'missing_evidence' && ($f['missing']['what'] ?? '') === '') {
                    $add($issues, $path.'.missing.what', 'missing_what_required', 'missing_evidence must say what is missing (missing.what).');
                }
                if ($f['claim_type'] === 'assumption' && $f['confidence'] === 'high') {
                    $add($warnings, $path, 'assumption_high_confidence', 'Assumption marked high confidence; the Owner will see it as an assumption.');
                }
                unset($sections[$section]['findings'][$key]['_path']);
            }
            $sections[$section]['findings'] = array_values($sections[$section]['findings']);
        }

        $capUsed = $this->capabilities($output['capabilities_used'] ?? []);
        $capMissing = $this->capabilities($output['capabilities_missing'] ?? []);
        if ($verifiedCapabilities !== null) {
            foreach (array_diff($capUsed, $verifiedCapabilities) as $cap) {
                $add($issues, 'capabilities_used', 'capability_not_verified', 'capabilities_used lists '.$cap.', which was not verified for this session.');
            }
        }

        $text = json_encode([$summary, $sections, array_values($sources)], JSON_UNESCAPED_UNICODE) ?: '';
        foreach (self::SECRET_PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $add($issues, '*', 'secret_detected', 'Output contains something that looks like a credential. Remove it and resubmit.');
                break;
            }
        }

        // Claim discipline: signals for the Agent's own re-read. Always warnings, never a reason to refuse the report.
        foreach (MarketResearchClaimDiscipline::check($sections, $sources) as $finding => $codes) {
            foreach ($codes as $code) {
                $add($warnings, 'sections.'.str_replace('/', '.', $finding), 'claim_'.$code, MarketResearchClaimDiscipline::label($code));
            }
        }

        $normalized = $issues === [] ? [
            'research_date' => $researchDate,
            'language' => isset($output['language']) ? mb_substr((string) $output['language'], 0, 16) : null,
            'summary' => mb_substr($summary, 0, MarketResearchContract::LIMITS['summary_chars']),
            'sections' => $sections,
            'sources' => array_values(array_filter($sources, static fn (array $s): bool => ($s['origin'] ?? 'agent') === 'agent')),
            'capabilities_used' => $capUsed,
            'capabilities_missing' => $capMissing,
            'agent' => is_array($output['agent'] ?? null) ? array_map(static fn ($v): string => mb_substr((string) $v, 0, 120), array_filter($output['agent'], 'is_scalar')) : [],
        ] : null;

        return ['ok' => $issues === [], 'issues' => $issues, 'warnings' => $warnings, 'normalized' => $normalized];
    }

    /** @return list<string> */
    private function capabilities(mixed $raw): array
    {
        return array_values(array_unique(array_filter(array_map('strval', is_array($raw) ? $raw : []), static fn (string $c): bool => array_key_exists($c, MarketResearchContract::CAPABILITIES))));
    }

    private function httpUrl(string $url): bool
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true);
    }

    private function date(mixed $raw): ?string
    {
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }
        try {
            return Carbon::createFromFormat('!Y-m-d', $raw)?->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function dateTime(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        try {
            $at = Carbon::parse($raw);
        } catch (\Throwable) {
            return null;
        }

        return $at->greaterThan(now()->addDay()) ? null : $at->toIso8601String();
    }
}
