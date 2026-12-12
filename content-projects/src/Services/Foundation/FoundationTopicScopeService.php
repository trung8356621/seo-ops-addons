<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2ApplyService;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;

/**
 * K19 — Topic scope of the current Keyword Foundation run, and the Semantic Scan of Other when a Topic is added.
 *
 * Other = Keywords evaluated in the current run that belong to no Website Topic (seo_topic_keywords). It is decided
 * by the Backend from the Keyword–Topic relation only: never from Skill Node, industry zone, relevance or Strategy,
 * and the Agent is never asked to infer it. A Keyword in Other may carry Canonical Tags and a Skill Node.
 * Not counted: Keywords not yet evaluated, Pending (not merged), quarantined, or with an undecided quarantine proposal.
 * Other is no physical Topic, no Tag, no Quarantine and no Expansion Opportunity.
 */
final class FoundationTopicScopeService
{
    private const C = 'omi_seo_ai';

    private const EVALUATED = ['evaluated', 'proposed', 'approved', 'applied'];

    public const SCAN_PLAN_REF = 'semantic-scan';

    /** Review-only Semantic candidate floor (never moves a Keyword; same floor as Tag near-duplicates). */
    public const CANDIDATE_THRESHOLD = RangeTagService::CANDIDATE_THRESHOLD;

    /** @return array<string, mixed> */
    public function summary(int $siteId, ?string $runRef): array
    {
        $note = 'Other = evaluated Keywords without a Website Topic (Keyword–Topic relation). Not from Skill Node, zone or Strategy. Pending / unevaluated / quarantine are not Other.';
        if ($runRef === null || ! Schema::connection(self::C)->hasTable('seo_foundation_ledger') || ! Schema::connection(self::C)->hasTable('seo_topic_keywords')) {
            return ['available' => false, 'source' => 'topic_mapping', 'counts' => null, 'denominator' => null, 'note' => $note];
        }
        $counts = ['in_topic' => 0, 'other' => 0, 'quarantine_proposed' => 0, 'quarantined' => 0];
        $otherWithProposal = 0;
        foreach ($this->classify($siteId, $runRef) as $row) {
            $counts[$row['scope']]++;
            if ($row['scope'] === 'other' && $row['topic_proposed']) {
                $otherWithProposal++;
            }
        }
        $denominator = $counts['in_topic'] + $counts['other'];

        return [
            'available' => $denominator + $counts['quarantine_proposed'] + $counts['quarantined'] > 0,
            'source' => 'topic_mapping',
            'counts' => $counts,
            'denominator' => $denominator,
            'ratios' => $denominator > 0 ? ['in_topic' => $counts['in_topic'] / $denominator, 'other' => $counts['other'] / $denominator] : null,
            'other_with_topic_proposal' => $otherWithProposal,
            'note' => $note,
        ];
    }

    /**
     * Keyword ids in Other for the current run of the website.
     *
     * @return list<int>
     */
    public function otherKeywordIds(int $siteId, ?string $runRef = null, bool $excludeTopicProposals = false): array
    {
        $runRef ??= $this->currentRun($siteId);
        if ($runRef === null) {
            return [];
        }
        $out = [];
        foreach ($this->classify($siteId, $runRef) as $kid => $row) {
            if ($row['scope'] === 'other' && ! ($excludeTopicProposals && $row['topic_proposed'])) {
                $out[] = $kid;
            }
        }

        return $out;
    }

