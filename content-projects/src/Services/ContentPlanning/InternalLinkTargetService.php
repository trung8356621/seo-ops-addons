<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkBreakdownService;

/**
 * Which published pages of a website should receive an internal link from a planned article (read only).
 *
 * A target must need links (few articles link to it, from the link map) and be about the same thing as the planned
 * article (same topic, or enough distinctive words in common). Between related targets: links waiting in the pool,
 * pages the Owner fixed for a keyword, the approved Master Strategy, a shared topic tag and searches in Google come
 * first. URLs are read from the synced WordPress permalink, never from an Agent.
 */
final class InternalLinkTargetService
{
    /** A page named by the strategy, the Owner or the pool may still receive links up to this many linking articles. */
    private const PRIORITY_NEED = 3;

    /** Share of distinctive words a target must have in common with the planned article (0..1). */
    private const MIN_RELATED = 0.3;

    public function __construct(
        private readonly ContentQuarantineService $quarantine,
        private readonly ArticleInboundLinkGraphService $graph,
        private readonly PlanningCandidatePoolService $signals,
        private readonly PlanningWorkBreakdownService $words,
    ) {}

    /**
     * @param  list<SeoContentPlanItem>  $items  items of one website
     * @return array{status: string, targets: list<array<string, mixed>>, items: array<string, list<int>>, need: array<string, int>|null}
     */
    public function suggest(int $siteId, array $items, int $perItem = 6): array
    {
        $pages = $this->pages($siteId);
        $inbound = $pages === [] ? ['available' => null, 'counts' => []] : $this->graph->distinctSourceCounts($siteId, array_keys($pages));
        if ($inbound['available'] === false) {
            return ['status' => 'link_map_unavailable', 'targets' => [], 'items' => [], 'need' => null];
        }
        $phrase = static fn (SeoContentPlanItem $i): string => self::phrase($i) ?: ($i->object_type === 'article' ? (string) ($pages[(int) $i->object_id]['focus_keyword'] ?? '') : '');
        $busy = []; // promised to another article; a page these items already hold can be proposed again
        $own = array_map(static fn (SeoContentPlanItem $i): int => (int) $i->id, $items);
        $waiting = [];
        foreach (SeoInternalLinkRequirement::query()->where('site_id', $siteId)->whereNotNull('active_key')->get(['target_article_id', 'status', 'anchor_hint', 'reason', 'matched_plan_item_id', 'matched_task_id']) as $r) {
            if ($r->status === SeoInternalLinkRequirement::STATUS_WAITING) {
                $waiting[(int) $r->target_article_id] = $r;
            } elseif ($r->matched_task_id || ! in_array((int) $r->matched_plan_item_id, $own, true)) {
                $busy[(int) $r->target_article_id] = true;
            }
        }
        $fixed = $this->fixedPages($siteId);
        $rows = [];
        foreach ($pages as $id => $p) {
            $n = (int) ($inbound['counts'][$id] ?? 0);
            if ($n < self::PRIORITY_NEED && ! isset($busy[$id])) {
                $rows[$id] = $p + ['inbound_sources' => $n];
            }
        }
        $topics = $this->topics($siteId, array_merge(array_column($rows, 'focus_keyword'), array_map($phrase, $items)));
        foreach ($rows as $id => $r) {
            $topic = $topics[PlanningCandidatePoolService::fold((string) $r['focus_keyword'])] ?? null;
            $rows[$id] = $r + ['topic' => $topic['name'] ?? null, 'topic_id' => $topic['id'] ?? null, 'tags' => $topic['tags'] ?? [],
                'words' => array_fill_keys($this->words->tokens($r['focus_keyword'].' '.$r['title']), true)];
        }
        // First what each page is about, for every page; the slower signals only for the related ones.
        $weight = $this->weights($rows);
        $linked = $this->alreadyLinked($items);
        $related = [];
        $near = [];
        foreach ($items as $item) {
            $words = array_fill_keys($this->words->tokens($phrase($item).' '.($item->proposal['title'] ?? '').' '.($item->original['title'] ?? '')), true);
            $topic = $topics[PlanningCandidatePoolService::fold($phrase($item))] ?? null;
            $self = $item->object_type === 'article' ? (int) $item->object_id : 0;
            foreach ($rows as $id => $r) {
                if ($id === $self || isset($linked[$self][$id])) {
                    continue;
                }
                $share = self::related($words, $r['words'], $weight);
                $sameTopic = $topic !== null && $topic['id'] === $r['topic_id'];
                if ($share >= self::MIN_RELATED || $sameTopic) {
                    $related[$item->ref()][$id] = 100 * $share + ($sameTopic ? 25 : 0) + ($topic !== null && array_intersect($topic['tags'], $r['tags']) !== [] ? 6 : 0);
                    $near[$id] = $r;
                }
            }
        }
        foreach ($this->signals->linkTargetSignals($siteId, $near) as $id => $s) {
            $r = $near[$id];
            $isFixed = isset($fixed[self::urlKey($r['url'])]);
            $chosen = $isFixed || isset($waiting[$id]) || $s['strategy'] !== null;
            if (($s['excluded'] && ! $isFixed) || (! $chosen && ($r['inbound_sources'] >= InternalLinkPoolService::NEED_THRESHOLD || $r['focus_keyword'] === ''))) {
                unset($near[$id]);
                continue;
            }
            $why = [$r['inbound_sources'] === 0 ? 'Chưa có bài nào liên kết tới' : 'Mới có '.$r['inbound_sources'].' bài liên kết tới'];
            $score = $r['inbound_sources'] === 0 ? 10.0 : 4.0;
            if (isset($waiting[$id])) {
                $score += 12;
                $why[] = 'Đang chờ trong Link Pool';
            }
            if ($isFixed) {
                $score += 12;
                $why[] = 'Trang bạn đã chọn cho từ khóa "'.$fixed[self::urlKey($r['url'])].'"';
            }
            if ($s['strategy'] !== null) {
                $score += 12;
                $why[] = 'Master Strategy: '.$s['strategy'];
            }
            if ($s['impressions'] > 0) {
                $score += min(10.0, 2.5 * log10(1 + $s['impressions']));
                $why[] = $s['impressions'].' lượt hiển thị Google 90 ngày';
            }
            $near[$id] = $r + ['score' => $score, 'why' => $why, 'anchor_hint' => (string) ($waiting[$id]->anchor_hint ?? '') ?: (string) $r['focus_keyword']];
        }
        $picked = [];
        $out = [];
        foreach ($items as $item) {
            $scored = [];
            foreach ($related[$item->ref()] ?? [] as $id => $points) {
                if (isset($near[$id])) {
                    $scored[$id] = $points + $near[$id]['score'];
                }
            }
            arsort($scored);
            $out[$item->ref()] = $ids = array_slice(array_keys($scored), 0, max(1, min(20, $perItem)));
            $picked += array_fill_keys($ids, true);
        }
        $targets = [];
        foreach (array_keys($picked) as $id) {
            $r = $near[$id];
            $targets[] = ['article_id' => $id, 'title' => $r['title'], 'url' => $r['url'], 'focus_keyword' => $r['focus_keyword'], 'topic' => $r['topic'],
                'inbound_sources' => $r['inbound_sources'], 'anchor_hint' => $r['anchor_hint'], 'why' => $r['why']];
        }

        $need = ['pages' => count($pages), 'without_links' => count(array_filter(array_keys($pages), static fn (int $id): bool => ((int) ($inbound['counts'][$id] ?? 0)) === 0)), 'waiting' => count($waiting)];

        return ['status' => 'ok', 'targets' => $targets, 'items' => $out, 'need' => $need];
    }

