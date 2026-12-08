<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleInboundLinkGraphService;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;

/**
 * Native Manager V0.4 (Plan V2, WP4) — system hydration of Plan V2 records.
 *
 * The Agent never supplies originals: every ref of a plan is resolved here, in batches, inside one website and
 * data-language boundary. For each record the response carries the original values, URL, the authoritative
 * publication date (publishing_article_states.published_at — never articles.created_at), the stored GSC Index
 * Health (status + observation date; no inspection is triggered) and an inspectable Impact Analysis (direct vs
 * indirect relationships, deduplicated). Read-only.
 */
final class PlanV2HydrationService
{
    public const MAX_REFS = 500;

    private const C = 'omi_seo_ai';

    public function __construct(
        private readonly ArticleInboundLinkGraphService $inbound,
        private readonly PlanV2AssessmentService $assessments,
        private readonly ?PlanV2DependencyAnalysisService $dependencies = null,
    ) {}

    /**
     * @param  list<string>  $refs
     * @return array{site_ref: string, records: array<string, array<string, mixed>>, unavailable: list<array{ref: string, reason: string}>, impact_summary: array<string, int>}
     */
    public function hydrate(int $siteId, ?string $language, array $refs): array
    {
        $byType = ['keyword' => [], 'topic' => [], 'article' => [], 'keyword_group' => []];
        $unavailable = [];
        foreach (array_slice(array_values(array_unique(array_filter($refs, 'is_string'))), 0, self::MAX_REFS) as $ref) {
            if (preg_match('/^(keyword|topic|article|keyword_group):([1-9]\d*)$/', $ref, $m) === 1) {
                $byType[$m[1]][] = (int) $m[2];
            } else {
                $unavailable[] = ['ref' => $ref, 'reason' => 'invalid_ref'];
            }
        }

        $records = $this->keywords($siteId, $byType['keyword'])
            + $this->topics($siteId, $byType['topic'])
            + $this->articles($siteId, $byType['article'])
            + $this->groups($siteId, $byType['keyword_group']);

        $assessed = $this->assessments->current($siteId, array_keys($records));
        foreach ($assessed as $ref => $fields) {
            $records[$ref]['assessment'] = $fields;
        }
        // V0.5 WP7: authoritative dependency analysis (member keywords, articles, links, CP work, reservations).
        $depRefs = array_values(array_filter(array_keys($records), static fn (string $r): bool => preg_match('/^(keyword|topic|article):/', $r) === 1));
        if ($depRefs !== []) {
            try {
                $deps = ($this->dependencies ?? app(PlanV2DependencyAnalysisService::class))->analyze($siteId, $language, $depRefs);
                foreach ($deps as $ref => $d) {
                    $records[$ref]['dependencies'] = $d;
                }
            } catch (\Throwable $e) {
                foreach ($depRefs as $ref) {
                    $records[$ref]['dependencies'] = ['status' => 'unavailable', 'unknown' => ['all'], 'error' => mb_substr($e->getMessage(), 0, 200)];
                }
            }
        }
        foreach ($byType as $type => $ids) {
            foreach ($ids as $id) {
                if (! isset($records[$type.':'.$id])) {
                    $unavailable[] = ['ref' => $type.':'.$id, 'reason' => 'not_found_in_website'];
                }
            }
        }
        // Batch aggregation of the impact (deduplicated across the requested records).
        $summary = [];
        $seen = [];
        foreach ($records as $rec) {
            foreach (['direct', 'indirect'] as $level) {
                foreach ($rec['impact'][$level] ?? [] as $rel) {
                    foreach ($rel['refs'] ?? [] as $r) {
                        if (! isset($seen[$level][$rel['kind']][$r])) {
                            $seen[$level][$rel['kind']][$r] = true;
                            $summary[$level.'.'.$rel['kind']] = ($summary[$level.'.'.$rel['kind']] ?? 0) + 1;
                        }
                    }
                }
            }
        }

        return ['site_ref' => 'site:'.$siteId, 'data_language' => $language, 'records' => $records, 'unavailable' => $unavailable, 'impact_summary' => $summary];
    }

