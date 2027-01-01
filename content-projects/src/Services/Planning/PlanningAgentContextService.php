<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract;

/**
 * What the Planning Agent reads, by EFFECTIVE version only (never a draft):
 * Industry Context, approved Market Research (eligible findings only), Website Direction, Master Strategy,
 * Keyword Foundation, GSC snapshot (from the session) and existing content inventory.
 *
 * - cluster(): one aggregate for the whole cluster. Shared sources (Industry Context, Market Research) appear
 *   once per key / snapshot, each site carries version refs and short summaries only.
 * - site(): retrieval for one website, optionally one topic: full strategy directions, Market Research findings
 *   for that site, ranked candidates and inventory. The Agent asks for it per site / topic / task.
 * - context_ref: hash of every version ref. Child plans store the ref they were built from, so the cluster plan
 *   and its child plans provably used the same context.
 * - a layer, or the published articles, that could not be READ stop the whole answer: context_ref would change, and an
 *   approved layer would look as if nobody had approved it. Candidates that could not be read are named in read_errors.
 *
 * Read only.
 */
final class PlanningAgentContextService
{
    public const VERSION = 'planning-agent-context.v1';

    /** Test seam: fn(int $siteId): array{direction?: ?array, strategy?: ?array, foundation?: ?array} (active records). */
    private ?\Closure $sources = null;

    public function withSources(?callable $fn): self
    {
        $this->sources = $fn !== null ? \Closure::fromCallable($fn) : null;

        return $this;
    }

    /** @return array{0: bool, 1: mixed} [overridden, value] */
    private function source(int $siteId, string $key): array
    {
        if ($this->sources === null) {
            return [false, null];
        }
        $all = ($this->sources)($siteId);

        return is_array($all) && array_key_exists($key, $all) ? [true, $all[$key]] : [false, null];
    }

    /**
     * The approved record of one Prepare layer; null when there is none.
     *
     * @return array<string, mixed>|null
     *
     * @throws \RuntimeException when it could not be read: that is never the same as "there is none"
     */
    private function prepared(int $siteId, string $key, string $layer): ?array
    {
        [$overridden, $value] = $this->source($siteId, $key);
        if ($overridden) {
            return is_array($value) ? $value : null;
        }
        $read = app(PrepareLayerReader::class)->layer($siteId, $layer);
        if ($read['status'] === PrepareLayerReader::UNREADABLE) {
            throw self::unreadable($siteId, PrepareAuditService::LAYERS[$layer]['label']);
        }

        return $read['data'];
    }

    private static function unreadable(int $siteId, string $what, ?\Throwable $previous = null): \RuntimeException
    {
        try {
            $domain = Site::query()->whereKey($siteId)->value('domain');
        } catch (\Throwable) {
            $domain = null;
        }

        return new \RuntimeException('Chưa đọc được '.$what.' của website '.($domain ?: '#'.$siteId).'. Đây là lỗi đọc dữ liệu, không phải website thiếu phần này. Bạn thử lại sau ít phút.', 0, $previous);
    }

