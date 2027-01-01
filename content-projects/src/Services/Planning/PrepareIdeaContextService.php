<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContext;
use Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStrategyReader;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract;

/**
 * The approved Prepare of one website, cut down to what helps to write the Ideas of some plan items, and what is kept
 * with an Idea about it. Read only; every layer comes from {@see PrepareLayerReader}, nothing is researched again.
 *
 * - forItems(): what the Agent gets, with the refs it may cite and a basis_ref (null when a layer could not be read).
 * - provenance(): what the server keeps when the Ideas come back. The Agent's refs are checked against the layers in
 *   effect here, so a client can neither invent a source nor a version.
 */
final class PrepareIdeaContextService
{
    public const VERSION = 'prepare-idea-context.v1';

    /** Size of one answer. Topics beyond `topics_full` keep their name only. `facts` = all a business can have: a cut could drop a “never write”. */
    public const LIMITS = ['items' => 50, 'topics_full' => 12, 'topics' => 30, 'findings' => 30, 'findings_per_item' => 5, 'facts' => 120, 'sources_per_idea' => 8, 'direction_chars' => 2400, 'text_chars' => 300];

    public function __construct(
        private readonly PrepareLayerReader $layers,
        private readonly PlanningContentService $plans,
        private readonly PlanningCandidatePoolService $pool,
        private readonly PlanItemContext $place,
    ) {}

    /**
     * @param  list<int>  $siteIds  websites of the connection
     * @param  array<string, mixed>  $input  plan_ref, site_id, refs[]
     * @return array<string, mixed>
     */
    public function forItems(int $ownerId, array $siteIds, array $input): array
    {
        $siteId = is_numeric($input['site_id'] ?? null) ? (int) $input['site_id'] : 0;
        if (! in_array($siteId, $siteIds, true)) {
            throw new \InvalidArgumentException('Website ngoài phạm vi.');
        }
        $plan = $this->plans->requirePlan($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds);
        $refs = array_values(array_unique(array_map('strval', array_filter((array) ($input['refs'] ?? []), 'is_scalar'))));
        if ($refs === [] || count($refs) > self::LIMITS['items']) {
            throw new \InvalidArgumentException('Chọn từ 1 đến '.self::LIMITS['items'].' mục của kế hoạch.');
        }
        $items = [];
        foreach ($plan->items()->where('site_id', $siteId)->orderBy('id')->get() as $item) {
            if (in_array($item->ref(), $refs, true)) {
                $items[$item->ref()] = $item;
            }
        }
        if (count($items) !== count($refs)) {
            throw new \InvalidArgumentException('Có mục không thuộc website này trong kế hoạch.');
        }

        $read = $this->read($siteId);
        $matches = $this->topicsOf($siteId, $items, $read);
        $out = [];
        foreach ($items as $ref => $item) {
            $match = $matches[$ref] ?? null;
            $out[$ref] = [
                'topic' => $match !== null ? $read['topics'][$match['id']]['name'] : null,
                'topic_ref' => $match !== null ? $read['topics'][$match['id']]['ref'] : null,
                'topic_by' => $match['by'] ?? null,
                'findings' => self::closest($item, $read['findings']),
                'keyword_foundation' => $this->placeOf($item, $read),
            ];
        }
        $missing = $read['missing'];
        $layers = $this->compact($read, array_values(array_filter(array_column($out, 'topic_ref'))), array_merge([], ...array_values(array_column($out, 'findings'))));

        return [
            'version' => self::VERSION,
            'plan_ref' => (string) $plan->plan_ref,
            'site_id' => $siteId,
            'layers' => $layers,
            'items' => $out,
            'cite' => self::citable($layers),
            'basis_ref' => $read['read_errors'] === [] ? $read['basis_ref'] : null,
            'missing' => $missing,
            'read_errors' => array_values(array_unique($read['read_errors'])),
            'limits' => self::LIMITS,
        ];
    }

    /**
     * The approved Prepare of one website for somebody looking for new Ideas (AG-02 P11): the same layers, refs and
     * basis_ref as forItems(), without plan items to cut them down to.
     *
     * @param  list<int>  $siteIds  websites of the connection
     * @return array<string, mixed>
     */
    public function forSite(array $siteIds, int $siteId): array
    {
        if (! in_array($siteId, $siteIds, true)) {
            throw new \InvalidArgumentException('Website ngoài phạm vi.');
        }
        $read = $this->read($siteId);
        $layers = $this->compact($read, array_slice(array_column($read['topics'], 'ref'), 0, self::LIMITS['topics']), []);

        return [
            'version' => self::VERSION, 'site_id' => $siteId, 'layers' => $layers, 'cite' => self::citable($layers), 'basis_ref' => $read['read_errors'] === [] ? $read['basis_ref'] : null,
            'missing' => $read['missing'], 'read_errors' => array_values(array_unique($read['read_errors'])), 'limits' => self::LIMITS,
        ];
    }