    /** @param list<int> $ids @return array<string, array<string, mixed>> */
    private function keywords(int $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = DB::connection(self::C);
        $rows = $db->table('keywords')->whereIn('id', $ids)->get(['id', 'phrase', 'type', 'source', 'review_status']);
        $meta = [];
        $keys = [KeywordMetaKey::siteMainArticleId($siteId), KeywordMetaKey::siteSearchVolume($siteId), KeywordMetaKey::siteTargetUrl($siteId), KeywordMetaKey::SeoHidden->value];
        foreach ($db->table('keyword_meta')->whereIn('keyword_id', $ids)->whereIn('meta_key', $keys)->get(['keyword_id', 'meta_key', 'meta_value']) as $m) {
            $meta[(int) $m->keyword_id][(string) $m->meta_key] = (string) $m->meta_value;
        }
        $topics = [];
        foreach ($db->table('seo_topic_keywords as tk')->join('seo_topics as t', 't.id', '=', 'tk.topic_id')
            ->where('tk.site_id', $siteId)->whereIn('tk.keyword_id', $ids)
            ->get(['tk.keyword_id', 't.id', 't.name', 'tk.is_locked', 'tk.source']) as $t) {
            $topics[(int) $t->keyword_id] = ['ref' => 'topic:'.(int) $t->id, 'name' => (string) $t->name, 'membership_locked' => (bool) $t->is_locked, 'source' => (string) $t->source];
        }
        $groups = [];
        foreach ($db->table('seo_keyword_group_keywords as gk')->join('seo_keyword_groups as g', 'g.id', '=', 'gk.group_id')
            ->where('gk.site_id', $siteId)->whereIn('gk.keyword_id', $ids)
            ->get(['gk.keyword_id', 'g.id', 'g.name', 'gk.source', 'g.is_locked']) as $g) {
            $groups[(int) $g->keyword_id] = ['ref' => 'keyword_group:'.(int) $g->id, 'name' => (string) $g->name, 'source' => (string) $g->source, 'locked' => (bool) $g->is_locked];
        }
        $links = [];
        foreach ($db->table('seo_link_maps as l')->join('articles as a', 'a.id', '=', 'l.source_article_id')
            ->where('a.site_id', $siteId)->whereIn('l.keyword_id', $ids)->whereNull('a.deleted_at')
            ->select('l.keyword_id', 'l.source_article_id')->distinct()->get() as $l) {
            $links[(int) $l->keyword_id][] = 'article:'.(int) $l->source_article_id;
        }
        $quarantined = $this->quarantined($siteId, SeoContentQuarantine::TYPE_KEYWORD, $ids);
        $open = $this->openTaskKeywords($siteId, $rows->pluck('phrase')->all());

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $m = $meta[$id] ?? [];
            $focus = (int) ($m[KeywordMetaKey::siteMainArticleId($siteId)] ?? 0);
            $direct = array_values(array_filter([
                $focus > 0 ? ['kind' => 'focus_article', 'label' => 'Bài trọng tâm', 'count' => 1, 'refs' => ['article:'.$focus]] : null,
                isset($topics[$id]) ? ['kind' => 'topic', 'label' => 'Chủ đề', 'count' => 1, 'refs' => [$topics[$id]['ref']]] : null,
                isset($groups[$id]) ? ['kind' => 'keyword_group', 'label' => 'Nhóm từ khóa', 'count' => 1, 'refs' => [$groups[$id]['ref']]] : null,
                isset($open[mb_strtolower(trim((string) $r->phrase))]) ? ['kind' => 'open_content_task', 'label' => 'Task Content Project đang mở', 'count' => $open[mb_strtolower(trim((string) $r->phrase))], 'refs' => []] : null,
            ]));
            $linkRefs = array_values(array_unique($links[$id] ?? []));
            $indirect = $linkRefs !== [] ? [['kind' => 'anchor_source_article', 'label' => 'Bài có link dùng từ khóa này', 'count' => count($linkRefs), 'refs' => array_slice($linkRefs, 0, 50)]] : [];
            $out['keyword:'.$id] = [
                'original' => [
                    'phrase' => (string) $r->phrase,
                    'type' => (string) ($r->type ?? ''),
                    'review_status' => $r->review_status,
                    'search_volume' => is_numeric($m[KeywordMetaKey::siteSearchVolume($siteId)] ?? null) ? (int) $m[KeywordMetaKey::siteSearchVolume($siteId)] : null,
                    'target_url' => ($m[KeywordMetaKey::siteTargetUrl($siteId)] ?? '') ?: null,
                    'focus_article_ref' => $focus > 0 ? 'article:'.$focus : null,
                    'topic' => $topics[$id] ?? null,
                    'keyword_group' => $groups[$id] ?? null,
                    'excluded_in_website' => isset($quarantined[$id]),
                    'seo_hidden_global' => ($m[KeywordMetaKey::SeoHidden->value] ?? '') === '1',
                ],
                'impact' => $this->impact($direct, $indirect),
            ];
        }

