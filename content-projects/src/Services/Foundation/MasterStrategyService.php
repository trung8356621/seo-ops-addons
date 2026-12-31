<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * V0.6 WP2 / WP6 — Master Strategy: the long-lived Default Plan of a website (D-128).
 *
 * Revisions only: every change writes a new row; activating one supersedes the previous active revision in the same
 * transaction (one active revision per website, enforced under a row lock on the website's foundation row).
 * Directions keep stable ids across revisions; pausing never deletes, so Plans referencing old directions stay valid.
 * The new/existing article ratio is null until the Manager configures it (no default is invented).
 */
final class MasterStrategyService
{
    private const C = 'omi_seo_ai';

    public const TEXT_FIELDS = ['business_profile', 'goals', 'industry', 'products_services', 'audiences', 'focus', 'content_scope', 'restrictions', 'foundation_summary'];

    public const LIST_FIELDS = ['core_topics', 'support_topics'];

    /** Topic registry limit for ADDING topics. Approved topics already in the registry are never cut by it. */
    public const MAX_DIRECTIONS = 30;

    /** How a revision came to be, not what the website will write about: a difference here alone is nothing to approve. */
    private const TECHNICAL_FIELDS = ['foundation_summary', 'scope_counts'];

    private const TECHNICAL_DIRECTION_FIELDS = ['created_in', 'origin'];

    /** Drafts older Desktop versions saved by themselves after a keyword survey (a copy of the active revision + a summary). */
    private const SURVEY_SUMMARY_SOURCE = 'agent_post_audit_twostage';

    /** Drafts of the earlier keyword-survey methods: history only, never offered for approval. */
    private const LEGACY_SOURCES = ['agent_initialization', 'agent_post_survey_rc2', 'reopen_review'];

    /** Exchanges approved together; far above what one screen holds. */
    public const MAX_SWAPS = 50;

    public const DIRECTION_FIELDS = ['name', 'goal', 'audience', 'content_scope', 'limits', 'keywords_hint', 'focus', 'objective', 'reason', 'content_ideas'];

    /** Content Ideas a topic is asked for. Fewer is allowed and reported; the missing ones are never made up. */
    public const IDEAS_PER_DIRECTION = 5;

    /**
     * Topics whose Content Ideas are too few or are filler (sentences that only fill a number, a repeat, the topic name
     * itself). Read-only and a warning: the ideas are returned and stored as they were sent, nothing is replaced.
     *
     * @param  array<mixed>  $directions
     * @return list<array{direction_id: ?string, direction: string, codes: list<string>, expected: int, usable: int, filler: list<string>, message: string}>
     */
    public static function ideaWarnings(array $directions): array
    {
        $out = [];
        foreach ($directions as $d) {
            if (! is_array($d) || ($d['status'] ?? 'active') !== 'active' || ($d['selected'] ?? true) === false) {
                continue;
            }
            $name = trim((string) ($d['name'] ?? ''));
            $seen = [];
            $filler = [];
            foreach (is_array($d['content_ideas'] ?? null) ? $d['content_ideas'] : [] as $idea) {
                $text = is_scalar($idea) ? trim((string) $idea) : '';
                if ($text === '') {
                    continue;
                }
                $key = self::nameKey($text);
                if (isset($seen[$key]) || $key === self::nameKey($name) || self::isFillerIdea($key)) {
                    $filler[] = $text;
                }
                $seen[$key] = true;
            }
            $usable = count(array_filter(is_array($d['content_ideas'] ?? null) ? $d['content_ideas'] : [], static fn ($x): bool => is_scalar($x) && trim((string) $x) !== '')) - count($filler);
            $codes = array_values(array_filter([$usable < self::IDEAS_PER_DIRECTION ? 'ideas_missing' : null, $filler !== [] ? 'ideas_filler' : null]));
            if ($codes === []) {
                continue;
            }
            $out[] = [
                'direction_id' => isset($d['id']) && is_string($d['id']) ? $d['id'] : null,
                'direction' => $name,
                'codes' => $codes,
                'expected' => self::IDEAS_PER_DIRECTION,
                'usable' => $usable,
                'filler' => $filler,
                'message' => ($usable < self::IDEAS_PER_DIRECTION ? 'Có '.$usable.'/'.self::IDEAS_PER_DIRECTION.' ví dụ bài viết dùng được.' : '')
                    .($filler !== [] ? ($usable < self::IDEAS_PER_DIRECTION ? ' ' : '').count($filler).' ví dụ chỉ để cho đủ số lượng hoặc bị lặp.' : ''),
            ];
        }

        return $out;
    }

    /** The sentence older Desktops added to reach five ideas, and bare placeholders. $key is a nameKey(). */
    private static function isFillerIdea(string $key): bool
    {
        return preg_match('/^(ý tưởng bổ sung cho hướng(\s.*)?|(ý tưởng|content idea|idea)(\s*(số\s*)?\d+)?\s*[.:]?|n\/a|tbd|todo|[\s.…\-–—_]+)$/u', $key) === 1;
    }

    /** @return array<string, mixed>|null */
    public function active(int $siteId): ?array
    {
        $row = DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'active')->orderByDesc('version')->first();

        return $row ? $this->present($row) : null;
    }

    /** @return array<string, mixed>|null latest draft (not yet approved) */
    public function draft(int $siteId): ?array
    {
        $row = DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'draft')->orderByDesc('version')->first();

        return $row ? $this->present($row) : null;
    }

    /** @return list<array<string, mixed>> revision history, newest first (bodies omitted) */
    public function history(int $siteId, int $limit = 50): array
    {
        return DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->orderByDesc('version')->limit(max(1, min(200, $limit)))
            ->get(['id', 'version', 'status', 'new_article_ratio', 'change_note', 'created_by', 'approved_by', 'approved_at', 'created_at'])
            ->map(static fn ($r): array => [
                'version' => (int) $r->version, 'status' => (string) $r->status, 'new_article_ratio' => $r->new_article_ratio !== null ? (int) $r->new_article_ratio : null,
                'change_note' => $r->change_note, 'created_by' => $r->created_by !== null ? (int) $r->created_by : null,
                'approved_by' => $r->approved_by !== null ? (int) $r->approved_by : null, 'approved_at' => $r->approved_at, 'created_at' => $r->created_at,
            ])->all();
    }

    /** @return array<string, mixed>|null */
    public function version(int $siteId, int $version): ?array
    {
        $row = DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->where('version', $version)->first();

        return $row ? $this->present($row) : null;
    }

    /**
     * Saves a draft revision (replaces an existing draft of the same website, keeps its version number).
     * Base = the active revision when the input omits fields, so a partial change never drops directions.
     *
     * @param  array<string, mixed>  $input  {body, new_article_ratio?, provenance?, change_note?}
     * @return array<string, mixed>
     */
    public function saveDraft(int $siteId, array $input, int $actorId): array
    {
        return DB::connection(self::C)->transaction(function () use ($siteId, $input, $actorId): array {
            $this->lockSite($siteId);
            $active = $this->active($siteId);
            $base = $active['body'] ?? $this->emptyBody();
            $body = $this->normalizeBody(is_array($input['body'] ?? null) ? $input['body'] : [], $base);
            $ratio = array_key_exists('new_article_ratio', $input) ? $this->ratio($input['new_article_ratio']) : ($active['new_article_ratio'] ?? null);
            $db = DB::connection(self::C);
            $draft = $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'draft')->lockForUpdate()->first();
            $values = [
                'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'new_article_ratio' => $ratio,
                'provenance' => isset($input['provenance']) && is_array($input['provenance']) ? json_encode($this->provenance($input['provenance']), JSON_UNESCAPED_UNICODE) : ($draft->provenance ?? null),
                'change_note' => isset($input['change_note']) ? mb_substr(trim((string) $input['change_note']), 0, 500) : null,
                'updated_at' => now(),
            ];
            if ($draft) {
                $db->table('seo_master_strategies')->where('id', $draft->id)->update($values);
                $id = (int) $draft->id;
            } else {
                $version = (int) $db->table('seo_master_strategies')->where('site_id', $siteId)->max('version') + 1;
                $id = (int) $db->table('seo_master_strategies')->insertGetId($values + ['site_id' => $siteId, 'version' => $version, 'status' => 'draft', 'created_by' => $actorId, 'created_at' => now()]);
            }

            return $this->present($db->table('seo_master_strategies')->where('id', $id)->first());
        });
    }

    /**
     * What `strategy-save` does: a draft exists only when there is something to approve. Content equal to the active
     * revision creates no draft, and an Agent never writes such a copy over the draft that is being worked on. A Manager
     * who takes back their own changes still gets the draft updated (it then reports has_changes = false).
     *
     * @param  array<string, mixed>  $input  as saveDraft()
     * @return array{draft: array<string, mixed>|null, unchanged: bool}
     */
    public function saveDraftIfChanged(int $siteId, array $input, int $actorId): array
    {
        return DB::connection(self::C)->transaction(function () use ($siteId, $input, $actorId): array {
            $this->lockSite($siteId);
            $active = $this->active($siteId);
            $draft = $this->draft($siteId);
            if ($active !== null) {
                $next = [
                    'body' => $this->normalizeBody(is_array($input['body'] ?? null) ? $input['body'] : [], $active['body']),
                    'new_article_ratio' => array_key_exists('new_article_ratio', $input) ? $this->ratio($input['new_article_ratio']) : $active['new_article_ratio'],
                ];
                $source = (string) ($input['provenance']['source'] ?? 'manual');
                if ($this->sameContent($next, $active) && ($draft === null || $source !== 'manual')) {
                    return ['draft' => $draft === null ? null : $draft + ['has_changes' => $this->draftHasChanges($siteId, $draft, $active)], 'unchanged' => true];
                }
            }
            if (! isset($input['provenance']) && ($draft['provenance']['source'] ?? null) === self::SURVEY_SUMMARY_SOURCE) {
                $input['provenance'] = ['source' => 'manual']; // the Manager took the survey copy over: it is their draft now
            }
            $saved = $this->saveDraft($siteId, $input, $actorId);

            return ['draft' => $saved + ['has_changes' => $this->draftHasChanges($siteId, $saved, $active)], 'unchanged' => false];
        });
    }

    /**
     * True when approving the draft would change topics, goals, scope or another strategy setting. The survey copies stay
     * without value after the active revision moved on: they equal a revision that was already in effect.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>|null  $active
     */
    public function draftHasChanges(int $siteId, array $draft, ?array $active): bool
    {
        if ($active === null) {
            return true;
        }
        if ($this->sameContent($draft, $active)) {
            return false;
        }
        if (($draft['provenance']['source'] ?? null) !== self::SURVEY_SUMMARY_SOURCE) {
            return true;
        }
        $earlier = DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'superseded')->orderByDesc('version')->get();
        foreach ($earlier as $row) {
            if ($this->sameContent($draft, $this->present($row))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Closes a draft that has nothing to approve: it leaves the queue and stays in the history as withdrawn. The active
     * revision, its version number and everything that reads it (Planning) are not touched. A draft with real changes is
     * refused, so nobody's work can be lost here.
     *
     * @return array<string, mixed>
     */
    public function closeEmptyDraft(int $siteId, int $version, int $actorId): array
    {
        return DB::connection(self::C)->transaction(function () use ($siteId, $version, $actorId): array {
            $this->lockSite($siteId);
            $table = DB::connection(self::C)->table('seo_master_strategies')->where('site_id', $siteId)->where('version', $version);
            $row = (clone $table)->lockForUpdate()->first();
            if (! $row) {
                throw new InvalidArgumentException('STRATEGY_NOT_FOUND: không có phiên bản này ở website đang chọn.');
            }
            if ($row->status !== 'draft') {
                throw new InvalidArgumentException('STRATEGY_NOT_DRAFT: phiên bản này không còn là bản nháp.');
            }
            $draft = $this->present($row);
            if ($this->draftHasChanges($siteId, $draft, $this->active($siteId))) {
                throw new InvalidArgumentException('STRATEGY_DRAFT_HAS_CHANGES: bản nháp có thay đổi thật, cần xem và duyệt, không đóng được.');
            }
            $provenance = ($draft['provenance'] ?? []) + ['withdrawn' => ['at' => now()->toIso8601String(), 'by' => $actorId, 'previous_status' => 'draft', 'note' => 'Đóng bản nháp không có thay đổi']];
            (clone $table)->update(['status' => 'withdrawn', 'provenance' => json_encode($provenance, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

            return $this->present((clone $table)->first());
        });
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function sameContent(array $a, array $b): bool
    {
        return ($a['new_article_ratio'] ?? null) === ($b['new_article_ratio'] ?? null) && $this->content($a['body']) === $this->content($b['body']);
    }

    /**
     * The part of a body a Manager decides on, in one fixed order (topic order and group order carry no meaning).
     *
     * @param  array<string, mixed>  $body  normalized
     */
    private function content(array $body): string
    {
        $sorted = static function (array $ids): array {
            sort($ids);

            return $ids;
        };
        $body = array_diff_key($body, array_flip(self::TECHNICAL_FIELDS));
        $body['skill_node_ids'] = $sorted($body['skill_node_ids']);
        $body['skill_node_reasons'] = array_column($body['skill_node_reasons'], 'reason', 'node_id');
        ksort($body['skill_node_reasons']);
        $topics = [];
        foreach ($body['directions'] as $d) {
            $d = array_diff_key($d, array_flip(self::TECHNICAL_DIRECTION_FIELDS));
            $d['skill_node_ids'] = $sorted($d['skill_node_ids']);
            ksort($d);
            $topics[$d['id']] = $d;
        }
        ksort($topics);
        $body['directions'] = $topics;
        ksort($body);

        return (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Manager approval: the draft becomes active, the previous active revision superseded (one transaction).
     *
     * @return array<string, mixed>
     */
    public function activate(int $siteId, int $version, int $actorId): array
    {
        $result = $this->activateRevision($siteId, $version, $actorId);
        $this->recordMarketResearchLink($siteId, $version, $actorId);

        return $result;
    }

    /** Provenance only (insert-only link to the Market Research snapshot current at approval); never throws. */
    private function recordMarketResearchLink(int $siteId, int $version, int $actorId): void
    {
        try {
            $compact = app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class)->compactForSite($siteId);
            $snapshot = ($compact['available'] ?? false) === true
                ? DB::connection(self::C)->table('seo_market_research_snapshots')->where('ref', $compact['snapshot_ref'])->first() : null;
            app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService::class)->recordLink('master_strategy', $siteId, 'strategy:v'.$version, $snapshot, $actorId);
        } catch (\Throwable) {
        }
    }

    private function activateRevision(int $siteId, int $version, int $actorId): array
    {
        return DB::connection(self::C)->transaction(function () use ($siteId, $version, $actorId): array {
            $this->lockSite($siteId);
            $db = DB::connection(self::C);
            $row = $db->table('seo_master_strategies')->where('site_id', $siteId)->where('version', $version)->lockForUpdate()->first();
            if (! $row) {
                throw new InvalidArgumentException('STRATEGY_NOT_FOUND: revision not found for this website.');
            }
            if ($row->status === 'active') {
                return $this->present($row);
            }
            if ($row->status !== 'draft') {
                throw new InvalidArgumentException('STRATEGY_NOT_DRAFT: only a draft revision can be approved.');
            }
            $body = json_decode((string) $row->body, true) ?: [];
            if (trim((string) ($body['business_profile'] ?? '')) === '' || array_filter($body['directions'] ?? [], static fn ($d) => ($d['status'] ?? 'active') === 'active') === []) {
                throw new InvalidArgumentException('STRATEGY_INCOMPLETE: Business Profile and at least one active Strategy Direction are required.');
            }
            $this->assertTopicsNotMoved($siteId, $body);
            $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'active')->update(['status' => 'superseded', 'updated_at' => now()]);
            $db->table('seo_master_strategies')->where('id', $row->id)->update(['status' => 'active', 'approved_by' => $actorId, 'approved_at' => now(), 'updated_at' => now()]);

            return $this->present($db->table('seo_master_strategies')->where('id', $row->id)->first());
        });
    }

    /**
     * Direction change on top of the ACTIVE revision → new active revision directly (Manager action, no
     * re-initialization). op: add | update | pause | resume. Other directions are copied unchanged.
     *
     * @param  array<string, mixed>  $direction
     * @return array<string, mixed>
     */
    public function changeDirection(int $siteId, string $op, array $direction, int $actorId, ?array $provenance = null): array
    {
        if (! in_array($op, ['add', 'update', 'pause', 'resume'], true)) {
            throw new InvalidArgumentException('Unsupported direction operation.');
        }

        return DB::connection(self::C)->transaction(function () use ($siteId, $op, $direction, $actorId, $provenance): array {
            $this->lockSite($siteId);
            $active = $this->active($siteId);
            if ($active === null) {
                throw new InvalidArgumentException('STRATEGY_NOT_ACTIVE: approve the Master Strategy first.');
            }
            $body = $active['body'];
            $dirs = $body['directions'];
            $note = '';
            if ($op === 'add') {
                $new = $this->direction($direction, null, $active['version'] + 1);
                if (count($dirs) >= self::MAX_DIRECTIONS) {
                    throw new InvalidArgumentException('STRATEGY_TOPIC_LIMIT: Master Strategy giữ tối đa '.self::MAX_DIRECTIONS.' chủ đề.');
                }
                foreach ($dirs as $d) {
                    if ($this->sameName($d['name'], $new['name'])) {
                        throw new InvalidArgumentException('DIRECTION_DUPLICATE: a direction with this name already exists ('.$d['name'].').');
                    }
                }
                $dirs[] = $new;
                $note = 'Thêm hướng: '.$new['name'];
            } else {
                $id = (string) ($direction['id'] ?? '');
                $idx = null;
                foreach ($dirs as $i => $d) {
                    if ($d['id'] === $id) {
                        $idx = $i;
                    }
                }
                if ($idx === null) {
                    throw new InvalidArgumentException('DIRECTION_NOT_FOUND: direction not found in the active Master Strategy.');
                }
                if ($op === 'update') {
                    $upd = $this->direction($direction + $dirs[$idx], $dirs[$idx], (int) $dirs[$idx]['created_in']);
                    foreach ($dirs as $i => $d) {
                        if ($i !== $idx && $this->sameName($d['name'], $upd['name'])) {
                            throw new InvalidArgumentException('DIRECTION_DUPLICATE: a direction with this name already exists ('.$d['name'].').');
                        }
                    }
                    $dirs[$idx] = $upd;
                    $note = 'Sửa hướng: '.$upd['name'];
                } else {
                    $dirs[$idx]['status'] = $op === 'pause' ? 'paused' : 'active';
                    $note = ($op === 'pause' ? 'Ngừng hướng: ' : 'Dùng lại hướng: ').$dirs[$idx]['name'];
                    if ($op === 'pause' && array_filter($dirs, static fn ($d) => $d['status'] === 'active') === []) {
                        throw new InvalidArgumentException('DIRECTION_LAST_ACTIVE: keep at least one active direction.');
                    }
                }
            }
            $body['directions'] = array_values($dirs);
            if ($this->content($body) === $this->content($active['body'])) {
                return $active; // saved without a change (or pausing a paused topic): no new revision
            }
            $db = DB::connection(self::C);
            $version = (int) $db->table('seo_master_strategies')->where('site_id', $siteId)->max('version') + 1;
            $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'active')->update(['status' => 'superseded', 'updated_at' => now()]);
            $id = $db->table('seo_master_strategies')->insertGetId([
                'site_id' => $siteId, 'version' => $version, 'status' => 'active',
                'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'new_article_ratio' => $active['new_article_ratio'],
                'provenance' => json_encode($this->provenance($provenance ?? ['source' => 'manual']), JSON_UNESCAPED_UNICODE),
                'change_note' => mb_substr($note, 0, 500), 'created_by' => $actorId, 'approved_by' => $actorId, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->present($db->table('seo_master_strategies')->where('id', $id)->first());
        });
    }

    /**
     * Topics that exchange websites, approved in one go: every website gets one new active revision, or none does (one
     * transaction, all websites locked first). A topic keeps its id and content and takes the place of the one it is
     * exchanged for, so no topic is copied and every website keeps its number of topics. Earlier revisions, articles,
     * Content Projects and keyword links are not touched: they are not written here.
     *
     * @param  list<array{site_a: int, topic_a: string, site_b: int, topic_b: string}>  $swaps  in the order they were made
     * @param  array<int, int>  $versions  site id → active version the Manager decided on
     * @return array{unchanged: bool, ref: ?string, moves: list<array<string, mixed>>, strategies: array<int, array<string, mixed>>}
     */
    public function swapTopics(array $swaps, array $versions, int $actorId): array
    {
        $siteIds = self::swapSites($swaps);

        return DB::connection(self::C)->transaction(function () use ($siteIds, $swaps, $versions, $actorId): array {
            // All locks before the first read, always in the same order: no deadlock and no decision on an old revision.
            foreach ($siteIds as $siteId) {
                $this->lockSite($siteId);
            }
            $plan = $this->planSwaps($swaps, $versions);
            if ($plan['moves'] === []) {
                return ['unchanged' => true, 'ref' => null, 'moves' => [], 'strategies' => []];
            }
            $ref = 'swap_'.Str::lower((string) Str::ulid());
            $db = DB::connection(self::C);
            $out = [];
            foreach ($plan['after'] as $siteId => $body) {
                $active = $plan['before'][$siteId];
                $in = array_values(array_filter($plan['moves'], static fn (array $m): bool => $m['to'] === $siteId));
                $left = array_values(array_filter($plan['moves'], static fn (array $m): bool => $m['from'] === $siteId));
                $version = (int) $db->table('seo_master_strategies')->where('site_id', $siteId)->max('version') + 1;
                foreach ($body['directions'] as &$d) {
                    if (in_array($d['id'], array_column($in, 'topic_id'), true)) {
                        $d['created_in'] = $version;
                    }
                }
                unset($d);
                $note = 'Hoán đổi chủ đề: nhận '.implode(', ', array_map(static fn (array $m): string => '“'.$m['name'].'”', $in)).'; chuyển đi '.implode(', ', array_map(static fn (array $m): string => '“'.$m['name'].'”', $left));
                $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'active')->update(['status' => 'superseded', 'updated_at' => now()]);
                $id = $db->table('seo_master_strategies')->insertGetId([
                    'site_id' => $siteId, 'version' => $version, 'status' => 'active',
                    'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'new_article_ratio' => $active['new_article_ratio'],
                    'provenance' => json_encode(['source' => 'topic_swap', 'swap' => ['ref' => $ref, 'from_version' => $active['version'], 'in' => array_map(static fn (array $m): array => ['id' => $m['topic_id'], 'site_id' => $m['from']], $in), 'out' => array_map(static fn (array $m): array => ['id' => $m['topic_id'], 'site_id' => $m['to']], $left)]], JSON_UNESCAPED_UNICODE),
                    'change_note' => mb_substr($note, 0, 500), 'created_by' => $actorId, 'approved_by' => $actorId, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $out[$siteId] = $this->present($db->table('seo_master_strategies')->where('id', $id)->first());
            }

            return ['unchanged' => false, 'ref' => $ref, 'moves' => $plan['moves'], 'strategies' => $out];
        });
    }

    /**
     * The result of the exchanges without writing anything. Refuses what cannot be done: another version in effect than
     * the one shown, a draft that would bring the old topics back when approved, two topics with one name on a website.
     *
     * @param  list<array{site_a: int, topic_a: string, site_b: int, topic_b: string}>  $swaps
     * @param  array<int, int>  $versions
     * @return array{moves: list<array{topic_id: string, name: string, from: int, to: int}>, before: array<int, array<string, mixed>>, after: array<int, array<string, mixed>>} after: only the websites that change
     */
    public function planSwaps(array $swaps, array $versions): array
    {
        $before = [];
        $topics = [];
        $home = [];
        foreach (self::swapSites($swaps) as $siteId) {
            $active = $this->active($siteId);
            if ($active === null) {
                throw new InvalidArgumentException('STRATEGY_NOT_ACTIVE: '.$this->domain($siteId).' chưa có chiến lược đang dùng.');
            }
            if (($versions[$siteId] ?? null) !== $active['version']) {
                throw new \RuntimeException('STRATEGY_CHANGED: Chiến lược của '.$this->domain($siteId).' vừa được thay đổi (đang dùng v'.$active['version'].'). Chưa website nào được lưu. Hãy tải lại rồi xem lại các lượt hoán đổi.', 409);
            }
            $draft = $this->draft($siteId);
            if ($draft !== null && ! in_array($draft['provenance']['source'] ?? null, self::LEGACY_SOURCES, true)) {
                throw new \RuntimeException('STRATEGY_SWAP_DRAFT_OPEN: '.$this->domain($siteId).' có bản nháp v'.$draft['version'].' chưa xử lý. Duyệt hoặc đóng bản nháp trước, nếu không khi duyệt sau này nó sẽ đưa chủ đề cũ trở lại.', 409);
            }
            $before[$siteId] = $active;
            $topics[$siteId] = array_values($active['body']['directions']);
            foreach ($topics[$siteId] as $d) {
                $home[$siteId][$d['id']] = true;
            }
        }
        $at = function (int $siteId, string $id) use (&$topics): int {
            foreach ($topics[$siteId] as $i => $d) {
                if ($d['id'] === $id && $d['status'] === 'active') {
                    return $i;
                }
            }
            throw new InvalidArgumentException('DIRECTION_NOT_FOUND: không còn chủ đề này trong các chủ đề đang dùng của '.$this->domain($siteId).'.');
        };
        foreach ($swaps as $s) {
            $i = $at($s['site_a'], $s['topic_a']);
            $j = $at($s['site_b'], $s['topic_b']);
            [$topics[$s['site_a']][$i], $topics[$s['site_b']][$j]] = [$topics[$s['site_b']][$j], $topics[$s['site_a']][$i]];
        }
        $from = [];
        foreach ($home as $siteId => $ids) {
            foreach (array_keys($ids) as $id) {
                $from[$id] = $siteId;
            }
        }
        $moves = [];
        $after = [];
        foreach ($topics as $siteId => $list) {
            $in = array_values(array_filter($list, static fn (array $d): bool => ! isset($home[$siteId][$d['id']])));
            if ($in === []) {
                continue; // exchanged back: nothing to write for this website
            }
            $names = [];
            foreach ($list as $d) {
                $key = self::nameKey($d['name']);
                if (isset($names[$key])) {
                    throw new InvalidArgumentException('DIRECTION_DUPLICATE: '.$this->domain($siteId).' sẽ có hai chủ đề cùng tên “'.$d['name'].'”.');
                }
                $names[$key] = true;
            }
            foreach ($in as $d) {
                $moves[] = ['topic_id' => $d['id'], 'name' => $d['name'], 'from' => $from[$d['id']], 'to' => $siteId];
            }
            $body = $before[$siteId]['body'];
            $body['skill_node_ids'] = $this->swappedScope($body, $list, $in);
            $body['directions'] = $list;
            $after[$siteId] = $body;
        }

        return ['moves' => $moves, 'before' => $before, 'after' => $after];
    }

    /**
     * Knowledge groups of the website after an exchange: those of the topics that came are added, those only the topics
     * that left had are removed. An empty scope means "not limited" and stays so.
     *
     * @param  array<string, mixed>  $body
     * @param  list<array<string, mixed>>  $list
     * @param  list<array<string, mixed>>  $in
     * @return list<string>
     */
    private function swappedScope(array $body, array $list, array $in): array
    {
        $scope = $body['skill_node_ids'];
        if ($scope === []) {
            return [];
        }
        $nodes = static fn (array $topics): array => array_merge([], ...array_column($topics, 'skill_node_ids'));
        $gone = array_diff($nodes($body['directions']), $nodes($list));
        $next = array_values(array_unique(array_merge(array_diff($scope, $gone), $nodes($in))));

        return $next === [] ? $scope : $next;
    }

    /** @param  list<array{site_a: int, topic_a: string, site_b: int, topic_b: string}>  $swaps @return list<int> ascending */
    public static function swapSites(array $swaps): array
    {
        $ids = array_values(array_unique(array_merge(array_column($swaps, 'site_a'), array_column($swaps, 'site_b'))));
        sort($ids);

        return $ids;
    }

    /**
     * A topic exchanged away belongs to another website now. A draft written before that would put it back here while it
     * stays there: the same topic twice.
     *
     * @param  array<string, mixed>  $body
     */
    private function assertTopicsNotMoved(int $siteId, array $body): void
    {
        $here = array_column($this->active($siteId)['body']['directions'] ?? [], 'id');
        foreach ((array) ($body['directions'] ?? []) as $d) {
            $id = (string) ($d['id'] ?? '');
            if (preg_match('/^dir_[a-z0-9]{6,26}$/', $id) !== 1 || in_array($id, $here, true)) {
                continue;
            }
            $other = DB::connection(self::C)->table('seo_master_strategies')->where('status', 'active')->where('site_id', '!=', $siteId)->where('body', 'like', '%"id":"'.$id.'"%')->value('site_id');
            if ($other !== null) {
                throw new InvalidArgumentException('STRATEGY_TOPIC_MOVED: chủ đề “'.($d['name'] ?? '').'” đã được chuyển sang '.$this->domain((int) $other).'. Bỏ chủ đề này khỏi bản nháp rồi duyệt lại.');
            }
        }
    }

    private function domain(int $siteId): string
    {
        return (string) (\App\Models\Site::query()->whereKey($siteId)->value('domain') ?? 'website '.$siteId);
    }

    /** Ratio change = new active revision (Manager setting; null clears it). @return array<string, mixed> */
    public function setRatio(int $siteId, mixed $ratio, int $actorId): array
    {
        return DB::connection(self::C)->transaction(function () use ($siteId, $ratio, $actorId): array {
            $this->lockSite($siteId);
            $active = $this->active($siteId);
            if ($active === null) {
                throw new InvalidArgumentException('STRATEGY_NOT_ACTIVE: approve the Master Strategy first.');
            }
            $value = $this->ratio($ratio);
            if ($value === $active['new_article_ratio']) {
                return $active;
            }
            $db = DB::connection(self::C);
            $version = (int) $db->table('seo_master_strategies')->where('site_id', $siteId)->max('version') + 1;
            $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'active')->update(['status' => 'superseded', 'updated_at' => now()]);
            $id = $db->table('seo_master_strategies')->insertGetId([
                'site_id' => $siteId, 'version' => $version, 'status' => 'active', 'body' => json_encode($active['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'new_article_ratio' => $value, 'provenance' => json_encode(['source' => 'manual'], JSON_UNESCAPED_UNICODE),
                'change_note' => $value === null ? 'Bỏ cấu hình tỷ lệ bài mới/bài cũ' : "Tỷ lệ bài mới/bài cũ: {$value}% / ".(100 - $value).'%',
                'created_by' => $actorId, 'approved_by' => $actorId, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->present($db->table('seo_master_strategies')->where('id', $id)->first());
        });
    }

    /**
     * Compact Agent context (WP4): identity, version, profile, goals, active directions (+ the selected one in full),
     * ratio. No keyword lists.
     *
     * @return array<string, mixed>|null
     */
    public function agentContext(int $siteId, ?string $directionId = null): ?array
    {
        $s = $this->active($siteId);
        if ($s === null) {
            return null;
        }
        $b = $s['body'];
        $dirs = array_values(array_filter($b['directions'], static fn ($d) => $d['status'] === 'active'));
        $selected = null;
        foreach ($b['directions'] as $d) {
            if ($directionId !== null && $d['id'] === $directionId) {
                $selected = $d;
            }
        }

        $officialSite = $this->compactOfficialSite($siteId);

        return [
            'site_ref' => 'site:'.$siteId,
            'official_site' => $officialSite,
            'strategy_version' => $s['version'],
            'approved_at' => $s['approved_at'],
            'business_profile' => mb_substr((string) $b['business_profile'], 0, 2000),
            'goals' => mb_substr((string) $b['goals'], 0, 1000),
            'focus' => mb_substr((string) $b['focus'], 0, 500),
            'audiences' => mb_substr((string) $b['audiences'], 0, 600),
            'core_topics' => array_slice($b['core_topics'], 0, 20),
            'support_topics' => array_slice($b['support_topics'], 0, 20),
            'content_scope' => mb_substr((string) $b['content_scope'], 0, 800),
            'restrictions' => mb_substr((string) $b['restrictions'], 0, 800),
            'directions' => array_map(static fn ($d) => ['id' => $d['id'], 'name' => $d['name'], 'goal' => $d['goal'], 'focus' => $d['focus']] + (($d['depends_on_gaps'] ?? []) !== [] ? ['depends_on_gaps' => $d['depends_on_gaps']] : []), $dirs),
            'selected_direction' => $selected,
            'selected_direction_status' => $directionId === null ? 'none' : ($selected === null ? 'not_found' : $selected['status']),
            'new_article_ratio' => $s['new_article_ratio'],
            'new_article_ratio_note' => $s['new_article_ratio'] === null ? 'not configured by the owner: do not apply a fixed new/existing ratio; create-first methodology still applies' : null,
            // Prepare Step 1.5: approved immutable Market Research snapshot (compact; never a draft).
            'market_research' => app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class)->compactForSite($siteId),
            'market_research_rules' => \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract::consumerRules(),
        ];
    }

    /** @return array<string, mixed> */
    private function compactOfficialSite(int $siteId): array
    {
        $errors = [];
        try {
            $ctx = app(FoundationSiteContextService::class)->compose($siteId);
        } catch (\Throwable $e) {
            return [
                'composition_status' => 'error',
                'composition_errors' => [['component' => 'official_site_context', 'message' => $e->getMessage()]],
                'note' => 'Official Site Context composition failed — totals are unavailable, not zero.',
            ];
        }
        foreach ((array) ($ctx['composition_errors'] ?? []) as $err) {
            if (is_array($err)) {
                $errors[] = $err;
            }
        }
        $identity = is_array($ctx['identity'] ?? null) ? $ctx['identity'] : [];
        $pages = is_array($ctx['important_pages'] ?? null) ? $ctx['important_pages'] : [];
        $links = is_array($ctx['domain_link_list'] ?? null) ? $ctx['domain_link_list'] : [];
        $cats = is_array($ctx['verified_product_cats'] ?? null) ? $ctx['verified_product_cats'] : [];
        $topics = is_array($ctx['topics'] ?? null) ? $ctx['topics'] : [];
        $primary = is_array($ctx['primary_domain'] ?? null) ? $ctx['primary_domain'] : null;

        return array_filter([
            'website_type' => $ctx['website_type_label'] ?? ($identity['website_type'] ?? null),
            'company' => $identity['company_short_identity'] ?? ($ctx['company'] ?? null),
            'short_description' => $identity['short_description'] ?? ($ctx['short_description'] ?? null),
            'seo_structure' => $ctx['seo_structure'] ?? null,
            'important_pages' => [
                'total' => ($pages['availability'] ?? null) === 'unavailable' ? null : ($pages['total'] ?? null),
                'availability' => $pages['availability'] ?? null,
                'note' => 'roots only',
            ],
            'domain_link_list_total' => ($links['availability'] ?? null) === 'unavailable' ? null : ($links['total'] ?? null),
            'verified_product_cat_total' => ($cats['availability'] ?? null) === 'unavailable' ? null : ($cats['total'] ?? null),
            'topics_total' => ($topics['availability'] ?? null) === 'unavailable' ? null : ($topics['total'] ?? null),
            'primary_domain' => $primary,
            'is_primary_domain' => $identity['is_primary_domain'] ?? ($primary['current_site_is_primary'] ?? null),
            'composition_status' => $errors !== [] ? 'error' : ((bool) ($ctx['available'] ?? false) ? 'ok' : 'partial'),
            'composition_errors' => $errors !== [] ? $errors : null,
        ], static fn ($v) => $v !== null);
    }

    /** @return array<string, mixed> */
    private function present(object $row): array
    {
        $body = $this->normalizeBody(json_decode((string) $row->body, true) ?: [], $this->emptyBody());

        return [
            'version' => (int) $row->version,
            'status' => (string) $row->status,
            'body' => $body,
            'idea_warnings' => self::ideaWarnings($body['directions']),
            'new_article_ratio' => $row->new_article_ratio !== null ? (int) $row->new_article_ratio : null,
            'provenance' => $row->provenance ? (json_decode((string) $row->provenance, true) ?: null) : null,
            'change_note' => $row->change_note,
            'created_by' => $row->created_by !== null ? (int) $row->created_by : null,
            'approved_by' => $row->approved_by !== null ? (int) $row->approved_by : null,
            'approved_at' => $row->approved_at,
            'created_at' => $row->created_at,
        ];
    }

    /** @return array<string, mixed> */
    private function emptyBody(): array
    {
        return array_fill_keys(self::TEXT_FIELDS, '') + array_fill_keys(self::LIST_FIELDS, []) + [
            'directions' => [],
            'scope_counts' => null,
            'skill_node_ids' => [],
            'skill_node_reasons' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function normalizeBody(array $in, array $base): array
    {
        $out = [];
        foreach (self::TEXT_FIELDS as $f) {
            $v = array_key_exists($f, $in) ? $in[$f] : ($base[$f] ?? '');
            $out[$f] = mb_substr(trim(is_array($v) ? implode("\n", array_map('strval', $v)) : (string) $v), 0, 6000);
        }
        foreach (self::LIST_FIELDS as $f) {
            $v = array_key_exists($f, $in) ? $in[$f] : ($base[$f] ?? []);
            $out[$f] = array_values(array_slice(array_filter(array_map(static fn ($x) => mb_substr(trim((string) $x), 0, 160), is_array($v) ? $v : [])), 0, 60));
        }
        $baseDirs = [];
        foreach ((array) ($base['directions'] ?? []) as $d) {
            if (is_array($d) && isset($d['id'])) {
                $baseDirs[(string) $d['id']] = $d;
            }
        }
        $dirs = [];
        $names = [];
        foreach (array_key_exists('directions', $in) ? (array) $in['directions'] : array_values($baseDirs) as $d) {
            if (! is_array($d)) {
                continue;
            }
            $prev = isset($d['id']) ? ($baseDirs[(string) $d['id']] ?? null) : null;
            $dir = $this->direction($d, $prev, (int) ($prev['created_in'] ?? ($d['created_in'] ?? 0)));
            $key = mb_strtolower($dir['name']);
            if ($dir['name'] === '' || isset($names[$key])) {
                continue;
            }
            $names[$key] = true;
            $dirs[] = $dir;
        }
        // A direction removed from the input is kept as paused (history and Plan references stay valid).
        $ids = array_column($dirs, 'id');
        foreach ($baseDirs as $id => $d) {
            if (array_key_exists('directions', $in) && ! in_array($id, $ids, true)) {
                $dirs[] = ['status' => 'paused'] + $this->direction($d, $d, (int) ($d['created_in'] ?? 0));
            }
        }
        // Never drop a topic that already exists in the base revision; the limit only caps new entries.
        $room = max(self::MAX_DIRECTIONS, count($baseDirs)) - count(array_filter($dirs, static fn (array $d): bool => isset($baseDirs[$d['id']])));
        $out['directions'] = array_values(array_filter($dirs, static function (array $d) use ($baseDirs, &$room): bool {
            if (isset($baseDirs[$d['id']])) {
                return true;
            }

            return $room-- > 0;
        }));
        $out['scope_counts'] = isset($in['scope_counts']) && is_array($in['scope_counts']) ? $in['scope_counts'] : ($base['scope_counts'] ?? null);
        // WP4 — strategic Skill Node scope (not equal to Directions; not Radar targets).
        $nodeIds = array_key_exists('skill_node_ids', $in) ? $in['skill_node_ids'] : ($base['skill_node_ids'] ?? []);
        $out['skill_node_ids'] = array_values(array_unique(array_filter(array_map(
            static fn ($x) => mb_substr(trim((string) $x), 0, 80),
            is_array($nodeIds) ? $nodeIds : []
        ), static fn ($x) => $x !== '')));
        $reasons = array_key_exists('skill_node_reasons', $in) ? $in['skill_node_reasons'] : ($base['skill_node_reasons'] ?? []);
        $out['skill_node_reasons'] = [];
        if (is_array($reasons)) {
            foreach (array_slice($reasons, 0, 40) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $nid = mb_substr(trim((string) ($row['node_id'] ?? '')), 0, 80);
                $why = mb_substr(trim((string) ($row['reason'] ?? '')), 0, 500);
                if ($nid === '' || $why === '') {
                    continue;
                }
                $out['skill_node_reasons'][] = ['node_id' => $nid, 'reason' => $why];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $d
     * @param  array<string, mixed>|null  $prev
     * @return array<string, mixed>
     */
    private function direction(array $d, ?array $prev, int $createdIn): array
    {
        $out = ['id' => $prev['id'] ?? (isset($d['id']) && preg_match('/^dir_[a-z0-9]{6,26}$/', (string) $d['id']) === 1 ? (string) $d['id'] : 'dir_'.Str::lower((string) Str::ulid()))];
        foreach (self::DIRECTION_FIELDS as $f) {
            $v = $d[$f] ?? ($prev[$f] ?? ($f === 'content_ideas' || $f === 'keywords_hint' ? [] : ''));
            if ($f === 'keywords_hint' || $f === 'content_ideas') {
                $list = is_array($v) ? $v : preg_split('/[,\n]+/', (string) $v);
                $limit = $f === 'content_ideas' ? 10 : 40;
                $len = $f === 'content_ideas' ? 240 : 120;
                $out[$f] = array_values(array_slice(array_filter(array_map(static fn ($x) => mb_substr(trim((string) $x), 0, $len), $list ?: [])), 0, $limit));
            } else {
                $out[$f] = mb_substr(trim((string) $v), 0, $f === 'name' ? 120 : ($f === 'objective' ? 40 : 1500));
            }
        }
        $status = (string) ($d['status'] ?? ($prev['status'] ?? 'active'));
        $out['status'] = in_array($status, ['active', 'paused'], true) ? $status : 'active';
        $out['created_in'] = $createdIn;
        $out['origin'] = in_array((string) ($d['origin'] ?? ($prev['origin'] ?? 'manual')), ['initialization', 'generated', 'manual'], true) ? (string) ($d['origin'] ?? ($prev['origin'] ?? 'manual')) : 'manual';
        $nodeIds = $d['skill_node_ids'] ?? ($prev['skill_node_ids'] ?? []);
        $out['skill_node_ids'] = array_values(array_unique(array_filter(array_map(
            static fn ($x) => mb_substr(trim((string) $x), 0, 80),
            is_array($nodeIds) ? array_slice($nodeIds, 0, 20) : []
        ), static fn ($x) => $x !== '')));
        $sp = array_key_exists('supports_product', $d) ? $d['supports_product'] : ($prev['supports_product'] ?? null);
        $out['supports_product'] = is_bool($sp) ? $sp : null;
        // Market Research evidence gaps (section/key) this topic directly relies on: flagged, never silently used.
        $gaps = $d['depends_on_gaps'] ?? ($prev['depends_on_gaps'] ?? []);
        $gaps = array_values(array_unique(array_filter(array_map(static fn ($x): string => trim((string) $x), is_array($gaps) ? array_slice($gaps, 0, 10) : []), static fn (string $x): bool => preg_match('/^[a-z0-9_]{1,40}\/[A-Za-z0-9_.-]{1,80}$/', $x) === 1)));
        if ($gaps !== []) {
            $out['depends_on_gaps'] = $gaps;
        }

        return $out;
    }

    private function sameName(string $a, string $b): bool
    {
        return self::nameKey($a) === self::nameKey($b);
    }

    /** Topic name identity: case-insensitive, surrounding/inner whitespace collapsed (diacritics are significant). */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Adds several topics to the active Master Strategy in ONE new active revision. Existing topics are carried over
     * unchanged (id, status, content, created_in); names already in the registry are skipped, never replaced.
     * Refuses instead of truncating when the registry would exceed the limit.
     *
     * @param  list<array<string, mixed>>  $directions
     * @param  list<string>  $skillNodeIds  extra strategic Skill Nodes (union with the current scope)
     * @return array{strategy: array<string, mixed>, added: list<array{id: string, name: string}>, skipped: list<string>}
     */
    public function addDirections(int $siteId, array $directions, array $skillNodeIds, int $actorId, ?array $provenance = null): array
    {
        return DB::connection(self::C)->transaction(function () use ($siteId, $directions, $skillNodeIds, $actorId, $provenance): array {
            $this->lockSite($siteId);
            $active = $this->active($siteId);
            if ($active === null) {
                throw new InvalidArgumentException('STRATEGY_NOT_ACTIVE: approve the Master Strategy first.');
            }
            $body = $active['body'];
            $dirs = array_values((array) $body['directions']);
            $names = [];
            foreach ($dirs as $d) {
                $names[self::nameKey((string) $d['name'])] = true;
            }
            $added = [];
            $skipped = [];
            foreach ($directions as $in) {
                $new = $this->direction($in, null, (int) $active['version'] + 1);
                $key = self::nameKey($new['name']);
                if ($new['name'] === '' || isset($names[$key])) {
                    $skipped[] = $new['name'];

                    continue;
                }
                $names[$key] = true;
                $dirs[] = $new;
                $added[] = ['id' => $new['id'], 'name' => $new['name']];
            }
            if ($added === []) {
                return ['strategy' => $active, 'added' => [], 'skipped' => $skipped];
            }
            if (count($dirs) > self::MAX_DIRECTIONS) {
                throw new InvalidArgumentException('STRATEGY_TOPIC_LIMIT: Master Strategy giữ tối đa '.self::MAX_DIRECTIONS.' chủ đề; không thêm để tránh cắt bớt chủ đề đã duyệt.');
            }
            $body['directions'] = $dirs;
            $body['skill_node_ids'] = array_values(array_unique(array_merge((array) ($body['skill_node_ids'] ?? []), array_map('strval', $skillNodeIds), ...array_map(static fn (array $d): array => $d['skill_node_ids'], array_slice($dirs, -count($added))))));
            $db = DB::connection(self::C);
            $version = (int) $db->table('seo_master_strategies')->where('site_id', $siteId)->max('version') + 1;
            $db->table('seo_master_strategies')->where('site_id', $siteId)->where('status', 'active')->update(['status' => 'superseded', 'updated_at' => now()]);
            $id = $db->table('seo_master_strategies')->insertGetId([
                'site_id' => $siteId, 'version' => $version, 'status' => 'active',
                'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'new_article_ratio' => $active['new_article_ratio'],
                'provenance' => json_encode($this->provenance($provenance ?? ['source' => 'manual']), JSON_UNESCAPED_UNICODE),
                'change_note' => mb_substr('Thêm chủ đề: '.implode(', ', array_column($added, 'name')), 0, 500),
                'created_by' => $actorId, 'approved_by' => $actorId, 'approved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['strategy' => $this->present($db->table('seo_master_strategies')->where('id', $id)->first()), 'added' => $added, 'skipped' => $skipped];
        });
    }

    private function ratio(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v) || (int) $v < 0 || (int) $v > 100) {
            throw new InvalidArgumentException('new_article_ratio must be 0..100 or null.');
        }

        return (int) $v;
    }

    /** @param array<string, mixed> $p @return array<string, mixed> */
    private function provenance(array $p): array
    {
        $research = [];
        foreach (array_slice((array) ($p['research'] ?? []), 0, 30) as $r) {
            if (is_array($r)) {
                $research[] = ['source' => mb_substr((string) ($r['source'] ?? ''), 0, 500), 'title' => mb_substr((string) ($r['title'] ?? ''), 0, 300), 'at' => mb_substr((string) ($r['at'] ?? ''), 0, 40)];
            }
        }

        $snapshot = is_array($p['website_strategy_snapshot'] ?? null) ? $p['website_strategy_snapshot'] : null;

        return array_filter([
            'source' => mb_substr((string) ($p['source'] ?? 'manual'), 0, 40),
            'run_ref' => isset($p['run_ref']) ? mb_substr((string) $p['run_ref'], 0, 40) : null,
            'provider' => isset($p['provider']) ? mb_substr((string) $p['provider'], 0, 60) : null,
            'industry_context_key' => isset($p['industry_context_key']) && $p['industry_context_key'] !== '' ? mb_substr((string) $p['industry_context_key'], 0, 120) : null,
            'industry_core_revision_id' => isset($p['industry_core_revision_id']) && is_numeric($p['industry_core_revision_id']) ? (int) $p['industry_core_revision_id'] : null,
            'catalog_revision' => isset($p['catalog_revision']) && is_numeric($p['catalog_revision']) ? (int) $p['catalog_revision'] : null,
            'website_strategy_snapshot' => $snapshot,
            'research' => $research ?: null,
            'research_status' => isset($p['research_status']) ? mb_substr((string) $p['research_status'], 0, 200) : null,
            'note' => isset($p['note']) ? mb_substr((string) $p['note'], 0, 1000) : null,
        ], static fn ($v) => $v !== null);
    }

    /** Serializes strategy writes of one website (row lock on its foundation row, created on demand). */
    private function lockSite(int $siteId): void
    {
        $db = DB::connection(self::C);
        // insertOrIgnore: a concurrent insert never aborts the surrounding (PostgreSQL) transaction.
        $db->table('seo_site_foundations')->insertOrIgnore(['site_id' => $siteId, 'state' => 'not_started', 'created_at' => now(), 'updated_at' => now()]);
        $db->table('seo_site_foundations')->where('site_id', $siteId)->lockForUpdate()->first();
    }
}
