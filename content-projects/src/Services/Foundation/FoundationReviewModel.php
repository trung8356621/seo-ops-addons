<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentQuarantineService;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicalMapReadModel;
use Throwable;

/**
 * KF V5.2 Manager Review read model (Architect review 2026-12-13).
 *
 * - Categories come from structured proposal fields (top-level keys + ledger columns), never from a substring search
 *   of the proposal JSON: `skill_mapping.evidence.topic_ref: null` used to put every keep row into "Chuyển Topic".
 * - Only valid proposals (Cách ly, Chuyển Topic) are decidable; Giữ nguyên is view-only; Nghi vấn is handled manually
 *   (keep / assign Node+Tag / quarantine) and never blocks the workflow.
 * - Skill Map structure: Skill Node → Catalog Topic → Canonical Tag → Keyword, Survey Preview (ledger) or official
 *   (seo_keyword_range_tags after Apply). Website Topic is an independent dimension.
 * - Skill Coverage = Catalog Topics with ≥ 1 valid Keyword / active Catalog Topics of the Skill Node. Valid = not
 *   Pending, not Quarantine, not an open Nghi vấn, reaching the Catalog Topic through an active Canonical Tag.
 */
final class FoundationReviewModel
{
    private const C = 'omi_seo_ai';

    /** Manager Review tabs. */
    public const TABS = ['all', 'unchanged', 'quarantine', 'topic', 'doubt', 'case_study'];

    /** Only these tabs hold proposals the Manager approves/rejects. */
    public const DECIDABLE = ['quarantine', 'topic', 'case_study'];

    /** Historical filters kept for old runs (read only; never decidable). */
    public const LEGACY = ['keep', 'new_topic', 'tags', 'directions'];

    public const DOUBT_ACTIONS = ['keep', 'assign', 'quarantine', 'reopen', 'case_study'];

    /** Ledger states a Keyword result is read from (queued/retrieved = not evaluated yet; stale/failed = invalid). */
    private const RESULT_STATES = ['evaluated', 'proposed', 'approved', 'rejected', 'applied'];

    private const ITEM_CAP = 400;

    /** @var array<string, list<array<string, mixed>>> */
    private array $rows = [];

    /**
     * Categories of one ledger row, from structured fields only.
     *
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    public static function categories(string $state, ?string $decision, array $p): array
    {
        if ($state === 'queued') {
            return [];
        }
        $quarantine = $decision === 'quarantine';
        $topic = ! $quarantine && self::isTopicRef($p['topic_ref'] ?? null);
        $doubt = is_array($p['doubt'] ?? null);
        $out = ['all'];
        if ($quarantine) {
            $out[] = 'quarantine';
        }
        if ($topic) {
            $out[] = 'topic';
        }
        if ($doubt) {
            $out[] = 'doubt';
        }
        if (is_array($p['case_study'] ?? null)) {
            $out[] = 'case_study';
        }
        if (! $quarantine && ! $topic && ! $doubt && ! isset($p['case_study']) && $state !== 'retrieved') {
            $out[] = 'unchanged';
        }
        if (! $quarantine) {
            $out[] = 'keep';
            if (is_string($p['new_topic'] ?? null) && trim($p['new_topic']) !== '') {
                $out[] = 'new_topic';
            }
        }
        if (isset($p['semantic_tags']) || isset($p['quality_tags'])) {
            $out[] = 'tags';
        }
        if (isset($p['directions'])) {
            $out[] = 'directions';
        }

        return $out;
    }

    /**
     * A valid proposal the Manager can approve (from proposed/rejected) or reject (from proposed/approved).
     * `evaluated` (Giữ nguyên) is never decidable.
     *
     * @param  array<string, mixed>  $p
     */
    public static function isDecidable(string $state, ?string $decision, array $p, bool $approve): bool
    {
        if (! in_array($state, $approve ? ['proposed', 'rejected'] : ['proposed', 'approved'], true)) {
            return false;
        }

        return array_intersect(self::categories($state, $decision, $p), self::DECIDABLE) !== [];
    }

    /** A proposal still waiting for the Manager (verify gate). Case Study is auto-approved; Nghi vấn requires Owner resolution. */
    public static function isOpenProposal(string $state, ?string $decision, array $p): bool
    {
        if (in_array($state, ['evaluated', 'proposed', 'approved', 'rejected'], true)
            && is_array($p['doubt'] ?? null)
            && ! is_array($p['doubt']['resolution'] ?? null)) {
            return true;
        }

        return $state === 'proposed' && array_intersect(self::categories($state, $decision, $p), ['quarantine', 'topic']) !== [];
    }

    /** The semantic check sent this proposal back to the Agent: open, but nothing for the Owner to decide yet. */
    public static function isAwaitingAgent(string $state, array $p): bool
    {
        if (($p['semantic_check']['verdict'] ?? null) !== 'agent' || is_array($p['semantic_review'] ?? null)) {
            return false;
        }
        $doubt = is_array($p['doubt'] ?? null) && ! is_array($p['doubt']['resolution'] ?? null) ? (string) ($p['doubt']['reason'] ?? '') : null;

        return $doubt === null ? $state === 'proposed'
            : in_array($state, ['evaluated', 'proposed'], true) && in_array($doubt, FoundationAutoAllowPolicy::AGENT_DOUBTS, true);
    }

    /** Read twice and still not settled: kept as it is, not used, nobody has to act. */
    public static function isParked(string $state, array $p): bool
    {
        return $state === 'evaluated' && is_array($p['parked'] ?? null);
    }

    /** An open proposal the Owner is asked about. */
    public static function isOwnerPending(string $state, ?string $decision, array $p): bool
    {
        return self::isOpenProposal($state, $decision, $p) && ! self::isAwaitingAgent($state, $p);
    }

    public static function isTopicRef(mixed $v): bool
    {
        return is_string($v) && preg_match('/^topic:[1-9]\d*$/', $v) === 1;
    }

