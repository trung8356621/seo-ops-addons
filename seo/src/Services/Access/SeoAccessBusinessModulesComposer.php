<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services\Access;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Agent\AgentExecutionContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Agent\ContentProjectAgentReadService;
use Omnichannel\Addons\SearchFoundation\Models\SeoLinkMap;
use Omnichannel\Addons\Seo\Enums\SeoLinkMapType;
use Omnichannel\Addons\Seo\Services\SeoAudit\Agent\SeoAuditAgentReadService;
use Omnichannel\Addons\Seo\Support\ArticlePublicationStatus;

/** Compact, site-scoped read projections for Agent business modules. */
final class SeoAccessBusinessModulesComposer
{
    public function __construct(
        private readonly ContentProjectAgentReadService $projects,
        private readonly ?SeoAuditAgentReadService $audit = null,
    ) {}

    /** @return array<string, mixed> */
    public function articles(int $siteId, int $limit = 30, ?string $task = null, array $filters = []): array
    {
        $limit = max(1, min(250, $limit));

        if (in_array($task, ['low_score', 'high_score'], true)) {
            if ($this->audit === null) {
                return ['site_ref' => 'site:'.$siteId, 'available' => false, 'reason' => 'audit_unavailable'];
            }
            $context = new AgentExecutionContext(
                actorRef: 'seo-access',
                actorType: 'agent',
                tenantRef: 'seo-access',
                siteRef: 'site:'.$siteId,
                requestRef: 'seo-access:ranked-audit',
                resolvedSiteId: $siteId,
                scopes: ['seo:read'],
            );
            $highest = $task === 'high_score';
            $offset = max(0, (int) ($filters['offset'] ?? 0));
            $result = $this->audit->rankedPublishedPosts($context, $limit, $highest, $offset);
            [$result['items'], $prunedRanked] = GrowthScopeFilter::prune($result['items'], $siteId, null, GrowthScopeFilter::scope($filters));
            $page = $result['page'] ?? ['offset' => $offset, 'returned' => count($result['items']), 'next_offset' => null, 'has_more' => false];

            return [
                'schema' => 'seo.access.articles.audit-ranked.v2',
                'site_ref' => 'site:'.$siteId,
                'task' => $task,
                'items' => $result['items'],
                'total' => $result['total'],
                'audit_counts' => array_intersect_key($result, array_flip(['audited_count', 'unaudited_count', 'eligible_count'])),
                'universe' => $result['universe'] ?? null,
                'growth_scope' => GrowthScopeFilter::meta(GrowthScopeFilter::scope($filters), $prunedRanked),
                'relationships' => $this->articleRelationships($siteId, $result['items']),
                'pagination' => [
                    'requested' => $limit,
                    'offset' => (int) $page['offset'],
                    'returned' => count($result['items']),
                    'total' => $result['total'],
                    'next_offset' => $page['next_offset'],
                    'has_more' => (bool) $page['has_more'],
                    'page_max' => SeoAuditAgentReadService::RANKING_PAGE_MAX,
                ],
                'selection' => [
                    'reason' => 'eligible_audit_universe',
                    'order' => $highest ? 'ranking_score_desc' : 'ranking_score_asc',
                    'tie_breaker' => 'article_id_asc',
                ],
            ];
        }

        if ($task === 'improve' && $this->audit !== null) {
            $context = new AgentExecutionContext(
                actorRef: 'seo-access',
                actorType: 'agent',
                tenantRef: 'seo-access',
                siteRef: 'site:'.$siteId,
                requestRef: 'seo-access:articles',
                resolvedSiteId: $siteId,
                scopes: ['seo:read'],
            );
            $candidatePoolLimit = max($limit, min(100, max(50, $limit * 2)));
            $auditResult = $this->audit->listArticles($context, [
                'limit' => $candidatePoolLimit,
                'low_score' => true,
            ]);
            if ($auditResult['items'] === []) {
                $auditResult = $this->audit->listArticles($context, [
                    'limit' => $candidatePoolLimit,
                ]);
            }
            [$poolItems, $prunedImprove] = GrowthScopeFilter::prune($auditResult['items'], $siteId, null, GrowthScopeFilter::scope($filters));
            $rows = array_slice($poolItems, 0, $limit);

            return [
                'schema' => 'seo.access.articles.v1',
                'site_ref' => 'site:'.$siteId,
                'task' => 'improve',
                'articles' => $rows,
                'growth_scope' => GrowthScopeFilter::meta(GrowthScopeFilter::scope($filters), $prunedImprove),
            ];
        }

        $query = SeoArticle::query()
            ->where('site_id', $siteId)
            ->where('status', '!=', 'trash');
        $language = trim((string) ($filters['language'] ?? ''));
        if ($language !== '' && $language !== 'all') {
            $query->where('language', $language);
        }
        // V0.6 WP3: growth scope at query level (quarantined articles and articles whose focus keyword is quarantined).
        $dataScope = GrowthScopeFilter::scope($filters);
        GrowthScopeFilter::articles($query, $siteId, $language !== '' && $language !== 'all' ? $language : null, $dataScope);
        $status = trim((string) ($filters['status'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));
        // Website inventory (D-96): without an explicit status the Agent reads the articles that are live on the
        // website (SeoArticle::PUBLISHED_STATUSES). Drafts — mostly unpublished Content Project work — are reported
        // as a count, never mixed into the website list or its SEO evaluation. A title lookup keeps every
        // non-trash status so a named article still resolves; `status=draft|all` stays available explicitly.
        $unpublished = null;
        $websiteDefault = $status === '' && $search === '';
        if ($status === 'all') {
            $status = '';
        } elseif ($status !== '') {
            $query->whereIn('status', ArticlePublicationStatus::storedValuesFor($status));
        } elseif ($websiteDefault) {
            $unpublished = (clone $query)->whereNotIn('status', SeoArticle::PUBLISHED_STATUSES)->count();
            $query->whereIn('status', SeoArticle::PUBLISHED_STATUSES);
        }
        $exactTitleMatches = null;
        if ($search !== '') {
            \App\Support\Database\AccentInsensitiveLike::where($query, 'title', '%'.addcslashes($search, '%_\\').'%');
            $exactTitleMatches = (clone $query)->where('title', $search)->count();
        }
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $total = (clone $query)->count();
        // Aggregated in the database (no rows loaded): totals per canonical publication status.
        $statusCounts = [];
        foreach ((clone $query)->reorder()->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status') as $stored => $count) {
            $canonical = ArticlePublicationStatus::canonical((string) $stored);
            $statusCounts[$canonical] = ($statusCounts[$canonical] ?? 0) + (int) $count;
        }
        arsort($statusCounts);
        if ($search !== '') {
            // Exact title first, then a stable order so candidate lists are deterministic.
            $query->orderByRaw('CASE WHEN title = ? THEN 0 ELSE 1 END', [$search]);
        }
        $rows = $query
            ->with('seoProfile:article_id,seo_score,focus_keyword,internal_link_count,external_link_count')
            ->orderBy('updated_at')
            ->orderBy('id')
            ->offset($offset)
            ->limit($limit)
            ->get(['id', 'site_id', 'title', 'slug', 'status', 'language', 'created_at', 'updated_at'])
            ->map(static function (SeoArticle $article) use ($filters, $search): array {
                $identity = [
                    'article_ref' => 'article:'.$article->id,
                    'title' => (string) $article->title,
                    'slug' => $article->slug,
                    'status' => ArticlePublicationStatus::canonical((string) $article->status),
                    'stored_status' => (string) $article->status,
                    'language' => (string) $article->language,
                ];
                if ($search !== '') {
                    $identity['title_match'] = mb_strtolower(trim((string) $article->title)) === mb_strtolower($search) ? 'exact' : 'contains';
                }
                if (($filters['projection'] ?? null) === 'article_identity') {
                    return $identity;
                }
                $profile = $article->seoProfile;

                return $identity + [
                    'focus_keyword' => $profile?->focus_keyword,
                    'seo_score' => $profile?->seo_score !== null ? (float) $profile->seo_score : null,
                    'internal_link_count' => $profile?->internal_link_count !== null ? (int) $profile->internal_link_count : null,
                    'external_link_count' => $profile?->external_link_count !== null ? (int) $profile->external_link_count : null,
                    'created_at' => $article->created_at?->toIso8601String(),
                    'updated_at' => $article->updated_at?->toIso8601String(),
                ];
            })->all();
        $nextOffset = $offset + count($rows) < $total ? $offset + count($rows) : null;

        return [
            'schema' => 'seo.access.articles.v2',
            'site_ref' => 'site:'.$siteId,
            'summary' => ['total' => $total, 'status_counts' => $statusCounts, ...($unpublished !== null ? ['scope' => 'website_published', 'unpublished_excluded' => $unpublished] : [])],
            'articles' => $rows,
            'growth_scope' => GrowthScopeFilter::meta($dataScope),
            ...($task === 'relationship_context' ? ['relationships' => $this->articleRelationships($siteId, $rows)] : []),
            'pagination' => [
                'requested' => $limit,
                'offset' => $offset,
                'returned' => count($rows),
                'total' => $total,
                'next_offset' => $nextOffset,
                'has_more' => $nextOffset !== null,
                'complete' => $offset === 0 && count($rows) >= $total,
            ],
            'selection' => [
                'status' => $status !== '' ? ArticlePublicationStatus::canonical($status) : ($websiteDefault ? 'website_published' : 'not_trash'),
                'stored_statuses' => $status !== '' ? ArticlePublicationStatus::storedValuesFor($status) : null,
                'projection' => (string) ($filters['projection'] ?? 'full'),
                'search' => $search !== '' ? $search : null,
                'title_match' => $search !== '' ? ['exact' => $exactTitleMatches, 'contains' => $total] : null,
                'order' => $search !== '' ? ['exact_title_first', 'updated_at_asc', 'article_id_asc'] : ['updated_at_asc', 'article_id_asc'],
                'reason' => $search !== '' ? 'title_match' : 'oldest_updated_first',
            ],
        ];
    }

    /** @param list<array<string, mixed>> $articles */
    private function articleRelationships(int $siteId, array $articles): array
    {
        $ids = [];
        foreach ($articles as $article) {
            if (preg_match('/^article:([1-9]\d*)$/', (string) ($article['article_ref'] ?? ''), $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }

        return app(ArticleRelationshipResolver::class)->forArticles($siteId, $ids);
    }

    /** @return array<string, mixed>|null */
    public function articleDetail(int $siteId, string $articleRef): ?array
    {
        $articleId = 0;
        if (preg_match('/^article:([1-9]\d*)$/', $articleRef, $m) === 1) {
            $articleId = (int) $m[1];
        } elseif (is_numeric($articleRef) && (int) $articleRef > 0) {
            $articleId = (int) $articleRef;
        }

        if ($articleId <= 0) {
            return null;
        }

        if ($this->audit !== null) {
            $context = new AgentExecutionContext(
                actorRef: 'seo-access',
                actorType: 'agent',
                tenantRef: 'seo-access',
                siteRef: 'site:'.$siteId,
                requestRef: 'seo-access:article:'.$articleId,
                resolvedSiteId: $siteId,
                scopes: ['seo:read'],
            );
            $detail = $this->audit->getArticle($context, $articleId);
            if ($detail !== null) {
                return [
                    'schema' => 'seo.access.article-detail.v1',
                    'site_ref' => 'site:'.$siteId,
                    'article' => $detail,
                ];
            }
        }

        $article = SeoArticle::query()
            ->where('id', $articleId)
            ->where('site_id', $siteId)
            ->where('status', '!=', 'trash')
            ->with('seoProfile:article_id,seo_score,focus_keyword,internal_link_count,external_link_count')
            ->first();

        if (! $article instanceof SeoArticle) {
            return null;
        }

        $profile = $article->seoProfile;

        return [
            'schema' => 'seo.access.article-detail.v1',
            'site_ref' => 'site:'.$siteId,
            'article' => [
                'article_ref' => 'article:'.$article->id,
                'title' => (string) $article->title,
                'slug' => $article->slug,
                'status' => ArticlePublicationStatus::canonical((string) $article->status),
                'stored_status' => (string) $article->status,
                'focus_keyword' => $profile?->focus_keyword,
                'seo_score' => $profile?->seo_score !== null ? (float) $profile->seo_score : null,
                'reason_labels' => [],
                'internal_link_count' => $profile?->internal_link_count !== null ? (int) $profile->internal_link_count : null,
                'external_link_count' => $profile?->external_link_count !== null ? (int) $profile->external_link_count : null,
                'created_at' => $article->created_at?->toIso8601String(),
                'updated_at' => $article->updated_at?->toIso8601String(),
            ],
        ];
    }


    /** @return array<string, mixed> */
    public function links(int $siteId, bool $internal): array
    {
        $types = $internal
            ? [SeoLinkMapType::Internal->value]
            : [SeoLinkMapType::External->value, SeoLinkMapType::WikiTrust->value, SeoLinkMapType::ManagedCrossSite->value, SeoLinkMapType::NeedsReview->value];

        $rows = SeoLinkMap::query()
            ->whereHas('sourceArticle', static fn ($query) => $query->where('site_id', $siteId))
            ->whereIn('link_type', $types)
            ->with(['sourceArticle:id,title,slug', 'targetArticle:id,title,slug'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(static fn (SeoLinkMap $link): array => [
                'source_article_ref' => 'article:'.$link->source_article_id,
                'source_title' => $link->sourceArticle?->title,
                'target_article_ref' => $link->target_article_id ? 'article:'.$link->target_article_id : null,
                'target_title' => $link->targetArticle?->title,
                'destination' => $link->target_external_url,
                'anchor_text' => $link->anchor_text,
                'link_type' => $link->link_type instanceof SeoLinkMapType ? $link->link_type->value : (string) $link->link_type,
                'status' => $link->status?->value ?? (is_string($link->status) ? $link->status : null),
                'http_status' => $link->last_http_status,
            ])->all();

        return [
            'schema' => $internal ? 'seo.access.internal-links.v1' : 'seo.access.external-links.v1',
            'site_ref' => 'site:'.$siteId,
            'links' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    public function contentProjects(int $siteId, ?string $period, string $requestRef): array
    {
        $context = new AgentExecutionContext(
            actorRef: 'seo-access', actorType: 'agent', tenantRef: 'seo-access',
            siteRef: 'site:'.$siteId, requestRef: $requestRef, resolvedSiteId: $siteId,
            scopes: ['content-projects:read'],
        );
        $input = is_string($period) && $period !== '' ? ['period' => $period] : [];
        $projects = $this->projects->listProjects($context, $input)['projects'] ?? [];
        if (is_string($period) && $period !== '') {
            $projects = array_values(array_filter($projects, static fn (array $project): bool => str_starts_with((string) ($project['month'] ?? ''), $period)));
        }
        foreach ($projects as $index => $project) {
            $projectRef = (string) ($project['project_ref'] ?? '');
            if ($projectRef !== '') {
                $projects[$index]['items'] = $this->projects->listItems($context, ['project_ref' => $projectRef])['items'] ?? [];
            }
        }

        return [
            'schema' => 'seo.access.content-projects.v1',
            'site_ref' => 'site:'.$siteId,
            // Explicit count and selection so an empty list is a finding ("none in this scope"), not a gap.
            'summary' => [
                'total' => count($projects),
                'period' => is_string($period) && $period !== '' ? $period : null,
                'item_total' => array_sum(array_map(static fn (array $p): int => count($p['items'] ?? []), $projects)),
            ],
            'projects' => $projects,
        ];
    }
}
