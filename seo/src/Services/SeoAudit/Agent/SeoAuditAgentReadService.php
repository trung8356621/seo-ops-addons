<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services\SeoAudit\Agent;

use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Enums\ContentType;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Agent\AgentExecutionContext;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroup;
use Omnichannel\Addons\SearchIntelligence\Models\SeoKeywordGroupKeyword;
use Omnichannel\Addons\Seo\Models\SeoArticleProfile;
use Omnichannel\Addons\Seo\Services\SeoAuditKeywordFlagService;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry;
use Omnichannel\Addons\Seo\Support\SeoScoringStatus;
use Omnichannel\Addons\Seo\Support\ArticlePublicationStatus;
use Omnichannel\Addons\Seo\Support\SeoReasonPresentation;
use Omnichannel\Addons\Seo\Support\SeoScoringRuleMessageResolver;
use Omnichannel\Addons\Content\Support\ArticleSeoInventoryPolicy;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Agent read adapter — reuse Web SEO Audit query (SeoAuditKeywordFlagService).
 * Site-level: requires site_ref context, không cần project_ref.
 */
class SeoAuditAgentReadService
{
    public const RANKING_SCHEMA = 'seo.audit.ranking-universe.v1';

    public const RANKING_PAGE_MAX = 25;

    private const CONNECTION = 'omi_seo_ai';

