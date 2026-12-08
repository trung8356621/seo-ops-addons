<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\Content\Models\SeoArticle;

/**
 * V0.5 WP7 — authoritative dependency and impact analysis for Keyword / Topic / Article records.
 *
 * Aggregated by the backend (never by the Agent), deduplicated per record, scoped to one website and data language.
 * For a Topic it walks every member keyword, so "0 articles directly on the topic" never hides member-keyword
 * article or internal-link dependencies. Each relation family is queried separately: if one fails, the result is
 * `partial` and that family is listed in `unknown` — an unknown count is never reported as zero.
 *
 * Relations: member keywords (with locked/manual membership), focus articles (keyword → main article), articles whose
 * focus keyword matches an affected keyword, internal links whose anchor keyword is affected, internal links pointing
 * to affected articles, open Content Project tasks, active Content Plan reservations.
 * `operation_effects` separates what an operation would change from related records it preserves.
 */
final class PlanV2DependencyAnalysisService
{
    private const C = 'omi_seo_ai';

    private const LIST_LIMIT = 200;

    private const FOCUS_KEYS = ['seo_focus_keyword', 'rank_math_focus_keyword', 'focus_keyword'];

    /**
     * @param  list<string>  $refs  keyword:<id> | topic:<id> | article:<id>
     * @return array<string, array<string, mixed>> ref → dependencies
     */
    public function analyze(int $siteId, ?string $language, array $refs, int $listLimit = self::LIST_LIMIT): array
    {
        $lang = $language !== null && $language !== '' && $language !== 'all' ? $language : null;
        $parsed = [];
        foreach ($refs as $ref) {
            if (is_string($ref) && preg_match('/^(keyword|topic|article):([1-9]\d*)$/', $ref, $m) === 1) {
                $parsed[$ref] = [$m[1], (int) $m[2]];
            }
        }
        if ($parsed === []) {
            return [];
        }

        $unknown = [];
        $topicIds = array_values(array_unique(array_map(static fn ($p) => $p[1], array_filter($parsed, static fn ($p) => $p[0] === 'topic'))));
        $members = $this->guard('member_keywords', $unknown, fn () => $this->topicMembers($siteId, $topicIds), []);

        // Keyword set per record.
        $keywordsOf = [];
        foreach ($parsed as $ref => [$type, $id]) {
            $keywordsOf[$ref] = match ($type) {
                'keyword' => [$id],
                'topic' => array_keys($members[$id] ?? []),
                default => [],
            };
        }
        $allKeywords = array_values(array_unique(array_merge([], ...array_values($keywordsOf))));
        $phrases = $this->guard('keywords', $unknown, fn () => $this->phrases($allKeywords), []);
        $kwMembership = $this->guard('keyword_membership', $unknown, fn () => $this->keywordMembership($siteId, $allKeywords), []);
        $focusArticle = $this->guard('focus_articles', $unknown, fn () => $this->focusArticles($siteId, $allKeywords), []);
        $focusMatch = $this->guard('focus_keyword_articles', $unknown, fn () => $this->articlesByFocusPhrase($siteId, $lang, $phrases), []);
        $anchorLinks = $this->guard('internal_links_anchor', $unknown, fn () => $this->anchorLinks($siteId, $allKeywords), []);

        // Article set per record (deduplicated, with every relation that put it there).
        $articlesOf = [];
        foreach ($parsed as $ref => [$type, $id]) {
            $set = [];
            if ($type === 'article') {
                $set[$id]['self'] = true;
            }
            foreach ($keywordsOf[$ref] as $k) {
                if (isset($focusArticle[$k])) {
                    $set[$focusArticle[$k]]['focus_article'] = true;
                }
                $p = $phrases[$k] ?? null;
                foreach ($p !== null ? ($focusMatch[$p] ?? []) : [] as $a) {
                    $set[$a]['focus_keyword_match'] = true;
                }
                foreach ($anchorLinks[$k] ?? [] as $l) {
                    $set[$l['source']]['link_source'] = true;
                    if ($l['target'] !== null) {
                        $set[$l['target']]['link_target'] = true;
                    }
                }
            }
            $articlesOf[$ref] = $set;
        }
        $allArticles = array_values(array_unique(array_merge([], ...array_map('array_keys', array_values($articlesOf)))));
        $articleInfo = $this->guard('articles', $unknown, fn () => $this->articleInfo($siteId, $lang, $allArticles), []);
        $inboundLinks = $this->guard('internal_links_to_articles', $unknown, fn () => $this->inboundLinkCounts($siteId, array_keys($articleInfo)), []);
        $tasks = $this->guard('content_project_tasks', $unknown, fn () => $this->openTasks($siteId, array_keys($articleInfo), array_values($phrases)), ['by_article' => [], 'by_phrase' => []]);
        $reservations = $this->guard('reservations', $unknown, fn () => $this->reservations($siteId, array_keys($articleInfo), $allKeywords), ['article' => [], 'keyword' => []]);

        $out = [];
        foreach ($parsed as $ref => [$type, $id]) {
            $kw = $keywordsOf[$ref];
            // Only articles that exist in this website / language count (others are outside the boundary).
            $arts = array_intersect_key($articlesOf[$ref], $articleInfo);
            $articleRows = [];
            foreach ($arts as $aid => $rel) {
                $info = $articleInfo[$aid];
                $articleRows[] = $info + ['ref' => 'article:'.$aid, 'relations' => array_keys($rel), 'inbound_links' => $inboundLinks[$aid] ?? 0,
                    'open_tasks' => count($tasks['by_article'][$aid] ?? []), 'reserved' => isset($reservations['article'][$aid])];
            }
            usort($articleRows, static fn ($a, $b) => [($a['seo_score'] ?? 999), $a['ref']] <=> [($b['seo_score'] ?? 999), $b['ref']]);
            $linkIds = [];
            foreach ($kw as $k) {
                foreach ($anchorLinks[$k] ?? [] as $l) {
                    if (isset($articleInfo[$l['source']])) {
                        $linkIds[$l['id']] = $l + ['keyword_ref' => 'keyword:'.$k];
                    }
                }
            }
            $keywordRows = array_map(fn (int $k): array => [
                'ref' => 'keyword:'.$k, 'phrase' => $phrases[$k] ?? null,
                'membership' => $kwMembership[$k] ?? null,
                'focus_article_ref' => isset($focusArticle[$k]) ? 'article:'.$focusArticle[$k] : null,
            ], $kw);
            $taskRows = [];
            foreach (array_keys($arts) as $aid) {
                foreach ($tasks['by_article'][$aid] ?? [] as $t) {
                    $taskRows[$t['task_id']] = $t;
                }
            }
            foreach ($kw as $k) {
                foreach ($tasks['by_phrase'][$phrases[$k] ?? "\0"] ?? [] as $t) {
                    $taskRows[$t['task_id']] = $t;
                }
            }
            $resRows = [];
            foreach (array_keys($arts) as $aid) {
                foreach ($reservations['article'][$aid] ?? [] as $r) {
                    $resRows[$r['plan_ref'].':article:'.$aid] = $r + ['ref' => 'article:'.$aid];
                }
            }
            foreach ($kw as $k) {
                foreach ($reservations['keyword'][$k] ?? [] as $r) {
                    $resRows[$r['plan_ref'].':keyword:'.$k] = $r + ['ref' => 'keyword:'.$k];
                }
            }
            $locked = count(array_filter($keywordRows, static fn ($r) => ! empty($r['membership']['locked'])));
            $manual = count(array_filter($keywordRows, static fn ($r) => ($r['membership']['source'] ?? '') === 'manual'));
            $linksToArticles = array_sum(array_map(static fn ($a) => $a['inbound_links'], $articleRows));
            $counts = [
                'keywords' => count($kw),
                'articles' => count($articleRows),
                'articles_with_score' => count(array_filter($articleRows, static fn ($a) => $a['seo_score'] !== null)),
                'internal_links_anchor' => count($linkIds),
                'internal_links_to_articles' => $linksToArticles,
                'content_project_tasks' => count($taskRows),
                'reservations' => count($resRows),
                'locked_memberships' => $locked,
                'manual_memberships' => $manual,
            ];
            $out[$ref] = [
                'status' => $unknown === [] ? 'complete' : 'partial',
                'unknown' => array_values(array_unique($unknown)),
                'computed_at' => now()->toIso8601String(),
                'scope' => ['site_id' => $siteId, 'data_language' => $lang ?? 'all'],
                'counts' => $counts,
                'keywords' => array_slice($keywordRows, 0, $listLimit),
                'articles' => array_slice($articleRows, 0, $listLimit),
                'internal_links' => array_slice(array_values($linkIds), 0, $listLimit),
                'content_project_tasks' => array_slice(array_values($taskRows), 0, $listLimit),
                'reservations' => array_slice(array_values($resRows), 0, $listLimit),
                'truncated' => count($articleRows) > $listLimit || count($linkIds) > $listLimit || count($kw) > $listLimit,
                'operation_effects' => $this->effects($type, $counts),
            ];
        }

        return $out;
    }