    /**
     * The link need of a website next to a plan: the best page of every planned article, those that fit most first.
     *
     * @param  list<SeoContentPlanItem>  $items
     * @return array{status: string, need: array{pages: int, without_links: int, waiting: int}|null, targets: list<array<string, mixed>>}
     */
    public function needs(int $siteId, array $items): array
    {
        $s = $this->suggest($siteId, $items, 1);
        $fits = array_count_values(array_merge([], ...array_values($s['items'])));
        $targets = array_map(static fn (array $t): array => $t + ['fits' => $fits[$t['article_id']] ?? 0], $s['targets']);
        usort($targets, static fn (array $a, array $b): int => [$b['fits'], $a['inbound_sources'], $a['article_id']] <=> [$a['fits'], $b['inbound_sources'], $b['article_id']]);

        return ['status' => $s['status'], 'need' => $s['need'], 'targets' => $targets];
    }

    /**
     * Pages that can be linked to: published, not quarantined, with a permalink on this website's own domain.
     *
     * @param  list<int>|null  $only
     * @return array<int, array{title: string, url: string, focus_keyword: string, wp_post_type: string}>
     */
    public function pages(int $siteId, ?array $only = null): array
    {
        $db = DB::connection('omi_seo_ai');
        $q = $db->table('articles as a')
            ->join('article_meta as m', static function ($j): void {
                $j->on('m.article_id', '=', 'a.id')->where('m.meta_key', '=', 'wp_permalink');
            })
            ->where('a.site_id', $siteId)->whereIn('a.status', SeoArticle::PUBLISHED_STATUSES)->where('m.meta_value', '!=', '')
            ->whereNotIn('a.id', $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_ARTICLE));
        if (Schema::connection('omi_seo_ai')->hasColumn('articles', 'deleted_at')) {
            $q->whereNull('a.deleted_at');
        }
        if ($only !== null) {
            $q->whereIn('a.id', $only);
        }
        $host = $this->host($siteId);
        $out = [];
        foreach ($q->orderBy('a.id')->get(['a.id', 'a.title', 'm.meta_value as url']) as $r) {
            $url = trim((string) $r->url);
            // A draft-style permalink (?p=12) is not a public address of the page.
            if (preg_match('#^https?://#i', $url) !== 1 || parse_url($url, PHP_URL_QUERY) !== null || ($host !== '' && self::bareHost($url) !== $host)) {
                continue;
            }
            $out[(int) $r->id] = ['title' => trim(html_entity_decode((string) $r->title, ENT_QUOTES | ENT_HTML5)), 'url' => $url, 'focus_keyword' => '', 'wp_post_type' => ''];
        }
        foreach (array_chunk(array_keys($out), 1000) as $chunk) {
            foreach ($db->table('article_meta')->whereIn('article_id', $chunk)->whereIn('meta_key', ['seo_focus_keyword', 'wp_post_type'])->get(['article_id', 'meta_key', 'meta_value']) as $m) {
                $out[(int) $m->article_id][$m->meta_key === 'wp_post_type' ? 'wp_post_type' : 'focus_keyword'] = trim(explode(',', (string) $m->meta_value)[0]);
            }
        }