    /**
     * The cited refs that are approved right now, with their names. Anything else the Agent cites is left out.
     *
     * @param  array<string, list<string>>  $cited  key => refs
     * @return array{state: string, basis_ref: ?string, missing: list<string>, items: array<string, list<array{ref: string, label: string}>>}
     */
    public function sourcesOf(int $siteId, ?string $claimed, array $cited): array
    {
        $read = $this->read($siteId);
        $labels = $read['read_errors'] === [] ? self::labels($read) : [];

        return [
            'state' => match (true) {
                $read['read_errors'] !== [] => PlanItemContext::PREPARE_UNREADABLE,
                $claimed === null => 'not_given',
                $claimed === $read['basis_ref'] => PlanItemContext::PREPARE_CURRENT,
                default => PlanItemContext::PREPARE_CHANGED,
            },
            'basis_ref' => $read['basis_ref'],
            'missing' => array_values(array_unique($read['missing'])),
            'items' => array_map(static fn (array $refs): array => array_values(array_map(static fn (string $r): array => ['ref' => $r, 'label' => $labels[$r]], array_filter($refs, static fn (string $r): bool => isset($labels[$r])))), $cited),
        ];
    }

    /**
     * What is kept with each Idea. The Agent worked on `$claimed`; only when that is still the Prepare in effect are
     * the versions of now the versions it used. Otherwise the Idea is kept and the version is said to be unknown.
     *
     * @param  array<string, array{item: SeoContentPlanItem, sources: mixed}>  $ideas  item ref => item and the refs the Agent cited
     * @return array{state: string, items: array<string, array<string, mixed>>}
     */
    public function provenance(int $siteId, ?string $claimed, array $ideas): array
    {
        $read = $this->read($siteId);
        $matches = $read['read_errors'] === [] && $claimed === $read['basis_ref'] ? $this->topicsOf($siteId, array_map(static fn (array $i): SeoContentPlanItem => $i['item'], $ideas), $read) : [];
        // Checked after the topics: matching them reads the Keyword Foundation too.
        $state = $read['read_errors'] !== [] ? PlanItemContext::PREPARE_UNREADABLE : ($claimed === $read['basis_ref'] ? PlanItemContext::PREPARE_CURRENT : PlanItemContext::PREPARE_CHANGED);
        $current = $state === PlanItemContext::PREPARE_CURRENT;
        $labels = $state === PlanItemContext::PREPARE_UNREADABLE ? [] : self::labels($read);
        $refs = $current ? array_filter(array_map(static fn (array $l): ?string => $l['ref'], $read['layers'])) : [];
        $out = [];
        foreach ($ideas as $ref => $idea) {
            $sources = [];
            foreach (is_array($idea['sources']) ? $idea['sources'] : [] as $source) {
                if (is_string($source) && isset($labels[$source]) && count($sources) < self::LIMITS['sources_per_idea']) {
                    $sources[$source] = ['ref' => $source, 'label' => $labels[$source]];
                }
            }
            $topic = $current && isset($matches[$ref]) ? $read['topics'][$matches[$ref]['id']] : null;
            $out[$ref] = [
                'state' => $state,
                'basis_ref' => $current ? $read['basis_ref'] : null,
                'refs' => $refs,
                'missing' => $current ? $read['missing'] : [],
                'topic' => $topic !== null ? ['ref' => $topic['ref'], 'name' => $topic['name'], 'audience' => $topic['audience'], 'limits' => $topic['limits']] : null,
                'sources' => array_values($sources),
                'at' => now()->toIso8601String(),
            ];
        }

        return ['state' => $state, 'items' => $out];
    }