    /**
     * Effective Skill mapping of a row: the Agent output, or the Manager's resolution of a Nghi vấn.
     *
     * @param  array<string, mixed>  $p
     * @return array{node: ?string, catalog_topic: ?string, tags: list<int>, classification: string, doubt_open: bool, parked: bool, quarantine: bool}
     */
    public static function effective(array $p, ?string $decision): array
    {
        $sm = is_array($p['skill_mapping'] ?? null) ? $p['skill_mapping'] : [];
        $doubt = is_array($p['doubt'] ?? null) ? $p['doubt'] : null;
        $res = $doubt !== null && is_array($doubt['resolution'] ?? null) ? $doubt['resolution'] : null;
        $node = isset($sm['skill_node_id']) && is_string($sm['skill_node_id']) && $sm['skill_node_id'] !== '' ? $sm['skill_node_id'] : null;
        // kf-survey.v6: Catalog Topic chosen directly by the Audit (nullable, validated against the Node at propose()).
        $catalogTopic = $node !== null && isset($sm['catalog_topic_id']) && is_string($sm['catalog_topic_id']) && $sm['catalog_topic_id'] !== '' ? $sm['catalog_topic_id'] : null;
        $classification = (string) ($sm['classification'] ?? 'unclassified');
        $tags = array_values(array_unique(array_filter(array_map('intval', (array) ($p['range_tag_ids'] ?? [])), static fn (int $v): bool => $v > 0)));
        if ($res !== null && ($res['action'] ?? null) === 'assign') {
            $resolved = isset($res['skill_node_id']) && is_string($res['skill_node_id']) && $res['skill_node_id'] !== '' ? $res['skill_node_id'] : null;
            if ($resolved !== $node) {
                $catalogTopic = null; // the Manager moved the Keyword to another Node: the Audit's Catalog Topic no longer applies
            }
            $node = $resolved;
            $classification = $node !== null || $tags !== [] ? 'matched' : 'unclassified';
        }

        return [
            'node' => $node,
            'catalog_topic' => $catalogTopic,
            'tags' => $tags,
            'classification' => $classification,
            'doubt_open' => $doubt !== null && $res === null,
            'parked' => is_array($p['parked'] ?? null),
            'quarantine' => $decision === 'quarantine',
        ];
    }

    /**
     * All non-queued ledger rows of a run (decoded once per request).
     *
     * @return list<array{id: int, keyword_id: int, state: string, decision: ?string, p: array<string, mixed>, res: array<string, mixed>, cats: list<string>}>
     */
    public function rows(int $siteId, string $runRef): array
    {
        $k = $siteId.':'.$runRef;
        if (! isset($this->rows[$k])) {
            $out = [];
            foreach (DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)
                ->where('state', '!=', 'queued')->orderBy('id')->get(['id', 'keyword_id', 'state', 'decision', 'proposal', 'result']) as $r) {
                $p = json_decode((string) $r->proposal, true) ?: [];
                $res = $r->result ? (json_decode((string) $r->result, true) ?: []) : [];
                $state = (string) $r->state;
                $decision = $r->decision !== null ? (string) $r->decision : null;
                $out[] = ['id' => (int) $r->id, 'keyword_id' => (int) $r->keyword_id, 'state' => $state, 'decision' => $decision, 'p' => $p, 'res' => $res,
                    'cats' => self::categories($state, $decision, $p)];
            }
            $this->rows[$k] = $out;
        }