    /**
     * What each operation would actually change versus what it keeps. Related records are not damage: moving a
     * keyword between topics changes one membership row; articles, links and content are untouched.
     *
     * @param  array<string, int>  $c
     * @return array<string, array<string, mixed>>
     */
    private function effects(string $type, array $c): array
    {
        $keep = ['articles' => $c['articles'], 'internal_links' => $c['internal_links_anchor'], 'keyword_identity' => true];
        return match ($type) {
            'keyword' => [
                'keyword.assign_topic' => ['changes' => ['topic_membership' => 1], 'preserves' => $keep + ['focus_article' => true], 'content_change' => false, 'destructive' => false,
                    'blocked_by' => $c['locked_memberships'] > 0 ? 'locked_membership' : null],
                'keyword.assign_group' => ['changes' => ['keyword_group_membership' => 1], 'preserves' => $keep, 'content_change' => false, 'destructive' => false],
                'keyword.exclude' => ['changes' => ['website_candidate_pool' => 1], 'preserves' => $keep + ['topic_membership' => true], 'content_change' => false, 'destructive' => false, 'reversible' => true],
                'keyword.normalize_content' => ['changes' => ['articles_needing_content_review' => $c['articles'], 'anchor_links_to_review' => $c['internal_links_anchor']], 'preserves' => ['article_ids' => true, 'urls' => true, 'keyword_identity' => true], 'content_change' => true, 'destructive' => false],
            ],
            'topic' => [
                'topic.exclude' => ['changes' => ['topic_mcp_visibility' => 1], 'preserves' => $keep + ['member_keywords' => $c['keywords']], 'content_change' => false, 'destructive' => false, 'reversible' => true],
                'topic.merge_into' => ['changes' => ['member_keywords_to_move' => $c['keywords'] - $c['locked_memberships']], 'preserves' => $keep, 'content_change' => false, 'destructive' => true,
                    'note' => 'decision only; merge is irreversible and not executed automatically'],
                'topic.normalize_content' => ['changes' => ['articles_needing_content_review' => $c['articles'], 'anchor_links_to_review' => $c['internal_links_anchor']], 'preserves' => ['article_ids' => true, 'urls' => true, 'keyword_identity' => true], 'content_change' => true, 'destructive' => false],
            ],
            default => [
                'article.quarantine' => ['changes' => ['candidate_pools' => 1], 'preserves' => ['wordpress_post' => true, 'inbound_links' => $c['internal_links_to_articles']], 'content_change' => false, 'destructive' => false, 'reversible' => true],
                'article.full_rewrite' => ['changes' => ['content' => 1], 'preserves' => ['article_id' => true, 'url' => true, 'inbound_links' => $c['internal_links_to_articles']], 'content_change' => true, 'destructive' => false],
            ],
        };
    }