    /**
     * Everything of the approved layers an Idea can use, not yet cut to size.
     *
     * @return array{layers: array<string, array<string, mixed>>, missing: list<string>, read_errors: list<string>, basis_ref: ?string, topics: array<string, array<string, mixed>>, findings: array<string, array<string, mixed>>, facts: array<string, array<string, mixed>>}
     */
    private function read(int $siteId): array
    {
        $read = $this->layers->site($siteId);
        $ok = static fn (string $layer): ?array => $read['layers'][$layer]['status'] === PrepareLayerReader::OK ? $read['layers'][$layer] : null;

        $topics = [];
        $strategy = $ok('master_strategy');
        foreach ((array) ($strategy['data']['body']['directions'] ?? []) as $d) {
            if (! is_array($d) || ! is_string($d['id'] ?? null) || $d['id'] === '' || ($d['status'] ?? 'active') !== 'active') {
                continue; // a paused topic is not approved for new articles
            }
            $topics[$d['id']] = [
                'ref' => $strategy['ref'].':dir:'.$d['id'], 'name' => self::text($d['name'] ?? '') ?? $d['id'], 'goal' => self::text($d['goal'] ?? ''), 'audience' => self::text($d['audience'] ?? ''),
                'content_scope' => self::text($d['content_scope'] ?? ''), 'limits' => self::text($d['limits'] ?? ''), 'focus' => self::text($d['focus'] ?? ''),
                'keywords_hint' => array_slice(array_values(array_filter(array_map(static fn ($h): ?string => self::text($h, 80), (array) ($d['keywords_hint'] ?? [])))), 0, 12),
            ];
        }

        $findings = [];
        $research = $ok('market_research');
        foreach ((array) ($research['data']['sections'] ?? []) as $section => $data) {
            foreach ((array) ($data['findings'] ?? []) as $f) {
                $of = array_map('intval', (array) ($f['site_ids'] ?? []));
                $statement = self::text($f['statement'] ?? '', 400);
                if ($statement === null || ($f['key'] ?? '') === '' || ! in_array($f['claim_type'] ?? null, MarketResearchContract::ANALYTICAL_CLAIM_TYPES, true) || ($of !== [] && ! in_array($siteId, $of, true))) {
                    continue;
                }
                $ref = $research['ref'].':'.$section.'/'.$f['key'];
                $findings[$ref] = ['ref' => $ref, 'section' => (string) ($data['label'] ?? MarketResearchContract::SECTIONS[$section] ?? $section), 'statement' => $statement,
                    'classification' => $f['claim_type'], 'confidence' => $f['confidence'] ?? null, 'about' => $of === [] ? 'market' : 'website'];
            }
        }

        $facts = [];
        $business = $ok('business_facts');
        foreach ((array) ($business['data']['facts'] ?? []) as $n => $f) {
            $kind = is_array($f) && ($f['status'] ?? null) === 'confirmed' ? (BusinessFacts::KINDS[$f['kind'] ?? ''] ?? null) : null;
            if ($kind !== null && ($value = self::text($f['value'] ?? '')) !== null) {
                $ref = $business['ref'].':'.($f['id'] ?? $n);
                $facts[$ref] = array_filter(['ref' => $ref, 'name' => $kind['label'], 'value' => $value, 'only_when' => self::text($f['condition'] ?? '')], static fn ($v): bool => $v !== null);
            }
        }
        if ($business !== null && $facts === []) {
            // A business was chosen but nobody confirmed a value: for a writer that is the same as no facts.
            $read['layers']['business_facts'] = ['status' => PrepareLayerReader::MISSING, 'reason' => 'none_confirmed'] + $business;
            $read['missing'][] = 'business_facts';
        }

        return $read + ['topics' => $topics, 'findings' => $findings, 'facts' => $facts];
    }

    /**
     * The approved topic of each item: the one the plan was made with, else what the keyword store or the candidate
     * pool says now. No matching rule of its own.
     *
     * @param  array<string, SeoContentPlanItem>  $items
     * @param  array<string, mixed>  $read  gets a read error when the matching could not be read
     * @return array<string, array{id: string, by: string}> item ref => topic
     */
    private function topicsOf(int $siteId, array $items, array &$read): array
    {
        if ($read['topics'] === []) {
            return [];
        }
        $out = [];
        $phrases = [];
        $pages = [];
        foreach ($items as $ref => $item) {
            $original = $item->original ?? [];
            $id = $original['signals']['strategy_match']['direction_id'] ?? null;
            if (is_string($id) && isset($read['topics'][$id])) {
                $out[$ref] = ['id' => $id, 'by' => 'plan'];
            } elseif ($item->object_type === 'keyword') {
                $phrases[(int) $item->object_id] = trim((string) ($original['phrase'] ?? $item->proposal['primary_keyword'] ?? ''));
            } else {
                $pages[$ref] = ['object_id' => (int) $item->object_id, 'title' => (string) ($original['title'] ?? $item->proposal['title'] ?? '')] + $original;
            }
        }
        try {
            foreach (array_filter($phrases) !== [] ? app(KeywordStrategyReader::class)->read($siteId, array_filter($phrases)) : [] as $keywordId => $fact) {
                if (is_string($fact['topic_id'] ?? null) && isset($read['topics'][$fact['topic_id']])) {
                    $out['keyword:'.$keywordId] = ['id' => $fact['topic_id'], 'by' => 'keyword_foundation'];
                }
            }
        } catch (\Throwable $e) {
            $this->unreadable($read, 'keyword_foundation', $siteId, $e);
        }
        try {
            $strategy = $pages !== [] ? $this->pool->strategyFrom($read['layers']['master_strategy']['data']) : [];
            foreach ($pages as $ref => $row) {
                $id = $this->pool->rank($siteId, 'rewrite', [$row], ['strategy' => $strategy])['items'][0]['signals']['strategy_match']['direction_id'] ?? null;
                if (is_string($id) && isset($read['topics'][$id])) {
                    $out[$ref] = ['id' => $id, 'by' => 'strategy_words'];
                }
            }
        } catch (\Throwable $e) {
            $this->unreadable($read, 'master_strategy', $siteId, $e);
        }

        return $out;
    }