    /** @param list<int> $siteIds @return array<string, mixed> */
    public function cluster(int $ownerId, array $siteIds): array
    {
        $industries = [];
        $research = [];
        $sites = [];
        foreach ($siteIds as $siteId) {
            $siteId = (int) $siteId;
            $industry = $this->industry($siteId);
            $key = $industry['key'] ?? null;
            if ($key !== null && ! isset($industries[$key])) {
                $industries[$key] = $industry;
            }
            $mr = $this->marketResearch($siteId);
            $snap = $mr['snapshot_ref'] ?? null;
            if ($snap !== null && ! isset($research[$snap])) {
                $research[$snap] = $mr;
            }
            $direction = $this->direction($siteId);
            $strategy = $this->strategy($siteId, false);
            $inventory = $this->inventory($siteId);
            $sites[] = [
                'site_id' => $siteId,
                'versions' => [
                    'industry_context' => $key !== null ? ['key' => $key, 'core_revision_id' => $industry['core_revision_id'] ?? null] : null,
                    'market_research' => $snap !== null ? ['snapshot_ref' => $snap, 'version' => $mr['version'] ?? null, 'content_hash' => $mr['content_hash'] ?? null] : null,
                    'website_direction' => $direction['version_ref'],
                    'master_strategy' => $strategy['version_ref'],
                    'keyword_foundation' => $this->foundation($siteId),
                    // Content inventory state: a new or removed article changes the context the Agent worked on.
                    // Reservations made by Planning itself are left out: only the published inventory counts.
                    'inventory' => self::inventoryRef($inventory['published_articles'] ?? null),
                ],
                'website_direction' => $direction['summary'],
                'master_strategy' => $strategy['summary'],
                'inventory' => $inventory,
                'missing' => array_values(array_filter([
                    $key === null ? 'industry_context' : null,
                    $direction['version_ref'] === null ? 'website_direction' : null,
                    $strategy['version_ref'] === null ? 'master_strategy' : null,
                    $snap === null ? 'market_research' : null,
                ])),
            ];
        }
        $refs = array_map(static fn (array $s): array => $s['versions'], $sites);

        return [
            'version' => self::VERSION,
            'context_ref' => self::ref($refs),
            'basis_ref' => self::basisRef($refs),
            'industry_contexts' => array_values($industries),
            'market_research' => array_values($research),
            'market_research_rules' => class_exists(MarketResearchContract::class) ? MarketResearchContract::consumerRules() : null,
            'sites' => $sites,
            'retrieval' => [
                'tool' => 'planning_context',
                'params' => ['site_id' => 'one website of this plan', 'topic' => 'optional topic / direction words'],
                'returns' => 'full Website Direction, Master Strategy directions, Market Research findings for that website, Keyword Foundation, ranked candidates with signals, content inventory (articles matching the topic) and the refs to cite',
            ],
        ];
    }

    /**
     * Retrieval for one website (and optionally one topic). Candidates come from the same ranked pool Planning uses.
     *
     * @return array<string, mixed>
     */
    public function site(int $siteId, ?string $topic = null, ?string $domain = null, int $limit = 40): array
    {
        $topicFold = $topic !== null ? PlanningCandidatePoolService::fold($topic) : '';
        $strategy = $this->strategy($siteId, true);
        $mr = $this->marketResearch($siteId, true);
        if ($topicFold !== '' && isset($mr['findings'])) {
            $mr['findings'] = $this->filterFindings($mr['findings'], $topicFold);
        }
        $pools = [];
        $readErrors = [];
        foreach (['new', 'rewrite'] as $kind) {
            try {
                $pool = app(PlanningCandidatePoolService::class)->pool($siteId, $kind, $domain);
            } catch (\Throwable $e) {
                Log::warning('planning.agent_context.pool_failed', ['site_id' => $siteId, 'kind' => $kind, 'error' => $e->getMessage()]);
                $pools[$kind] = ['available' => false, 'status' => PrepareLayerReader::UNREADABLE, 'reason' => 'read_failed'];
                $readErrors[] = 'candidates.'.$kind;

                continue;
            }
            if ($pool['read_failed'] ?? false) {
                $readErrors[] = 'candidates.'.$kind; // some of them are there, the counts below are too low
            }
            $items = $pool['items'];
            $byType = PlanningCandidatePoolService::typeEvidence($items);
            if ($topicFold !== '') {
                $items = array_values(array_filter($items, static function (array $i) use ($topicFold): bool {
                    $text = ' '.PlanningCandidatePoolService::fold(($i['phrase'] ?? '').' '.($i['title'] ?? '').' '.($i['topic'] ?? '').' '.($i['signals']['strategy_match']['name'] ?? '')).' ';
                    foreach (explode(' ', $topicFold) as $t) {
                        if (strlen($t) >= 3 && ! str_contains($text, ' '.$t.' ')) {
                            return false;
                        }
                    }

                    return true;
                }));
            }
            $pools[$kind] = [
                'eligible' => $pool['eligible'],
                'scanned' => $pool['scanned'],
                'excluded' => $pool['excluded'],
                'signals' => $pool['signals'],
                // Basis of the content mix: articles and product pages this website can really write or improve.
                'by_content_type' => $byType,
                'matching_topic' => $topicFold !== '' ? count($items) : null,
                'top' => array_map(static fn (array $i): array => array_filter([
                    'ref' => $i['ref'],
                    'phrase' => $i['phrase'] ?? null,
                    'title' => $i['title'] ?? null,
                    'topic' => $i['topic'] ?? null,
                    'content_type' => $i['content_type'] ?? null,
                    'score' => $i['score'],
                    'why' => $i['signals']['why'] ?? [],
                    'search_volume' => $i['search_volume'] ?? null,
                    'seo_score' => $i['seo_score'] ?? null,
                ], static fn ($v): bool => $v !== null), array_slice($items, 0, max(1, min(100, $limit)))),
            ];
        }

        $direction = $this->direction($siteId, true);
        $foundation = $this->foundation($siteId);
        $inventory = $this->inventory($siteId);
        $matching = $topicFold !== '' ? $this->matchingArticles($siteId, $topicFold) : null;
        if ($matching !== null) {
            $inventory['matching_articles'] = $matching;
        }
        $cite = self::citeRefs($siteId, $direction, $strategy, $foundation, $matching, $mr);

        return [
            'version' => self::VERSION,
            'site_id' => $siteId,
            'topic' => $topic,
            'prepare_complete' => $cite['website_direction'] !== null && $cite['master_strategy'] !== null && $cite['keyword_foundation'] !== null,
            'market_research_approved' => $cite['market_research'] !== null,
            'website_direction' => $direction,
            'master_strategy' => $strategy,
            'market_research' => $mr,
            'keyword_foundation' => $foundation,
            'inventory' => $inventory,
            'candidates' => $pools,
            // Read in part or not at all: a low or missing number there says nothing about the website.
            'read_errors' => $readErrors,
            // Refs the Agent cites as basis (duplicate assessment). The backend accepts only refs it returned here.
            'cite' => $cite,
        ];
    }