    /**
     * @template T
     * @param  callable(): T  $fn
     * @param  T  $fallback
     * @return T
     */
    private function guard(string $family, array &$unknown, callable $fn, mixed $fallback): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            $unknown[] = $family;
            Log::warning('plan_v2.dependency_analysis.family_failed', ['family' => $family, 'error' => $e->getMessage()]);

            return $fallback;
        }
    }

    /** @param list<int> $topicIds @return array<int, array<int, true>> */
    private function topicMembers(int $siteId, array $topicIds): array
    {
        $out = [];
        if ($topicIds === []) {
            return $out;
        }
        foreach (DB::connection(self::C)->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('topic_id', $topicIds)->get(['topic_id', 'keyword_id']) as $r) {
            $out[(int) $r->topic_id][(int) $r->keyword_id] = true;
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, string> keyword id → lowercase trimmed phrase */
    private function phrases(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('keywords')->whereIn('id', $chunk)->get(['id', 'phrase']) as $r) {
                $out[(int) $r->id] = mb_strtolower(trim((string) $r->phrase));
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, array<string, mixed>> */
    private function keywordMembership(int $siteId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_topic_keywords as tk')->join('seo_topics as t', 't.id', '=', 'tk.topic_id')
                ->where('tk.site_id', $siteId)->whereIn('tk.keyword_id', $chunk)->get(['tk.keyword_id', 't.id', 't.name', 'tk.is_locked', 'tk.source']) as $r) {
                $out[(int) $r->keyword_id] = ['topic_ref' => 'topic:'.(int) $r->id, 'topic_name' => (string) $r->name, 'locked' => (bool) $r->is_locked, 'source' => (string) $r->source];
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, int> keyword → focus article id */
    private function focusArticles(int $siteId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('keyword_meta')->whereIn('keyword_id', $chunk)->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))->get(['keyword_id', 'meta_value']) as $r) {
                if ((int) $r->meta_value > 0) {
                    $out[(int) $r->keyword_id] = (int) $r->meta_value;
                }
            }
        }

        return $out;
    }

    /** @param array<int, string> $phrases @return array<string, list<int>> lowercase phrase → article ids */
    private function articlesByFocusPhrase(int $siteId, ?string $lang, array $phrases): array
    {
        $norm = array_values(array_unique(array_filter($phrases, static fn ($p) => $p !== '')));
        $out = [];
        foreach (array_chunk($norm, 500) as $chunk) {
            $q = DB::connection(self::C)->table('article_meta as m')->join('articles as a', 'a.id', '=', 'm.article_id')
                ->where('a.site_id', $siteId)->whereNull('a.deleted_at')->whereIn('m.meta_key', self::FOCUS_KEYS)
                ->whereIn(DB::raw('LOWER(TRIM(m.meta_value))'), $chunk);
            if ($lang !== null) {
                $q->where('a.language', $lang);
            }
            foreach ($q->get(['m.article_id', DB::raw('LOWER(TRIM(m.meta_value)) as p')]) as $r) {
                $out[(string) $r->p][] = (int) $r->article_id;
            }
        }

        return array_map(static fn ($ids) => array_values(array_unique($ids)), $out);
    }

    /** @param list<int> $ids @return array<int, list<array{id: int, source: int, target: ?int, anchor: string}>> */
    private function anchorLinks(int $siteId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_link_maps as l')->join('articles as a', 'a.id', '=', 'l.source_article_id')
                ->where('a.site_id', $siteId)->whereNull('a.deleted_at')->whereIn('l.keyword_id', $chunk)
                ->get(['l.id', 'l.keyword_id', 'l.source_article_id', 'l.target_article_id', 'l.anchor_text', 'l.link_type']) as $r) {
                $out[(int) $r->keyword_id][] = ['id' => (int) $r->id, 'source' => (int) $r->source_article_id, 'target' => $r->target_article_id !== null ? (int) $r->target_article_id : null,
                    'anchor' => mb_substr((string) $r->anchor_text, 0, 200), 'link_type' => (string) $r->link_type,
                    'source_ref' => 'article:'.(int) $r->source_article_id, 'target_ref' => $r->target_article_id !== null ? 'article:'.(int) $r->target_article_id : null];
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, array<string, mixed>> only articles inside the website / language boundary */
    private function articleInfo(int $siteId, ?string $lang, array $ids): array
    {
        $db = DB::connection(self::C);
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $q = $db->table('articles')->where('site_id', $siteId)->whereIn('id', $chunk)->whereNull('deleted_at');
            if ($lang !== null) {
                $q->where('language', $lang);
            }
            foreach ($q->get(['id', 'title', 'status', 'language']) as $r) {
                $out[(int) $r->id] = ['title' => (string) $r->title, 'status' => (string) $r->status, 'language' => (string) $r->language,
                    'published' => in_array((string) $r->status, SeoArticle::PUBLISHED_STATUSES, true), 'url' => null, 'focus_keyword' => null, 'seo_score' => null];
            }
        }
        $found = array_keys($out);
        foreach (array_chunk($found, 1000) as $chunk) {
            foreach ($db->table('article_meta')->whereIn('article_id', $chunk)->whereIn('meta_key', array_merge(['wp_permalink'], self::FOCUS_KEYS))->get(['article_id', 'meta_key', 'meta_value']) as $m) {
                $a = (int) $m->article_id;
                if ($m->meta_key === 'wp_permalink') {
                    $out[$a]['url'] = ((string) $m->meta_value) ?: null;
                } elseif ($out[$a]['focus_keyword'] === null && trim((string) $m->meta_value) !== '') {
                    $out[$a]['focus_keyword'] = (string) $m->meta_value;
                }
            }
            if (Schema::connection(self::C)->hasTable('seo_article_profiles')) {
                foreach ($db->table('seo_article_profiles')->whereIn('article_id', $chunk)->get(['article_id', 'seo_score']) as $s) {
                    $out[(int) $s->article_id]['seo_score'] = $s->seo_score !== null ? (float) $s->seo_score : null;
                }
            }
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, int> article → internal links pointing to it */
    private function inboundLinkCounts(int $siteId, array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_link_maps as l')->join('articles as a', 'a.id', '=', 'l.source_article_id')
                ->where('a.site_id', $siteId)->whereNull('a.deleted_at')->where('l.link_type', 'internal')->whereIn('l.target_article_id', $chunk)
                ->selectRaw('l.target_article_id as t, COUNT(*) as n')->groupBy('l.target_article_id')->get() as $r) {
                $out[(int) $r->t] = (int) $r->n;
            }
        }

        return $out;
    }

    /**
     * @param  list<int>  $articleIds
     * @param  list<string>  $phrases
     * @return array{by_article: array<int, list<array<string, mixed>>>, by_phrase: array<string, list<array<string, mixed>>>}
     */
    private function openTasks(int $siteId, array $articleIds, array $phrases): array
    {
        $base = fn () => DB::connection(self::C)->table('seo_project_tasks as t')->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('p.archived_at')->whereNull('t.archived_at')
            ->whereNotIn('t.status', [SeoProjectTask::STATUS_CANCELLED, SeoProjectTask::STATUS_ARCHIVED])
            ->where(static fn ($w) => $w->where('t.site_id', $siteId)->orWhere(static fn ($l) => $l->whereNull('t.site_id')->where('p.site_id', $siteId)));
        $row = static fn ($t): array => ['task_id' => (int) $t->id, 'project_id' => (int) $t->project_id, 'project' => (string) $t->name, 'status' => (string) $t->status, 'type' => (string) $t->type,
            'article_ref' => $t->article_id ? 'article:'.(int) $t->article_id : null, 'keyword' => (string) ($t->keyword ?? '')];
        $out = ['by_article' => [], 'by_phrase' => []];
        foreach (array_chunk($articleIds, 1000) as $chunk) {
            foreach ($base()->whereIn('t.article_id', $chunk)->get(['t.id', 't.project_id', 'p.name', 't.status', 't.type', 't.article_id', 't.keyword']) as $t) {
                $out['by_article'][(int) $t->article_id][] = $row($t);
            }
        }
        $norm = array_values(array_unique(array_filter($phrases)));
        foreach (array_chunk($norm, 500) as $chunk) {
            foreach ($base()->whereIn(DB::raw('LOWER(TRIM(t.keyword))'), $chunk)->get(['t.id', 't.project_id', 'p.name', 't.status', 't.type', 't.article_id', 't.keyword']) as $t) {
                $out['by_phrase'][mb_strtolower(trim((string) $t->keyword))][] = $row($t);
            }
        }

        return $out;
    }

    /**
     * Active Content Plan reservations (plans still open, items not excluded/failed).
     *
     * @param  list<int>  $articleIds
     * @param  list<int>  $keywordIds
     * @return array{article: array<int, list<array<string, mixed>>>, keyword: array<int, list<array<string, mixed>>>}
     */
    private function reservations(int $siteId, array $articleIds, array $keywordIds): array
    {
        $out = ['article' => [], 'keyword' => []];
        if (! Schema::connection(self::C)->hasTable('seo_content_plan_items')) {
            return $out;
        }
        foreach (['article' => $articleIds, 'keyword' => $keywordIds] as $type => $ids) {
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach (DB::connection(self::C)->table('seo_content_plan_items as i')->join('seo_content_plans as p', 'p.id', '=', 'i.plan_id')
                    ->where('i.site_id', $siteId)->where('i.object_type', $type)->whereIn('i.object_id', $chunk)
                    ->whereIn('p.status', [SeoContentPlan::STATUS_CANDIDATES, SeoContentPlan::STATUS_IDEAS, SeoContentPlan::STATUS_PUBLISHING])
                    ->whereIn('i.state', [SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_TRANSFERRED])
                    ->get(['i.object_id', 'p.plan_ref', 'p.status', 'i.state']) as $r) {
                    $out[$type][(int) $r->object_id][] = ['plan_ref' => (string) $r->plan_ref, 'plan_status' => (string) $r->status, 'state' => (string) $r->state];
                }
            }
        }

        return $out;
    }
}
