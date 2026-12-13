<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService;
use Throwable;

/**
 * KF V6 (D-KF-V6, K18) — official Keyword Skill Mapping written at Apply.
 *
 * Storage = the existing website-scoped `seo_object_assessments` (field `skill_mapping`): append-only with supersede,
 * a manual value is never overwritten, provenance `foundation:{run}` (withdrawn by Reopen like every Foundation
 * assessment). No new table.
 *
 * Value = { classification, skill_node_id|null, catalog_topic_id|null, industry_zone|null }:
 * - the Audit's effective mapping (Manager doubt resolution wins; a Node moved by the Manager drops the Audit's
 *   Catalog Topic), never derived from Website Tags or topic_idea_ref;
 * - catalog_topic_id stays only when it belongs to the Keyword's own Skill Node in the active catalog at Apply,
 *   otherwise null (= Catalog Topic not determined — never moved, never guessed);
 * - open Nghi vấn and quarantine rows write nothing (no official mapping without evidence).
 */
final class FoundationSkillMappingService
{
    public const FIELD = 'skill_mapping';

    /** Rows whose Skill Mapping is final for this run (same set as the Canonical Tag mapping at Apply). */
    private const DECIDED_STATES = ['evaluated', 'proposed', 'rejected', 'applied'];

    private const C = 'omi_seo_ai';

    public function __construct(private readonly PlanV2AssessmentService $assessments) {}

    /**
     * Expected official value per keyword id of this run (deterministic; used by Apply and by Verify).
     *
     * @param  list<int>|null  $keywordIds  restrict (Merge); null = whole run
     * @return array{values: array<int, array<string, mixed>>, catalog_topic_dropped: int, catalog_available: bool}
     */
    public function expected(int $siteId, string $runRef, ?array $keywordIds = null): array
    {
        $q = DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)
            ->whereIn('state', self::DECIDED_STATES)->where('decision', 'keep')->whereNotNull('proposal');
        if ($keywordIds !== null) {
            $q->whereIn('keyword_id', $keywordIds === [] ? [0] : $keywordIds);
        } elseif (app(SiteFoundationService::class)->separatesPending($siteId, $runRef)) {
            app(FoundationAcceptanceService::class)->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id'); // Pending waits for Merge
        }
        $topicNode = $this->catalogTopicNode($siteId);
        $values = [];
        $dropped = 0;
        foreach ($q->orderBy('id')->get(['keyword_id', 'proposal', 'decision']) as $r) {
            $p = json_decode((string) $r->proposal, true) ?: [];
            if (! is_array($p['skill_mapping'] ?? null)) {
                continue; // runs without a Skill Mapping proposal (legacy) write nothing
            }
            $eff = FoundationReviewModel::effective($p, $r->decision !== null ? (string) $r->decision : null);
            if ($eff['doubt_open'] || $eff['quarantine']) {
                continue;
            }
            $sm = $p['skill_mapping'];
            $ct = $eff['catalog_topic'];
            if ($ct !== null && ($topicNode === null || ($topicNode[$ct] ?? null) !== $eff['node'])) {
                $ct = null;
                $dropped++;
            }
            $sameNode = $eff['node'] !== null && $eff['node'] === ($sm['skill_node_id'] ?? null);
            $values[(int) $r->keyword_id] = [
                'classification' => $eff['node'] !== null ? 'matched' : (in_array($eff['classification'], ['other', 'unclassified', 'outside'], true) ? $eff['classification'] : 'unclassified'),
                'skill_node_id' => $eff['node'],
                'catalog_topic_id' => $ct,
                'industry_zone' => $sameNode && is_string($sm['industry_zone'] ?? null) ? $sm['industry_zone'] : null,
            ];
        }