    /** @param array<string, mixed> $read @return array{topic: ?string, skill: ?string, tags: list<string>}|null */
    private function placeOf(SeoContentPlanItem $item, array &$read): ?array
    {
        if ($read['layers']['keyword_foundation']['status'] !== PrepareLayerReader::OK) {
            return null;
        }
        try {
            $place = $this->place->forItem($item);
        } catch (\Throwable $e) {
            $this->unreadable($read, 'keyword_foundation', (int) $item->site_id, $e);

            return null;
        }

        return ['topic' => $place['topic']['name'] ?? null, 'skill' => $place['skill']['name'] ?? null, 'tags' => array_slice($place['tags'], 0, 8)];
    }

    /** @param array<string, mixed> $read */
    private function unreadable(array &$read, string $layer, int $siteId, \Throwable $e): void
    {
        Log::warning('planning.idea_context.read_failed', ['site_id' => $siteId, 'layer' => $layer, 'error' => $e->getMessage()]);
        $read['read_errors'][] = $layer;
        $read['missing'] = array_values(array_diff($read['missing'], [$layer]));
        $read['layers'][$layer] = ['status' => PrepareLayerReader::UNREADABLE, 'ref' => null, 'error' => 'Chưa đọc được dữ liệu này.'] + $read['layers'][$layer];
    }

    /**
     * Findings that share words with the item, most shared words first: the word rule planning_context uses for a topic.
     *
     * @param  array<string, array<string, mixed>>  $findings
     * @return list<string>
     */
    private static function closest(SeoContentPlanItem $item, array $findings): array
    {
        $original = $item->original ?? [];
        $text = (string) ($original['phrase'] ?? $original['focus_keyword'] ?? '') ?: (string) ($original['title'] ?? $item->proposal['title'] ?? '');
        $words = array_unique(array_filter(explode(' ', PlanningCandidatePoolService::fold($text)), static fn (string $w): bool => strlen($w) >= 3));
        $shared = [];
        foreach ($findings as $ref => $f) {
            $n = count(array_intersect($words, explode(' ', PlanningCandidatePoolService::fold($f['statement']))));
            if ($n > 0) {
                $shared[$ref] = $n;
            }
        }
        arsort($shared); // stable: equal counts keep the order of the report

        return array_map('strval', array_keys(array_slice($shared, 0, self::LIMITS['findings_per_item'], true)));
    }

