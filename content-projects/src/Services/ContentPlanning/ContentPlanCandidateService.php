<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility;

use Omnichannel\Addons\Content\Enums\ContentType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;

/**
 * Step 1 Candidate Selection — deterministic, backend-authoritative eligibility (the Agent never decides
 * eligibility, it decides what to do with eligible candidates).
 *
 * Rewrite (article) candidates: published, not deleted, website + language, Article Scope:
 *   outside_projects (default) = no task in any non-Draft Content Project, active or archived;
 *   inside_projects            = at least one such task (active or archived Projects);
 *   entire_site                = both.
 * New-content (keyword) candidates: the website's keyword inventory without a focus article on this website,
 *   excluding SEO-hidden keywords (planning soft-hide). "MCP excluded" keywords stay eligible (still SEO-eligible
 *   by definition of that flag).
 * Always excluded: persistent Quarantine, reservations of active Content Plans, and objects already in
 * conflicting planning work (an open task in a Draft or a not-finished Content Project task).
 * Rewrite batches also exclude WordPress pages (B-89): the authoritative WordPress post type from sync
 * (`content_type` / `wp_post_type` = page). That covers WooCommerce system pages (Shop, Cart, Checkout,
 * My Account are always pages) and business pages (About, Contact, policies), which are reviewed separately.
 * Posts, products and category terms stay eligible. Pages are only left out of selection: never quarantined,
 * changed or deleted.
 * No is_improved flag; SEO Score is only one ordering signal.
 */
final class ContentPlanCandidateService
{
    /** Task states that are finished history (not conflicting planning work). */
    private const FINISHED_TASK_STATES = [
        SeoProjectTask::STATUS_COMPLETED,
        SeoProjectTask::STATUS_CANCELLED,
        SeoProjectTask::STATUS_ARCHIVED,
    ];

    public function __construct(private readonly ContentQuarantineService $quarantine) {}