    public function __construct(
        private readonly SeoAuditKeywordFlagService $auditResults,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{items: list<array<string, mixed>>, total: int, post_type: string|null}
     */
    public function listArticles(AgentExecutionContext $context, array $input = []): array
    {
        $siteId = (int) ($context->resolvedSiteId ?? 0);
        $postType = $this->normalizePostType($input['post_type'] ?? $input['postType'] ?? null);
        $limit = max(1, min(100, (int) ($input['limit'] ?? 50)));
        $selectedRules = $this->normalizeStringList($input['rules'] ?? $input['rule_keys'] ?? []);
        $filterLow = (bool) ($input['low_score'] ?? $input['filter_low_seo_score'] ?? false);
        $publishedOnly = (bool) ($input['published_only'] ?? false);
        $sortScoreAsc = (bool) ($input['sort_score_asc'] ?? false);
        $constrainedIds = array_key_exists('article_ids', $input) ? $this->normalizeIdList($input['article_ids']) : null;

        $base = $this->baseArticleQuery($siteId, $postType, $publishedOnly, (int) ($context->resolvedActorUserId ?? 0));
        if ($constrainedIds !== null) {
            if ($constrainedIds === []) {
                return [
                    'items' => [],
                    'total' => 0,
                    'post_type' => $postType,
                    'constraint' => ['applied' => true, 'matched' => 0],
                ];
            }
            $base->whereIn('articles.id', $constrainedIds);
        }
        $paginator = $this->auditResults->paginateMergedResults(
            $base,
            $selectedRules,
            $filterLow,
            false,
            1,
            $limit,
            $sortScoreAsc ? 'score' : null,
            'asc',
        );

        $items = [];
        foreach ($paginator->items() as $row) {
            if (! is_array($row) || ! $this->keepRetrievedArticle($row, $filterLow, $selectedRules)) {
                continue;
            }
            $items[] = $this->projectRetrievedArticle($row, $postType);
        }

        return [
            'items' => $items,
            'total' => (int) $paginator->total(),
            'post_type' => $postType,
        ];
    }

    /**
     * Legacy wrapper kept for SEO Access consumers: same eligible universe for low and high ranking.
     *
     * @return array<string, mixed>
     */
    public function rankedPublishedPosts(AgentExecutionContext $context, int $limit, bool $highest = false, int $offset = 0): array
    {
        $siteId = (int) $context->resolvedSiteId;
        if ($siteId <= 0) {
            return ['items' => [], 'total' => 0];
        }
        $ranking = $this->auditRanking($siteId, $limit, $highest, $offset);
        $universe = $ranking['universe'];

        return [
            'items' => $ranking['items'],
            'total' => $universe['eligible_total'],
            'audited_count' => $universe['audited_total'],
            'unaudited_count' => max(0, $universe['audit_scope_total'] - $universe['audited_total']),
            'eligible_count' => $universe['eligible_total'],
            'universe' => $universe,
            'page' => $ranking['page'],
        ];
    }

    /**
     * Audit ranking over one eligible universe (V2.5).
     *
     * Business scope = published posts in the SEO Audit candidate scope (same base query as the Audit page:
     * counts toward SEO score, not a term, not approved/archived for publish, not content-archived, not owned by a
     * Content Project task, not skip_seo_audit, content_type=post). Eligible = scope ∩ not a Page/protected WP object
     * ∩ canonical focus keyword ∩ analyzed (SeoScoringStatus::hasBeenAnalyzed) ∩ stored seo_score (0 is a real score,
     * null is unscored). low_score and high_score rank the same eligible set; only the direction differs.
     * Filters run before ordering and paging; ties break on article id ascending. Scores are never recomputed here.
     *
     * @return array{items: list<array<string, mixed>>, universe: array<string, mixed>, page: array<string, mixed>}
     */
    public function auditRanking(int $siteId, int $limit, bool $highest, int $offset = 0): array
    {
        $limit = max(1, min(self::RANKING_PAGE_MAX, $limit));
        $offset = max(0, $offset);
        $scope = $this->baseArticleQuery($siteId, 'post', true);
        $scopeIds = array_values(array_map('intval', (clone $scope)->reorder()->select('articles.id')->pluck('id')->all()));
        sort($scopeIds);

        $scores = [];
        $metas = [];
        $keywordFocus = [];
        foreach (array_chunk($scopeIds, 1000) as $chunk) {
            foreach (SeoArticleProfile::query()->whereIn('article_id', $chunk)->get(['article_id', 'seo_score']) as $profile) {
                $scores[(int) $profile->article_id] = $profile->seo_score !== null ? (float) $profile->seo_score : null;
            }
            foreach (DB::connection(self::CONNECTION)->table('article_meta')
                ->whereIn('article_id', $chunk)
                ->whereIn('meta_key', [
                    'seo_focus_keyword',
                    SeoScoringStatus::META_KEY_STATUS,
                    SeoScoringRulesRegistry::META_KEY_VIOLATIONS,
                    ArticleContentClassification::META_WP_POST_TYPE,
                ])
                ->whereNotNull('meta_value')
                ->selectRaw('article_id, meta_key, SUBSTR(meta_value, 1, 64) as value_prefix')
                ->get() as $meta) {
                $metas[(int) $meta->article_id][(string) $meta->meta_key] = trim((string) $meta->value_prefix);
            }
            // Same focus definition as FocusKeywordCoverageQuery::applyHasEffectiveFocusScope, batched instead of a
            // correlated EXISTS on keyword_meta.meta_value (longtext, unindexed) per article.
            foreach (DB::connection(self::CONNECTION)->table('keyword_meta')
                ->join('keywords', 'keywords.id', '=', 'keyword_meta.keyword_id')
                ->where('keyword_meta.meta_key', KeywordMetaKey::MainArticleId->value)
                ->whereIn('keyword_meta.meta_value', array_map('strval', $chunk))
                ->whereNotNull('keywords.phrase')
                ->whereRaw("TRIM(keywords.phrase) <> ''")
                ->pluck('keyword_meta.meta_value') as $value) {
                if (is_numeric($value)) {
                    $keywordFocus[(int) $value] = true;
                }
            }
        }

        $classified = AuditRankingUniverse::classify($scopeIds, $scores, $metas, $keywordFocus);
        $excluded = $classified['excluded'];
        $eligible = AuditRankingUniverse::order($classified['eligible'], $highest);
        $audited = $classified['audited'];
        $scored = $classified['scored'];
        $zero = $classified['zero'];
        $withViolations = $classified['with_violations'];
        $withFocus = $classified['with_focus'];
        $belowThreshold = $classified['below_threshold'];

        // Hydrate only the requested page. Rows that fail the projection rankable check are skipped and the next
        // eligible rows fill the page, so post-filtering never shortens a page that the universe can fill.
        $items = [];
        $skippedAfterHydration = 0;
        $cursor = $offset;
        $total = count($eligible);
        while (count($items) < $limit && $cursor < $total && $skippedAfterHydration <= self::RANKING_PAGE_MAX * 2) {
            $batch = array_slice($eligible, $cursor, $limit - count($items));
            $cursor += count($batch);
            $details = $this->articleDetailQuery($siteId)->whereIn('id', array_column($batch, 'id'))->get()->keyBy('id');
            foreach ($batch as $candidate) {
                $model = $details->get($candidate['id']);
                $article = $model instanceof SeoArticle ? $this->projectArticleDetail($model) : null;
                if ($article === null || $article['rankable'] !== true || ! is_numeric($article['seo_score'])) {
                    $skippedAfterHydration++;
                    continue;
                }
                $article['ranking_score'] = $candidate['score'];
                $article['violation_details_recorded'] = $candidate['violations'];
                $article['below_low_score_threshold'] = $candidate['score'] < SeoScoringRulesRegistry::AUDIT_LOW_SCORE_THRESHOLD;
                $items[] = $article;
            }
        }
        if ($skippedAfterHydration > 0) {
            $excluded['not_rankable_after_projection'] = $skippedAfterHydration;
        }

        $publishedTotal = SeoArticle::query()->where('site_id', $siteId)->whereIn('status', SeoArticle::PUBLISHED_STATUSES)->count();

        return [
            'items' => $items,
            'universe' => [
                'schema' => self::RANKING_SCHEMA,
                'scope' => 'published_audit_candidate_posts',
                'site_published_total' => $publishedTotal,
                'audit_scope_total' => count($scopeIds),
                'scope_exclusions' => $this->scopeExclusionCounts($siteId),
                'audited_total' => $audited,
                'scored_total' => $scored,
                'zero_score_total' => $zero,
                'violation_details_total' => $withViolations,
                'focus_keyword_coverage' => [
                    'with_focus_keyword' => $withFocus,
                    'without_focus_keyword' => count($scopeIds) - $withFocus,
                    'ratio' => $scopeIds === [] ? null : round($withFocus / count($scopeIds), 4),
                ],
                'eligible_total' => $total,
                'excluded' => $excluded,
                'low_score_threshold' => SeoScoringRulesRegistry::AUDIT_LOW_SCORE_THRESHOLD,
                'below_low_score_threshold' => $belowThreshold,
                'ranking' => [
                    'direction' => $highest ? 'desc' : 'asc',
                    'order' => [$highest ? 'seo_score_desc' : 'seo_score_asc', 'article_id_asc'],
                    'tie_breaker' => 'article_id_asc',
                    'scope' => 'low_score_and_high_score_share_the_same_eligible_universe',
                    'score_source' => 'seo_article_profiles.seo_score (stored; not recomputed)',
                    'null_score' => 'excluded_as_unscored',
                    'zero_score' => 'ranked_as_real_score',
                ],
                'definitions' => [
                    'site_published_total' => 'All published articles of the site (any content type), not trash.',
                    'audit_scope_total' => 'Published posts inside the SEO Audit candidate scope.',
                    'scope_exclusions' => 'Published articles outside the audit scope per reason; reasons can overlap.',
                    'audited_total' => 'Scope articles analyzed by SEO scoring (completed status, violation details or stored score; not pending/processing/failed).',
                    'eligible_total' => 'Rankable audited posts with a canonical focus keyword and a stored score.',
                ],
            ],
            'page' => [
                'offset' => $offset,
                'limit' => $limit,
                'returned' => count($items),
                'next_offset' => $cursor < $total ? $cursor : null,
                'has_more' => $cursor < $total,
            ],
        ];
    }

    /** @return array<string, int|string> */
    private function scopeExclusionCounts(int $siteId): array
    {
        $published = static fn (): Builder => SeoArticle::query()->where('site_id', $siteId)->whereIn('status', SeoArticle::PUBLISHED_STATUSES);
        $total = $published()->count();
        $postType = ArticleContentClassification::scopeContentType($published(), ContentType::Post)->count();
        $nonTerm = ArticleContentClassification::scopeNonTerm($published())->count();
        $notApproved = ArticleResource::applyNotApprovedForPublishScope($published())->count();
        $notArchived = $published()->notContentArchived()->count();
        $notSkipped = ArticleResource::applyExcludeSkipSeoAuditScope($published())->count();
        $counts = $published()->countsTowardSeoScore()->count();
        $projectTasks = $published()->whereExists(static function ($sub): void {
            $sub->selectRaw('1')->from('seo_project_tasks')->whereColumn('seo_project_tasks.article_id', 'articles.id');
        })->count();

        return [
            'not_post_content_type' => $total - $postType,
            'term' => $total - $nonTerm,
            'review_approved_or_archived' => $total - $notApproved,
            'content_archived' => $total - $notArchived,
            'content_project_task' => $projectTasks,
            'skip_seo_audit' => $total - $notSkipped,
            'skip_seo_score' => $total - $counts,
            'note' => 'overlapping_reasons_counted_against_site_published_total',
        ];
    }

    /**
     * Compact single Article audit detail scoped strictly to the working site.
     *
     * @return array<string, mixed>|null
     */
    public function getArticle(AgentExecutionContext $context, int $articleId): ?array
    {
        $siteId = (int) ($context->resolvedSiteId ?? 0);
        if ($siteId <= 0 || $articleId <= 0) {
            return null;
        }

        $article = $this->articleDetailQuery($siteId)->whereKey($articleId)->first();

        return $article instanceof SeoArticle ? $this->projectArticleDetail($article) : null;
    }

    private function articleDetailQuery(int $siteId): Builder
    {
        return SeoArticle::query()
            ->where('site_id', $siteId)
            ->where('status', '!=', 'trash')
            ->with([
                'site:id,domain',
                'seoProfile:article_id,seo_score,focus_keyword,internal_link_count,external_link_count',
                'articleMetas' => static function ($relation): void {
                    $relation->whereIn('meta_key', [
                        \Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry::META_KEY_VIOLATIONS,
                        'seo_focus_keyword',
                        'wp_permalink',
                        'meta_description',
                    ]);
                },
                'linkMaps.keyword.reviewReason',
            ]);
    }

    private function projectArticleDetail(SeoArticle $article): array
    {
        $audit = $this->auditResults->auditArticle($article);
        $profile = $article->seoProfile;

        $projected = $this->projectRetrievedArticle($audit, null);

        return [
            'article_ref' => 'article:'.$article->id,
            'title' => (string) ($article->title ?? ''),
            'slug' => $article->slug,
            'status' => ArticlePublicationStatus::canonical((string) $article->status),
            'stored_status' => (string) $article->status,
            'focus_keyword' => $projected['focus_keyword'] !== '' ? $projected['focus_keyword'] : ($profile?->focus_keyword ?: null),
            'seo_score' => $projected['seo_score'],
            'system_point' => $projected['system_point'],
            'quality_score' => $projected['quality_score'],
            'rankable' => $projected['rankable'],
            'has_focus_keyword' => $projected['has_focus_keyword'],
            'reason_labels' => $projected['reason_labels'],
            'reason_details' => $projected['reason_details'],
            'has_keyword_flags' => (bool) ($audit['has_keyword_flags'] ?? false),
            'internal_link_count' => $profile?->internal_link_count !== null ? (int) $profile->internal_link_count : null,
            'external_link_count' => $profile?->external_link_count !== null ? (int) $profile->external_link_count : null,
            'created_at' => $article->created_at?->toIso8601String(),
            'updated_at' => $article->updated_at?->toIso8601String(),
        ];
    }


    /**
     * @return Builder<SeoArticle>
     */
    /**
     * Topic/keyword/title relationship for a subject. Empty ids mean no eligible articles.
     * supported=false means the filter could not be applied and must not fall back to an unfiltered list.
     *
     * @param  list<int>|null  $restrictToIds
     * @return array{supported: bool, ids: list<int>, reason: ?string}
     */
    public function articleIdsForTopicSubject(int $siteId, string $subject, ?array $restrictToIds = null): array
    {
        $subject = trim($subject);
        if (mb_strlen($subject) < 2) {
            return ['supported' => false, 'ids' => [], 'reason' => 'subject_missing'];
        }

        $like = '%'.addcslashes(mb_strtolower($subject), '%_\\').'%';
        try {
            $ids = [];
            $articles = SeoArticle::query()->where('status', '!=', 'trash');
            if ($siteId > 0) {
                $articles->where('site_id', $siteId);
            }
            if ($restrictToIds !== null) {
                $articles->whereIn('id', $restrictToIds === [] ? [-1] : $restrictToIds);
            }
            foreach (\App\Support\Database\AccentInsensitiveLike::where($articles, \App\Support\Database\AccentInsensitiveLike::raw('LOWER(title)'), $like)->limit(500)->pluck('id') as $id) {
                $ids[] = (int) $id;
            }

            $profiles = \App\Support\Database\AccentInsensitiveLike::where(SeoArticleProfile::query(), \App\Support\Database\AccentInsensitiveLike::raw('LOWER(focus_keyword)'), $like);
            if ($restrictToIds !== null) {
                $profiles->whereIn('article_id', $restrictToIds === [] ? [-1] : $restrictToIds);
            }
            foreach ($profiles->limit(500)->pluck('article_id') as $id) {
                $ids[] = (int) $id;
            }

            $keywordIds = \App\Support\Database\AccentInsensitiveLike::where(Keyword::query(), \App\Support\Database\AccentInsensitiveLike::raw('LOWER(phrase)'), $like)->limit(200)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            if ($siteId > 0) {
                $groupIds = \App\Support\Database\AccentInsensitiveLike::where(SeoKeywordGroup::query()->where('site_id', $siteId), \App\Support\Database\AccentInsensitiveLike::raw('LOWER(name)'), $like)
                    ->pluck('id');
                if ($groupIds->isNotEmpty()) {
                    $keywordIds = array_values(array_unique([...$keywordIds, ...SeoKeywordGroupKeyword::query()
                        ->where('site_id', $siteId)
                        ->whereIn('group_id', $groupIds)
                        ->pluck('keyword_id')
                        ->map(static fn (mixed $id): int => (int) $id)
                        ->all()]));
                }
            }
            if ($keywordIds !== []) {
                $metaKey = $siteId > 0 ? KeywordMetaKey::siteMainArticleId($siteId) : null;
                $meta = DB::connection('omi_seo_ai')->table('keyword_meta')->whereIn('keyword_id', $keywordIds);
                if ($metaKey !== null) {
                    $meta->where('meta_key', $metaKey);
                }
                foreach ($meta->limit(500)->pluck('meta_value') as $value) {
                    if (is_numeric($value) && (int) $value > 0) {
                        $ids[] = (int) $value;
                    }
                }
            }

            $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
            if ($restrictToIds !== null) {
                $allowed = array_fill_keys($restrictToIds, true);
                $ids = array_values(array_filter($ids, static fn (int $id): bool => isset($allowed[$id])));
            }
            if ($siteId > 0 && $ids !== []) {
                $ids = SeoArticle::query()->where('site_id', $siteId)->whereIn('id', $ids)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
            }

            return ['supported' => true, 'ids' => $ids, 'reason' => null];
        } catch (Throwable $e) {
            return ['supported' => false, 'ids' => [], 'reason' => 'topic_relationship_unavailable'];
        }
    }

    /**
     * @return list<int>
     */
    public function ownedArticleIds(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $projectIds = SeoProject::query()
            ->whereNull('archived_at')
            ->where('user_id', $userId)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $fromTasks = $projectIds === []
            ? []
            : SeoProjectTask::query()
                ->active()
                ->whereIn('project_id', $projectIds)
                ->where('article_id', '>', 0)
                ->pluck('article_id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all();
        $owned = SeoArticle::query()->where('user_id', $userId)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        return array_values(array_unique([...$fromTasks, ...$owned]));
    }

    /**
     * @return Builder<SeoArticle>
     */
    private function baseArticleQuery(int $siteId, ?string $postType, bool $publishedOnly = false, int $actorUserId = 0): Builder
    {
        $query = ArticleContentClassification::scopeNonTerm(
            SeoArticle::query()
                ->countsTowardSeoScore()
                ->where('status', '!=', 'trash')
                ->orderByDesc('updated_at'),
        );
        if ($publishedOnly) {
            // WordPress sync stores publish; the editor also uses published.
            $query->whereIn('status', SeoArticle::PUBLISHED_STATUSES);
        }

        ArticleResource::applySeoAuditCandidateScope($query);

        if ($this->isContentManagerActor($actorUserId)) {
            $owned = $this->ownedArticleIds($actorUserId);
            $query->whereIn('articles.id', $owned === [] ? [-1] : $owned);
            if ($siteId > 0) {
                $query->where('site_id', $siteId);
            }
        } elseif ($siteId > 0) {
            $query->where('site_id', $siteId);
        } elseif (SeoAccessControl::shouldScopeToAccountOwner()) {
            $siteIds = SeoAccessControl::accessibleSiteIds();
            if ($siteIds !== []) {
                $query->whereIn('site_id', $siteIds);
            }
        }

        if ($postType !== null && $postType !== '') {
            $mapped = match ($postType) {
                'article' => ContentType::Post,
                default => ContentType::tryFromString($postType),
            };
            if ($mapped !== null) {
                ArticleContentClassification::scopeContentType($query, $mapped);
            }
        }

        return $query;
    }

    /**
     * Ordinary low-score optimization uses the SEO layer rankable flag.
     * An explicit missing-keyword rule still returns those articles.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $selectedRules
     */
    private function keepRetrievedArticle(array $row, bool $filterLow, array $selectedRules): bool
    {
        if (! $filterLow || in_array(SeoScoringRulesRegistry::KEY_MISSING_FOCUS_KEYWORD, $selectedRules, true)) {
            return true;
        }

        return ($row['rankable'] ?? null) === true;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function projectRetrievedArticle(array $row, ?string $postType): array
    {
        $rankable = ($row['rankable'] ?? null) === true;
        $measured = $row['quality_score'] ?? null;
        if (! is_numeric($measured) && $rankable && is_numeric($row['score'] ?? null)) {
            $measured = $row['score'];
        }
        $quality = $rankable && is_numeric($measured) ? (int) $measured : null;
        $systemPoint = is_numeric($row['system_point'] ?? null) ? (int) $row['system_point'] : null;
        $id = (int) ($row['id'] ?? 0);
        $articleRef = trim((string) ($row['article_ref'] ?? ''));
        if (preg_match('/^article:\d+$/', $articleRef) !== 1) {
            $articleRef = 'article:'.$id;
        }
        $reasons = $this->reasonPresentation($row);

        return [
            'article_ref' => $articleRef,
            'title' => (string) ($row['title'] ?? ''),
            'slug' => $row['slug'] ?? null,
            'status' => ArticlePublicationStatus::canonical((string) ($row['status'] ?? 'publish')),
            'stored_status' => (string) ($row['status'] ?? 'publish'),
            'domain' => (string) ($row['domain'] ?? ''),
            'score' => $quality,
            'seo_score' => $quality,
            'system_point' => $systemPoint,
            'quality_score' => $quality,
            'rankable' => $rankable,
            'post_type' => $postType,
            'focus_keyword' => (string) ($row['focus_keyword'] ?? ''),
            'has_focus_keyword' => array_key_exists('has_focus_keyword', $row) ? (bool) $row['has_focus_keyword'] : null,
            'reason_labels' => $reasons['labels'],
            'reason_details' => $reasons['details'],
            'has_keyword_flags' => (bool) ($row['has_keyword_flags'] ?? false),
            'updated_at' => (string) ($row['updated_at'] ?? ''),
        ];
    }

    /**
     * Stored audit snapshots keep rule keys, not the metric values (word/image counts) that templates such as
     * "Thiếu khoảng :missing từ." need. Unresolved placeholders are replaced by the rule's safe wording and the
     * missing metric is reported as a limitation instead of an invented number.
     *
     * @param  array<string, mixed>  $row
     * @return array{labels: list<string>, details: list<array<string, mixed>>}
     */
    private function reasonPresentation(array $row): array
    {
        $labels = array_values(array_filter(array_map('strval', is_array($row['reason_labels'] ?? null) ? $row['reason_labels'] : [])));
        $templateToCode = [];
        foreach (is_array($row['reason_keys'] ?? null) ? $row['reason_keys'] : [] as $key) {
            $key = (string) $key;
            $templateToCode[SeoScoringRuleMessageResolver::messageForKey($key)] = SeoScoringRuleMessageResolver::normalizeViolationKey($key) ?? $key;
        }
        $locale = str_starts_with((string) app()->getLocale(), 'en') ? 'en' : 'vi';
        $out = [];
        $details = [];
        foreach ($labels as $label) {
            $code = $templateToCode[$label] ?? null;
            if (preg_match('/(?<![\p{L}\d]):[a-z][a-z_]*/u', $label) === 1) {
                $label = SeoReasonPresentation::safeFallback((string) ($code ?? ''), $locale);
                $details[] = ['code' => $code, 'label' => $label, 'metrics' => null, 'limitation' => 'metric_not_stored_in_audit_snapshot'];
            } else {
                $details[] = ['code' => $code, 'label' => $label];
            }
            $out[] = $label;
        }

        return ['labels' => array_values(array_unique($out)), 'details' => $details];
    }

    private function isContentManagerActor(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        try {
            $user = User::query()->find($userId);
            if (! $user instanceof User) {
                return false;
            }

            return SeoAccessControl::roleForUser($user) === SeoAccessControl::ROLE_CONTENT_MANAGER;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @return list<int>|null
     */
    private function normalizeIdList(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return [];
        }

        $ids = [];
        foreach ($raw as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    private function normalizePostType(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = trim((string) $raw);
        if ($value === '' || strcasecmp($value, 'all') === 0) {
            return null;
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function normalizeStringList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $v): string => trim((string) $v),
            $raw,
        ), static fn (string $v): bool => $v !== ''));
    }
}