    /**
     * Citable refs of one retrieval: wd:<site>:<version>, ms:<site>:<version>[:dir:<id>], kf:<site>:<run_ref>,
     * inv:<site>:a<article id> for each published article matching the topic, inv:<site>:none when none matches.
     *
     * @param  array<string, mixed>  $direction
     * @param  array<string, mixed>  $strategy
     * @param  array<string, mixed>|null  $foundation
     * @param  list<array<string, mixed>>|null  $matching
     * @return array{website_direction: ?string, master_strategy: ?string, master_strategy_directions: list<string>, keyword_foundation: ?string, inventory: list<string>, all: list<string>}
     */
    public static function citeRefs(int $siteId, array $direction, array $strategy, ?array $foundation, ?array $matching, array $marketResearch = []): array
    {
        // Approved Market Research snapshot of this website: mr:<site>:<snapshot_ref>.
        $mr = is_string($marketResearch['snapshot_ref'] ?? null) && $marketResearch['snapshot_ref'] !== '' && ($marketResearch['approved_at'] ?? null) !== null
            ? 'mr:'.$siteId.':'.$marketResearch['snapshot_ref'] : null;
        $wd = ($direction['available'] ?? true) !== false && ($direction['version'] ?? null) !== null ? 'wd:'.$siteId.':'.$direction['version'] : null;
        $msVersion = ($strategy['available'] ?? true) !== false ? ($strategy['version'] ?? null) : null;
        $ms = $msVersion !== null ? 'ms:'.$siteId.':'.$msVersion : null;
        $dirs = [];
        if ($ms !== null) {
            foreach ((array) ($strategy['directions'] ?? []) as $d) {
                if (is_array($d) && is_scalar($d['id'] ?? null) && (string) $d['id'] !== '') {
                    $dirs[] = $ms.':dir:'.$d['id'];
                }
            }
        }
        $kf = is_array($foundation) && ($foundation['unlocked'] ?? false) === true && is_string($foundation['run_ref'] ?? null) && $foundation['run_ref'] !== ''
            ? 'kf:'.$siteId.':'.$foundation['run_ref'] : null;
        $inv = [];
        if ($matching !== null) {
            foreach ($matching as $a) {
                $inv[] = 'inv:'.$siteId.':a'.(int) $a['id'];
            }
            if ($inv === []) {
                $inv[] = 'inv:'.$siteId.':none';
            }
        }

        return [
            'website_direction' => $wd,
            'master_strategy' => $ms,
            'master_strategy_directions' => $dirs,
            'keyword_foundation' => $kf,
            'inventory' => $inv,
            'market_research' => $mr,
            'all' => array_values(array_filter(array_merge([$wd, $ms, $kf, $mr], $dirs, $inv))),
        ];
    }

