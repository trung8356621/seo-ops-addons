<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\PlanV2;

use App\Api\ExternalAgent\ExternalAgentReadLedger;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;

/**
 * Native Manager V0.4 (Plan V2, WP3) — runtime population bindings and the retrieval ledger.
 *
 * Bindings are system-computed totals the Agent must reference by id (never a free description). The ledger is
 * what this connection's MCP reads actually delivered under the conversation's ledger key; coverage and the next
 * page are derived from it, never from the Agent.
 */
final class PlanV2ContextService
{
    public function __construct(private readonly ContentPlanCandidateService $candidates) {}

    /** @return array<string, array{label: string, item_type: string, total: int, source: string}> */
    public function bindings(int $siteId, ?string $language, string $scope = 'outside_projects'): array
    {
        $lang = $this->candidates->lang($language);
        // V0.6 growth scope (D-125): populations exclude quarantined keywords and articles whose focus keyword is
        // quarantined, exactly like the MCP reads that fill the ledger (same totals on both sides).
        $growth = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class);
        $kq = app(KeywordUiInventoryQuery::class)->baseQuery($siteId, $lang !== null ? [$lang] : null);
        foreach (array_chunk($growth->excludedKeywordIds($siteId), 1000) as $chunk) {
            $kq->whereNotIn('keywords.id', $chunk);
        }
        $keywords = $kq->count();
        $aq = DB::connection('omi_seo_ai')->table('articles')->where('site_id', $siteId)->whereNull('deleted_at')
            ->whereIn('status', SeoArticle::PUBLISHED_STATUSES)->when($lang !== null, static fn ($q) => $q->where('language', $lang));
        \Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility::applyCandidateFilter($aq, 'articles');
        foreach (array_chunk($growth->excludedArticleIds($siteId, $lang), 1000) as $chunk) {
            $aq->whereNotIn('id', $chunk);
        }
        $articles = $aq->count();
        $topics = DB::connection('omi_seo_ai')->table('seo_topics')->where('site_id', $siteId)->count();
        $stats = $this->candidates->stats($siteId, $lang, $scope);

        return [
            'keywords.all' => ['label' => 'Từ khóa của website (phạm vi sạch)', 'item_type' => 'keyword', 'total' => $keywords, 'source' => 'keyword_inventory.summary.keyword_total'],
            'articles.all' => ['label' => 'Bài đã xuất bản của website (phạm vi sạch)', 'item_type' => 'article', 'total' => $articles, 'source' => 'articles.published'],
            'topics.all' => ['label' => 'Chủ đề của website', 'item_type' => 'topic', 'total' => $topics, 'source' => 'seo_topics'],
            'content_plan.new_eligible' => ['label' => 'Từ khóa đủ điều kiện Bài mới', 'item_type' => 'keyword', 'total' => (int) $stats['new']['eligible'], 'source' => 'content_plans.stats.new.eligible'],
            'content_plan.rewrite_eligible' => ['label' => 'Bài đủ điều kiện Viết lại', 'item_type' => 'article', 'total' => (int) $stats['rewrite']['eligible'], 'source' => 'content_plans.stats.rewrite.eligible'],
        ];
    }

    /**
     * Existing semantic structure (Keyword Groups + Topics) the Agent may reference in keyword.assign_group /
     * keyword.assign_topic — read from the current semantic infrastructure; no clustering is computed here.
     *
     * @return array{groups: list<array<string, mixed>>, topics: list<array<string, mixed>>, groups_total: int, topics_total: int, limit: int}
     */
    public function semantic(int $siteId, int $limit = 150): array
    {
        $db = DB::connection('omi_seo_ai');
        $groups = $db->table('seo_keyword_groups as g')->leftJoin('seo_keyword_group_keywords as gk', static fn ($j) => $j->on('gk.group_id', '=', 'g.id')->on('gk.site_id', '=', 'g.site_id'))
            ->where('g.site_id', $siteId)->groupBy('g.id', 'g.name', 'g.is_locked', 'g.source')
            ->selectRaw('g.id, g.name, g.is_locked, g.source, COUNT(gk.id) as size')->orderByDesc('size')->orderBy('g.id')->limit($limit)->get();
        $topics = $db->table('seo_topics as t')->leftJoin('seo_topic_keywords as tk', static fn ($j) => $j->on('tk.topic_id', '=', 't.id')->on('tk.site_id', '=', 't.site_id'))
            ->where('t.site_id', $siteId)->groupBy('t.id', 't.name', 't.is_locked', 't.mcp_excluded')
            ->selectRaw('t.id, t.name, t.is_locked, t.mcp_excluded, COUNT(tk.id) as size')->orderByDesc('size')->orderBy('t.id')->limit($limit)->get();

        return [
            'groups' => $groups->map(static fn ($g): array => ['ref' => 'keyword_group:'.(int) $g->id, 'name' => (string) $g->name, 'size' => (int) $g->size, 'locked' => (bool) $g->is_locked, 'source' => (string) $g->source])->all(),
            'topics' => $topics->map(static fn ($t): array => ['ref' => 'topic:'.(int) $t->id, 'name' => (string) $t->name, 'size' => (int) $t->size, 'locked' => (bool) $t->is_locked, 'mcp_excluded' => (bool) $t->mcp_excluded])->all(),
            'groups_total' => $db->table('seo_keyword_groups')->where('site_id', $siteId)->count(),
            'topics_total' => $db->table('seo_topics')->where('site_id', $siteId)->count(),
            'limit' => $limit,
        ];
    }

    /** @return array<string, mixed> */
    public function ledger(int $connectionId, string $key, int $siteId): array
    {
        if (ExternalAgentReadLedger::validKey($key) === null) {
            return ['available' => false, 'reason' => 'invalid_ledger_key', 'types' => []];
        }
        $state = app(ExternalAgentReadLedger::class)->read($connectionId, $key);
        if ($state['site_id'] !== null && $state['site_id'] !== $siteId) {
            return ['available' => true, 'reads' => 0, 'types' => [], 'note' => 'ledger belongs to another website'];
        }
        $types = [];
        foreach ($state['types'] as $type => $b) {
            $types[$type] = [
                'refs' => array_values($b['refs'] ?? []),
                'count' => count($b['refs'] ?? []),
                'sources' => $b['sources'] ?? [],
                'population' => $b['population'] ?? null,
                'next' => $b['next'] ?? null,
                'total' => $b['total'] ?? null,
            ];
        }

        return ['available' => true, 'reads' => $state['reads'], 'updated_at' => $state['updated_at'], 'types' => $types];
    }
}
