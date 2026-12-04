<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services\Access;

use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicLinkedArticleCounter;
use Omnichannel\Addons\Seo\Support\ArticlePublicationStatus;

/**
 * Bounded, site-scoped relationship evidence for a small set of candidate articles.
 *
 * Edges come only from stored relations (keyword_meta focus bindings, seo_topic_keywords,
 * seo_keyword_group_keywords, seo_topic_keyword_dna). Nothing is inferred from title similarity.
 * Per article the focus binding is `confirmed` (validated stored binding), `unlinked` (complete lookup,
 * no binding) or `unknown` (lookup truncated by the row budget). Every query is projected and limited.
 */
final class ArticleRelationshipResolver
{
    public const SCHEMA = 'seo.access.relationships.v2';

    public const MAX_ARTICLES = 25;

    public const MAX_BINDING_ROWS = 200;

    public const MAX_EDGES = 25;

    public const MAX_TOPICS = 15;

    public const MAX_DNA_PER_TOPIC = 5;

    public const MAX_RELATED_PER_TOPIC = 5;

    public const MAX_TOPIC_KEYWORD_SCAN = 400;

    private const CONNECTION = 'omi_seo_ai';

    public function __construct(private readonly TopicLinkedArticleCounter $focus) {}

    /**
     * @param  list<int>  $articleIds
     * @return array<string, mixed>
     */
    public function forArticles(int $siteId, array $articleIds): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(
            array_map('intval', $articleIds),
            static fn (int $id): bool => $id > 0,
        ))), 0, self::MAX_ARTICLES);
        if ($siteId <= 0 || $ids === []) {
            return ['schema' => self::SCHEMA, 'status' => 'no_candidates', 'edges' => [], 'article_coverage' => [], 'topics' => []];
        }

        $limitations = [];
        $db = DB::connection(self::CONNECTION);
        $metaKeys = [KeywordMetaKey::siteMainArticleId($siteId), KeywordMetaKey::MainArticleId->value];
        $bindingQuery = $db->table('keyword_meta')
            ->whereIn('meta_key', $metaKeys)
            ->whereIn('meta_value', array_map('strval', $ids));
        $matchedKeywords = (int) (clone $bindingQuery)->distinct()->count('keyword_id');
        $rows = $bindingQuery->orderBy('keyword_id')->limit(self::MAX_BINDING_ROWS + 1)->get(['keyword_id']);
        $bindingTruncated = $rows->count() > self::MAX_BINDING_ROWS;
        if ($bindingTruncated) {
            $limitations[] = 'focus_binding_lookup_truncated';
        }
        $keywordIds = array_values(array_unique(array_map(
            static fn ($row): int => (int) $row->keyword_id,
            $rows->take(self::MAX_BINDING_ROWS)->all(),
        )));

        // Site-scoped meta wins over legacy global meta; articles are re-validated against the site.
        $candidateSet = array_fill_keys($ids, true);
        $confirmed = [];
        foreach ($this->focus->focusArticleIdMapForKeywords($siteId, $keywordIds) as $keywordId => $articleId) {
            if (isset($candidateSet[$articleId])) {
                $confirmed[(int) $keywordId] = (int) $articleId;
            }
        }
        ksort($confirmed);
        $confirmedKeywordIds = array_keys($confirmed);

        $phrases = $this->pluck($db->table('keywords')->whereIn('id', $confirmedKeywordIds), 'phrase', 'id');
        $memberships = $this->memberships($siteId, $confirmedKeywordIds);
        $groups = $this->groups($siteId, $confirmedKeywordIds);

        $edges = [];
        $perArticle = array_fill_keys($ids, 0);
        foreach ($confirmed as $keywordId => $articleId) {
            $perArticle[$articleId]++;
            if (count($edges) >= self::MAX_EDGES) {
                continue;
            }
            $topic = $memberships['by_keyword'][$keywordId][0] ?? null;
            $group = $groups[$keywordId] ?? null;
            $edges[] = [
                'article_ref' => 'article:'.$articleId,
                'keyword_ref' => 'keyword:'.$keywordId,
                'keyword_phrase' => $phrases[$keywordId] ?? null,
                'topic_ref' => $topic !== null ? 'topic:'.$topic['id'] : null,
                'topic_name' => $topic['name'] ?? null,
                'keyword_group_ref' => $group !== null ? 'keyword_group:'.$group['id'] : null,
                'keyword_group_name' => $group['name'] ?? null,
                'type' => 'keyword_focus_article',
                'status' => 'confirmed',
                'provenance' => [
                    'focus' => 'keyword_meta',
                    'topic_membership' => $topic !== null ? 'seo_topic_keywords' : null,
                    'keyword_group' => $group !== null ? 'seo_keyword_group_keywords' : null,
                ],
            ];
        }
        if (count($confirmed) > count($edges)) {
            $limitations[] = 'relationship_edges_truncated';
        }

        $coverage = [];
        foreach ($ids as $articleId) {
            $count = $perArticle[$articleId] ?? 0;
            $coverage[] = [
                'article_ref' => 'article:'.$articleId,
                'focus_binding' => $count > 0 ? 'confirmed' : ($bindingTruncated ? 'unknown' : 'unlinked'),
                'confirmed_keyword_count' => $count,
            ];
        }

        return [
            'schema' => self::SCHEMA,
            'status' => 'bounded_lookup',
            'article_candidates' => count($ids),
            'keyword_candidates' => [
                'matched' => $matchedKeywords,
                'retrieved' => count($keywordIds),
                'confirmed' => count($confirmed),
                'omitted' => max(0, $matchedKeywords - count($keywordIds)),
            ],
            'edges' => $edges,
            'article_coverage' => $coverage,
            'topics' => $this->topics($siteId, $memberships['topics'], $confirmedKeywordIds, $candidateSet, $limitations),
            'legend' => [
                'confirmed' => 'Stored relation validated for this site.',
                'unlinked' => 'Complete bounded lookup found no stored focus binding; content may still cover the subject.',
                'unknown' => 'Lookup budget truncated before this article was resolved; absence is not evidence.',
                'dna.total' => 'Rows in seo_topic_keyword_dna (DNA facets per keyword). Not the same set as topic dna_count / topic_dna_terms_count from the Keyword Landscape.',
            ],
            'limitations' => array_values(array_unique($limitations)),
        ];
    }

    /**
     * @param  list<int>  $keywordIds
     * @return array{by_keyword: array<int, list<array{id: int, name: string}>>, topics: array<int, array{id: int, name: string, keyword_group_id: int|null}>}
     */
    private function memberships(int $siteId, array $keywordIds): array
    {
        if ($keywordIds === []) {
            return ['by_keyword' => [], 'topics' => []];
        }
        $db = DB::connection(self::CONNECTION);
        $rows = $db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $keywordIds)
            ->orderBy('topic_id')->limit(self::MAX_BINDING_ROWS)->get(['keyword_id', 'topic_id']);
        $topicIds = array_values(array_unique(array_map(static fn ($row): int => (int) $row->topic_id, $rows->all())));
        $topics = [];
        if ($topicIds !== []) {
            foreach ($db->table('seo_topics')->where('site_id', $siteId)->whereIn('id', $topicIds)
                ->get(['id', 'name', 'keyword_group_id']) as $topic) {
                $topics[(int) $topic->id] = [
                    'id' => (int) $topic->id,
                    'name' => (string) $topic->name,
                    'keyword_group_id' => $topic->keyword_group_id !== null ? (int) $topic->keyword_group_id : null,
                ];
            }
        }
        $byKeyword = [];
        foreach ($rows as $row) {
            $topic = $topics[(int) $row->topic_id] ?? null;
            if ($topic !== null) {
                $byKeyword[(int) $row->keyword_id][] = ['id' => $topic['id'], 'name' => $topic['name']];
            }
        }

        return ['by_keyword' => $byKeyword, 'topics' => $topics];
    }

    /**
     * @param  list<int>  $keywordIds
     * @return array<int, array{id: int, name: string}>
     */
    private function groups(int $siteId, array $keywordIds): array
    {
        if ($keywordIds === []) {
            return [];
        }
        $db = DB::connection(self::CONNECTION);
        $rows = $db->table('seo_keyword_group_keywords')->where('site_id', $siteId)->whereIn('keyword_id', $keywordIds)
            ->orderBy('group_id')->limit(self::MAX_BINDING_ROWS)->get(['keyword_id', 'group_id']);
        $groupIds = array_values(array_unique(array_map(static fn ($row): int => (int) $row->group_id, $rows->all())));
        $names = $groupIds === [] ? [] : $this->pluck($db->table('seo_keyword_groups')->where('site_id', $siteId)->whereIn('id', $groupIds), 'name', 'id');
        $out = [];
        foreach ($rows as $row) {
            $groupId = (int) $row->group_id;
            if (! isset($out[(int) $row->keyword_id]) && array_key_exists($groupId, $names)) {
                $out[(int) $row->keyword_id] = ['id' => $groupId, 'name' => (string) $names[$groupId]];
            }
        }

        return $out;
    }

    /**
     * Topic DNA sample and other articles that are the stored focus article of a keyword in the same topic.
     *
     * @param  array<int, array{id: int, name: string, keyword_group_id: int|null}>  $topics
     * @param  list<int>  $confirmedKeywordIds
     * @param  array<int, true>  $candidateSet
     * @param  list<string>  $limitations
     * @return list<array<string, mixed>>
     */
    private function topics(int $siteId, array $topics, array $confirmedKeywordIds, array $candidateSet, array &$limitations): array
    {
        if ($topics === []) {
            return [];
        }
        if (count($topics) > self::MAX_TOPICS) {
            $limitations[] = 'relationship_topics_truncated';
        }
        $topics = array_slice($topics, 0, self::MAX_TOPICS, true);
        $topicIds = array_keys($topics);
        $db = DB::connection(self::CONNECTION);

        $dnaTotals = $this->pluck($db->table('seo_topic_keyword_dna')->where('site_id', $siteId)->whereIn('topic_id', $topicIds)
            ->groupBy('topic_id')->selectRaw('topic_id, COUNT(*) as aggregate'), 'aggregate', 'topic_id');
        $dna = [];
        foreach ($db->table('seo_topic_keyword_dna')->where('site_id', $siteId)->whereIn('topic_id', $topicIds)
            ->orderBy('topic_id')->orderByDesc('confidence')->orderBy('id')
            ->limit(count($topicIds) * self::MAX_DNA_PER_TOPIC * 4)
            ->get(['topic_id', 'value', 'facet_type', 'placement', 'confidence']) as $row) {
            $topicId = (int) $row->topic_id;
            if (count($dna[$topicId] ?? []) < self::MAX_DNA_PER_TOPIC) {
                $dna[$topicId][] = [
                    'value' => (string) $row->value,
                    'facet_type' => $row->facet_type,
                    'placement' => $row->placement,
                    'confidence' => $row->confidence !== null ? (float) $row->confidence : null,
                ];
            }
        }

        $memberQuery = $db->table('seo_topic_keywords')->where('site_id', $siteId)->whereIn('topic_id', $topicIds);
        if ($confirmedKeywordIds !== []) {
            $memberQuery->whereNotIn('keyword_id', $confirmedKeywordIds);
        }
        $members = $memberQuery->orderBy('topic_id')->orderBy('keyword_id')
            ->limit(self::MAX_TOPIC_KEYWORD_SCAN + 1)->get(['topic_id', 'keyword_id']);
        $scanTruncated = $members->count() > self::MAX_TOPIC_KEYWORD_SCAN;
        if ($scanTruncated) {
            $limitations[] = 'related_article_scan_truncated';
        }
        $members = $members->take(self::MAX_TOPIC_KEYWORD_SCAN);
        $focusMap = $this->focus->focusArticleIdMapForKeywords(
            $siteId,
            array_values(array_unique(array_map(static fn ($row): int => (int) $row->keyword_id, $members->all()))),
        );
        $relatedIds = [];
        $relatedByTopic = [];
        foreach ($members as $row) {
            $articleId = $focusMap[(int) $row->keyword_id] ?? null;
            $topicId = (int) $row->topic_id;
            if ($articleId === null || isset($candidateSet[$articleId])) {
                continue;
            }
            if (count($relatedByTopic[$topicId] ?? []) < self::MAX_RELATED_PER_TOPIC && ! isset($relatedByTopic[$topicId][$articleId])) {
                $relatedByTopic[$topicId][$articleId] = (int) $row->keyword_id;
                $relatedIds[$articleId] = true;
            }
        }
        $articles = [];
        if ($relatedIds !== []) {
            foreach ($db->table('articles')->where('site_id', $siteId)->whereIn('id', array_keys($relatedIds))
                ->where('status', '!=', 'trash')->get(['id', 'title', 'status']) as $article) {
                $articles[(int) $article->id] = ['title' => (string) $article->title, 'status' => (string) $article->status];
            }
        }

        $out = [];
        foreach ($topics as $topicId => $topic) {
            $related = [];
            foreach ($relatedByTopic[$topicId] ?? [] as $articleId => $keywordId) {
                if (! isset($articles[$articleId])) {
                    continue;
                }
                $related[] = [
                    'article_ref' => 'article:'.$articleId,
                    'title' => $articles[$articleId]['title'],
                    'status' => ArticlePublicationStatus::canonical($articles[$articleId]['status']),
                    'stored_status' => $articles[$articleId]['status'],
                    'via_keyword_ref' => 'keyword:'.$keywordId,
                    'type' => 'same_topic_focus_article',
                    'status_basis' => 'confirmed',
                    'provenance' => ['topic_membership' => 'seo_topic_keywords', 'focus' => 'keyword_meta'],
                ];
            }
            $out[] = [
                'topic_ref' => 'topic:'.$topicId,
                'topic_name' => $topic['name'],
                'keyword_group_ref' => $topic['keyword_group_id'] !== null ? 'keyword_group:'.$topic['keyword_group_id'] : null,
                'dna' => [
                    'total' => (int) ($dnaTotals[$topicId] ?? 0),
                    'facets_total' => (int) ($dnaTotals[$topicId] ?? 0),
                    'count_basis' => 'seo_topic_keyword_dna_rows',
                    'sample' => $dna[$topicId] ?? [],
                ],
                'related_articles' => [
                    'items' => $related,
                    'scan_truncated' => $scanTruncated,
                ],
            ];
        }

        return $out;
    }

    /** @return array<int, mixed> */
    private function pluck(\Illuminate\Database\Query\Builder $query, string $value, string $key): array
    {
        $out = [];
        foreach ($query->get() as $row) {
            $out[(int) $row->{$key}] = $row->{$value};
        }

        return $out;
    }
}
