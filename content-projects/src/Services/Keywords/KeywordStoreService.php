<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Keywords;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationInventoryQuery;
use Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkBreakdownService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;

/**
 * The keyword store as a Manager (or an Agent) asks about it: how many, what for, why not, and one keyword in full.
 *
 * Every keyword of a website stands at exactly one stage. The stages that decide about new articles are Planning's own
 * (PlanningCandidatePoolService): the numbers here are the numbers Planning picks from, by construction. Read only.
 */
final class KeywordStoreService
{
    /** stage => what it leaves the keyword in: unusable, taken, filtered, or selectable for a new article */
    public const STAGES = [
        'case_study' => 'unusable', 'outdated' => 'unusable', 'hidden' => 'unusable', 'quarantine' => 'unusable', 'blocked' => 'unusable',
        'has_article' => 'taken', 'held' => 'taken', 'language' => 'taken',
        'filtered' => 'filtered',
        'near_article' => 'selectable', 'repeat' => 'selectable', 'open' => 'selectable', 'priority' => 'selectable',
    ];

    /** What the keywords of a topic are shown under. */
    public const BUCKETS = ['priority', 'open', 'article', 'held', 'duplicate', 'review'];

    private const C = 'omi_seo_ai';

    private const TTL = 21600;

    private const VERSION = 'keyword-store.v2';

    public function __construct(
        private readonly PlanningCandidatePoolService $pool,
        private readonly KeywordStrategyReader $reader,
        private readonly KeywordPlanReasons $reasons,
        private readonly MasterStrategyService $strategies,
    ) {}

    /**
     * The whole cluster, numbers only. A website whose numbers have to be worked out (again) is listed in `pending`: ask
     * for it with site(), then ask again. So opening the page never waits for six inventories at once.
     *
     * @param  array<int, string>  $sites  id => domain
     * @return array<string, mixed>
     */
    public function overview(array $sites): array
    {
        $rows = [];
        $pending = [];
        foreach ($sites as $id => $domain) {
            $summary = Cache::get($this->key($id).':summary');
            if (! is_array($summary)) {
                $pending[] = $id;
                $summary = Cache::get(self::VERSION.':last:'.$id); // the numbers before the latest change, marked as such
            }
            if (is_array($summary)) {
                $rows[] = ['site_id' => $id, 'domain' => $domain, 'stale' => in_array($id, $pending, true)] + $summary;
            }
        }
        $total = array_fill_keys(['total', 'usable', 'unwritten', 'selectable', 'distinct', 'priority', 'decisions', 'recheck', 'not_surveyed', 'to_survey'], 0);
        $stages = [];
        foreach ($rows as $row) {
            foreach ($total as $k => $n) {
                $total[$k] = $n + $row['counts'][$k];
            }
            foreach ($row['stages'] as $k => $n) {
                $stages[$k] = ($stages[$k] ?? 0) + $n;
            }
        }

        return ['sites' => $rows, 'pending' => $pending, 'counts' => $total, 'stages' => $stages];
    }

    /**
     * One website: numbers, its topics and why keywords are not for a new article. No list of keywords.
     *
     * @return array<string, mixed>
     */
    public function site(int $siteId, string $domain): array
    {
        $summary = Cache::get($this->key($siteId).':summary');

        return ['site_id' => $siteId, 'domain' => $domain] + (is_array($summary) ? $summary : $this->build($siteId, $domain)['summary']);
    }