    /**
     * Live statistics for the Step 1 controls (counts after scope and exclusions).
     *
     * @return array<string, mixed>
     */
    public function stats(int $siteId, ?string $language, string $scope): array
    {
        $scope = $this->scope($scope);
        $lang = $this->lang($language);
        $rewrite = (clone $this->rewriteQuery($siteId, $lang, $scope))->count();
        $new = (clone $this->newQuery($siteId, $lang))->count();

        $base = $this->publishedArticles($siteId, $lang);
        $this->applyScope($base, $scope);
        // Which ranking signal the candidate order can actually use (owner correction item 10): reported, not hidden.
        $scored = Schema::connection('omi_seo_ai')->hasTable('seo_article_profiles')
            ? (clone $this->rewriteQuery($siteId, $lang, $scope))->join('seo_article_profiles as osp', 'osp.article_id', '=', 'a.id')->whereNotNull('osp.seo_score')->count()
            : 0;
        $volumeKey = KeywordMetaKey::siteSearchVolume($siteId);
        $withVolume = (clone $this->newQuery($siteId, $lang))->whereIn('keywords.id', DB::connection('omi_seo_ai')->table('keyword_meta')->select('keyword_id')->where('meta_key', $volumeKey)->whereNotNull('meta_value'))->count();

        return [
            'ordering' => [
                'rewrite' => $scored > 0 ? 'seo_score_asc_then_oldest_update' : 'oldest_update_first',
                'rewrite_with_seo_score' => $scored,
                'new' => $withVolume > 0 ? 'search_volume_desc' : 'keyword_id',
                'new_with_search_volume' => $withVolume,
            ],
            'site_ref' => 'site:'.$siteId,
            'data_language' => $lang ?? 'all',
            'article_scope' => $scope,
            'rewrite' => [
                'eligible' => $rewrite,
                'in_scope' => (clone $base)->count(),
                'quarantined' => (clone $base)->whereIn('a.id', $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_ARTICLE))->count(),
                'focus_keyword_quarantined' => count($this->focusExcluded($siteId)),
                'reserved' => (clone $base)->whereIn('a.id', $this->reservedIds($siteId, 'article'))->count(),
                'in_planning_work' => (clone $base)->whereIn('a.id', $this->articlesInOpenWork($siteId))->count(),
                'wordpress_pages_excluded' => (clone $base)->whereExists($this->wordpressPageMeta())->count(),
            ],
            'new' => [
                'eligible' => $new,
                'quarantined' => $this->quarantine->count($siteId, SeoContentQuarantine::TYPE_KEYWORD),
                'reserved' => DB::connection('omi_seo_ai')->table('seo_content_plan_items as i')
                    ->join('seo_content_plans as p', 'p.id', '=', 'i.plan_id')
                    ->where('i.site_id', $siteId)->where('i.object_type', 'keyword')->whereNotNull('i.reservation_key')->count(),
            ],
        ];
    }

    /**
     * Allocation for a request (count + ratio). Never changes the requested ratio: a shortage is reported.
     *
     * @return array{requested: int, rewrite_percent: int, rewrite_wanted: int, new_wanted: int, rewrite_available: int, new_available: int, shortage: array{rewrite: int, new: int}, satisfiable: bool}
     */
    public function allocation(int $siteId, ?string $language, string $scope, int $count, int $rewritePercent): array
    {
        $count = max(1, min(200, $count));
        $rewritePercent = max(0, min(100, $rewritePercent));
        $rewriteWanted = (int) round($count * $rewritePercent / 100);
        $newWanted = $count - $rewriteWanted;
        $stats = $this->stats($siteId, $language, $scope);
        $ra = (int) $stats['rewrite']['eligible'];
        $na = (int) $stats['new']['eligible'];
        $shortage = ['rewrite' => max(0, $rewriteWanted - $ra), 'new' => max(0, $newWanted - $na)];

        return [
            'requested' => $count,
            'rewrite_percent' => $rewritePercent,
            'rewrite_wanted' => $rewriteWanted,
            'new_wanted' => $newWanted,
            'rewrite_available' => $ra,
            'new_available' => $na,
            'shortage' => $shortage,
            'satisfiable' => $shortage['rewrite'] === 0 && $shortage['new'] === 0,
        ];
    }

    /**
     * Ordered eligible article candidates with decision evidence (lowest SEO Score first, unknown last).
     *
     * @return list<array<string, mixed>>
     */
    public function rewriteCandidates(int $siteId, ?string $language, string $scope, int $limit, array $excludeIds = [], array $onlyIds = []): array
    {
        $lang = $this->lang($language);
        $q = $this->rewriteQuery($siteId, $lang, $this->scope($scope));
        if ($excludeIds !== []) {
            $q->whereNotIn('a.id', $excludeIds);
        }
        if ($onlyIds !== []) {
            $q->whereIn('a.id', $onlyIds);
        }
        $hasProfiles = Schema::connection('omi_seo_ai')->hasTable('seo_article_profiles');
        if ($hasProfiles) {
            $q->leftJoin('seo_article_profiles as sp', 'sp.article_id', '=', 'a.id')
                ->orderByRaw('CASE WHEN sp.seo_score IS NULL THEN 1 ELSE 0 END')
                ->orderBy('sp.seo_score')
                ->addSelect(['sp.seo_score', 'sp.internal_link_count']);
        }
        // Without an SEO Score the old order fell back to article id (consecutive early IDs). Prefer the content
        // that has gone longest without an update, then id for determinism (allocation() reports the signal used).
        $rows = $q->orderBy('a.updated_at')->orderBy('a.id')->limit(max(1, min(500, $limit)))
            ->addSelect(['a.id', 'a.title', 'a.slug', 'a.language', 'a.updated_at'])->get();
        $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $meta = $this->articleMeta($ids, ['wp_permalink', 'meta_description', ...self::FOCUS_KEYS]);
        $inside = $ids === [] ? [] : array_fill_keys($this->articlesWithProjectHistory($siteId)->whereIn('t.article_id', $ids)->pluck('t.article_id')->map(static fn ($v): int => (int) $v)->all(), true);

        return $rows->map(static fn ($r): array => [
            'ref' => 'article:'.(int) $r->id,
            'object_type' => 'article',
            'object_id' => (int) $r->id,
            'title' => (string) $r->title,
            'url' => $meta[(int) $r->id]['wp_permalink'] ?? null,
            'focus_keyword' => self::focusKeyword($meta[(int) $r->id] ?? []),
            'meta_description' => $meta[(int) $r->id]['meta_description'] ?? null,
            'language' => (string) $r->language,
            'seo_score' => isset($r->seo_score) && $r->seo_score !== null ? (float) $r->seo_score : null,
            'internal_link_count' => isset($r->internal_link_count) ? (int) $r->internal_link_count : null,
            'in_content_project_history' => isset($inside[(int) $r->id]),
            'updated_at' => (string) $r->updated_at,
        ])->all();
    }

    /**
     * Ordered eligible keyword candidates (highest website search volume first, unknown last).
     *
     * @return list<array<string, mixed>>
     */
    public function newCandidates(int $siteId, ?string $language, int $limit, array $excludeIds = [], array $onlyIds = []): array
    {
        $q = $this->newQuery($siteId, $this->lang($language));
        if ($excludeIds !== []) {
            $q->whereNotIn('keywords.id', $excludeIds);
        }
        if ($onlyIds !== []) {
            $q->whereIn('keywords.id', $onlyIds);
        }
        $volumeKey = KeywordMetaKey::siteSearchVolume($siteId);
        $q->leftJoin('keyword_meta as kv', static function ($j) use ($volumeKey): void {
            $j->on('kv.keyword_id', '=', 'keywords.id')->where('kv.meta_key', '=', $volumeKey);
        })
            ->orderByRaw('CASE WHEN kv.meta_value IS NULL THEN 1 ELSE 0 END')
            ->orderByRaw($this->intCast('kv.meta_value').' DESC')
            ->orderBy('keywords.id');
        $rows = $q->limit(max(1, min(500, $limit)))->get(['keywords.id', 'keywords.phrase', 'keywords.type', 'kv.meta_value as search_volume']);

        return $rows->map(static fn ($r): array => [
            'ref' => 'keyword:'.(int) $r->id,
            'object_type' => 'keyword',
            'object_id' => (int) $r->id,
            'phrase' => (string) $r->phrase,
            'type' => (string) ($r->type ?? ''),
            'search_volume' => is_numeric($r->search_volume) ? (int) $r->search_volume : null,
        ])->all();
    }

    /**
     * One page of the FULL eligible keyword range (keyset by id), for Planning: same eligibility as newCandidates.
     *
     * @return array{items: list<array<string, mixed>>, next_after: ?int}
     */
    public function newCandidatePage(int $siteId, ?string $language, int $afterId, int $limit = 500): array
    {
        $limit = max(1, min(500, $limit));
        $ids = $this->newQuery($siteId, $this->lang($language))
            ->where('keywords.id', '>', max(0, $afterId))
            ->reorder()->orderBy('keywords.id')->limit($limit)
            ->pluck('keywords.id')->map(static fn ($v): int => (int) $v)->unique()->values()->all();
        if ($ids === []) {
            return ['items' => [], 'next_after' => null];
        }

        return ['items' => $this->newCandidates($siteId, $language, $limit, [], $ids), 'next_after' => count($ids) < $limit ? null : max($ids)];
    }

    /**
     * One page of the FULL eligible article range (keyset by id), for Planning: same eligibility as rewriteCandidates.
     *
     * @return array{items: list<array<string, mixed>>, next_after: ?int}
     */
    public function rewriteCandidatePage(int $siteId, ?string $language, string $scope, int $afterId, int $limit = 500): array
    {
        $limit = max(1, min(500, $limit));
        $ids = $this->rewriteQuery($siteId, $this->lang($language), $this->scope($scope))
            ->where('a.id', '>', max(0, $afterId))
            // Explicit select: the scope joins can leave an empty column list, and pluck() keeps it (MySQL: "select  from").
            ->select('a.id')->reorder()->orderBy('a.id')->limit($limit)
            ->pluck('id')->map(static fn ($v): int => (int) $v)->unique()->values()->all();
        if ($ids === []) {
            return ['items' => [], 'next_after' => null];
        }
        $items = $this->rewriteCandidates($siteId, $language, $scope, $limit, [], $ids);
        $types = $this->articleMeta($ids, ['wp_post_type']);
        foreach ($items as $i => $item) {
            $items[$i]['wp_post_type'] = $types[(int) $item['object_id']]['wp_post_type'] ?? null;
        }

        return ['items' => $items, 'next_after' => count($ids) < $limit ? null : max($ids)];
    }

    /**
     * Re-check a single object right before reservation (prevents races with the UI counts).
     */
    public function isEligible(int $siteId, ?string $language, string $scope, string $objectType, int $objectId): bool
    {
        $lang = $this->lang($language);
        if ($objectType === 'article') {
            return $this->rewriteQuery($siteId, $lang, $this->scope($scope))->select('a.id')->where('a.id', $objectId)->exists();
        }

        return $this->newQuery($siteId, $lang)->where('keywords.id', $objectId)->exists();
    }

    /** V0.4 explicit mode: the candidate row (same shape as parameter mode) for one exact record, or null. */
    public function candidateRow(int $siteId, ?string $language, string $scope, string $objectType, int $objectId): ?array
    {
        $rows = $objectType === 'article'
            ? $this->rewriteCandidates($siteId, $language, $scope, 1, [], [$objectId])
            : $this->newCandidates($siteId, $language, 1, [], [$objectId]);

        return $rows[0] ?? null;
    }

    /** V0.4 explicit mode: why an exact record is not eligible (reported to the Manager; never substituted). */
    public function ineligibilityReason(int $siteId, ?string $language, string $objectType, int $objectId): string
    {
        $lang = $this->lang($language);
        $db = DB::connection('omi_seo_ai');
        $scope = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class);
        if ($objectType === 'keyword' && in_array($objectId, $scope->outdatedKeywordIds($siteId), true)) {
            return 'outdated_keyword';
        }
        if ($db->table('seo_content_quarantines')->where('site_id', $siteId)->where('object_type', $objectType)->where('object_id', $objectId)->exists()) {
            return 'quarantined_or_excluded';
        }
        if ((clone $this->reservedIds($siteId, $objectType))->where('object_id', $objectId)->exists()) {
            return 'reserved_by_active_content_plan';
        }
        if ($objectType === 'article') {
            if (! $this->publishedArticles($siteId, $lang)->where('a.id', $objectId)->exists()) {
                return 'not_published_in_website_or_language';
            }
            if ($this->articlesInOpenWork($siteId)->where('t.article_id', $objectId)->exists()) {
                return 'in_open_content_project_work';
            }
            if ($this->publishedArticles($siteId, $lang)->where('a.id', $objectId)->whereExists($this->wordpressPageMeta())->exists()) {
                return 'wordpress_page_not_in_rewrite_batches';
            }

            return 'not_eligible';
        }
        if (! app(KeywordUiInventoryQuery::class)->baseQuery($siteId, $lang !== null ? [$lang] : null)->whereKey($objectId)->exists()) {
            return 'not_in_website_keyword_inventory';
        }
        if ($db->table('keyword_meta')->where('keyword_id', $objectId)->where('meta_key', KeywordMetaKey::siteMainArticleId($siteId))->where('meta_value', '!=', '')->where('meta_value', '!=', '0')->exists()) {
            return 'already_has_focus_article';
        }
        if ($db->table('keyword_meta')->where('keyword_id', $objectId)->where('meta_key', KeywordMetaKey::SeoHidden->value)->where('meta_value', '1')->exists()) {
            return 'hidden_from_seo';
        }

        return 'in_open_content_project_work_or_covered';
    }

    /** Meta keys that hold a page's focus keyword, the current one first. */
    public const FOCUS_KEYS = ['seo_focus_keyword', 'rank_math_focus_keyword', 'focus_keyword'];

    /** @param  array<string, mixed>  $meta  meta_key => value; the first keyword of a comma list is the main one */
    public static function focusKeyword(array $meta): ?string
    {
        foreach (self::FOCUS_KEYS as $key) {
            $keyword = trim(explode(',', (string) ($meta[$key] ?? ''))[0]);
            if ($keyword !== '') {
                return $keyword;
            }
        }

        return null;
    }

    public function scope(string $scope): string
    {
        return in_array($scope, SeoContentPlan::SCOPES, true) ? $scope : SeoContentPlan::SCOPE_OUTSIDE;
    }

    public function lang(?string $language): ?string
    {
        $l = strtolower(trim((string) $language));

        return $l === '' || $l === 'all' ? null : $l;
    }

    /** @return list<int> articles excluded from growth only because their focus keyword is quarantined (V0.6). */
    private function focusExcluded(int $siteId): array
    {
        if (! class_exists(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class)) {
            return [];
        }
        $out = [];
        foreach (app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class)->articleReasons($siteId) as $id => $r) {
            if (! in_array('quarantined', $r['reasons'], true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function rewriteQuery(int $siteId, ?string $lang, string $scope): Builder
    {
        $q = $this->publishedArticles($siteId, $lang);
        $this->applyScope($q, $scope);

        $q->whereNotIn('a.id', $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_ARTICLE));
        // V0.6 growth scope: articles whose focus keyword is quarantined leave the growth candidates too.
        foreach (array_chunk($this->focusExcluded($siteId), 1000) as $chunk) {
            $q->whereNotIn('a.id', $chunk);
        }

        return $q
            ->whereNotIn('a.id', $this->reservedIds($siteId, 'article'))
            ->whereNotIn('a.id', $this->articlesInOpenWork($siteId))
            ->whereNotExists($this->wordpressPageMeta())
            ->select([]);
    }

    /** Correlated subquery: the article is a WordPress page per its synced post type (B-89). */
    private function wordpressPageMeta(): \Closure
    {
        return static function ($q): void {
            $q->selectRaw('1')->from('article_meta as pm')
                ->whereColumn('pm.article_id', 'a.id')
                ->whereIn('pm.meta_key', [ArticleContentClassification::META_CONTENT_TYPE, ArticleContentClassification::META_WP_POST_TYPE])
                ->where('pm.meta_value', ContentType::Page->value);
        };
    }

    private function publishedArticles(int $siteId, ?string $lang): Builder
    {
        $q = DB::connection('omi_seo_ai')->table('articles as a')
            ->where('a.site_id', $siteId)
            ->whereIn('a.status', SeoArticle::PUBLISHED_STATUSES);
        // Rewrite Eligibility: WP-observed status wins over the articles.status mirror (WP Draft out).
        ArticleRewriteEligibility::applyCandidateFilter($q, 'a');
        if (Schema::connection('omi_seo_ai')->hasColumn('articles', 'deleted_at')) {
            $q->whereNull('a.deleted_at');
        }
        if ($lang !== null) {
            $q->where('a.language', $lang);
        }

        return $q;
    }

    private function applyScope(Builder $q, string $scope): void
    {
        if ($scope === SeoContentPlan::SCOPE_ALL) {
            return;
        }
        $history = $this->articlesWithProjectHistory(null)->select('t.article_id');
        $scope === SeoContentPlan::SCOPE_INSIDE ? $q->whereIn('a.id', $history) : $q->whereNotIn('a.id', $history);
    }

    /**
     * Tasks of real Content Projects (active or archived; Drafts and Plan Drafts are planning, not membership).
     */
    private function articlesWithProjectHistory(?int $siteId): Builder
    {
        $q = DB::connection('omi_seo_ai')->table('seo_project_tasks as t')
            ->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->whereNotNull('t.article_id')
            ->where('p.status', '!=', SeoProject::STATUS_DRAFT);
        if ($siteId !== null) {
            $q->where('t.site_id', $siteId);
        }

        return $q;
    }

    /** Articles in conflicting planning work: open task in a live Draft or in a not-finished live Content Project. */
    private function articlesInOpenWork(int $siteId): Builder
    {
        return $this->openTasks($siteId)->whereNotNull('t.article_id')->select('t.article_id');
    }

    private function openTasks(int $siteId): Builder
    {
        $q = DB::connection('omi_seo_ai')->table('seo_project_tasks as t')
            ->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('p.archived_at')
            ->whereNull('t.archived_at')
            ->whereNotIn('t.status', self::FINISHED_TASK_STATES)
            ->where(static function ($w) use ($siteId): void {
                $w->where('t.site_id', $siteId)->orWhere(static function ($legacy) use ($siteId): void {
                    $legacy->whereNull('t.site_id')->where('p.site_id', $siteId);
                });
            });
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'deleted_at')) {
            $q->whereNull('t.deleted_at');
        }

        return $q;
    }

    private function reservedIds(int $siteId, string $type): Builder
    {
        return DB::connection('omi_seo_ai')->table('seo_content_plan_items')
            ->select('object_id')->where('site_id', $siteId)->where('object_type', $type)->whereNotNull('reservation_key');
    }

    private function newQuery(int $siteId, ?string $lang): Builder
    {
        $inventory = app(KeywordUiInventoryQuery::class)->baseQuery($siteId, $lang !== null ? [$lang] : null)->toBase();
        $mainKey = KeywordMetaKey::siteMainArticleId($siteId);
        $db = DB::connection('omi_seo_ai');

        return $inventory
            // Focus article on this website (site-scoped SoT) → not a new-content gap.
            ->whereNotIn('keywords.id', $db->table('keyword_meta')->select('keyword_id')->where('meta_key', $mainKey)->where('meta_value', '!=', '')->where('meta_value', '!=', '0'))
            // Legacy global focus article that lives on this website (read fallback of KeywordMetaRepository).
            ->whereNotIn('keywords.id', $db->table('keyword_meta as km')->join('articles as la', DB::raw($this->intCast('km.meta_value')), '=', 'la.id')
                ->select('km.keyword_id')->where('km.meta_key', KeywordMetaKey::MainArticleId->value)->where('la.site_id', $siteId))
            ->whereNotIn('keywords.id', $db->table('keyword_meta')->select('keyword_id')->where('meta_key', KeywordMetaKey::SeoHidden->value)->where('meta_value', '1'))
            ->whereNotIn('keywords.id', $this->quarantine->idSubquery($siteId, SeoContentQuarantine::TYPE_KEYWORD))
            ->whereNotIn('keywords.id', app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class)->caseStudyKeywordIds($siteId))
            ->whereNotIn('keywords.id', app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class)->outdatedKeywordIds($siteId))
            ->whereNotIn('keywords.id', $this->reservedIds($siteId, 'keyword'))
            ->whereRaw('LOWER(TRIM(keywords.phrase)) NOT IN ('.$this->openKeywordSql($siteId, $bindings).')', $bindings);
    }

    private function intCast(string $column): string
    {
        return DB::connection('omi_seo_ai')->getDriverName() === 'pgsql'
            ? "CAST(NULLIF(regexp_replace({$column}, '[^0-9]', '', 'g'), '') AS BIGINT)"
            : "CAST({$column} AS SIGNED)";
    }

    /** @param-out list<mixed> $bindings */
    private function openKeywordSql(int $siteId, ?array &$bindings): string
    {
        $sub = $this->openTasks($siteId)->whereNotNull('t.keyword')->selectRaw('LOWER(TRIM(t.keyword))');
        $bindings = $sub->getBindings();

        return $sub->toSql();
    }

    /**
     * @param  list<int>  $ids
     * @param  list<string>  $keys
     * @return array<int, array<string, string>>
     */
    private function articleMeta(array $ids, array $keys): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('article_meta')->whereIn('article_id', $ids)->whereIn('meta_key', $keys)->get(['article_id', 'meta_key', 'meta_value']) as $m) {
            $out[(int) $m->article_id][(string) $m->meta_key] = (string) $m->meta_value;
        }

        return $out;
    }
}