        return $out;
    }

    /**
     * The links of a planned article that are still valid now: page published on the same website, current address,
     * never the article itself, each page once. Links whose page is gone are left out.
     *
     * @param  array<int, mixed>|null  $links
     * @return list<array<string, mixed>>
     */
    public function current(int $siteId, ?array $links, int $selfArticleId = 0): array
    {
        $links = array_values(array_filter($links ?? [], 'is_array'));
        $ids = array_values(array_filter(array_map(self::targetId(...), $links)));
        $pages = $ids === [] ? [] : $this->pages($siteId, $ids);
        $host = $this->host($siteId);
        $out = [];
        $seen = [];
        foreach ($links as $l) {
            $id = self::targetId($l);
            if ($id > 0) {
                if (! isset($pages[$id]) || $id === $selfArticleId) {
                    continue;
                }
                $l['target_url'] = $pages[$id]['url'];
            } elseif (($l['target_url'] ?? '') === '' || ($host !== '' && self::bareHost((string) $l['target_url']) !== $host)) {
                continue;
            }
            $key = self::urlKey((string) $l['target_url']);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $l;
            }
        }

        return $out;
    }

    public static function urlKey(string $url): string
    {
        return strtolower(rtrim((string) preg_replace('#^https?://(www\.)?#i', '', trim(explode('#', $url)[0])), '/'));
    }

    /** @param array<string, mixed> $link */
    public static function targetId(array $link): int
    {
        return (int) ($link['target_article_id'] ?? preg_replace('/^article:/', '', (string) ($link['target_ref'] ?? '0')));
    }

    public static function phrase(SeoContentPlanItem $item): string
    {
        $o = $item->original ?? [];

        return trim((string) ($item->proposal['primary_keyword'] ?? '')) ?: trim((string) ($o['phrase'] ?? $o['focus_keyword'] ?? ''));
    }

    /**
     * Share of the distinctive words two texts have in common; words found on most pages of the website ("may",
     * "balo") weigh little.
     *
     * @param  array<string, true>  $a
     * @param  array<string, true>  $b
     * @param  array<string, float>  $weight
     */
    private static function related(array $a, array $b, array $weight): float
    {
        $sum = static function (array $set) use ($weight): float {
            $n = 0.0;
            foreach ($set as $w => $_) {
                $n += $weight[$w] ?? 1.0;
            }

            return $n;
        };
        $common = array_intersect_key($a, $b);
        if ($common === []) {
            return 0.0;
        }
        $size = sqrt($sum($a) * $sum($b));

        return $size > 0 ? $sum($common) / $size : 0.0;
    }

    /** @param array<int, array<string, mixed>> $rows @return array<string, float> */
    private function weights(array $rows): array
    {
        $df = [];
        foreach ($rows as $r) {
            foreach ($r['words'] as $w => $_) {
                $df[$w] = ($df[$w] ?? 0) + 1;
            }
        }
        $n = max(1, count($rows));

        return array_map(static fn (int $c): float => 0.05 + min(1.0, log(($n + 1) / $c) / log(max(2, $n + 1))), $df);
    }

    /**
     * Keyword Foundation topic (and its tags) of exact phrases.
     *
     * @param  list<string>  $phrases
     * @return array<string, array{id: int, name: string, tags: list<int>}>
     */
    private function topics(int $siteId, array $phrases): array
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_topic_keywords') || ! $schema->hasTable('seo_topics') || ! $schema->hasTable('keywords')) {
            return [];
        }
        $db = DB::connection('omi_seo_ai');
        $want = array_fill_keys(array_filter(array_map([PlanningCandidatePoolService::class, 'fold'], $phrases)), true);
        $tags = [];
        if ($schema->hasTable('seo_topic_tag_assignments')) {
            foreach ($db->table('seo_topic_tag_assignments as x')->join('seo_topics as t', 't.id', '=', 'x.topic_id')->where('t.site_id', $siteId)->get(['x.topic_id', 'x.tag_id']) as $r) {
                $tags[(int) $r->topic_id][] = (int) $r->tag_id;
            }
        }
        $out = [];
        foreach ($db->table('seo_topic_keywords as tk')->join('seo_topics as t', 't.id', '=', 'tk.topic_id')->join('keywords as k', 'k.id', '=', 'tk.keyword_id')
            ->where('tk.site_id', $siteId)->orderByDesc('tk.is_seed')->orderBy('tk.id')->get(['k.phrase', 't.id', 't.name']) as $r) {
            $key = PlanningCandidatePoolService::fold((string) $r->phrase);
            if (isset($want[$key])) {
                $out[$key] ??= ['id' => (int) $r->id, 'name' => (string) $r->name, 'tags' => $tags[(int) $r->id] ?? []];
            }
        }

        return $out;
    }

    /** @return array<string, string> url key => keyword: pages the Owner fixed for a keyword in Site Sync */
    private function fixedPages(int $siteId): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_site_manual_links')) {
            return [];
        }
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_site_manual_links')->where('site_id', $siteId)->get(['keyword', 'url']) as $r) {
            $out[self::urlKey((string) $r->url)] ??= (string) $r->keyword;
        }

        return $out;
    }

    /** @param list<SeoContentPlanItem> $items @return array<int, array<int, true>> links the articles to rewrite already have */
    private function alreadyLinked(array $items): array
    {
        $ids = array_values(array_filter(array_map(static fn (SeoContentPlanItem $i): int => $i->object_type === 'article' ? (int) $i->object_id : 0, $items)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_link_maps')->whereIn('source_article_id', $ids)->whereNotNull('target_article_id')->get(['source_article_id', 'target_article_id']) as $r) {
            $out[(int) $r->source_article_id][(int) $r->target_article_id] = true;
        }

        return $out;
    }

    private function host(int $siteId): string
    {
        try {
            $domain = (string) (Site::query()->whereKey($siteId)->value('domain') ?? '');
        } catch (\Throwable) {
            $domain = '';
        }

        return $domain === '' ? '' : self::bareHost(preg_match('#^https?://#i', $domain) === 1 ? $domain : 'https://'.$domain);
    }

    private static function bareHost(string $url): string
    {
        return (string) preg_replace('/^www\./', '', strtolower((string) parse_url(trim($url), PHP_URL_HOST)));
    }
}