    /**
     * Keywords, a page at a time, over one website or the whole cluster. Nothing is cut silently: `total` counts all.
     *
     * @param  array<int, string>  $sites
     * @param  array{topic?: ?string, bucket?: ?string, stage?: ?string, reason?: ?string, state?: ?string, q?: ?string, page?: int, per_page?: int}  $filter
     * @return array<string, mixed>
     */
    public function search(array $sites, array $filter): array
    {
        $perPage = max(1, min(100, (int) ($filter['per_page'] ?? 50)));
        $page = max(1, (int) ($filter['page'] ?? 1));
        $is = static fn (string $k): ?string => isset($filter[$k]) && $filter[$k] !== '' ? (string) $filter[$k] : null;
        $q = PlanningCandidatePoolService::fold((string) ($filter['q'] ?? ''));
        $hits = [];
        foreach ($sites as $siteId => $domain) {
            foreach ($this->rows($siteId, $domain) as $id => $r) {
                if (($is('topic') !== null && ! $this->inTopic($r, (string) $is('topic'))) || ($is('bucket') !== null && self::bucket($r) !== $is('bucket'))
                    || ($is('stage') !== null && ! in_array($is('stage'), [$r['stage'], self::STAGES[$r['stage']]], true)) || ($is('reason') !== null && ! in_array($r['reason'], explode(',', (string) $is('reason')), true))
                    || ($is('state') !== null && $r['state'] !== $is('state'))) {
                    continue;
                }
                $folded = $q === '' ? '' : PlanningCandidatePoolService::fold($r['phrase']);
                if ($q !== '' && ! str_contains($folded, $q)) {
                    continue;
                }
                // The very phrase first, then the ones Planning would take first, then the rest.
                $hits[] = [$folded === $q ? 0 : 1, $r['rank'] ?? PHP_INT_MAX, $folded, $siteId, $id, $domain];
            }
        }
        sort($hits);
        $items = [];
        foreach (array_slice($hits, ($page - 1) * $perPage, $perPage) as [, , , $siteId, $id, $domain]) {
            $items[] = ['site_id' => $siteId, 'domain' => $domain, 'keyword_id' => $id, 'bucket' => self::bucket($this->rows($siteId, $domain)[$id])] + $this->rows($siteId, $domain)[$id];
        }

        return ['items' => $items, 'total' => count($hits), 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * One keyword of one website in full: where it stands, on what grounds, and what happened to it before.
     *
     * @param  array<int, string>  $sites  websites the caller may see
     * @return ?array<string, mixed>
     */
    public function show(int $siteId, int $keywordId, array $sites): ?array
    {
        $row = $this->rows($siteId, $sites[$siteId])[$keywordId] ?? null;
        if ($row === null) {
            return null;
        }
        $db = DB::connection(self::C);
        $answer = $db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('keyword_id', $keywordId)->whereNotNull('proposal')->orderByDesc('evaluated_at')->first(['state', 'proposal', 'evaluated_at']);
        $answer = $answer === null ? null : ['at' => (string) $answer->evaluated_at, 'reason' => (json_decode((string) $answer->proposal, true) ?: [])['reason'] ?? null];
        $quarantine = SeoContentQuarantine::query()->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)->where('object_id', $keywordId)->first(['reason', 'source', 'created_at']);
        $elsewhere = [];
        foreach ($sites as $id => $domain) {
            // Only websites already worked out: one keyword is not worth building another inventory.
            $other = $id === $siteId ? null : (Cache::has($this->key($id).':summary') ? ($this->rows($id, $domain)[$keywordId] ?? null) : null);
            if ($other !== null) {
                $elsewhere[] = ['site_id' => $id, 'domain' => $domain, 'stage' => $other['stage'], 'topic_name' => $other['topic_name']];
            }
        }

        return ['site_id' => $siteId, 'domain' => $sites[$siteId], 'keyword_id' => $keywordId, 'bucket' => self::bucket($row)] + $row + [
            'group_name' => $row['group'] === null ? null : ($this->groupNames($siteId)[$row['group']] ?? null),
            'site_topic' => app(PlanningWorkBreakdownService::class)->topicsForKeywords($siteId, [$keywordId])[$keywordId] ?? null,
            'candidate_topics' => array_values(array_intersect_key($this->topicNames($siteId), array_fill_keys($row['candidates'], true))),
            'survey' => $answer,
            'quarantine' => $quarantine === null ? null : ['reason' => $quarantine->reason, 'source' => (string) $quarantine->source, 'at' => $quarantine->created_at?->toIso8601String()],
            'plans' => $this->reasons->history($siteId, $keywordId),
            'elsewhere' => $elsewhere,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function bucket(array $row): ?string
    {
        return match ($row['stage']) {
            'priority', 'open' => $row['stage'],
            'has_article' => 'article',
            'held' => 'held',
            'repeat' => $row['reason'] === 'same_search' ? 'duplicate' : 'review',
            'near_article' => 'review',
            'filtered' => match ($row['reason']) {
                'existing_article', 'product_page', 'plan_duplicate' => 'article',
                'kf_recheck' => 'review',
                default => null,
            },
            default => null,
        };
    }

    /** @param array<string, mixed> $row */
    private function inTopic(array $row, string $topic): bool
    {
        return match ($topic) {
            'several' => $row['basis'] === 'several_topics',
            'none' => $row['topic_id'] === null && $row['basis'] !== 'several_topics',
            default => $row['topic_id'] === $topic,
        };
    }

    /** @return array<int, array<string, mixed>> keyword id => row */
    private function rows(int $siteId, string $domain): array
    {
        $key = $this->key($siteId);
        if (! isset($this->memo[$key])) {
            $packed = Cache::get($key.':rows');
            $rows = is_string($packed) ? json_decode((string) gzuncompress((string) base64_decode($packed)), true) : null;
            $this->memo[$key] = is_array($rows) ? $rows : $this->build($siteId, $domain)['rows'];
        }

        return $this->memo[$key];
    }

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $memo = [];

    /** @var array<int, string> */
    private array $keys = [];

    /** @var array<int, string> site => time of the latest write its numbers depend on */
    private array $newest = [];

    /**
     * Works out one website and keeps it until something it depends on changes.
     *
     * @return array{summary: array<string, mixed>, rows: array<int, array<string, mixed>>}
     */
    private function build(int $siteId, string $domain): array
    {
        $key = $this->key($siteId);
        $startedAt = now()->subSeconds(2)->toDateTimeString();
        $pool = $this->pool->classify($siteId, $domain);
        $phrases = app(FoundationInventoryQuery::class)->baseQuery($siteId)->toBase()->pluck('keywords.phrase', 'keywords.id')->map(static fn ($p): string => (string) $p)->all();
        $facts = $pool['facts'] + $this->reader->read($siteId, array_diff_key($phrases, $pool['facts']));
        $rows = [];
        $outside = $this->outsidePool($siteId, $phrases);
        $rank = 0;
        $ranked = [];
        foreach ($pool['items'] as $item) {
            $ranked[(int) $item['object_id']] = [$item, $rank++];
        }
        foreach ($phrases as $id => $phrase) {
            $f = $facts[$id];
            [$stage, $reason, $note, $article] = [null, null, null, null];
            if (isset($ranked[$id])) {
                $item = $ranked[$id][0];
                $near = $item['signals']['existing_page'] ?? null;
                $stage = match (true) {
                    $near !== null => 'near_article',
                    ($item['last'] ?? false) === true => 'repeat',
                    $f['in_strategy'] => 'priority',
                    default => 'open',
                };
                $reason = $stage === 'repeat' ? ($item['last_reason'] ?? 'same_search') : ($stage === 'near_article' ? 'near_article' : null);
                $note = $stage === 'repeat' && isset($item['same_as']) ? (string) ($phrases[$item['same_as']] ?? '') : null;
                $article = $near === null ? null : ['id' => (int) $near['article_id'], 'title' => (string) $near['title']];
            } elseif (isset($pool['dropped'][$id])) {
                $d = $pool['dropped'][$id];
                [$stage, $reason, $note, $article] = ['filtered', $d['code'], $d['evidence'], $d['article'] ?? null];
            } else {
                [$stage, $reason, $note, $article] = $outside[$id] ?? ['language', null, null, null];
            }
            $rows[$id] = ['phrase' => $phrase, 'stage' => $stage, 'reason' => $reason, 'note' => $note, 'article' => $article, 'rank' => $ranked[$id][1] ?? null,
                'impressions' => $ranked[$id][0]['signals']['gsc_impressions'] ?? null, 'state' => $f['state'], 'relevance' => $f['relevance'], 'surveyed_version' => $f['surveyed_version'],
                'topic_id' => $f['topic_id'], 'topic_name' => $f['topic_name'], 'basis' => $f['basis'], 'match' => $f['match'], 'candidates' => $f['candidates'], 'group' => $f['group']];
        }
        $summary = $this->summary($siteId, $rows, $pool);
        if (! $pool['read_failed']) { // half an inventory is not kept as the numbers of the website
            // Times are kept by the second: a write in the second of the last one would not show, so that answer is short-lived.
            $ttl = ($this->newest[$siteId] ?? '') >= $startedAt ? 5 : self::TTL;
            Cache::put($key.':rows', base64_encode((string) gzcompress((string) json_encode($rows, JSON_UNESCAPED_UNICODE))), $ttl);
            Cache::put($key.':summary', $summary, $ttl);
            Cache::put(self::VERSION.':last:'.$siteId, $summary, 7 * 86400);
        }
        $this->memo[$key] = $rows;

        return ['summary' => $summary, 'rows' => $rows];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $pool
     * @return array<string, mixed>
     */
    private function summary(int $siteId, array $rows, array $pool): array
    {
        $stages = array_fill_keys(array_keys(self::STAGES), 0);
        $kinds = array_fill_keys(['unusable', 'taken', 'filtered', 'selectable'], 0);
        $reasons = [];
        $states = array_fill_keys(KeywordStrategyReader::STATES, 0);
        $blank = array_fill_keys(self::BUCKETS, 0);
        $active = $this->strategies->active($siteId);
        $topics = [];
        foreach ((array) ($active['body']['directions'] ?? []) as $d) {
            if (($d['status'] ?? 'active') === 'active') {
                $topics[(string) $d['id']] = ['id' => (string) $d['id'], 'name' => (string) ($d['name'] ?? $d['id']), 'content_key' => StrategyDifference::fingerprint($d)] + $blank;
            }
        }
        $unread = 0;
        $rest = ['several' => $blank, 'none' => $blank];
        foreach ($rows as $r) {
            $stages[$r['stage']]++;
            $kinds[self::STAGES[$r['stage']]]++;
            if ($r['stage'] === 'filtered') {
                $reasons[$r['reason']] = ($reasons[$r['reason']] ?? 0) + 1;
            }
            if (self::STAGES[$r['stage']] === 'selectable' || $r['reason'] === 'kf_recheck') {
                $states[$r['state']]++;
            }
            // What a survey of the part that needs one would read (SiteFoundationService::AUDIT_PENDING).
            $unread += in_array($r['state'], [KeywordStrategyReader::RECHECK, KeywordStrategyReader::NOT_SURVEYED], true) && ! in_array($r['stage'], ['quarantine', 'blocked'], true) ? 1 : 0;
            $bucket = self::bucket($r);
            if ($bucket !== null && isset($topics[$r['topic_id'] ?? ''])) {
                $topics[$r['topic_id']][$bucket]++;
            } elseif ($bucket !== null) {
                $rest[$r['basis'] === 'several_topics' ? 'several' : 'none'][$bucket]++;
            }
        }
        arsort($reasons);
        $total = count($rows);
        $usable = $total - $kinds['unusable'];
        $unwritten = $usable - $kinds['taken'];
        $run = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->value('run_ref');

        return [
            'counts' => ['total' => $total, 'usable' => $usable, 'unwritten' => $unwritten, 'selectable' => $kinds['selectable'], 'distinct' => $stages['open'] + $stages['priority'], 'priority' => $stages['priority'],
                'decisions' => $run === null ? 0 : app(SiteFoundationService::class)->openProposalCounts((string) $run)['owner'], 'recheck' => $states[KeywordStrategyReader::RECHECK], 'not_surveyed' => $states[KeywordStrategyReader::NOT_SURVEYED], 'to_survey' => $unread],
            'stages' => $stages, 'filtered' => $reasons, 'states' => $states, 'topics' => array_values($topics), 'without_topic' => $rest,
            'strategy_version' => $active['version'] ?? null, 'read_failed' => $pool['read_failed'], 'truncated' => $pool['truncated'], 'computed_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Why Planning does not even look at a keyword, in the order it leaves them out.
     *
     * @param  array<int, string>  $phrases
     * @return array<int, array{0: string, 1: ?string, 2: ?string, 3: ?array<string, mixed>}>
     */
    private function outsidePool(int $siteId, array $phrases): array
    {
        $db = DB::connection(self::C);
        $scope = app(GrowthScopeService::class);
        $out = [];
        // The last one written wins, so the first reason is read last.
        $tasks = app(ContentProjectKeywordGuard::class)->liveTasks($siteId);
        foreach ($phrases as $id => $phrase) {
            if (isset($tasks[ContentProjectKeywordGuard::key($phrase)])) {
                $out[$id] = ['held', 'open_task', null, null];
            }
        }
        foreach ($db->table('seo_content_plan_items as i')->join('seo_content_plans as p', 'p.id', '=', 'i.plan_id')->where('i.site_id', $siteId)->where('i.object_type', 'keyword')
            ->whereNotNull('i.reservation_key')->get(['i.object_id', 'i.state', 'p.title', 'p.plan_ref']) as $r) {
            $out[(int) $r->object_id] = ['held', $r->state === SeoContentPlanItem::STATE_EXCLUDED ? 'plan_excluded' : 'plan', $r->title ?? $r->plan_ref, null];
        }
        $main = $db->table('keyword_meta as m')->join('articles as a', DB::raw($this->number('m.meta_value')), '=', 'a.id')->where('a.site_id', $siteId)
            ->whereIn('m.meta_key', [KeywordMetaKey::MainArticleId->value, KeywordMetaKey::siteMainArticleId($siteId)])->get(['m.keyword_id', 'a.id', 'a.title']);
        foreach ($main as $r) {
            $out[(int) $r->keyword_id] = ['has_article', null, null, ['id' => (int) $r->id, 'title' => (string) $r->title]];
        }
        foreach ($db->table('keyword_meta')->where('meta_key', KeywordMetaKey::SeoHidden->value)->where('meta_value', '1')->pluck('keyword_id') as $id) {
            $out[(int) $id] = ['hidden', null, null, null];
        }
        foreach ($scope->outdatedKeywordIds($siteId) as $id) {
            $out[$id] = ['outdated', null, null, null];
        }
        foreach ($db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)->get(['object_id', 'reason', 'source']) as $r) {
            $out[(int) $r->object_id] = [$r->source === SeoContentQuarantine::SOURCE_MANAGER_BLOCK ? 'blocked' : 'quarantine', null, $r->reason, null];
        }
        foreach ($scope->caseStudyKeywordIds($siteId) as $id) {
            $out[$id] = ['case_study', null, null, null];
        }

        return $out;
    }

    private function number(string $column): string
    {
        return DB::connection(self::C)->getDriverName() === 'pgsql' ? "CAST(NULLIF(regexp_replace({$column}, '[^0-9]', '', 'g'), '') AS BIGINT)" : "CAST({$column} AS SIGNED)";
    }

    /** Changes with everything the numbers depend on: a write shows at the next read, nothing has to announce it. */
    private function key(int $siteId): string
    {
        if (! isset($this->keys[$siteId])) {
            $db = DB::connection(self::C);
            $mark = function (string $table, string $time, array $where) use ($db, $siteId): string {
                $r = $db->table($table)->where($where)->selectRaw("COUNT(*) as n, MAX(id) as i, MAX({$time}) as t")->first();
                $this->newest[$siteId] = max($this->newest[$siteId] ?? '', (string) $r->t);

                return $r->n.':'.$r->i.':'.$r->t;
            };
            $own = ['site_id' => $siteId];
            $this->keys[$siteId] = 'kwstore:'.$siteId.':'.md5(implode('|', [self::VERSION, PlanningCandidatePoolService::VERSION, now()->toDateString(),
                // Tasks change all day while articles are written; only which keywords they hold matters here.
                md5((string) json_encode(array_keys(app(ContentProjectKeywordGuard::class)->liveTasks($siteId)))),
                $mark('seo_master_strategies', 'updated_at', ['status' => 'active']), $mark('seo_content_plan_items', 'updated_at', $own), $mark('seo_content_quarantines', 'updated_at', $own),
                $mark('seo_foundation_ledger', 'updated_at', $own), $mark('seo_object_assessments', 'updated_at', $own), $mark('articles', 'updated_at', $own + ['deleted_at' => null]),
                $mark('seo_link_maps', 'updated_at', []), $mark('keyword_meta', 'updated_at', []), $mark('seo_topic_keywords', 'updated_at', $own),
                $mark('seo_keyword_range_tags', 'updated_at', $own), $mark('seo_site_foundations', 'updated_at', $own)]));
        }

        return $this->keys[$siteId];
    }

    /** @return array<string, string> topic id => name */
    private function topicNames(int $siteId): array
    {
        return array_column((array) ($this->strategies->active($siteId)['body']['directions'] ?? []), 'name', 'id');
    }

    /** @return array<string, string> knowledge group id => name */
    private function groupNames(int $siteId): array
    {
        try {
            $scope = app(RangeTagService::class)->scopeForSite($siteId);

            return array_column((array) (app(IndustrySkillCatalogService::class)->active($scope['industry_context_key'], $scope['account_owner_id'])['nodes'] ?? []), 'name', 'id');
        } catch (\RuntimeException) {
            return []; // the website has no industry yet: the group is shown without a name
        }
    }
}