        return $this->rows[$k];
    }

    public function forget(): void
    {
        $this->rows = [];
    }

    /**
     * Per-category state counts (tab badges). `pending` = proposals still waiting (proposed) in decidable tabs only.
     *
     * @return array<string, array<string, int>>
     */
    public function summary(int $siteId, string $runRef): array
    {
        $summary = array_fill_keys([...self::TABS, ...self::LEGACY], []);
        foreach ($this->rows($siteId, $runRef) as $r) {
            foreach ($r['cats'] as $c) {
                if (isset($summary[$c])) {
                    $state = $c === 'case_study' ? (string) ($r['p']['case_study']['review_state'] ?? 'proposed') : $r['state'];
                    $summary[$c][$state] = ($summary[$c][$state] ?? 0) + 1;
                }
            }
        }

        return $summary;
    }

    /**
     * Independent Manager Review queues (no double-counting across statuses or decision types):
     * topic, quarantine, doubt, and case_study (auto-approved, removable by Owner).
     *
     * `parked` counts what the Agent read twice and could not settle: no queue, nobody has to act.
     *
     * @return array<string, array<string, int>>
     */
    public function queues(int $siteId, string $runRef): array
    {
        $blank = static fn (): array => [
            'total' => 0,
            'auto_approved' => 0,
            'inherited' => 0,
            'pending_owner' => 0,
            'pending_agent' => 0,
            'owner_approved' => 0,
            'rejected' => 0,
            'applied' => 0,
            'failed' => 0,
            'stale' => 0,
        ];
        $queues = [
            'topic' => $blank(),
            'quarantine' => $blank(),
            'doubt' => $blank(),
            'case_study' => $blank(),
            'parked' => ['total' => 0],
        ];

        foreach ($this->rows($siteId, $runRef) as $r) {
            $state = $r['state'];
            $p = $r['p'];
            $res = $r['res'];

            // 1. Primary decision queue (mutually exclusive: parked > doubt > quarantine > topic).
            if (self::isParked($state, $p)) {
                $queues['parked']['total']++;
            } elseif (is_array($p['doubt'] ?? null)) {
                $queues['doubt']['total']++;
                if ($state === 'failed') {
                    $queues['doubt']['failed']++;
                } elseif ($state === 'stale') {
                    $queues['doubt']['stale']++;
                } elseif ($state === 'applied') {
                    $queues['doubt']['applied']++;
                } elseif (is_array($p['doubt']['resolution'] ?? null)) {
                    $queues['doubt']['owner_approved']++;
                } elseif (self::isAwaitingAgent($state, $p)) {
                    $queues['doubt']['pending_agent']++;
                } else {
                    $queues['doubt']['pending_owner']++;
                }
            } elseif ($r['decision'] === 'quarantine') {
                $queues['quarantine']['total']++;
                $bucket = self::isAwaitingAgent($state, $p) ? 'pending_agent' : self::queueStateBucket($state, (string) ($p['decision_source'] ?? ''));
                $queues['quarantine'][$bucket]++;
            } elseif (self::isTopicRef($p['topic_ref'] ?? null)) {
                $queues['topic']['total']++;
                $bucket = self::isAwaitingAgent($state, $p) ? 'pending_agent' : self::queueStateBucket($state, (string) ($p['decision_source'] ?? ''));
                $queues['topic'][$bucket]++;
            }

            // 2. Orthogonal Case Study queue (auto-approved System Tag, removable by Owner).
            if (is_array($p['case_study'] ?? null)) {
                $queues['case_study']['total']++;
                $cs = $p['case_study'];
                $csState = (string) ($cs['review_state'] ?? 'proposed');
                $csApplied = ($res['case_study'] ?? null) === 'applied';
                $csSource = (string) ($cs['decision_source'] ?? '');
                if ($csApplied && $csState === 'approved') {
                    $queues['case_study']['applied']++;
                } elseif ($csState === 'rejected') {
                    $queues['case_study']['rejected']++;
                } elseif ($csState === 'approved') {
                    $queues['case_study'][$csSource === 'owner' ? 'owner_approved' : 'auto_approved']++;
                } else {
                    $queues['case_study']['pending_owner']++;
                }
            }
        }

        return $queues;
    }

    private static function queueStateBucket(string $state, string $decisionSource): string
    {
        return match ($state) {
            'approved' => match ($decisionSource) { 'auto' => 'auto_approved', 'inherited' => 'inherited', default => 'owner_approved' },
            'rejected' => 'rejected',
            'applied' => 'applied',
            'failed' => 'failed',
            'stale' => 'stale',
            default => 'pending_owner',
        };
    }

    public function doubtOpenCount(int $siteId, string $runRef): int
    {
        $n = 0;
        foreach ($this->rows($siteId, $runRef) as $r) {
            if (self::effective($r['p'], $r['decision'])['doubt_open']) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Review items get display names: Skill Node name, Canonical Tag labels (effective mapping, incl. Nghi vấn resolution).
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function enrichItems(int $siteId, array $items): array
    {
        if ($items === []) {
            return $items;
        }
        $nodeNames = [];
        $catalogTopicNames = [];
        try {
            $scope = app(RangeTagService::class)->scopeForSite($siteId);
            foreach ((array) ((app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id']) ?? [])['nodes'] ?? []) as $n) {
                if (is_array($n) && isset($n['id'])) {
                    $nodeNames[(string) $n['id']] = (string) ($n['name'] ?? $n['id']);
                    foreach ((array) ($n['topics'] ?? []) as $t) {
                        if (is_array($t) && isset($t['id'])) {
                            $catalogTopicNames[(string) $t['id']] = (string) ($t['name'] ?? $t['id']);
                        }
                    }
                }
            }
        } catch (\RuntimeException) {
            $nodeNames = [];
            $catalogTopicNames = [];
        }
        $tagIds = [];
        foreach ($items as $i) {
            foreach (self::effective((array) ($i['proposal'] ?? []), $i['decision'] ?? null)['tags'] as $t) {
                $tagIds[$t] = true;
            }
        }
        $labels = $tagIds !== [] && RangeTagService::ready()
            ? DB::connection(self::C)->table('seo_range_tags')->whereIn('id', array_keys($tagIds))->pluck('label', 'id')->all() : [];
        foreach ($items as &$i) {
            $p = (array) ($i['proposal'] ?? []);
            $eff = self::effective($p, $i['decision'] ?? null);
            $ctId = $eff['catalog_topic'];
            $ctName = $ctId !== null ? ($catalogTopicNames[$ctId] ?? null) : null;
            $i['skill'] = [
                'node_id' => $eff['node'],
                'node_name' => $eff['node'] !== null ? ($nodeNames[$eff['node']] ?? null) : null,
                'catalog_topic_id' => $ctId,
                'catalog_topic_name' => $ctName,
                'classification' => $eff['classification'],
                'doubt_open' => $eff['doubt_open'],
            ];
            $i['catalog_topic'] = $ctId !== null ? ['id' => $ctId, 'name' => $ctName] : null;
            $i['canonical_tags'] = array_map(static fn (int $t): array => ['id' => $t, 'label' => isset($labels[$t]) ? (string) $labels[$t] : null], $eff['tags']);
            $i['categories'] = array_values(array_intersect(self::categories((string) $i['state'], $i['decision'] ?? null, $p), self::TABS));
            $i['confidence'] = $p['confidence'] ?? ($p['case_study']['confidence'] ?? null);
            $i['reason'] = $p['reason'] ?? ($p['case_study']['reason'] ?? ($p['doubt']['reason'] ?? null));
            $i['evidence'] = $p['case_study']['evidence'] ?? ($p['skill_mapping']['evidence'] ?? ($p['evidence'] ?? null));
            $i['decision_source'] = $p['decision_source']
                ?? ($p['case_study']['decision_source'] ?? (is_array($p['doubt']['resolution'] ?? null) ? 'owner' : null));
            $i['agent_proposal'] = array_filter([
                'decision' => $i['decision'] ?? ($p['decision'] ?? null),
                'topic_ref' => $p['topic_ref'] ?? null,
                'topic_name' => $p['topic_name'] ?? null,
                'doubt' => $p['doubt'] ?? null,
                'case_study' => $p['case_study'] ?? null,
            ], static fn ($v): bool => $v !== null);
        }
        unset($i);

        return $items;
    }

    /**
     * Ledger ids matching a review filter, or null when no id restriction is needed (whole run).
     *
     * @param  array<string, mixed>  $filter
     * @return list<int>|null
     */
    public function filterIds(int $siteId, string $runRef, array $filter): ?array
    {
        $cat = (string) ($filter['category'] ?? '');
        if ($cat !== '' && ! in_array($cat, [...self::TABS, ...self::LEGACY], true)) {
            throw new InvalidArgumentException('REVIEW_CATEGORY_INVALID: unknown review category.');
        }
        $node = trim((string) ($filter['skill_node_id'] ?? ''));
        $tag = (int) ($filter['tag_id'] ?? 0);
        $cls = trim((string) ($filter['classification'] ?? ''));
        $src = trim((string) ($filter['topic_source'] ?? ''));
        $doubtState = trim((string) ($filter['doubt_state'] ?? ''));
        $queueOnly = filter_var($filter['queue_only'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $decisionSource = trim((string) ($filter['decision_source'] ?? ''));
        if (($cat === '' || $cat === 'all') && $node === '' && $tag <= 0 && $cls === '' && $src === '' && $doubtState === '' && ! $queueOnly && $decisionSource === '') {
            return null;
        }
        $ids = [];
        foreach ($this->rows($siteId, $runRef) as $r) {
            if ($cat !== '' && ! in_array($cat, $r['cats'], true)) {
                continue;
            }
            if ($queueOnly && ! self::isOwnerPending($r['state'], $r['decision'], $r['p'])) {
                continue;
            }
            if ($decisionSource !== '') {
                $rowSource = $r['p']['decision_source']
                    ?? ($r['p']['case_study']['decision_source'] ?? (is_array($r['p']['doubt']['resolution'] ?? null) ? 'owner' : 'pending'));
                if ($rowSource !== $decisionSource) {
                    continue;
                }
            }
            $eff = self::effective($r['p'], $r['decision']);
            if ($node !== '' && $eff['node'] !== $node) {
                continue;
            }
            if ($tag > 0 && ! in_array($tag, $eff['tags'], true)) {
                continue;
            }
            if ($cls !== '' && $eff['classification'] !== $cls) {
                continue;
            }
            if ($src !== '' && (($src === 'canonical_tag') !== (($r['p']['topic_source'] ?? null) === 'canonical_tag') || ! in_array('topic', $r['cats'], true))) {
                continue;
            }
            if ($doubtState !== '' && ($doubtState === 'open') !== $eff['doubt_open']) {
                continue;
            }
            $ids[] = $r['id'];
        }

        return $ids;
    }

    /**
     * Rows a decide() call may change: valid proposals only, inside the run/site, inside the requested tab, in a state
     * the action applies to. Explicit ids outside that scope are reported as skipped, never changed.
     *
     * @param  array<string, mixed>  $input
     * @return array{ids: list<int>, skipped: int, category: ?string}
     */
    public function decideScope(int $siteId, string $runRef, array $input, bool $approve): array
    {
        $cat = isset($input['category']) && $input['category'] !== '' ? (string) $input['category'] : null;
        if ($cat !== null && ! in_array($cat, self::DECIDABLE, true)) {
            throw new InvalidArgumentException('REVIEW_CATEGORY_NOT_DECIDABLE: only Cách ly and Chuyển Topic hold proposals to approve or reject.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($input['ledger_ids'] ?? [])), static fn (int $v): bool => $v > 0)));
        $refs = array_values(array_unique(array_filter(array_map(static fn ($r) => preg_match('/^keyword:([1-9]\d*)$/', (string) $r, $m) === 1 ? (int) $m[1] : 0, (array) ($input['refs'] ?? [])))));
        if ($cat === 'quarantine' && count($ids) + count($refs) !== 1) {
            throw new InvalidArgumentException('QUARANTINE_REVIEW_SINGLE_ONLY: Cách ly must be reviewed one Keyword at a time.');
        }
        if ($ids === [] && $refs === [] && $cat === null) {
            throw new InvalidArgumentException('Select ledger_ids, refs or a category.');
        }
        $wantIds = $ids !== [] ? array_fill_keys(array_slice($ids, 0, 5000), true) : null;
        $wantRefs = $wantIds === null && $refs !== [] ? array_fill_keys(array_slice($refs, 0, 5000), true) : null;
        $out = [];
        $requested = 0;
        foreach ($this->rows($siteId, $runRef) as $r) {
            if ($wantIds !== null && ! isset($wantIds[$r['id']])) {
                continue;
            }
            if ($wantRefs !== null && ! isset($wantRefs[$r['keyword_id']])) {
                continue;
            }
            $requested++;
            if ($cat !== null && ! in_array($cat, $r['cats'], true)) {
                continue;
            }
            if (! self::isDecidable($r['state'], $r['decision'], $r['p'], $approve)) {
                continue;
            }
            $out[] = $r['id'];
        }
        $asked = $wantIds !== null ? count($wantIds) : ($wantRefs !== null ? count($wantRefs) : $requested);

        return ['ids' => $out, 'skipped' => max(0, $asked - count($out)), 'category' => $cat];
    }

    /**
     * Manual handling of a Nghi vấn by the Manager. The Agent output is kept in `doubt.original`; each action starts
     * from it, so actions can be changed until Apply. assign → range_tag_ids (written at Apply like any Tag),
     * quarantine → approved Cách ly, keep → no mapping, reopen → back to the open Nghi vấn.
     *
     * @param  list<int>  $ledgerIds
     * @param  list<int>  $tagIds
     * @return array<string, mixed>
     */
    public function resolveDoubt(int $siteId, string $runRef, array $ledgerIds, string $action, ?string $nodeId, array $tagIds, int $actorId): array
    {
        if (! in_array($action, self::DOUBT_ACTIONS, true)) {
            throw new InvalidArgumentException('DOUBT_ACTION_INVALID: keep | assign | quarantine | reopen | case_study.');
        }
        $ledgerIds = array_values(array_unique(array_filter(array_map('intval', $ledgerIds), static fn (int $v): bool => $v > 0)));
        if ($ledgerIds === []) {
            throw new InvalidArgumentException('Select at least one Nghi vấn.');
        }
        if (count($ledgerIds) !== 1) {
            throw new InvalidArgumentException('DOUBT_REVIEW_SINGLE_ONLY: Nghi vấn must be handled one Keyword at a time.');
        }
        $nodeId = $nodeId !== null && trim($nodeId) !== '' ? mb_substr(trim($nodeId), 0, 80) : null;
        $tagIds = array_values(array_slice(array_unique(array_filter(array_map('intval', $tagIds), static fn (int $v): bool => $v > 0)), 0, 3));
        $assign = null;
        if ($action === 'assign') {
            $assign = $this->validateAssignment($siteId, $nodeId, $tagIds);
        }
        $db = DB::connection(self::C);
        $changed = 0;
        $skipped = [];
        $matchedIds = [];
        $keywordIds = [];
        $db->transaction(function () use ($db, $siteId, $runRef, $ledgerIds, $action, $assign, $actorId, &$changed, &$skipped, &$matchedIds, &$keywordIds): void {
            $rows = $db->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId)->whereIn('id', $ledgerIds)->lockForUpdate()->get(['id', 'keyword_id', 'state', 'decision', 'proposal', 'result']);
            foreach ($rows as $r) {
                $matchedIds[] = (int) $r->id;
                $p = json_decode((string) $r->proposal, true) ?: [];
                if (! is_array($p['doubt'] ?? null)) {
                    $skipped[] = ['ledger_id' => (int) $r->id, 'reason' => 'not_doubt'];

                    continue;
                }
                if (! in_array((string) $r->state, ['evaluated', 'proposed', 'approved', 'rejected'], true)) {
                    $skipped[] = ['ledger_id' => (int) $r->id, 'reason' => 'state_'.$r->state];

                    continue;
                }
                $orig = is_array($p['doubt']['original'] ?? null) ? $p['doubt']['original'] : [
                    'state' => (string) $r->state,
                    'decision' => $r->decision !== null ? (string) $r->decision : 'keep',
                    'range_tag_ids' => $p['range_tag_ids'] ?? null,
                ];
                // Start from the Agent output.
                $p['decision'] = $orig['decision'];
                if ($orig['range_tag_ids'] !== null) {
                    $p['range_tag_ids'] = $orig['range_tag_ids'];
                } else {
                    unset($p['range_tag_ids']);
                }
                $state = (string) $orig['state'];
                $decision = (string) $orig['decision'];
                unset($p['doubt']['resolution']);
                $nowAt = now()->toIso8601String();
                if ($action === 'reopen') {
                    unset($p['doubt']['original'], $p['decision_source']);
                } elseif ($action === 'case_study') {
                    $kid = (int) $r->keyword_id;
                    $phrase = (string) ($db->table('keywords')->where('id', $kid)->value('phrase') ?? '');
                    $det = (new FoundationCaseStudyDetector())->detect($phrase, [], $p['group_ref'] ?? null);
                    $csBase = $det !== null ? [
                        'tag' => 'CASE_STUDY',
                        'candidate_type' => $det['candidate_type'],
                        'confidence' => $det['confidence'],
                        'signals' => $det['signals'],
                        'reason' => $det['reason'],
                        'evidence' => $det['evidence'],
                    ] : [
                        'tag' => 'CASE_STUDY',
                        'candidate_type' => 'owner_converted',
                        'confidence' => 'medium',
                        'signals' => ['owner_doubt_conversion'],
                        'reason' => 'Owner chuyển từ Nghi vấn sang Case Study.',
                        'evidence' => array_filter([
                            'source' => 'doubt.'.(string) ($p['doubt']['reason'] ?? 'unknown'),
                            'group_ref' => $p['group_ref'] ?? null,
                        ]),
                    ];
                    $p['case_study'] = $csBase + [
                        'review_state' => 'approved',
                        'decision_source' => 'owner',
                        'decided_by' => $actorId,
                        'decided_at' => $nowAt,
                    ];
                    $p['decision_source'] = 'owner';
                    unset($p['doubt']);
                    if ($state === 'proposed' && $decision !== 'quarantine' && ! self::isTopicRef($p['topic_ref'] ?? null)) {
                        $state = 'evaluated';
                    }
                } else {
                    $p['doubt']['original'] = $orig;
                    $p['decision_source'] = 'owner';
                    $resolution = ['action' => $action, 'by' => $actorId, 'at' => $nowAt];
                    if ($action === 'assign') {
                        $resolution['skill_node_id'] = $assign['node_id'];
                        $resolution['tag_ids'] = $assign['tag_ids'];
                        if ($assign['tag_ids'] !== []) {
                            $p['range_tag_ids'] = $assign['tag_ids'];
                        }
                    } elseif ($action === 'quarantine') {
                        $p['decision'] = 'quarantine';
                        unset($p['range_tag_ids']);
                        $decision = 'quarantine';
                        $state = 'approved'; // the Manager's own decision: no second approval
                    } elseif ($action === 'keep' && $state === 'proposed' && $decision !== 'quarantine' && ! self::isTopicRef($p['topic_ref'] ?? null)) {
                        $state = 'evaluated';
                    }
                    $p['doubt']['resolution'] = $resolution;
                }
                $resJson = $r->result ? (json_decode((string) $r->result, true) ?: []) : [];
                $resJson['decision_history'] = array_merge($resJson['decision_history'] ?? [], [[
                    'action' => 'doubt.'.$action,
                    'from_state' => (string) $r->state,
                    'to_state' => $state,
                    'decision_source' => $action === 'reopen' ? null : 'owner',
                    'by' => $actorId,
                    'at' => $nowAt,
                ]]);
                $update = [
                    'state' => $state,
                    'decision' => $decision,
                    'proposal' => json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'result' => json_encode($resJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ];
                if ($action === 'quarantine') {
                    $update += ['decided_by' => $actorId, 'decided_at' => now()];
                }
                $db->table('seo_foundation_ledger')->where('id', $r->id)->update($update);
                $keywordIds[] = (int) $r->keyword_id;
                $changed++;
            }
        });
        foreach (array_diff($ledgerIds, $matchedIds) as $missing) {
            $skipped[] = ['ledger_id' => (int) $missing, 'reason' => 'not_in_run'];
        }
        $this->forget();
        // A changed Nghi vấn decision withdraws the official mapping this run wrote from the previous decision; the new
        // decision becomes official at the next Apply (manual mappings kept).
        $withdrawn = $changed > 0 ? app(FoundationSkillMappingService::class)->withdrawStale($siteId, $runRef, false, $keywordIds) : null;

        return ['run_ref' => $runRef, 'action' => $action, 'changed' => $changed, 'skipped' => $skipped, 'mappings_withdrawn' => $withdrawn];
    }

    /**
     * Node must be in the active Skill Catalog; Tags must be active Canonical Tags of the website's scope; when both are
     * given every Tag must reach a Catalog Topic of that Node.
     *
     * @param  list<int>  $tagIds
     * @return array{node_id: ?string, tag_ids: list<int>}
     */
    private function validateAssignment(int $siteId, ?string $nodeId, array $tagIds): array
    {
        if ($nodeId === null && $tagIds === []) {
            throw new InvalidArgumentException('DOUBT_ASSIGN_EMPTY: choose a Skill Node and/or Canonical Tags.');
        }
        $scope = app(RangeTagService::class)->scopeForSite($siteId);
        $catalog = app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id']);
        $topicToNode = [];
        $nodes = [];
        foreach ((array) ($catalog['nodes'] ?? []) as $n) {
            if (is_array($n) && isset($n['id'])) {
                $nodes[(string) $n['id']] = true;
                foreach ((array) ($n['topics'] ?? []) as $t) {
                    if (is_array($t) && isset($t['id'])) {
                        $topicToNode[(string) $t['id']] = (string) $n['id'];
                    }
                }
            }
        }
        if ($nodeId !== null && ! isset($nodes[$nodeId])) {
            throw new InvalidArgumentException('DOUBT_NODE_UNKNOWN: Skill Node is not in the active Skill Catalog.');
        }
        if ($tagIds !== []) {
            if (! RangeTagService::ready()) {
                throw new InvalidArgumentException('DOUBT_TAGS_UNAVAILABLE: Canonical Tags are not available.');
            }
            $db = DB::connection(self::C);
            $active = $db->table('seo_range_tags')->whereIn('id', $tagIds)->where('state', RangeTagService::STATE_ACTIVE)
                ->where('industry_context_key', $scope['industry_context_key'])->where('account_owner_id', $scope['account_owner_id'])
                ->pluck('id')->map(static fn ($v): int => (int) $v)->all();
            if (count($active) !== count($tagIds)) {
                throw new InvalidArgumentException('DOUBT_TAG_INVALID: every Tag must be an active Canonical Tag of this website.');
            }
            if ($nodeId !== null) {
                $byTag = [];
                foreach ($db->table('seo_range_tag_topics')->whereIn('tag_id', $tagIds)->where('topic_kind', 'catalog')->get(['tag_id', 'catalog_topic_id']) as $tt) {
                    if (($topicToNode[(string) $tt->catalog_topic_id] ?? null) === $nodeId) {
                        $byTag[(int) $tt->tag_id] = true;
                    }
                }
                if (count($byTag) !== count($tagIds)) {
                    throw new InvalidArgumentException('DOUBT_TAG_NODE_MISMATCH: a chosen Tag has no Catalog Topic in the chosen Skill Node.');
                }
            }
        }

        return ['node_id' => $nodeId, 'tag_ids' => $tagIds];
    }

    /**
     * Skill Map structure + Skill Coverage. mode preview = this run's Survey results (not applied); official = Keyword ↔
     * Tag relations written by Apply (seo_keyword_range_tags) + the official Skill Mapping written by Apply (KF V6:
     * Node + nullable Catalog Topic in seo_object_assessments). Nothing here writes.
     *
     * @param  list<string>|null  $strategyNodeIds
     * @return array<string, mixed>
     */
    public function structure(int $siteId, ?string $runRef, string $mode = 'preview', ?string $industryKey = null, ?int $ownerId = null, ?array $strategyNodeIds = null): array
    {
        $mode = $mode === 'official' ? 'official' : 'preview';
        // The metrics pass their own scope and never read the map; only the screen read of one website carries it.
        $withMap = $mode === 'official' && $industryKey === null;
        if ($industryKey === null || $ownerId === null) {
            $scope = app(RangeTagService::class)->scopeForSite($siteId);
            $industryKey = $scope['industry_context_key'];
            $ownerId = $scope['account_owner_id'];
        }
        $catalog = app(IndustrySkillCatalogService::class)->active($industryKey, $ownerId);
        $base = ['mode' => $mode, 'run_ref' => $runRef, 'catalog_revision' => $catalog['catalog_revision'] ?? null,
            'label' => $mode === 'preview' ? 'Survey Preview — chưa Apply' : 'Chính thức — đã Apply'];
        if ($withMap) {
            $base['topical_map'] = $this->topicalMap($siteId);
        }
        if ($catalog === null) {
            return $base + ['available' => false, 'reason' => 'catalog_missing'];
        }
        if ($mode === 'preview' && $runRef === null) {
            return $base + ['available' => false, 'reason' => 'run_missing'];
        }

        // Catalog skeleton.
        $nodes = [];
        $topicToNode = [];
        foreach ((array) ($catalog['nodes'] ?? []) as $n) {
            if (! is_array($n) || ! isset($n['id'])) {
                continue;
            }
            $nid = (string) $n['id'];
            $topics = [];
            foreach ((array) ($n['topics'] ?? []) as $t) {
                if (! is_array($t) || ! isset($t['id'])) {
                    continue;
                }
                $status = (string) ($t['status'] ?? 'active');
                $topics[(string) $t['id']] = ['id' => (string) $t['id'], 'name' => (string) ($t['name'] ?? $t['id']), 'status' => $status, 'tags' => [], 'kw' => []];
                $topicToNode[(string) $t['id']] = $nid;
            }
            $nodes[$nid] = ['node_id' => $nid, 'name' => (string) ($n['name'] ?? $nid), 'topics' => $topics, 'without_tag' => [], 'kw' => [],
                'applicable' => $strategyNodeIds === null ? true : in_array($nid, $strategyNodeIds, true)];
        }

        // Keyword → Tags (+ context) for the requested mode.
        $tagsReady = RangeTagService::ready();
        $kwTags = [];
        $kwNode = [];
        $kwCatalogTopic = [];
        $kwState = [];
        $kwProposedTopic = [];
        $officialUnmatched = [];
        $buckets = ['other' => [], 'unclassified' => [], 'doubt_open' => []];
        $excluded = ['quarantine' => 0, 'case_study' => 0, 'pending' => 0, 'stale_or_failed' => 0];
        if ($mode === 'preview') {
            $pendingIds = $this->pendingIds($siteId, (string) $runRef);
            foreach ($this->rows($siteId, (string) $runRef) as $r) {
                if (! in_array($r['state'], self::RESULT_STATES, true)) {
                    if (in_array($r['state'], ['stale', 'failed'], true)) {
                        $excluded['stale_or_failed']++;
                    }

                    continue;
                }
                $kid = $r['keyword_id'];
                $eff = self::effective($r['p'], $r['decision']);
                if ($eff['quarantine'] && $r['state'] !== 'rejected') {
                    $excluded['quarantine']++;

                    continue;
                }
                if (is_array($r['p']['case_study'] ?? null) && in_array($r['state'], ['approved', 'applied'], true)) {
                    $excluded['case_study']++;

                    continue;
                }
                if (isset($pendingIds[$kid])) {
                    $excluded['pending']++;

                    continue;
                }
                $kwState[$kid] = ['state' => $r['state'], 'ledger_id' => $r['id']];
                if (self::isTopicRef($r['p']['topic_ref'] ?? null)) {
                    $kwProposedTopic[$kid] = (int) substr((string) $r['p']['topic_ref'], 6);
                }
                if ($eff['doubt_open']) {
                    $buckets['doubt_open'][] = $kid;

                    continue;
                }
                $kwTags[$kid] = $eff['tags'];
                if ($eff['node'] !== null) {
                    $kwNode[$kid] = $eff['node'];
                    if ($eff['catalog_topic'] !== null) {
                        $kwCatalogTopic[$kid] = $eff['catalog_topic'];
                    }
                }
                if ($eff['tags'] === [] && $eff['node'] === null) {
                    $buckets[$eff['classification'] === 'other' ? 'other' : 'unclassified'][] = $kid;
                }
            }
        }
        if ($mode === 'official') {
            // KF V6 / K18: official Skill Mapping written by Apply (Node + nullable Catalog Topic) — read directly, no
            // Website Tag, no topic_idea_ref. Same exclusions as the Tag relations below (quarantine, unmerged Pending).
            $official = app(FoundationSkillMappingService::class)->current($siteId);
            if ($official !== []) {
                $quarantined = array_fill_keys(DB::connection(self::C)->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', 'keyword')
                    ->whereIn('object_id', array_keys($official))->pluck('object_id')->map(static fn ($v): int => (int) $v)->all(), true);
                $acceptance = app(FoundationAcceptanceService::class);
                $accepted = $acceptance->hasBaseline($siteId) ? $acceptance->acceptedIds($siteId, array_keys($official)) : null;
                foreach ($official as $kid => $v) {
                    if (isset($quarantined[$kid]) || ($accepted !== null && ! isset($accepted[$kid]))) {
                        continue;
                    }
                    $kwTags[$kid] ??= [];
                    $node = is_string($v['skill_node_id'] ?? null) && $v['skill_node_id'] !== '' ? $v['skill_node_id'] : null;
                    if ($node !== null) {
                        $kwNode[$kid] = $node;
                        if (is_string($v['catalog_topic_id'] ?? null) && $v['catalog_topic_id'] !== '') {
                            $kwCatalogTopic[$kid] = $v['catalog_topic_id'];
                        }
                    } else {
                        $officialUnmatched[$kid] = ($v['classification'] ?? '') === 'other' ? 'other' : 'unclassified';
                    }
                }
            }
        }
        if ($mode === 'official' && $tagsReady) {
            $db = DB::connection(self::C);
            $q = $db->table('seo_keyword_range_tags as kt')->join('keywords as k', 'k.id', '=', 'kt.keyword_id')->where('kt.site_id', $siteId);
            $q->whereNotIn('kt.keyword_id', app(ContentQuarantineService::class)->idSubquery($siteId, 'keyword'));
            $acceptance = app(FoundationAcceptanceService::class);
            if ($acceptance->hasBaseline($siteId)) {
                $excluded['pending'] = (int) (clone $q)->distinct()->count('kt.keyword_id') - (int) $acceptance->whereAccepted(clone $q, $siteId, 'kt.keyword_id')->distinct()->count('kt.keyword_id');
                $acceptance->whereAccepted($q, $siteId, 'kt.keyword_id');
            }
            $excluded['quarantine'] = (int) $db->table('seo_keyword_range_tags')->where('site_id', $siteId)
                ->whereIn('keyword_id', app(ContentQuarantineService::class)->idSubquery($siteId, 'keyword'))->distinct()->count('keyword_id');
            foreach ($q->get(['kt.keyword_id', 'kt.tag_id']) as $r) {
                $kwTags[(int) $r->keyword_id][] = (int) $r->tag_id;
            }
        }
        foreach ($officialUnmatched as $kid => $bucket) {
            if (($kwTags[$kid] ?? []) === []) {
                unset($kwTags[$kid]);
                $buckets[$bucket][] = $kid; // official Other / Unclassified (Skill Mapping only)
            }
        }

        // Tags: labels + Catalog Topic relations (active Tags of the scope only).
        $allTagIds = array_values(array_unique(array_merge([], ...array_values($kwTags))));
        $tagInfo = [];
        $tagTopics = [];
        if ($tagsReady && $allTagIds !== []) {
            $db = DB::connection(self::C);
            foreach (array_chunk($allTagIds, 1000) as $chunk) {
                foreach ($db->table('seo_range_tags')->whereIn('id', $chunk)->get(['id', 'label', 'state']) as $t) {
                    $tagInfo[(int) $t->id] = ['tag_id' => (int) $t->id, 'label' => (string) $t->label, 'state' => (string) $t->state];
                }
                foreach ($db->table('seo_range_tag_topics')->whereIn('tag_id', $chunk)->where('topic_kind', 'catalog')->get(['tag_id', 'catalog_topic_id']) as $tt) {
                    $tagTopics[(int) $tt->tag_id][] = (string) $tt->catalog_topic_id;
                }
            }
        }

        // Place Keywords.
        $tagsNoCatalog = [];
        $mismatch = 0;
        $mappedAny = 0;
        $mappedDirect = 0;
        foreach ($kwTags as $kid => $tags) {
            $nodesHit = [];
            // kf-survey.v6: the Audit's own Catalog Topic places the Keyword directly (no Tag needed, no Website Tag used).
            $ownCt = $kwCatalogTopic[$kid] ?? null;
            if ($ownCt !== null && ($topicToNode[$ownCt] ?? null) === ($kwNode[$kid] ?? null)) {
                $nid = $topicToNode[$ownCt];
                $nodesHit[$nid] = true;
                $nodes[$nid]['topics'][$ownCt]['kw'][$kid] = true;
                $nodes[$nid]['topics'][$ownCt]['direct'][$kid] = true;
                $nodes[$nid]['kw'][$kid] = true;
                $mappedDirect++;
            }
            foreach ($tags as $tid) {
                $info = $tagInfo[$tid] ?? null;
                if ($info === null || $info['state'] !== RangeTagService::STATE_ACTIVE) {
                    continue; // Review / missing Tag decides nothing
                }
                $placed = false;
                foreach ($tagTopics[$tid] ?? [] as $ctid) {
                    $nid = $topicToNode[$ctid] ?? null;
                    if ($nid === null) {
                        continue;
                    }
                    $placed = true;
                    $nodesHit[$nid] = true;
                    $nodes[$nid]['topics'][$ctid]['tags'][$tid] ??= ['tag_id' => $tid, 'label' => $info['label'], 'kw' => []];
                    $nodes[$nid]['topics'][$ctid]['tags'][$tid]['kw'][$kid] = true;
                    $nodes[$nid]['topics'][$ctid]['kw'][$kid] = true;
                    $nodes[$nid]['kw'][$kid] = true;
                }
                if (! $placed) {
                    $tagsNoCatalog[$tid] ??= ['tag_id' => $tid, 'label' => $info['label'], 'kw' => []];
                    $tagsNoCatalog[$tid]['kw'][$kid] = true;
                }
            }
            if ($nodesHit !== []) {
                $mappedAny++;
            }
            $own = $kwNode[$kid] ?? null;
            if ($own !== null && isset($nodes[$own]) && ! isset($nodesHit[$own])) {
                $nodes[$own]['without_tag'][$kid] = true;
                $nodes[$own]['kw'][$kid] = true;
                if ($nodesHit !== []) {
                    $mismatch++;
                }
            }
        }

        // Names: keywords + Website Topics (independent dimension).
        $allKw = array_keys($kwTags + array_fill_keys(array_merge($buckets['other'], $buckets['unclassified'], $buckets['doubt_open']), true));
        $phrases = [];
        $current = [];
        $db = DB::connection(self::C);
        foreach (array_chunk($allKw, 1000) as $chunk) {
            $phrases += $db->table('keywords')->whereIn('id', $chunk)->pluck('phrase', 'id')->all();
            if (Schema::connection(self::C)->hasTable('seo_topic_keywords')) {
                foreach ($db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $chunk)->get(['keyword_id', 'topic_id']) as $tk) {
                    $current[(int) $tk->keyword_id] = (int) $tk->topic_id;
                }
            }
        }
        $topicIds = array_values(array_unique(array_merge(array_values($current), array_values($kwProposedTopic))));
        $topicNames = $topicIds !== [] ? $db->table('seo_topics')->where('site_id', $siteId)->whereIn('id', $topicIds)->pluck('name', 'id')->all() : [];
        $item = function (int $kid) use ($phrases, $current, $kwProposedTopic, $topicNames, $kwState): array {
            $cur = $current[$kid] ?? null;
            $prop = $kwProposedTopic[$kid] ?? null;

            return array_filter([
                'ref' => 'keyword:'.$kid,
                'phrase' => (string) ($phrases[$kid] ?? ''),
                'topic' => $cur !== null ? ['id' => $cur, 'name' => (string) ($topicNames[$cur] ?? '')] : null,
                'proposed_topic' => $prop !== null ? ['id' => $prop, 'name' => (string) ($topicNames[$prop] ?? '')] : null,
                'state' => $kwState[$kid]['state'] ?? null,
                'ledger_id' => $kwState[$kid]['ledger_id'] ?? null,
            ], static fn ($v) => $v !== null);
        };
        $list = function (array $kwSet) use ($item): array {
            $ids = array_keys($kwSet);
            sort($ids);

            return ['keywords' => count($ids), 'items' => array_map($item, array_slice($ids, 0, self::ITEM_CAP)), 'truncated' => count($ids) > self::ITEM_CAP];
        };

        // Output tree + Skill Coverage per Node.
        $outNodes = [];
        $topicsWithoutTags = 0;
        $topicsWithoutKeyword = 0;
        $unspecified = 0;
        $catalogTagged = [];
        if ($tagsReady) {
            foreach (DB::connection(self::C)->table('seo_range_tag_topics as tt')->join('seo_range_tags as t', 't.id', '=', 'tt.tag_id')
                ->where('tt.topic_kind', 'catalog')->where('t.state', RangeTagService::STATE_ACTIVE)
                ->where('t.industry_context_key', $industryKey)->where('t.account_owner_id', $ownerId)
                ->distinct()->pluck('tt.catalog_topic_id') as $ct) {
                $catalogTagged[(string) $ct] = true;
            }
        }
        foreach ($nodes as $nid => $n) {
            $unspecified += count($n['without_tag']);
            $topicsOut = [];
            $active = 0;
            $covered = 0;
            foreach ($n['topics'] as $ctid => $t) {
                $isActive = $t['status'] === 'active';
                if ($isActive) {
                    $active++;
                    if ($t['kw'] !== []) {
                        $covered++;
                    }
                    if (! isset($catalogTagged[$ctid])) {
                        $topicsWithoutTags++;
                    }
                }
                $tags = [];
                foreach ($t['tags'] as $tg) {
                    $tags[] = ['tag_id' => $tg['tag_id'], 'label' => $tg['label']] + $list($tg['kw']);
                }
                usort($tags, static fn ($a, $b) => $b['keywords'] <=> $a['keywords']);
                if ($isActive && $t['kw'] === []) {
                    $topicsWithoutKeyword++;
                }
                $topicsOut[] = ['catalog_topic_id' => $ctid, 'name' => $t['name'], 'status' => $t['status'], 'keywords' => count($t['kw']), 'audit_keywords' => count($t['direct'] ?? []),
                    // "chưa có Keyword" (a Catalog Topic no Keyword reached) ≠ "Catalog Topic chưa xác định" (a Keyword of the Node without one).
                    'has_keywords' => $t['kw'] !== [], 'tagged' => isset($catalogTagged[$ctid]), 'tags' => $tags, 'direct' => $list($t['direct'] ?? [])];
            }
            $outNodes[] = [
                'node_id' => $nid,
                'name' => $n['name'],
                'applicable' => $n['applicable'],
                'keywords' => count($n['kw']),
                'catalog_topics' => $topicsOut,
                'without_tag' => $list($n['without_tag']),
                // Same set, V6 name: Keywords of this Node whose Catalog Topic is not determined (no Audit Catalog Topic, no Tag path).
                'catalog_topic_unspecified' => $list($n['without_tag']),
                'coverage' => [
                    'numerator' => $covered,
                    'denominator' => $active,
                    'ratio' => $active > 0 ? $covered / $active : null,
                    'status' => $active > 0 ? 'ok' : 'unavailable',
                ],
            ];
        }
        $noCatalog = [];
        foreach ($tagsNoCatalog as $tg) {
            $noCatalog[] = ['tag_id' => $tg['tag_id'], 'label' => $tg['label']] + $list($tg['kw']);
        }

        $available = ($tagsReady && $mappedAny > 0) || $mappedDirect > 0 || ($mode === 'official' && $kwNode !== []);
        $reason = $available ? null : ($mode === 'official' ? 'no_applied_mapping' : (! $tagsReady ? 'canonical_tags_unavailable' : 'no_tag_mapping'));

        return $base + [
            'available' => $available,
            'reason' => $reason,
            'formula' => 'Skill Coverage = Catalog Topic có ≥ 1 Keyword hợp lệ / Catalog Topic active của Skill Node',
            'nodes' => $outNodes,
            'buckets' => [
                'other' => $list(array_fill_keys($buckets['other'], true)),
                'unclassified' => $list(array_fill_keys($buckets['unclassified'], true)),
                'doubt_open' => $list(array_fill_keys($buckets['doubt_open'], true)),
                'tags_without_catalog_topic' => $noCatalog,
            ],
            'excluded' => $excluded,
            'website_topics' => $this->websiteTopicCounts($siteId, array_keys($kwTags + array_fill_keys(array_merge($buckets['other'], $buckets['unclassified'], $buckets['doubt_open']), true)), $current, $topicNames),
            'data_quality' => [
                'keywords_considered' => count($allKw),
                'keywords_reaching_catalog_topic' => $mappedAny,
                'keywords_with_audit_catalog_topic' => $mappedDirect,
                'keywords_catalog_topic_unspecified' => $unspecified,
                'active_catalog_topics_without_keyword' => $topicsWithoutKeyword,
                'mapping_source' => $mode === 'official' ? 'applied_skill_mapping+applied_tags' : 'survey_proposal',
                'tags_without_catalog_topic' => count($noCatalog),
                'active_catalog_topics_without_any_tag' => $topicsWithoutTags,
                'node_tag_mismatch' => $mismatch,
            ],
        ];
    }

    /**
     * The website's Topical Map as the web draws it: Topic share, DNA phrases and the user's Topic Tags. Null when it
     * cannot be read: the Skill Map must never fail because of it.
     *
     * @return array<string, mixed>|null
     */
    private function topicalMap(int $siteId): ?array
    {
        try {
            return app(TopicalMapReadModel::class)->topicShares($siteId);
        } catch (Throwable $e) {
            Log::warning('foundation.review_structure.topical_map_failed', ['site_id' => $siteId, 'error' => $e::class]);

            return null;
        }
    }

    /**
     * @param  list<int>  $kwIds
     * @param  array<int, int>  $current
     * @param  array<int|string, string>  $names
     * @return list<array{id: ?int, name: string, keywords: int}>
     */
    private function websiteTopicCounts(int $siteId, array $kwIds, array $current, array $names): array
    {
        $counts = [];
        $none = 0;
        foreach ($kwIds as $kid) {
            $t = $current[$kid] ?? null;
            if ($t === null) {
                $none++;
            } else {
                $counts[$t] = ($counts[$t] ?? 0) + 1;
            }
        }
        arsort($counts);
        $out = [];
        foreach ($counts as $id => $n) {
            $out[] = ['id' => (int) $id, 'name' => (string) ($names[$id] ?? ''), 'keywords' => $n];
        }
        $out[] = ['id' => null, 'name' => 'Other (không có Website Topic)', 'keywords' => $none];

        return $out;
    }

    /** @return array<int, true> keyword ids of this run that are Pending (kept out until merged). */
    private function pendingIds(int $siteId, string $runRef): array
    {
        if (! Schema::connection(self::C)->hasColumn('seo_site_foundations', 'inventory_breakdown')
            || ! app(SiteFoundationService::class)->separatesPending($siteId, $runRef)) {
            return [];
        }
        $q = DB::connection(self::C)->table('seo_foundation_ledger')->where('run_ref', $runRef)->where('site_id', $siteId);
        app(FoundationAcceptanceService::class)->whereAccepted($q, $siteId, 'seo_foundation_ledger.keyword_id', false);

        return array_fill_keys($q->pluck('keyword_id')->map(static fn ($v): int => (int) $v)->all(), true);
    }
}