        return ['values' => $values, 'catalog_topic_dropped' => $dropped, 'catalog_available' => $topicNode !== null];
    }

    /**
     * Writes the official mapping (idempotent: the same value again = unchanged; manual values kept).
     *
     * @param  list<int>|null  $keywordIds
     * @return array<string, int>
     */
    public function apply(int $siteId, string $runRef, ?int $actorId, ?array $keywordIds = null): array
    {
        $out = ['written' => 0, 'unchanged' => 0, 'kept_manual' => 0, 'with_catalog_topic' => 0, 'catalog_topic_unspecified' => 0, 'catalog_topic_dropped' => 0];
        if (! PlanV2AssessmentService::ready()) {
            return $out;
        }
        $exp = $this->expected($siteId, $runRef, $keywordIds);
        $out['catalog_topic_dropped'] = $exp['catalog_topic_dropped'];
        $prov = ['plan_ref' => 'foundation:'.$runRef, 'group_key' => 'foundation.skill_mapping', 'actor_id' => $actorId, 'data_language' => null];
        foreach ($exp['values'] as $kid => $value) {
            $res = $this->assessments->record($siteId, 'keyword:'.$kid, [self::FIELD => $value], $prov);
            foreach (['written', 'unchanged', 'kept_manual'] as $k) {
                $out[$k] += in_array(self::FIELD, $res[$k], true) ? 1 : 0;
            }
            if ($value['skill_node_id'] !== null) {
                $out[$value['catalog_topic_id'] !== null ? 'with_catalog_topic' : 'catalog_topic_unspecified']++;
            }
        }

        return $out;
    }

    /**
     * Verify: every expected mapping of the run is the current official value (a manual value counts as recorded:
     * it is the user's decision and wins), and every official Catalog Topic belongs to its Node in the active catalog.
     *
     * @return array<string, mixed>
     */
    public function verify(int $siteId, string $runRef): array
    {
        if (! PlanV2AssessmentService::ready()) {
            return ['ok' => true, 'checked' => 0, 'note' => 'assessments_unavailable'];
        }
        $exp = $this->expected($siteId, $runRef);
        $official = $this->current($siteId, array_keys($exp['values']), true);
        $topicNode = $this->catalogTopicNode($siteId);
        $missing = [];
        $mismatch = [];
        $foreign = [];
        $withCt = 0;
        foreach ($exp['values'] as $kid => $value) {
            $cur = $official[$kid] ?? null;
            if ($cur === null) {
                $missing[] = $kid;

                continue;
            }
            if ($cur['source'] !== PlanV2AssessmentService::SOURCE_MANUAL && $cur['value'] !== $value) {
                $mismatch[] = $kid;
            }
            $ct = $cur['value']['catalog_topic_id'] ?? null;
            if ($ct !== null) {
                $withCt++;
                if ($topicNode !== null && ($topicNode[$ct] ?? null) !== ($cur['value']['skill_node_id'] ?? null)) {
                    $foreign[] = $kid;
                }
            }
        }

        return [
            'ok' => $missing === [] && $mismatch === [] && $foreign === [],
            'checked' => count($exp['values']),
            'with_catalog_topic' => $withCt,
            'missing' => count($missing), 'mismatch' => count($mismatch), 'catalog_topic_not_in_node' => count($foreign),
            'sample' => array_slice(array_merge($missing, $mismatch, $foreign), 0, 20),
        ];
    }

    /**
     * Current official mapping per keyword id (non-superseded assessment).
     *
     * @param  list<int>|null  $keywordIds  null = every keyword of the website
     * @return array<int, array{value: array<string, mixed>, source: string}>|array<int, array<string, mixed>>
     */
    public function current(int $siteId, ?array $keywordIds = null, bool $withSource = false): array
    {
        if (! PlanV2AssessmentService::ready()) {
            return [];
        }
        $out = [];
        $read = function ($q) use (&$out, $withSource): void {
            foreach ($q->orderBy('id')->get(['object_id', 'value', 'source']) as $row) {
                $v = json_decode((string) $row->value, true);
                if (! is_array($v)) {
                    continue;
                }
                $out[(int) $row->object_id] = $withSource ? ['value' => $v, 'source' => (string) $row->source] : $v;
            }
        };
        $base = fn () => DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', 'keyword')
            ->where('field', self::FIELD)->whereNull('superseded_at');
        if ($keywordIds === null) {
            $read($base());
        } else {
            foreach (array_chunk($keywordIds, 1000) as $chunk) {
                $read($base()->whereIn('object_id', $chunk));
            }
        }

        return $out;
    }

    /** @return array<string, string>|null Catalog Topic id → Skill Node id of the active catalog (null = unavailable) */
    private function catalogTopicNode(int $siteId): ?array
    {
        try {
            $scope = app(RangeTagService::class)->scopeForSite($siteId);
            $catalog = app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id']);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
        if (! is_array($catalog)) {
            return null;
        }
        $map = [];
        foreach ((array) ($catalog['nodes'] ?? []) as $n) {
            foreach ((array) (is_array($n) ? ($n['topics'] ?? []) : []) as $t) {
                if (is_array($t) && isset($t['id'], $n['id'])) {
                    $map[(string) $t['id']] = (string) $n['id'];
                }
            }
        }

        return $map;
    }
}
