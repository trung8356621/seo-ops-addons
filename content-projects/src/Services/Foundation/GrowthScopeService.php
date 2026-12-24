<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\SearchFoundation\Contracts\GrowthScopeProvider;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;

/**
 * V0.6 WP3 — authoritative Growth / Remediation / Administrative scopes (D-125, D-126).
 *
 * Growth excludes: every quarantined keyword of the website; every quarantined article; every article whose FOCUS
 * keyword is quarantined (keyword main-article meta, or the article's focus-keyword meta equal to a quarantined
 * phrase). An article that only uses a quarantined keyword as anchor text stays in growth: the link goes to the
 * remediation backlog. Semantic similarity never excludes anything. Nothing is deleted or unpublished.
 */
final class GrowthScopeService implements GrowthScopeProvider
{
    private const C = 'omi_seo_ai';

    private const FOCUS_KEYS = ['seo_focus_keyword', 'rank_math_focus_keyword', 'focus_keyword'];

    private const TTL = 60;

    /** @var array<string, mixed> */
    private array $memo = [];

    public function excludedKeywordIds(int $siteId): array
    {
        return $this->remember("kw:{$siteId}", function () use ($siteId): array {
            $db = DB::connection(self::C);
            $ids = $db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)->pluck('object_id');
            $ids = $ids->merge($this->caseStudyKeywordIds($siteId));
            $ids = $ids->merge($this->outdatedKeywordIds($siteId));

            return $ids->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
        }, $siteId);
    }

    /** Official Case Study keyword: excluded as a topic for new content, never a quarantine/quality error. */
    public function caseStudyKeywordIds(int $siteId): array
    {
        return $this->systemTagKeywordIds($siteId, 'CASE_STUDY');
    }

    /** Independent OUTDATED System Tag: excludes expired-time keywords from new content workflows without deleting history. */
    public function outdatedKeywordIds(int $siteId): array
    {
        return $this->systemTagKeywordIds($siteId, 'OUTDATED');
    }

    /** @return list<int> */
    private function systemTagKeywordIds(int $siteId, string $tag): array
    {
        if (! \Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService::ready()) {
            return [];
        }

        return DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('object_type', 'keyword')
            ->where('field', 'system_tags')->whereNull('superseded_at')->where('value', 'like', '%'.$tag.'%')
            ->pluck('object_id')->map(static fn ($v): int => (int) $v)->unique()->sort()->values()->all();
    }

    public function excludedArticleIds(int $siteId, ?string $language = null): array
    {
        return array_keys($this->articleReasons($siteId, $language));
    }

    /**
     * Article id → reasons (quarantined | focus_keyword_quarantined) and the quarantined keyword refs behind it.
     *
     * @return array<int, array{reasons: list<string>, keyword_refs: list<string>}>
     */
    public function articleReasons(int $siteId, ?string $language = null): array
    {
        $lang = $this->lang($language);

        return $this->remember("art:{$siteId}:".($lang ?? 'all'), function () use ($siteId, $lang): array {
            $db = DB::connection(self::C);
            $out = [];
            $add = static function (int $id, string $reason, ?string $kw = null) use (&$out): void {
                $out[$id]['reasons'][$reason] = true;
                if ($kw !== null) {
                    $out[$id]['keyword_refs'][$kw] = true;
                }
            };
            foreach ($db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_ARTICLE)->pluck('object_id') as $id) {
                $add((int) $id, 'quarantined');
            }
            // A Case Study is product content: its page stays in growth, only its keyword is not a topic for a new page.
            $kwIds = $db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)->pluck('object_id')
                ->map(static fn ($v): int => (int) $v)->merge($this->outdatedKeywordIds($siteId))->unique()->sort()->values()->all();
            foreach (array_chunk($kwIds, 1000) as $chunk) {
                foreach ($db->table('keyword_meta')->whereIn('keyword_id', $chunk)->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))->get(['keyword_id', 'meta_value']) as $r) {
                    if ((int) $r->meta_value > 0) {
                        $add((int) $r->meta_value, 'focus_keyword_quarantined', 'keyword:'.(int) $r->keyword_id);
                    }
                }
                $phrases = [];
                foreach ($db->table('keywords')->whereIn('id', $chunk)->get(['id', 'phrase']) as $k) {
                    $p = mb_strtolower(trim((string) $k->phrase));
                    if ($p !== '') {
                        $phrases[$p][] = 'keyword:'.(int) $k->id;
                    }
                }
                foreach (array_chunk(array_keys($phrases), 500) as $pchunk) {
                    $q = $db->table('article_meta as m')->join('articles as a', 'a.id', '=', 'm.article_id')
                        ->where('a.site_id', $siteId)->whereNull('a.deleted_at')->whereIn('m.meta_key', self::FOCUS_KEYS)
                        ->whereIn(DB::raw('LOWER(TRIM(m.meta_value))'), $pchunk);
                    foreach ($q->get(['m.article_id', DB::raw('LOWER(TRIM(m.meta_value)) as p')]) as $r) {
                        foreach ($phrases[(string) $r->p] ?? [] as $kw) {
                            $add((int) $r->article_id, 'focus_keyword_quarantined', $kw);
                        }
                    }
                }
            }
            // Keep only live articles of this website (and data language when one is selected).
            $ids = array_keys($out);
            $live = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $q = $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')->whereIn('id', $chunk);
                if ($lang !== null) {
                    $q->where('language', $lang);
                }
                foreach ($q->pluck('id') as $id) {
                    $live[(int) $id] = true;
                }
            }
            $res = [];
            ksort($out);
            foreach ($out as $id => $row) {
                if (isset($live[$id])) {
                    $res[$id] = ['reasons' => array_keys($row['reasons']), 'keyword_refs' => array_keys($row['keyword_refs'] ?? [])];
                }
            }

            return $res;
        }, $siteId);
    }

    /**
     * Remediation backlog of links: internal links whose anchor keyword is quarantined. The source article is NOT
     * excluded for that (only recorded); a link on an already excluded article is flagged.
     *
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function anchorBacklog(int $siteId, int $page = 1, int $perPage = 50): array
    {
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);
        $kwIds = $this->excludedKeywordIds($siteId);
        if ($kwIds === []) {
            return ['items' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage];
        }
        $db = DB::connection(self::C);
        $base = fn () => $db->table('seo_link_maps as l')->join('articles as a', 'a.id', '=', 'l.source_article_id')
            ->where('a.site_id', $siteId)->whereNull('a.deleted_at')
            ->whereIn('l.keyword_id', $db->table('seo_content_quarantines')->select('object_id')->where('site_id', $siteId)->where('object_type', SeoContentQuarantine::TYPE_KEYWORD));
        $total = (int) $base()->count();
        $rows = $base()->leftJoin('keywords as k', 'k.id', '=', 'l.keyword_id')->leftJoin('articles as t', 't.id', '=', 'l.target_article_id')
            ->orderBy('l.id')->forPage($page, $perPage)
            ->get(['l.id', 'l.keyword_id', 'k.phrase', 'l.source_article_id', 'a.title as source_title', 'l.target_article_id', 't.title as target_title', 'l.anchor_text', 'l.target_external_url', 'l.link_type']);
        $excluded = $this->articleReasons($siteId);
        $items = [];
        foreach ($rows as $r) {
            $items[] = [
                'link_id' => (int) $r->id,
                'keyword_ref' => 'keyword:'.(int) $r->keyword_id,
                'keyword' => $r->phrase !== null ? (string) $r->phrase : null,
                'source_ref' => 'article:'.(int) $r->source_article_id,
                'source_title' => (string) $r->source_title,
                'source_in_growth' => ! isset($excluded[(int) $r->source_article_id]),
                'target_ref' => $r->target_article_id !== null ? 'article:'.(int) $r->target_article_id : null,
                'target_title' => $r->target_title !== null ? (string) $r->target_title : null,
                'target_url' => $r->target_external_url !== null ? (string) $r->target_external_url : null,
                'anchor' => mb_substr((string) $r->anchor_text, 0, 200),
                'link_type' => (string) $r->link_type,
            ];
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * Administrative totals, quarantine counts and growth counts (growth = admin − excluded, recounted from data).
     *
     * @return array<string, mixed>
     */
    public function stats(int $siteId, ?string $language = null): array
    {
        $lang = $this->lang($language);
        $db = DB::connection(self::C);
        $inventory = app(KeywordUiInventoryQuery::class);
        $kwAdmin = $inventory->baseQuery($siteId, $lang !== null ? [$lang] : null)->count();
        $excludedKw = $this->excludedKeywordIds($siteId);
        $caseStudies = $this->caseStudyKeywordIds($siteId);
        $outdated = $this->outdatedKeywordIds($siteId);
        $quarantinedKeywords = DB::connection(self::C)->table('seo_content_quarantines')->where('site_id', $siteId)
            ->where('object_type', SeoContentQuarantine::TYPE_KEYWORD)->distinct()->count('object_id');
        $kwExcludedInInventory = 0;
        foreach (array_chunk($excludedKw, 1000) as $chunk) {
            $kwExcludedInInventory += (int) $inventory->baseQuery($siteId, $lang !== null ? [$lang] : null)->whereIn('keywords.id', $chunk)->count();
        }
        $aq = $db->table('articles')->where('site_id', $siteId)->whereNull('deleted_at');
        if ($lang !== null) {
            $aq->where('language', $lang);
        }
        $artAdmin = (int) $aq->count();
        $reasons = $this->articleReasons($siteId, $lang);
        $quarantinedArticles = count(array_filter($reasons, static fn ($r) => in_array('quarantined', $r['reasons'], true)));
        $focusOnly = count(array_filter($reasons, static fn ($r) => ! in_array('quarantined', $r['reasons'], true)));
        $backlog = $this->anchorBacklog($siteId, 1, 1)['total'];

        return [
            'site_ref' => 'site:'.$siteId,
            'data_language' => $lang,
            'admin' => ['keywords' => $kwAdmin, 'articles' => $artAdmin],
            'quarantine' => ['keywords' => (int) $quarantinedKeywords, 'keywords_in_inventory' => $kwExcludedInInventory, 'articles_quarantined' => $quarantinedArticles,
                'articles_focus_keyword_quarantined' => $focusOnly, 'anchor_links_backlog' => $backlog],
            'system_tags' => ['case_study' => count($caseStudies), 'outdated' => count($outdated)],
            'growth' => ['keywords' => max(0, $kwAdmin - $kwExcludedInInventory), 'articles' => max(0, $artAdmin - count($reasons))],
            'computed_at' => now()->toIso8601String(),
        ];
    }

    /** Drops cached scope sets of one website (after a quarantine / restore / apply). */
    public function forget(int $siteId): void
    {
        $this->memo = array_filter($this->memo, static fn (string $k): bool => ! str_contains($k, ":{$siteId}"), ARRAY_FILTER_USE_KEY);
        try {
            Cache::put($this->versionKey($siteId), (int) Cache::get($this->versionKey($siteId), 0) + 1, 86400);
        } catch (\Throwable) {
            // cache unavailable: the quarantine fingerprint still changes on every quarantine write
        }
    }

    private function lang(?string $language): ?string
    {
        return $language !== null && $language !== '' && $language !== 'all' ? $language : null;
    }

    private function versionKey(int $siteId): string
    {
        return "growth_scope:v:{$siteId}";
    }

    /** Cache keyed by a cheap fingerprint of the website's quarantine rows (count + max id + max updated_at). */
    private function remember(string $key, callable $fn, int $siteId): array
    {
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $fp = DB::connection(self::C)->table('seo_content_quarantines')->where('site_id', $siteId)
            ->selectRaw('COUNT(*) as n, MAX(id) as m, MAX(updated_at) as u')->first();
        $systemTagVersion = \Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService::ready()
            ? DB::connection(self::C)->table('seo_object_assessments')->where('site_id', $siteId)->where('field', 'system_tags')->whereNull('superseded_at')->max('updated_at') : null;
        $ver = Cache::get($this->versionKey($siteId), 0);
        $cacheKey = 'growth_scope:'.$key.':'.md5(json_encode([(int) ($fp->n ?? 0), (int) ($fp->m ?? 0), (string) ($fp->u ?? ''), (string) $systemTagVersion, $ver]));
        try {
            $val = Cache::remember($cacheKey, self::TTL, $fn);
        } catch (\Throwable) {
            $val = $fn();
        }

        return $this->memo[$key] = $val;
    }
}