    /** Source of a cite ref (website_direction / master_strategy / keyword_foundation / inventory) and its site, or null. */
    public static function citeSource(string $ref): ?array
    {
        if (preg_match('/^(wd|ms|kf|inv|mr|gsc):([1-9]\d*):/', $ref, $m) !== 1) {
            return null;
        }
        $source = ['wd' => 'website_direction', 'ms' => 'master_strategy', 'kf' => 'keyword_foundation', 'inv' => 'inventory', 'mr' => 'market_research', 'gsc' => 'gsc'][$m[1]];
        if ($source === 'master_strategy' && preg_match('/^ms:[1-9]\d*:[^:]+:dir:.+$/', $ref) === 1) {
            $source = 'master_strategy_topic';
        }

        return ['source' => $source, 'site_id' => (int) $m[2]];
    }

    /**
     * Published articles of the website whose title holds every topic word (3+ letters), newest first.
     *
     * @return list<array{id: int, title: string, ref: string}>
     */
    private function matchingArticles(int $siteId, string $topicFold, int $limit = 20): array
    {
        $words = array_values(array_filter(explode(' ', $topicFold), static fn (string $w): bool => strlen($w) >= 3));
        if ($words === []) {
            return [];
        }
        try {
            $rows = DB::connection('omi_seo_ai')->table('articles')->where('site_id', $siteId)
                ->whereIn('status', SeoArticle::PUBLISHED_STATUSES)->orderByDesc('id')->limit(20000)->get(['id', 'title']);
        } catch (\Throwable $e) {
            throw $this->inventoryUnreadable($siteId, $e);
        }
        $out = [];
        foreach ($rows as $row) {
            $title = ' '.PlanningCandidatePoolService::fold((string) $row->title).' ';
            foreach ($words as $w) {
                if (! str_contains($title, ' '.$w.' ')) {
                    continue 2;
                }
            }
            $out[] = ['id' => (int) $row->id, 'title' => (string) $row->title, 'ref' => 'inv:'.$siteId.':a'.(int) $row->id];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Versions the plan rests on, without the content inventory. Publishing an article, or rewriting one of the plan
     * itself, changes the number of published articles but not the research, direction, strategy or keywords.
     *
     * @param  list<array<string, mixed>>  $versions
     */
    public static function basisRef(array $versions): string
    {
        return self::ref(array_map(static fn (array $v): array => array_diff_key($v, ['inventory' => true]), $versions));
    }

    /** context_ref as it would be with other published-article counts (site id => difference). */
    public static function refWithInventory(array $sites, array $difference): string
    {
        return self::ref(array_map(static function (array $s) use ($difference): array {
            $count = $s['inventory']['published_articles'] ?? null;
            $by = (int) ($difference[(int) $s['site_id']] ?? 0);

            return $count === null || $by === 0 ? $s['versions'] : array_replace($s['versions'], ['inventory' => self::inventoryRef((int) $count + $by)]);
        }, $sites));
    }

    private static function inventoryRef(?int $published): string
    {
        return substr(sha1((string) json_encode($published)), 0, 12);
    }

    /** @param array<int|string, mixed> $refs */
    public static function ref(array $refs): string
    {
        return 'ctx_'.substr(hash('sha256', (string) json_encode($refs, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** @return array<string, mixed> */
    private function industry(int $siteId): array
    {
        $p = $this->prepared($siteId, 'industry', 'industry_context');
        if (($p['available'] ?? false) !== true) {
            return [];
        }

        return [
            'key' => $p['industry_context_key'] ?? null,
            'name' => $p['name'] ?? null,
            'core_revision_id' => $p['core_revision_id'] ?? null,
            'core' => $p['core'] ?? null,
        ];
    }

    /** @return array<string, mixed> eligible findings only (compactContent analysis consumer) */
    private function marketResearch(int $siteId, bool $full = false): array
    {
        $mr = $this->prepared($siteId, 'market_research', 'market_research');
        if ($mr === null || ($mr['available'] ?? true) !== true) {
            return $full ? ['available' => false, 'reason' => $mr['reason'] ?? null] : [];
        }
        $findings = [];
        // compactContent (analysis consumer) already keeps only active verified_fact / inference / assumption findings;
        // missing_evidence lives in evidence_gaps and withdrawn findings are gone.
        $eligible = (array) ($mr['analytical_input']['claim_types'] ?? ['verified_fact', 'inference', 'assumption']);
        foreach ((array) ($mr['sections'] ?? []) as $section => $data) {
            foreach ((array) ($data['findings'] ?? []) as $row) {
                if (! is_array($row) || ! in_array($row['claim_type'] ?? null, $eligible, true)) {
                    continue;
                }
                $siteIds = array_map('intval', (array) ($row['site_ids'] ?? []));
                if ($full && $siteIds !== [] && ! in_array($siteId, $siteIds, true)) {
                    continue;
                }
                $findings[] = [
                    'ref' => $section.'/'.(string) ($row['key'] ?? ''),
                    'statement' => $row['statement'] ?? null,
                    'classification' => $row['claim_type'] ?? null,
                    'confidence' => $row['confidence'] ?? null,
                    'source_refs' => $row['evidence_refs'] ?? [],
                    'site_ids' => $siteIds,
                ];
            }
        }
        $out = [
            'snapshot_ref' => $mr['snapshot_ref'] ?? null,
            'version' => $mr['version'] ?? null,
            'content_hash' => $mr['content_hash'] ?? null,
            'approved_at' => $mr['approved_at'] ?? null,
            'readiness' => isset($mr['readiness']) ? ['ready' => $mr['readiness']['ready'] ?? null, 'state' => $mr['readiness']['state'] ?? null] : null,
            'findings_count' => count($findings),
            'evidence_gaps_count' => count((array) ($mr['evidence_gaps']['items'] ?? [])),
        ];
        if ($full) {
            $out['findings'] = $findings;
            $out['sources'] = array_map(static fn ($s): array => ['ref' => $s['ref'] ?? null, 'source_type' => $s['source_type'] ?? null, 'title' => $s['title'] ?? null, 'url' => $s['url'] ?? null], (array) ($mr['sources'] ?? []));
            $out['usage_rules'] = $mr['usage_rules'] ?? null;
        } else {
            $out['findings'] = array_slice($findings, 0, 40);
            $out['sources'] = array_map(static fn ($s): array => ['ref' => $s['ref'] ?? null, 'source_type' => $s['source_type'] ?? null, 'title' => $s['title'] ?? null], array_slice((array) ($mr['sources'] ?? []), 0, 40));
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $findings @return list<array<string, mixed>> */
    private function filterFindings(array $findings, string $topicFold): array
    {
        $words = array_values(array_filter(explode(' ', $topicFold), static fn (string $w): bool => strlen($w) >= 3));
        if ($words === []) {
            return $findings;
        }

        return array_values(array_filter($findings, static function (array $f) use ($words): bool {
            $text = ' '.PlanningCandidatePoolService::fold((string) ($f['statement'] ?? '')).' ';
            foreach ($words as $w) {
                if (str_contains($text, ' '.$w.' ')) {
                    return true;
                }
            }

            return false;
        }));
    }

    /** @return array{version_ref: ?array<string, mixed>, summary: ?array<string, mixed>}|array<string, mixed> */
    private function direction(int $siteId, bool $full = false): array
    {
        $active = $this->prepared($siteId, 'direction', 'website_direction');
        if ($active === null) {
            return $full ? ['available' => false] : ['version_ref' => null, 'summary' => null];
        }
        $text = (string) ($active['direction'] ?? '');
        $summary = [
            'version' => $active['version'] ?? null,
            'confirmed_at' => $active['confirmed_at'] ?? null,
            'direction' => mb_substr($text, 0, $full ? 3000 : 400),
            'period_priorities' => array_slice((array) ($active['period_priorities'] ?? []), 0, 5),
        ];
        if ($full) {
            return $summary + ['criteria' => $active['criteria'] ?? [], 'depends_on_gaps' => $active['depends_on_gaps'] ?? []];
        }

        return ['version_ref' => ['version' => $active['version'] ?? null, 'confirmed_at' => $active['confirmed_at'] ?? null], 'summary' => $summary];
    }

    /** @return array<string, mixed> */
    private function strategy(int $siteId, bool $full): array
    {
        $active = $this->prepared($siteId, 'strategy', 'master_strategy');
        if ($active === null) {
            return $full ? ['available' => false] : ['version_ref' => null, 'summary' => null];
        }
        $body = (array) ($active['body'] ?? []);
        $dirs = array_values(array_filter((array) ($body['directions'] ?? []), static fn ($d): bool => is_array($d) && ($d['status'] ?? 'active') === 'active'));
        if ($full) {
            return [
                'version' => $active['version'] ?? null,
                'approved_at' => $active['approved_at'] ?? null,
                'new_article_ratio' => $active['new_article_ratio'] ?? null,
                'goals' => mb_substr((string) ($body['goals'] ?? ''), 0, 1000),
                'audiences' => mb_substr((string) ($body['audiences'] ?? ''), 0, 800),
                'products_services' => mb_substr((string) ($body['products_services'] ?? ''), 0, 800),
                'content_scope' => mb_substr((string) ($body['content_scope'] ?? ''), 0, 800),
                'restrictions' => mb_substr((string) ($body['restrictions'] ?? ''), 0, 800),
                'core_topics' => array_slice((array) ($body['core_topics'] ?? []), 0, 30),
                'support_topics' => array_slice((array) ($body['support_topics'] ?? []), 0, 30),
                'directions' => array_map(static fn (array $d): array => [
                    'id' => $d['id'] ?? null, 'name' => $d['name'] ?? null, 'goal' => $d['goal'] ?? null, 'audience' => $d['audience'] ?? null,
                    'content_scope' => $d['content_scope'] ?? null, 'limits' => $d['limits'] ?? null, 'focus' => $d['focus'] ?? null,
                    'keywords_hint' => array_slice((array) ($d['keywords_hint'] ?? []), 0, 40), 'supports_product' => $d['supports_product'] ?? null,
                ], $dirs),
            ];
        }

        return [
            'version_ref' => ['version' => $active['version'] ?? null, 'approved_at' => $active['approved_at'] ?? null],
            'summary' => [
                'focus' => mb_substr((string) ($body['focus'] ?? ''), 0, 300),
                'core_topics' => array_slice((array) ($body['core_topics'] ?? []), 0, 12),
                'directions' => array_map(static fn (array $d): array => ['id' => $d['id'] ?? null, 'name' => $d['name'] ?? null, 'audience' => isset($d['audience']) ? mb_substr((string) $d['audience'], 0, 160) : null], array_slice($dirs, 0, 20)),
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function foundation(int $siteId): ?array
    {
        $s = $this->prepared($siteId, 'foundation', 'keyword_foundation');
        if ($s === null) {
            return null;
        }

        return [
            'unlocked' => (bool) ($s['unlocked'] ?? false),
            'run_ref' => $s['run_ref'] ?? null,
            'verified_at' => $s['verified_at'] ?? null,
            'unlocked_at' => $s['unlocked_at'] ?? null,
            'methodology_version' => $s['methodology_version'] ?? null,
        ];
    }

    /** @return array<string, mixed> existing content inventory counts (published articles; reserved / in work plan items) */
    private function inventory(int $siteId): array
    {
        try {
            $db = DB::connection('omi_seo_ai');
            $published = $db->table('articles')->where('site_id', $siteId)->whereIn('status', SeoArticle::PUBLISHED_STATUSES)->count();
            $reserved = $db->table('seo_content_plan_items')->where('site_id', $siteId)->whereNotNull('reservation_key')->count();

            return ['published_articles' => $published, 'reserved_plan_items' => $reserved];
        } catch (\Throwable $e) {
            throw $this->inventoryUnreadable($siteId, $e);
        }
    }

    private function inventoryUnreadable(int $siteId, \Throwable $e): \RuntimeException
    {
        Log::warning('planning.agent_context.inventory_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

        return self::unreadable($siteId, 'danh sách bài đã đăng', $e);
    }
}
