<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * WP6 — Deterministic Coverage / Alignment metrics from stored Foundation mappings + Skill Catalog.
 * Does not invent scores; unavailable stays unavailable (never coerced to 0%).
 */
final class IndustryAlignmentMetricsService
{
    private const C = 'omi_seo_ai';

    public const EXPANSION_THRESHOLD = 0.90;

    public function __construct(
        private readonly IndustrySkillCatalogService $catalogs,
        private readonly MasterStrategyService $strategies,
    ) {}

    /**
     * @param  list<string>|null  $strategyNodeIds  confirmed strategic scope; null = unavailable
     * @return array<string, mixed>
     */
    public function forSite(int $siteId, string $industryKey, int $accountOwnerId, ?array $strategyNodeIds = null, ?string $runRef = null): array
    {
        $catalog = $this->catalogs->active($industryKey, $accountOwnerId);
        $survey = $this->surveyContext($siteId, $runRef);
        $runRef = $survey['run_ref'];
        $strategy = null;
        try {
            if (Schema::connection(self::C)->hasTable('seo_master_strategies')) {
                $strategy = $this->strategies->active($siteId);
            }
        } catch (\Throwable) {
            $strategy = null;
        }
        if ($strategyNodeIds === null && $strategy !== null) {
            $strategyNodeIds = $this->nodeIdsFromStrategy($strategy['body'] ?? []);
        }
        if ($strategyNodeIds === []) {
            $strategyNodeIds = null; // a Strategy without Skill Node ids does not exclude every Node
        }
        $mappings = $runRef !== null
            ? $this->loadMappings($siteId, $runRef, $catalog['catalog_revision'] ?? null, $strategy['version'] ?? null)
            : [];

        $alignment = $this->industryAlignment($mappings);
        $classification = $this->classificationBuckets($mappings);
        $distribution = $this->contentDistribution($mappings, $catalog);
        // KF V5.2 (Architect 2026-12-13): Coverage no longer depends on topic_idea_ref. Skill Coverage = Catalog Topics
        // with ≥ 1 valid Keyword / active Catalog Topics of the Skill Node, through Canonical Tags. Preview = this run's
        // Survey (not applied); official = Keyword ↔ Tag written by Apply. Radar/Industry Coverage use official only.
        $official = $this->skillStructure($siteId, null, 'official', $industryKey, $accountOwnerId, $strategyNodeIds);
        $preview = $runRef !== null
            ? $this->skillStructure($siteId, $runRef, 'preview', $industryKey, $accountOwnerId, $strategyNodeIds)
            : ['available' => false, 'reason' => 'run_missing', 'mode' => 'preview'];
        $nodeCoverage = $this->nodeCoverageFrom($official, $catalog);
        $industryCoverage = $this->industryCoverage($nodeCoverage, $catalog, $strategyNodeIds);
        $strategyAlignment = $this->strategyAlignment($mappings);
        $completeness = $this->completeness($mappings, $catalog);
        $expansion = $this->expansionReadiness($industryCoverage, $completeness);
        $surveyPartial = ($survey['status'] ?? 'unavailable') === 'partial';

        return [
            'site_id' => $siteId,
            'industry_context_key' => $industryKey,
            'catalog_revision' => $catalog['catalog_revision'] ?? null,
            'strategy_version' => $strategy['version'] ?? null,
            'run_ref' => $runRef,
            'survey' => $survey,
            'data_completeness' => $completeness,
            'industry_alignment' => $alignment,
            'classification' => $classification,
            // K19: Other is decided by the Keyword–Topic relation, not by the Skill classification above.
            'topic_scope' => app(FoundationTopicScopeService::class)->summary($siteId, $runRef),
            'strategy_alignment' => $strategyAlignment,
            'content_distribution' => $distribution,
            'survey_coverage' => $survey,
            'skill_distribution' => [
                'preview' => $this->distributionFrom($preview),
                'official' => $this->distributionFrom($official),
            ],
            'skill_coverage' => [
                'formula' => 'Catalog Topic có ≥ 1 Keyword hợp lệ / Catalog Topic active của Skill Node',
                'valid_keyword' => 'không Pending, không Cách ly, không Nghi vấn chưa xử lý; qua Canonical Tag active → Catalog Topic',
                'preview' => $this->coverageFrom($preview),
                'official' => $this->coverageFrom($official),
            ],
            'node_coverage' => $nodeCoverage,
            'industry_coverage' => $industryCoverage + [
                'partial' => $surveyPartial,
                'partial_note' => $surveyPartial
                    ? 'Coverage trong survey đang partial — chưa đủ inventory evaluated.'
                    : null,
            ],
            'expansion' => $expansion,
            'assumptions' => [
                'radial_distance' => 'zone_bands_only',
                'radial_distance_note' => 'Owner chưa chốt công thức khoảng cách liên tục; Alignment Map dùng vùng Core/Discovery/Breakout/Outside.',
                'weights' => 'none',
                'target_percentages' => 'none',
                'other_is_not_radar_axis' => true,
                'unclassified_ne_unevaluated' => true,
                'other_source' => 'topic_mapping',
                'classification_scope' => 'skill_mapping_only',
            ],
        ];
    }