    /**
     * K19 Semantic Scan: after Tags were generated for a Topic the user added, compare that Topic's active Canonical
     * Tags with the Keywords in Other — once, internally, no AI Provider. A Keyword moves to the Topic only through an
     * exact Canonical Tag relation that points to this Topic alone; everything else stays in Other. Semantic similarity
     * only lists review candidates, it never moves a Keyword. Keywords that already have a Topic are never touched.
     *
     * @return array<string, mixed>
     */
    public function scanOtherForTopic(int $siteId, int $topicId, ?int $actorId = null, bool $dryRun = false): array
    {
        $db = DB::connection(self::C);
        $report = ['site_ref' => 'site:'.$siteId, 'topic_ref' => 'topic:'.$topicId, 'dry_run' => $dryRun, 'provider_calls' => 0,
            'other_scanned' => 0, 'matched' => 0, 'moved' => 0, 'in_review' => 0, 'ambiguous' => [], 'failed' => [], 'candidates' => [], 'review_tags' => 0];
        if (! $db->table('seo_topics')->where('site_id', $siteId)->where('id', $topicId)->exists()) {
            return ['status' => 'topic_not_found'] + $report;
        }
        if (! RangeTagService::ready()) {
            return ['status' => 'tags_unavailable'] + $report;
        }
        $runRef = $this->currentRun($siteId);
        if ($runRef === null) {
            return ['status' => 'no_run'] + $report;
        }
        $report['run_ref'] = $runRef;
        $topicKey = 'site:'.$siteId.':topic:'.$topicId;
        $tagRows = $db->table('seo_range_tag_topics as tt')->join('seo_range_tags as t', 't.id', '=', 'tt.tag_id')
            ->where('tt.topic_key', $topicKey)->get(['t.id', 't.label', 't.state']);
        $tags = [];
        foreach ($tagRows as $t) {
            if ((string) $t->state === RangeTagService::STATE_ACTIVE) {
                $tags[(int) $t->id] = (string) $t->label;
            } else {
                $report['review_tags']++; // a near-duplicate waits for the user; it moves nothing until resolved
            }
        }
        if ($tags === []) {
            return ['status' => 'no_active_tags'] + $report;
        }

        $all = $this->classify($siteId, $runRef);
        $other = [];
        foreach ($all as $kid => $row) {
            if ($row['scope'] !== 'other') {
                continue;
            }
            if ($row['topic_proposed']) {
                $report['in_review']++; // a Topic proposal of the run is the Manager's to decide

                continue;
            }
            $other[] = $kid;
        }
        $report['other_scanned'] = count($other);

        // Tags of this Topic that also belong to another Website Topic of the site: a match there is not unique.
        $shared = [];
        foreach ($db->table('seo_range_tag_topics')->whereIn('tag_id', array_keys($tags))->where('topic_kind', 'website')
            ->where('site_id', $siteId)->where('topic_key', '!=', $topicKey)->get(['tag_id', 'topic_id']) as $r) {
            $shared[(int) $r->tag_id][] = 'topic:'.(int) $r->topic_id;
        }
        $matches = [];
        foreach (array_chunk($other, 1000) as $chunk) {
            foreach ($db->table('seo_keyword_range_tags')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)
                ->whereIn('tag_id', array_keys($tags))->get(['keyword_id', 'tag_id']) as $r) {
                $matches[(int) $r->keyword_id][] = (int) $r->tag_id;
            }
        }
        $moves = [];
        foreach ($matches as $kid => $tagIds) {
            $report['matched']++;
            $elsewhere = [];
            foreach ($tagIds as $tid) {
                foreach ($shared[$tid] ?? [] as $ref) {
                    $elsewhere[$ref] = true;
                }
            }
            if ($elsewhere !== []) {
                $report['ambiguous'][] = ['ref' => 'keyword:'.$kid, 'tag_ids' => $tagIds, 'other_topics' => array_keys($elsewhere)];

                continue;
            }
            $moves[$kid] = $tagIds;
        }
        $report['candidates'] = $this->semanticCandidates($siteId, array_values(array_diff($other, array_keys($matches))), $tags);
        if ($dryRun || $moves === []) {
            return ['status' => 'ok', 'would_move' => array_map(static fn ($k) => 'keyword:'.$k, array_keys($moves))] + $report;
        }