        return $out;
    }

    /** @param list<int> $ids @return array<string, array<string, mixed>> */
    private function topics(int $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = DB::connection(self::C);
        $rows = $db->table('seo_topics')->where('site_id', $siteId)->whereIn('id', $ids)->get(['id', 'name', 'status', 'source', 'is_locked', 'mcp_excluded', 'keyword_group_id']);
        $members = [];
        foreach ($db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('topic_id', $ids)->get(['topic_id', 'keyword_id']) as $m) {
            $members[(int) $m->topic_id][] = (int) $m->keyword_id;
        }
        $allKeywords = array_values(array_unique(array_merge([], ...array_values($members))));
        $focus = [];
        foreach (array_chunk($allKeywords, 1000) as $chunk) {
            foreach ($db->table('keyword_meta')->whereIn('keyword_id', $chunk)->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))
                ->where('meta_value', '!=', '')->where('meta_value', '!=', '0')->get(['keyword_id', 'meta_value']) as $f) {
                $focus[(int) $f->keyword_id] = (int) $f->meta_value;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $kw = $members[$id] ?? [];
            $articles = array_values(array_unique(array_filter(array_map(static fn (int $k): ?int => $focus[$k] ?? null, $kw))));
            $out['topic:'.$id] = [
                'original' => [
                    'name' => (string) $r->name,
                    'status' => (string) ($r->status ?? ''),
                    'source' => (string) ($r->source ?? ''),
                    'locked' => (bool) $r->is_locked,
                    'mcp_excluded' => (bool) $r->mcp_excluded,
                    'keyword_count' => count($kw),
                    'article_count' => count($articles),
                    'keyword_group_ref' => $r->keyword_group_id ? 'keyword_group:'.(int) $r->keyword_group_id : null,
                ],
                'impact' => $this->impact(array_values(array_filter([
                    $kw !== [] ? ['kind' => 'member_keyword', 'label' => 'Từ khóa thuộc chủ đề', 'count' => count($kw), 'refs' => array_map(static fn (int $k): string => 'keyword:'.$k, array_slice($kw, 0, 50))] : null,
                ])), array_values(array_filter([
                    $articles !== [] ? ['kind' => 'focus_article', 'label' => 'Bài trọng tâm của từ khóa trong chủ đề', 'count' => count($articles), 'refs' => array_map(static fn (int $a): string => 'article:'.$a, array_slice($articles, 0, 50))] : null,
                ]))),
            ];
        }

        return $out;
    }

    /** @param list<int> $ids @return array<string, array<string, mixed>> */
    private function articles(int $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = DB::connection(self::C);
        $rows = $db->table('articles')->where('site_id', $siteId)->whereIn('id', $ids)->whereNull('deleted_at')
            ->get(['id', 'title', 'slug', 'language', 'status', 'updated_at']);
        $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        if ($ids === []) {
            return [];
        }
        $meta = [];
        foreach ($db->table('article_meta')->whereIn('article_id', $ids)->whereIn('meta_key', ['wp_permalink', 'seo_focus_keyword', 'rank_math_focus_keyword', 'focus_keyword', 'seo_meta_description', 'meta_description', 'seo_title', 'meta_title'])
            ->get(['article_id', 'meta_key', 'meta_value']) as $m) {
            $meta[(int) $m->article_id][(string) $m->meta_key] = (string) $m->meta_value;
        }
        $published = [];
        foreach ($db->table('publishing_article_states')->whereIn('article_id', $ids)->whereNotNull('published_at')
            ->get(['article_id', 'published_at']) as $p) {
            $cur = $published[(int) $p->article_id] ?? null;
            $published[(int) $p->article_id] = $cur === null || (string) $p->published_at < $cur ? (string) $p->published_at : $cur;
        }
        $health = [];
        if (Schema::connection(self::C)->hasTable('seo_article_index_health')) {
            foreach ($db->table('seo_article_index_health')->where('site_id', $siteId)->whereIn('article_id', $ids)
                ->get(['article_id', 'current_status', 'last_checked_at', 'last_indexed_at']) as $h) {
                $health[(int) $h->article_id] = ['status' => (string) $h->current_status, 'observed_at' => $h->last_checked_at ? (string) $h->last_checked_at : null,
                    'last_indexed_at' => $h->last_indexed_at ? (string) $h->last_indexed_at : null, 'source' => 'gsc_url_inspection'];
            }
        }
        $scores = [];
        if (Schema::connection(self::C)->hasTable('seo_article_profiles')) {
            foreach ($db->table('seo_article_profiles')->whereIn('article_id', $ids)->get(['article_id', 'seo_score']) as $s) {
                $scores[(int) $s->article_id] = $s->seo_score !== null ? (float) $s->seo_score : null;
            }
        }
        $inbound = $this->inbound->distinctSourceCounts($siteId, $ids);
        $outbound = [];
        foreach ($db->table('seo_link_maps')->whereIn('source_article_id', $ids)->where('link_type', 'internal')
            ->selectRaw('source_article_id, COUNT(DISTINCT COALESCE(CAST(target_article_id AS TEXT), target_external_url)) as n')->groupBy('source_article_id')->get() as $o) {
            $outbound[(int) $o->source_article_id] = (int) $o->n;
        }
        $focusKeywords = [];
        foreach ($db->table('keyword_meta')->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))->whereIn('meta_value', array_map('strval', $ids))
            ->get(['keyword_id', 'meta_value']) as $f) {
            $focusKeywords[(int) $f->meta_value][] = 'keyword:'.(int) $f->keyword_id;
        }
        $projects = [];
        foreach ($db->table('seo_project_tasks')->whereIn('article_id', $ids)->select('article_id', 'project_id')->distinct()->get() as $t) {
            $projects[(int) $t->article_id][] = (int) $t->project_id;
        }
        $quarantined = $this->quarantined($siteId, SeoContentQuarantine::TYPE_ARTICLE, $ids);

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $m = $meta[$id] ?? [];
            $in = $inbound['counts'][$id] ?? null;
            $fk = array_values(array_unique($focusKeywords[$id] ?? []));
            $out['article:'.$id] = [
                'original' => [
                    'title' => (string) $r->title,
                    'slug' => (string) $r->slug,
                    'language' => (string) $r->language,
                    'status' => (string) $r->status,
                    'published' => in_array((string) $r->status, SeoArticle::PUBLISHED_STATUSES, true),
                    'url' => ($m['wp_permalink'] ?? '') ?: null,
                    'published_at' => $published[$id] ?? null,
                    'index_health' => $health[$id] ?? null,
                    'focus_keyword' => ($m['seo_focus_keyword'] ?? '') ?: (($m['rank_math_focus_keyword'] ?? '') ?: (($m['focus_keyword'] ?? '') ?: null)), // B-71: canonical key
                    'meta_title' => ($m['seo_title'] ?? '') ?: (($m['meta_title'] ?? '') ?: null),
                    'meta_description' => ($m['seo_meta_description'] ?? '') ?: (($m['meta_description'] ?? '') ?: null),
                    'seo_score' => $scores[$id] ?? null,
                    'inbound_sources' => $in,
                    'outbound_internal' => $outbound[$id] ?? 0,
                    'quarantined' => isset($quarantined[$id]),
                    'content_project_count' => count(array_unique($projects[$id] ?? [])),
                ],
                'impact' => $this->impact(array_values(array_filter([
                    $fk !== [] ? ['kind' => 'focus_keyword', 'label' => 'Từ khóa trỏ bài này làm bài trọng tâm', 'count' => count($fk), 'refs' => array_slice($fk, 0, 50)] : null,
                    ($projects[$id] ?? []) !== [] ? ['kind' => 'content_project', 'label' => 'Content Project có bài này', 'count' => count(array_unique($projects[$id])), 'refs' => []] : null,
                ])), array_values(array_filter([
                    $in ? ['kind' => 'inbound_link_source', 'label' => 'Bài khác đang link tới bài này', 'count' => (int) $in, 'refs' => []] : null,
                    ($outbound[$id] ?? 0) > 0 ? ['kind' => 'outbound_internal_link', 'label' => 'Link nội bộ đi ra', 'count' => $outbound[$id], 'refs' => []] : null,
                ]))),
            ];
        }

        return $out;
    }

    /** @param list<int> $ids @return array<string, array<string, mixed>> */
    private function groups(int $siteId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $db = DB::connection(self::C);
        $sizes = $db->table('seo_keyword_group_keywords')->where('site_id', $siteId)->whereIn('group_id', $ids)
            ->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id');
        $out = [];
        foreach ($db->table('seo_keyword_groups')->where('site_id', $siteId)->whereIn('id', $ids)->get(['id', 'name', 'source', 'is_locked', 'representative_keyword_id']) as $g) {
            $out['keyword_group:'.(int) $g->id] = [
                'original' => ['name' => (string) $g->name, 'source' => (string) $g->source, 'locked' => (bool) $g->is_locked,
                    'size' => (int) ($sizes[$g->id] ?? 0), 'representative_keyword_ref' => $g->representative_keyword_id ? 'keyword:'.(int) $g->representative_keyword_id : null],
                'impact' => $this->impact([], []),
            ];
        }

        return $out;
    }

    /** @return array{direct: list<array<string, mixed>>, indirect: list<array<string, mixed>>, direct_count: int, indirect_count: int} */
    private function impact(array $direct, array $indirect): array
    {
        return [
            'direct' => $direct,
            'indirect' => $indirect,
            'direct_count' => array_sum(array_map(static fn (array $r): int => (int) $r['count'], $direct)),
            'indirect_count' => array_sum(array_map(static fn (array $r): int => (int) $r['count'], $indirect)),
        ];
    }

    /** @param list<int> $ids @return array<int, true> */
    private function quarantined(int $siteId, string $type, array $ids): array
    {
        return array_fill_keys(DB::connection(self::C)->table('seo_content_quarantines')->where('site_id', $siteId)
            ->where('object_type', $type)->whereIn('object_id', $ids)->pluck('object_id')->map(static fn ($v): int => (int) $v)->all(), true);
    }

    /** @param list<string> $phrases @return array<string, int> lowercase phrase → open task count */
    private function openTaskKeywords(int $siteId, array $phrases): array
    {
        $norm = array_values(array_unique(array_map(static fn ($p): string => mb_strtolower(trim((string) $p)), $phrases)));
        if ($norm === []) {
            return [];
        }
        $out = [];
        $q = DB::connection(self::C)->table('seo_project_tasks as t')->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('p.archived_at')->whereNull('t.archived_at')
            ->whereNotIn('t.status', [SeoProjectTask::STATUS_COMPLETED, SeoProjectTask::STATUS_CANCELLED, SeoProjectTask::STATUS_ARCHIVED])
            ->where(static fn ($w) => $w->where('t.site_id', $siteId)->orWhere(static fn ($l) => $l->whereNull('t.site_id')->where('p.site_id', $siteId)))
            ->whereIn(DB::raw('LOWER(TRIM(t.keyword))'), $norm)
            ->selectRaw('LOWER(TRIM(t.keyword)) as k, COUNT(*) as n')->groupBy(DB::raw('LOWER(TRIM(t.keyword))'));
        foreach ($q->get() as $row) {
            $out[(string) $row->k] = (int) $row->n;
        }

        return $out;
    }
}