    /**
     * Visual band for Alignment Map — not a continuous score.
     *
     * @param  array<string, mixed>  $industryAlignment
     * @return array{band: string, available: bool}
     */
    public function alignmentBand(array $industryAlignment): array
    {
        if (($industryAlignment['available'] ?? false) !== true) {
            return ['band' => 'unsurveyed', 'available' => false];
        }
        $counts = $industryAlignment['counts'] ?? [];
        $classified = (int) ($industryAlignment['classified'] ?? 0);
        if ($classified <= 0) {
            return ['band' => 'unsurveyed', 'available' => false];
        }
        $outside = (int) ($counts['outside'] ?? 0);
        $breakout = (int) ($counts['breakout'] ?? 0);
        $discovery = (int) ($counts['discovery'] ?? 0);
        $core = (int) ($counts['core'] ?? 0);
        if ($outside > $classified * 0.5) {
            return ['band' => 'outside', 'available' => true];
        }
        if ($breakout >= $discovery && $breakout >= $core) {
            return ['band' => 'breakout', 'available' => true];
        }
        if ($discovery >= $core) {
            return ['band' => 'discovery', 'available' => true];
        }

        return ['band' => 'core', 'available' => true];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadMappings(int $siteId, string $runRef, int|string|null $catalogRevision, int|string|null $strategyVersion): array
    {
        if (! Schema::connection(self::C)->hasTable('seo_foundation_ledger')) {
            return [];
        }
        $rows = DB::connection(self::C)->table('seo_foundation_ledger')
            ->where('site_id', $siteId)
            ->where('run_ref', $runRef)
            ->whereIn('state', ['evaluated', 'proposed', 'approved', 'applied'])
            // QĐ-4a: Pending keywords of a run do not change Coverage before the user merges them.
            ->when(app(SiteFoundationService::class)->separatesPending($siteId, $runRef),
                static fn ($q) => app(FoundationAcceptanceService::class)->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id'))
            ->orderBy('id')
            ->get(['keyword_id', 'proposal', 'state']);
        $out = [];
        foreach ($rows as $row) {
            $proposal = json_decode((string) $row->proposal, true) ?: [];
            if ($catalogRevision !== null && isset($proposal['catalog_revision'])
                && (int) $proposal['catalog_revision'] !== (int) $catalogRevision) {
                continue;
            }
            if ($strategyVersion !== null && isset($proposal['strategy_version'])
                && (int) $proposal['strategy_version'] !== (int) $strategyVersion) {
                continue;
            }
            $mapping = is_array($proposal['skill_mapping'] ?? null) ? $proposal['skill_mapping'] : null;
            // Legacy / pre-Skill-Catalog ledger rows are not survey evidence for Coverage.
            // Skipping them keeps unavailable ≠ 0% before Step 2 under the current catalog.
            if ($mapping === null) {
                continue;
            }
            $articleRef = is_array($mapping['evidence'] ?? null) ? ($mapping['evidence']['article_ref'] ?? null) : null;
            $dedupe = $articleRef ? 'article:'.$articleRef : 'kw:'.(int) $row->keyword_id;
            $zone = (string) ($mapping['industry_zone'] ?? 'unclassified');
            $nodeId = isset($mapping['skill_node_id']) && $mapping['skill_node_id'] !== ''
                ? (string) $mapping['skill_node_id']
                : null;
            $classification = isset($mapping['classification']) ? (string) $mapping['classification'] : null;
            if ($classification === null || $classification === '') {
                $classification = match ($zone) {
                    'core', 'discovery', 'breakout' => $nodeId !== null ? 'matched' : 'unclassified',
                    'other' => 'other',
                    'outside' => 'outside',
                    default => 'unclassified',
                };
            }
            $out[] = [
                'keyword_id' => (int) $row->keyword_id,
                'industry_zone' => $zone,
                'classification' => $classification,
                'skill_node_id' => $nodeId,
                'secondary_node_ids' => array_values(array_filter(array_map('strval', (array) ($mapping['secondary_node_ids'] ?? [])))),
                'strategy_fit' => (string) ($mapping['strategy_fit'] ?? 'unknown'),
                'evidence_status' => (string) ($mapping['evidence_status'] ?? 'unavailable'),
                // B-KF-13: zone 'other' no longer implies expansion; stored historical flags are read as-is.
                'expansion_candidate' => ! empty($mapping['expansion_candidate']),
                'evidence' => $mapping['evidence'] ?? null,
                'dedupe_key' => $dedupe,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     * @return array<string, mixed>
     */
    private function industryAlignment(array $mappings): array
    {
        $counts = ['core' => 0, 'discovery' => 0, 'breakout' => 0, 'other' => 0, 'outside' => 0, 'unclassified' => 0];
        $seen = [];
        foreach ($mappings as $m) {
            $key = $m['dedupe_key'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $zone = $m['industry_zone'];
            if (! isset($counts[$zone])) {
                $zone = 'unclassified';
            }
            $counts[$zone]++;
        }
        $total = array_sum($counts);
        $classified = $total - $counts['unclassified'];

        return [
            'available' => $total > 0,
            'counts' => $counts,
            'total_evaluated' => $total,
            'classified' => $classified,
            'denominator' => $total,
            'note' => 'Unclassified is not counted as Outside. Other is not a Radar Coverage axis.',
        ];
    }

    /**
     * Matched / Other / Outside / Unclassified — keyword-primary counts (secondary nodes do not duplicate).
     * Denominator = evaluated keywords that carry skill_mapping (not inventory remaining).
     *
     * @param  list<array<string, mixed>>  $mappings
     * @return array<string, mixed>
     */
    private function classificationBuckets(array $mappings): array
    {
        $counts = ['matched' => 0, 'other' => 0, 'outside' => 0, 'unclassified' => 0];
        $seenKw = [];
        foreach ($mappings as $m) {
            $kid = (int) ($m['keyword_id'] ?? 0);
            if ($kid <= 0 || isset($seenKw[$kid])) {
                continue; // one keyword → one bucket (ignore secondary-node fan-out)
            }
            $seenKw[$kid] = true;
            $bucket = (string) ($m['classification'] ?? 'unclassified');
            if (! isset($counts[$bucket])) {
                $bucket = 'unclassified';
            }
            $counts[$bucket]++;
        }
        $denominator = array_sum($counts);

        return [
            'available' => $denominator > 0,
            'counts' => $counts,
            'denominator' => $denominator,
            'ratios' => $denominator > 0 ? [
                'matched' => $counts['matched'] / $denominator,
                'other' => $counts['other'] / $denominator,
                'outside' => $counts['outside'] / $denominator,
                'unclassified' => $counts['unclassified'] / $denominator,
            ] : null,
            'scope' => 'skill_mapping',
            'note' => 'Skill Mapping only (Skill Node fit). Other of the Topic scope (K19) = topic_scope.other. other/outside here are historical Skill buckets, read as-is. Denominator = evaluated keywords with skill_mapping.',
        ];
    }

    /** @return array{run_ref: ?string, status: string, evaluated: int, inventory_total: int, percent: ?float} */
    private function surveyContext(int $siteId, ?string $requestedRunRef): array
    {
        if (! Schema::connection(self::C)->hasTable('seo_site_foundations')) {
            return ['run_ref' => null, 'status' => 'unavailable', 'evaluated' => 0, 'inventory_total' => 0, 'percent' => null];
        }
        $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
        if (! $row || ! $row->run_ref) {
            return ['run_ref' => null, 'status' => 'unavailable', 'evaluated' => 0, 'inventory_total' => (int) ($row->inventory_total ?? 0), 'percent' => null];
        }
        $currentRunRef = (string) $row->run_ref;
        // Metrics are a current-run read model. Historical runs remain in the ledger but cannot be selected as current.
        if ($requestedRunRef !== null && $requestedRunRef !== $currentRunRef) {
            return ['run_ref' => null, 'status' => 'unavailable', 'evaluated' => 0, 'inventory_total' => (int) ($row->inventory_total ?? 0), 'percent' => null];
        }
        $doneStates = ['evaluated', 'proposed', 'approved', 'rejected', 'applied', 'failed'];
        $evaluated = (int) DB::connection(self::C)->table('seo_foundation_ledger')
            ->where('site_id', $siteId)
            ->where('run_ref', $currentRunRef)
            ->whereIn('state', $doneStates)
            ->count();
        $total = max(0, (int) ($row->inventory_total ?? 0));
        $complete = $total > 0 && $evaluated >= $total;

        return [
            'run_ref' => $currentRunRef,
            'status' => $complete ? 'complete' : 'partial',
            'evaluated' => $evaluated,
            'inventory_total' => $total,
            'percent' => $total > 0 ? round($evaluated * 100 / $total, 1) : null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     * @param  array<string, mixed>|null  $catalog
     * @return array<string, mixed>
     */
    private function contentDistribution(array $mappings, ?array $catalog): array
    {
        $byNode = [];
        $seenArticle = [];
        $articleCount = 0;
        $keywordOnly = 0;
        foreach ($mappings as $m) {
            $nodeId = $m['skill_node_id'];
            if ($nodeId === null || $nodeId === '') {
                continue;
            }
            $evidence = is_array($m['evidence'] ?? null) ? $m['evidence'] : [];
            $articleRef = isset($evidence['article_ref']) ? (string) $evidence['article_ref'] : '';
            if ($articleRef === '') {
                $keywordOnly++;

                continue;
            }
            // Primary node only — secondary must not multiply article totals.
            $key = $nodeId.'|'.$articleRef;
            if (isset($seenArticle[$key])) {
                continue;
            }
            $seenArticle[$key] = true;
            $byNode[$nodeId] = ($byNode[$nodeId] ?? 0) + 1;
            $articleCount++;
        }
        $labels = [];
        foreach (is_array($catalog['nodes'] ?? null) ? $catalog['nodes'] : [] as $n) {
            if (is_array($n) && isset($n['id'])) {
                $labels[(string) $n['id']] = (string) ($n['name'] ?? $n['id']);
            }
        }

        $items = [];
        foreach ($byNode as $id => $count) {
            $items[] = [
                'node_id' => (string) $id,
                'name' => $labels[(string) $id] ?? (string) $id,
                'count' => (int) $count,
            ];
        }

        if ($items === [] && $keywordOnly > 0) {
            return [
                'available' => false,
                'unit' => 'article',
                'by_node' => [],
                'keyword_mapped_without_article' => $keywordOnly,
                'note' => 'keyword-based mapping present but not article distribution — Anchor-only / Focus-only without article_ref is not counted as Article.',
            ];
        }

        return [
            'available' => $items !== [],
            'unit' => 'article',
            'article_total' => $articleCount,
            'by_node' => $items,
            'note' => 'Content Distribution uses unique primary-node Articles. Secondary mappings and Keyword counts are excluded from totals.',
        ];
    }

    /**
     * @param  list<string>|null  $strategyNodeIds
     * @return array<string, mixed>
     */
    private function skillStructure(int $siteId, ?string $runRef, string $mode, string $industryKey, int $ownerId, ?array $strategyNodeIds): array
    {
        try {
            return app(FoundationReviewModel::class)->structure($siteId, $runRef, $mode, $industryKey, $ownerId, $strategyNodeIds);
        } catch (\Throwable $e) {
            report($e);

            return ['available' => false, 'reason' => 'structure_unavailable', 'mode' => $mode];
        }
    }

    /**
     * Radar / Industry Coverage shape from the official Skill Coverage. Unavailable stays unavailable (never 0%).
     *
     * @param  array<string, mixed>  $structure
     * @param  array<string, mixed>|null  $catalog
     * @return array<string, mixed>
     */
    private function nodeCoverageFrom(array $structure, ?array $catalog): array
    {
        if ($catalog === null) {
            return ['available' => false, 'reason' => 'catalog_missing', 'nodes' => []];
        }
        $available = ($structure['available'] ?? false) === true;
        $nodes = [];
        foreach ((array) ($structure['nodes'] ?? []) as $n) {
            $cov = (array) ($n['coverage'] ?? []);
            $applicable = ($n['applicable'] ?? true) !== false;
            $ok = $available && $applicable && ($cov['status'] ?? '') === 'ok';
            $nodes[] = [
                'node_id' => (string) $n['node_id'],
                'name' => (string) $n['name'],
                'applicable' => $applicable,
                'coverage' => $ok ? $cov['ratio'] : null,
                'numerator' => $ok ? (int) $cov['numerator'] : null,
                'denominator' => $applicable ? (int) ($cov['denominator'] ?? 0) : null,
                'status' => ! $applicable ? 'out_of_scope' : ($ok ? 'ok' : 'unavailable'),
                'keywords' => (int) ($n['keywords'] ?? 0),
                'catalog_revision' => $catalog['catalog_revision'] ?? null,
            ];
        }

        return [
            'available' => $available,
            'reason' => $available ? null : ($structure['reason'] ?? 'unavailable'),
            'basis' => 'official_catalog_topics',
            'nodes' => $nodes,
            'note' => $available ? null : 'Chưa có Keyword ↔ Tag chính thức (sau Apply) — không hiển thị 0%.',
        ];
    }

    /**
     * @param  array<string, mixed>  $structure
     * @return array<string, mixed>
     */
    private function coverageFrom(array $structure): array
    {
        $nodes = [];
        $num = 0;
        $den = 0;
        $available = ($structure['available'] ?? false) === true;
        foreach ((array) ($structure['nodes'] ?? []) as $n) {
            $cov = (array) ($n['coverage'] ?? []);
            $applicable = ($n['applicable'] ?? true) !== false;
            if ($available && $applicable && ($cov['status'] ?? '') === 'ok') {
                $num += (int) $cov['numerator'];
                $den += (int) $cov['denominator'];
            }
            $nodes[] = ['node_id' => (string) $n['node_id'], 'name' => (string) $n['name'], 'applicable' => $applicable,
                'numerator' => $available ? ($cov['numerator'] ?? null) : null, 'denominator' => $cov['denominator'] ?? null,
                'coverage' => $available && ($cov['status'] ?? '') === 'ok' ? $cov['ratio'] : null,
                'status' => ! $applicable ? 'out_of_scope' : ($available ? ($cov['status'] ?? 'unavailable') : 'unavailable')];
        }

        return [
            'mode' => $structure['mode'] ?? null,
            'label' => $structure['label'] ?? null,
            'available' => $available,
            'reason' => $available ? null : ($structure['reason'] ?? 'unavailable'),
            'numerator' => $available ? $num : null,
            'denominator' => $den,
            'ratio' => $available && $den > 0 ? $num / $den : null,
            'nodes' => $nodes,
            'excluded' => $structure['excluded'] ?? null,
            'data_quality' => $structure['data_quality'] ?? null,
        ];
    }

    /**
     * Skill Distribution: distinct Keywords per Skill Node (+ buckets). Not a Coverage.
     *
     * @param  array<string, mixed>  $structure
     * @return array<string, mixed>
     */
    private function distributionFrom(array $structure): array
    {
        $byNode = [];
        foreach ((array) ($structure['nodes'] ?? []) as $n) {
            $byNode[] = ['node_id' => (string) $n['node_id'], 'name' => (string) $n['name'], 'keywords' => (int) ($n['keywords'] ?? 0)];
        }
        $b = (array) ($structure['buckets'] ?? []);

        return [
            'mode' => $structure['mode'] ?? null,
            'label' => $structure['label'] ?? null,
            'available' => isset($structure['nodes']),
            'reason' => isset($structure['nodes']) ? null : ($structure['reason'] ?? 'unavailable'),
            'by_node' => $byNode,
            'other' => (int) ($b['other']['keywords'] ?? 0),
            'unclassified' => (int) ($b['unclassified']['keywords'] ?? 0),
            'doubt_open' => (int) ($b['doubt_open']['keywords'] ?? 0),
            'excluded' => $structure['excluded'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $nodeCoverage
     * @param  array<string, mixed>|null  $catalog
     * @param  list<string>|null  $strategyNodeIds
     * @return array<string, mixed>
     */
    private function industryCoverage(array $nodeCoverage, ?array $catalog, ?array $strategyNodeIds): array
    {
        if (($nodeCoverage['available'] ?? false) !== true || $catalog === null) {
            return [
                'available' => false,
                'reason' => $catalog === null ? 'catalog_missing' : 'node_coverage_unavailable',
                'numerator' => null,
                'denominator' => null,
                'ratio' => null,
            ];
        }
        $num = 0;
        $den = 0;
        foreach ($nodeCoverage['nodes'] as $n) {
            if (($n['applicable'] ?? false) !== true || ($n['status'] ?? '') !== 'ok') {
                continue;
            }
            if ($strategyNodeIds !== null && ! in_array($n['node_id'], $strategyNodeIds, true)) {
                continue;
            }
            $num += (int) ($n['numerator'] ?? 0);
            $den += (int) ($n['denominator'] ?? 0);
        }
        if ($den <= 0) {
            return [
                'available' => false,
                'reason' => 'denominator_invalid',
                'numerator' => $num,
                'denominator' => $den,
                'ratio' => null,
                'catalog_revision' => $catalog['catalog_revision'] ?? null,
                'note' => 'Do not treat as 0% Coverage.',
            ];
        }

        return [
            'available' => true,
            'numerator' => $num,
            'denominator' => $den,
            'ratio' => $num / $den,
            'catalog_revision' => $catalog['catalog_revision'] ?? null,
            'scope' => $strategyNodeIds === null ? 'all_applicable_nodes' : 'strategy_nodes',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     * @return array<string, mixed>
     */
    private function strategyAlignment(array $mappings): array
    {
        $counts = ['aligned' => 0, 'partial' => 0, 'off' => 0, 'unknown' => 0];
        $seen = [];
        foreach ($mappings as $m) {
            $key = $m['dedupe_key'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $fit = $m['strategy_fit'] ?? 'unknown';
            if (! isset($counts[$fit])) {
                $fit = 'unknown';
            }
            $counts[$fit]++;
        }
        $total = array_sum($counts);

        return [
            'available' => $total > 0,
            'counts' => $counts,
            'total_evaluated' => $total,
            'note' => 'Industry-aligned content may still be off Strategy; not an auto-quarantine signal.',
        ];
    }

    /**
     * @param  array<string, mixed>  $industryCoverage
     * @param  array<string, mixed>  $completeness
     * @return array<string, mixed>
     */
    private function expansionReadiness(array $industryCoverage, array $completeness = []): array
    {
        $ready = ($industryCoverage['available'] ?? false) === true
            && isset($industryCoverage['ratio'])
            && is_numeric($industryCoverage['ratio'])
            && (int) ($industryCoverage['denominator'] ?? 0) >= 5
            && (float) $industryCoverage['ratio'] >= self::EXPANSION_THRESHOLD
            && ($completeness['trustworthy'] ?? false) === true
            && ($completeness['catalog_present'] ?? true) === true;

        return [
            'threshold' => self::EXPANSION_THRESHOLD,
            'triggered' => $ready,
            'auto_generate' => false,
            'propose_only' => true,
            'ratio' => $industryCoverage['ratio'] ?? null,
            'denominator' => $industryCoverage['denominator'] ?? null,
            'data_contract' => [
                'reads' => ['industry_context', 'skill_catalog', 'site_coverage', 'underexploited_territories'],
                'writes' => ['expansion_proposal_draft'],
                'forbidden' => ['auto_activate', 'cron', 'provider_invoke'],
            ],
            'note' => $ready
                ? 'Manager may request Industry Knowledge Expansion — Provider is not auto-invoked.'
                : 'Expansion suggestion hidden until Coverage denominator is trustworthy and ratio ≥ 90%.',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $mappings
     * @param  array<string, mixed>|null  $catalog
     * @return array<string, mixed>
     */
    private function completeness(array $mappings, ?array $catalog): array
    {
        $withMapping = 0;
        $insufficient = 0;
        foreach ($mappings as $m) {
            if (($m['industry_zone'] ?? 'unclassified') !== 'unclassified' || $m['skill_node_id']) {
                $withMapping++;
            }
            if (($m['evidence_status'] ?? '') === 'insufficient' || ($m['evidence_status'] ?? '') === 'unavailable') {
                $insufficient++;
            }
        }

        return [
            'catalog' => $catalog !== null,
            'catalog_present' => $catalog !== null,
            'mapped_rows' => $withMapping,
            'total_rows' => count($mappings),
            'insufficient_evidence_rows' => $insufficient,
            'trustworthy' => $catalog !== null && count($mappings) > 0 && $insufficient < max(1, (int) floor(count($mappings) * 0.8)),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<string>
     */
    private function nodeIdsFromStrategy(array $body): array
    {
        $ids = [];
        foreach (is_array($body['skill_node_ids'] ?? null) ? $body['skill_node_ids'] : [] as $id) {
            $s = trim((string) $id);
            if ($s !== '') {
                $ids[] = $s;
            }
        }
        foreach (is_array($body['directions'] ?? null) ? $body['directions'] : [] as $dir) {
            if (! is_array($dir) || ($dir['status'] ?? 'active') !== 'active') {
                continue;
            }
            foreach (is_array($dir['skill_node_ids'] ?? null) ? $dir['skill_node_ids'] : [] as $id) {
                $s = trim((string) $id);
                if ($s !== '') {
                    $ids[] = $s;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