    /**
     * The layers as the Agent gets them: what the items need first, then the rest while there is room.
     *
     * @param  array<string, mixed>  $read
     * @param  list<string>  $topicRefs
     * @param  list<string>  $findingRefs
     * @return array<string, array<string, mixed>>
     */
    private function compact(array $read, array $topicRefs, array $findingRefs): array
    {
        $out = [];
        foreach ($read['layers'] as $name => $l) {
            $out[$name] = array_filter(['status' => $l['status'], 'ref' => $l['status'] === PrepareLayerReader::OK ? $l['ref'] : null, 'version' => $l['status'] === PrepareLayerReader::OK ? $l['version'] : null,
                'approved_at' => $l['status'] === PrepareLayerReader::OK ? $l['approved_at'] : null, 'reason' => $l['reason'] ?? null], static fn ($v): bool => $v !== null);
        }
        $data = static fn (string $layer): ?array => $read['layers'][$layer]['status'] === PrepareLayerReader::OK ? (array) $read['layers'][$layer]['data'] : null;
        $first = static function (array $rows, array $refs): array {
            $wanted = array_flip($refs);

            return array_values(array_merge(array_filter($rows, static fn (array $r): bool => isset($wanted[$r['ref']])), array_filter($rows, static fn (array $r): bool => ! isset($wanted[$r['ref']]))));
        };
        if (($industry = $data('industry_context')) !== null) {
            $out['industry_context']['name'] = self::text($industry['name'] ?? $industry['industry_context_key'] ?? '');
        }
        if (($direction = $data('website_direction')) !== null) {
            $out['website_direction'] += [
                'direction' => self::text($direction['direction'] ?? '', self::LIMITS['direction_chars']),
                'period_priorities' => array_slice(array_values(array_filter(array_map(static fn ($p): ?string => self::text($p), (array) ($direction['period_priorities'] ?? [])))), 0, 5),
            ];
        }
        if (($strategy = $data('master_strategy')) !== null) {
            $body = (array) ($strategy['body'] ?? []);
            $rows = $first($read['topics'], $topicRefs);
            $full = max(self::LIMITS['topics_full'], count(array_unique($topicRefs))); // a topic of these items is never cut
            $out['master_strategy'] += [
                'goals' => self::text($body['goals'] ?? '', 600), 'audiences' => self::text($body['audiences'] ?? '', 600), 'products_services' => self::text($body['products_services'] ?? '', 600),
                'content_scope' => self::text($body['content_scope'] ?? '', 600), 'restrictions' => self::text($body['restrictions'] ?? '', 600),
                'topics' => array_map(static fn (array $t, int $n): array => $n < $full ? array_filter($t, static fn ($v): bool => $v !== null && $v !== []) : ['ref' => $t['ref'], 'name' => $t['name']],
                    array_slice($rows, 0, self::LIMITS['topics']), array_keys(array_slice($rows, 0, self::LIMITS['topics']))),
                'topics_total' => count($rows),
            ];
        }
        if (($research = $data('market_research')) !== null) {
            // After those of the items: what is said about this very website, then the general statements about the market.
            $rows = $first($first($read['findings'], array_column(array_filter($read['findings'], static fn (array $f): bool => $f['about'] === 'website'), 'ref')), $findingRefs);
            $out['market_research'] += ['state' => $research['readiness']['state'] ?? null, 'findings' => array_slice($rows, 0, self::LIMITS['findings']), 'findings_total' => count($rows)];
        }
        if ($data('business_facts') !== null) {
            $out['business_facts'] += ['facts' => array_slice(array_values($read['facts']), 0, self::LIMITS['facts']), 'facts_total' => count($read['facts'])];
        }

        return $out;
    }

    /** @param array<string, array<string, mixed>> $layers @return list<string> the refs of what the Agent is really shown */
    private static function citable(array $layers): array
    {
        $out = [];
        foreach (['website_direction', 'master_strategy', 'market_research', 'business_facts', 'keyword_foundation'] as $layer) {
            if (($layers[$layer]['status'] ?? null) === PrepareLayerReader::OK) {
                $out = array_merge($out, [$layers[$layer]['ref']], array_column($layers[$layer]['topics'] ?? $layers[$layer]['findings'] ?? $layers[$layer]['facts'] ?? [], 'ref'));
            }
        }

        return $out;
    }

    /**
     * Every ref that may be cited now, in words for people (a brief names a source, never its code).
     *
     * @param  array<string, mixed>  $read
     * @return array<string, string>
     */
    private static function labels(array $read): array
    {
        $out = [];
        foreach (['website_direction' => 'Định hướng website', 'master_strategy' => 'Chiến lược chủ đề', 'market_research' => 'Nghiên cứu thị trường', 'business_facts' => 'Dữ kiện doanh nghiệp', 'keyword_foundation' => 'Nền tảng từ khóa'] as $layer => $label) {
            if ($read['layers'][$layer]['status'] === PrepareLayerReader::OK) {
                $out[$read['layers'][$layer]['ref']] = $label;
            }
        }
        foreach ($read['topics'] as $t) {
            $out[$t['ref']] = 'Chủ đề “'.$t['name'].'”';
        }
        foreach ($read['findings'] as $f) {
            $out[$f['ref']] = 'Nghiên cứu thị trường, phần '.$f['section'];
        }
        foreach ($read['facts'] as $f) {
            $out[$f['ref']] = 'Dữ kiện doanh nghiệp: '.$f['name'];
        }

        return $out;
    }

    private static function text(mixed $value, int $max = self::LIMITS['text_chars']): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : (mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text);
    }
}