        // System action on behalf of the website owner unless a user triggered it; provenance = plan_ref semantic-scan.
        $actor = $actorId ?? (int) (\App\Models\Site::query()->find($siteId)?->user_id ?? 0);
        foreach (array_chunk(array_keys($moves), PlanV2ApplyService::MAX_ITEMS) as $chunk) {
            // Re-check right before the move: a Keyword that got a Topic meanwhile is never overwritten.
            $assigned = array_fill_keys($db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)
                ->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all(), true);
            $items = [];
            foreach ($chunk as $kid) {
                if (isset($assigned[$kid])) {
                    continue;
                }
                $items[] = ['ref' => 'keyword:'.$kid, 'reason' => 'Semantic Scan: Canonical Tag '.implode(', ', array_map(static fn ($t) => '#'.$t, $moves[$kid])),
                    'proposed' => ['topic_ref' => 'topic:'.$topicId]];
            }
            if ($items === []) {
                continue;
            }
            $res = app(PlanV2ApplyService::class)->apply($siteId, null, ['action' => 'keyword.assign_topic', 'plan_ref' => self::SCAN_PLAN_REF.':topic:'.$topicId,
                'group_key' => 'foundation.semantic_scan', 'items' => $items], $actor);
            foreach ((array) ($res['body']['results'] ?? []) as $x) {
                if (($x['state'] ?? '') === 'applied') {
                    $report['moved']++;
                } elseif (($x['state'] ?? '') !== 'unchanged') {
                    $report['failed'][] = ['ref' => (string) ($x['ref'] ?? ''), 'reason' => (string) ($x['reason'] ?? $x['state'] ?? 'failed')];
                }
            }
        }

        return ['status' => 'ok'] + $report;
    }

    /**
     * Website Topics that got their first Tag relation in a Generate Tags session → Semantic Scan each (K19).
     *
     * @param  list<string>  $topicKeys  `site:{siteId}:topic:{topicId}`
     * @return list<array<string, mixed>>
     */
    public function scanNewlyTaggedTopics(array $topicKeys, ?int $actorId = null): array
    {
        $out = [];
        foreach (array_unique($topicKeys) as $key) {
            if (preg_match('/^site:([1-9]\d*):topic:([1-9]\d*)$/', $key, $m) !== 1) {
                continue;
            }
            try {
                $out[] = $this->scanOtherForTopic((int) $m[1], (int) $m[2], $actorId);
            } catch (\Throwable $e) {
                report($e);
                $out[] = ['status' => 'failed', 'topic_ref' => 'topic:'.(int) $m[2], 'error' => mb_substr($e->getMessage(), 0, 160)];
            }
        }

        return $out;
    }

    public function currentRun(int $siteId): ?string
    {
        if (! Schema::connection(self::C)->hasTable('seo_site_foundations')) {
            return null;
        }
        $run = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->value('run_ref');

        return $run ? (string) $run : null;
    }

    /**
     * keyword id => {scope: in_topic|other|quarantine_proposed|quarantined, topic_proposed: bool}
     *
     * @return array<int, array{scope: string, topic_proposed: bool}>
     */
    private function classify(int $siteId, string $runRef): array
    {
        $db = DB::connection(self::C);
        $q = $db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', $runRef)->whereIn('state', self::EVALUATED);
        // QĐ-4a: Pending of a Pending-scope run stays out until the user merges it.
        if (app(SiteFoundationService::class)->separatesPending($siteId, $runRef)) {
            app(FoundationAcceptanceService::class)->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id');
        }
        $rows = [];
        foreach ($q->orderBy('id')->get(['keyword_id', 'state', 'decision', 'proposal']) as $r) {
            $rows[(int) $r->keyword_id] = $r;
        }
        $out = [];
        $schema = Schema::connection(self::C);
        $hasQuarantine = $schema->hasTable('seo_content_quarantines');
        $hasTopics = $schema->hasTable('seo_topic_keywords');
        foreach (array_chunk(array_keys($rows), 1000) as $ids) {
            $quarantined = ! $hasQuarantine ? [] : array_fill_keys($db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)
                ->whereIn('object_id', $ids)->pluck('object_id')->map(static fn ($v): int => (int) $v)->all(), true);
            $inTopic = ! $hasTopics ? [] : array_fill_keys($db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $ids)
                ->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all(), true);
            foreach ($ids as $kid) {
                $r = $rows[$kid];
                $p = json_decode((string) $r->proposal, true) ?: [];
                $scope = match (true) {
                    isset($quarantined[$kid]) => 'quarantined',
                    // An applied quarantine that is no longer live was restored by the user: back to the Topic scope.
                    (string) $r->decision === 'quarantine' && (string) $r->state !== 'applied' => 'quarantine_proposed',
                    isset($inTopic[$kid]) => 'in_topic',
                    default => 'other',
                };
                $out[$kid] = ['scope' => $scope, 'topic_proposed' => isset($p['topic_ref']) && in_array((string) $r->state, ['proposed', 'approved'], true)];
            }
        }

        return $out;
    }

    /**
     * Review-only list: Other Keywords (without a matching Tag) whose phrase is semantically close to a Tag of the
     * Topic. Never moves anything; Semantic down ⇒ empty list.
     *
     * @param  list<int>  $keywordIds
     * @param  array<int, string>  $tags
     * @return list<array{ref: string, tag_id: int, score: float}>
     */
    private function semanticCandidates(int $siteId, array $keywordIds, array $tags): array
    {
        if ($keywordIds === [] || ! (bool) config('semantic.enabled', false)) {
            return [];
        }
        $client = app(SemanticAnalyticsClient::class);
        $concepts = [];
        foreach ($tags as $id => $label) {
            $concepts[] = ['key' => 'tag:'.$id, 'positive_examples' => [$label], 'match_mode' => 'semantic', 'matching_strategy' => 'semantic'];
        }
        $phrases = DB::connection(self::C)->table('keywords')->whereIn('id', array_slice($keywordIds, 0, 500))->pluck('phrase', 'id')->all();
        $out = [];
        foreach (array_chunk($phrases, 100, true) as $chunk) {
            $entities = [];
            foreach ($chunk as $id => $phrase) {
                $entities[] = ['ref' => 'keyword:'.$id, 'text' => (string) $phrase];
            }
            try {
                $response = $client->postJson('/v1/concept-matches/analyses', ['scope_ref' => 'kf-semantic-scan:site:'.$siteId, 'entities' => $entities, 'concepts' => $concepts], 'kf-semantic-scan');
            } catch (\Throwable $e) {
                report($e);

                return $out;
            }
            foreach ((array) ($response['entities'] ?? []) as $ent) {
                $best = null;
                foreach ((array) ($ent['concepts'] ?? []) as $c) {
                    $score = isset($c['positive_max']) && is_numeric($c['positive_max']) ? (float) $c['positive_max'] : null;
                    $tid = (int) substr((string) ($c['key'] ?? ''), 4);
                    if ($score !== null && $score >= self::CANDIDATE_THRESHOLD && isset($tags[$tid]) && ($best === null || $score > $best['score'])) {
                        $best = ['ref' => (string) ($ent['ref'] ?? ''), 'tag_id' => $tid, 'score' => round($score, 4)];
                    }
                }
                if ($best !== null) {
                    $out[] = $best;
                }
            }
        }

        return array_slice($out, 0, 50);
    }
}
