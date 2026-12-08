<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services\Access;

use InvalidArgumentException;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\Dto\KeywordLandscapeTopic;
use Omnichannel\Addons\SearchIntelligence\Services\Topic\TopicLinkedArticleCounter;
use Omnichannel\Addons\Seo\Services\Context\Support\KeywordRelationshipSectionFilter;
use Omnichannel\Addons\Seo\Services\KeywordLandscape\KeywordLandscapeGateway;
use Omnichannel\Addons\Seo\Services\KeywordRelationship\KeywordRelationshipGateway;
use Omnichannel\Addons\Seo\Support\ArticlePublicationStatus;

/**
 * Keywords resource for SEO Access — landscape (GET), topic detail, relationship (POST read).
 */
class SeoAccessKeywordsComposer
{
    public const SCHEMA_LANDSCAPE = 'seo.access.keywords.v2';

    public const SCHEMA_INVENTORY = 'seo.access.keyword-inventory.v1';

    public const SCHEMA_TOPIC = 'seo.access.keywords.topic.v1';

    public const SCHEMA_RELATIONSHIP = 'seo.access.keywords.relationship.v1';

    public const DEFAULT_PER_PAGE = 50;

    public const MAX_PER_PAGE = 100;

    /** @var list<string> */
    public const SORT_ALLOWLIST = ['mcp', 'name', 'article_count', 'dna_count'];

    public const MENTION_MIN_WORDS = 2;

    public const MENTION_MAX_WORDS = 8;

    public const MENTION_MAX_RESULTS = 5;

    /** Token-coverage candidates (lexical, never reported as matches). */
    public const TOKEN_MIN_WORDS = 3;

    public const TOKEN_MAX_BIGRAMS = 60;

    public const TOKEN_MAX_ROWS = 500;

    /** Meaning of landscape/topic count fields (V2.5); values are unchanged for existing consumers. */
    public const FIELD_DEFINITIONS = [
        'dna_count' => 'Topic DNA terms shown by the Keyword Landscape (MCP-excluded keywords removed). Same value as topic_dna_terms_count.',
        'article_count' => 'Articles linked to the topic through stored focus bindings, any publication status.',
        'has_focus_article' => 'At least one stored focus binding, any publication status (a draft counts). Use has_published_focus_article for published coverage.',
        'has_published_focus_article' => 'At least one focus article whose canonical status is published (topic detail only).',
        'relationship_dna_facets_total' => 'Relationship evidence dna.total counts rows of seo_topic_keyword_dna (facets per keyword); it is a different set from topic DNA terms.',
    ];

    public function __construct(
        private readonly KeywordLandscapeGateway $landscape,
        private readonly KeywordRelationshipGateway $relationship,
        private readonly TopicLinkedArticleCounter $articleCounter,
        private readonly ?KeywordUiInventoryQuery $inventory = null,
    ) {}

    /** @param array<string, mixed> $query @return array<string, mixed> */
    public function inventory(int $siteId, array $query = []): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = (int) ($query['per_page'] ?? self::DEFAULT_PER_PAGE);
        if ($perPage < 1) {
            $perPage = self::DEFAULT_PER_PAGE;
        }
        $perPage = min($perPage, self::MAX_PER_PAGE);
        $inventory = $this->inventory ?? app(KeywordUiInventoryQuery::class);
        $mentionedIn = trim((string) ($query['mentioned_in'] ?? ''));
        $dataScope = GrowthScopeFilter::scope($query);
        if ($mentionedIn !== '') {
            [$out, $removed] = GrowthScopeFilter::prune($this->mentions($siteId, $inventory, $mentionedIn), $siteId, null, $dataScope);

            return $out + ['growth_scope' => GrowthScopeFilter::meta($dataScope, $removed)];
        }
        $language = trim((string) ($query['language'] ?? ''));
        $queryBuilder = $inventory->baseQuery($siteId, $language !== '' && $language !== 'all' ? [$language] : null);
        // V0.6 WP3: growth scope at query level (totals and pages exclude quarantined keywords).
        GrowthScopeFilter::keywords($queryBuilder, $siteId, $dataScope);
        $phrase = trim((string) ($query['phrase'] ?? ''));
        $keywordRef = trim((string) ($query['keyword_ref'] ?? ''));
        $mode = $query['search_mode'] ?? 'exact';
        $candidates = null;
        if ($phrase !== '' && in_array($mode, ['contains', 'exact_and_contains'], true)) {
            $contains = \App\Support\Database\AccentInsensitiveLike::where(
                clone $queryBuilder,
                'phrase',
                '%'.strtr($phrase, ['!' => '!!', '%' => '!%', '_' => '!_']).'%',
                escape: '!',
            );
            $candidates = [
                'matched' => (clone $contains)->count(),
                'items' => $contains->orderBy('phrase')->orderBy('id')->limit($perPage)->get(['id', 'phrase'])
                    ->map(static fn ($keyword): array => ['keyword_ref' => 'keyword:'.$keyword->id, 'phrase' => $keyword->phrase])->all(),
            ];
        }
        if ($phrase !== '') {
            $queryBuilder->where('phrase', $phrase);
        }
        if (preg_match('/^keyword:([1-9]\d*)$/i', $keywordRef, $match) === 1) {
            $queryBuilder->whereKey((int) $match[1]);
        } elseif ($keywordRef !== '') {
            throw new InvalidArgumentException('Invalid keyword_ref.');
        }
        $keywords = $queryBuilder
            ->orderBy('phrase')
            ->orderBy('id')
            ->paginate($perPage, ['id', 'phrase', 'type', 'source', 'review_status'], 'page', $page);

        $items = [];
        foreach ($keywords->items() as $keyword) {
            $items[] = [
                'keyword_ref' => 'keyword:'.(int) $keyword->id,
                'id' => (int) $keyword->id,
                'phrase' => (string) $keyword->phrase,
                'type' => (string) ($keyword->type ?? ''),
                'source' => $keyword->source !== null ? (string) $keyword->source : null,
                'review_status' => $keyword->review_status !== null ? (string) $keyword->review_status : null,
            ];
        }

        $lookup = null;
        if ($phrase !== '' || $keywordRef !== '') {
            $lookup = ['status' => match ($keywords->total()) {
                0 => 'not_found',
                1 => 'found',
                default => 'ambiguous',
            }];
            if ($keywords->total() === 1 && isset($items[0])) {
                $relationship = $this->relationship->forKeyword($siteId, $items[0]['id'], includeGsc: false);
                $data = $relationship?->toArray();
                if ($data !== null) {
                    $data = array_intersect_key($data, array_flip(['site_id', 'keyword', 'topics', 'focus_articles', 'dna', 'meta']));
                    unset($data['meta']['limits']['gsc_query_mappings']);
                }
                $lookup['relationship'] = $data;
                $lookup['relationship_status'] = $data === null ? 'unavailable' : 'available';
            }
        }

        return [
            'schema' => self::SCHEMA_INVENTORY,
            'site_ref' => 'site:'.$siteId,
            'generated_at' => now()->toIso8601String(),
            'summary' => ['keyword_total' => $keywords->total()],
            'data_language' => $language !== '' ? $language : null,
            'growth_scope' => GrowthScopeFilter::meta($dataScope),
            'items' => $items,
            ...($lookup === null || $mode === 'contains' ? [] : ['lookup' => $lookup]),
            ...($candidates === null ? [] : ['contains_candidates' => $candidates]),
            'pagination' => [
                'page' => $keywords->currentPage(),
                'per_page' => $keywords->perPage(),
                'total' => $keywords->total(),
                'total_pages' => $keywords->lastPage(),
            ],
        ];
    }

    /**
     * Managed keywords whose exact phrase occurs in a user message (bounded n-gram lookup on the unique phrase).
     * Overlapping matches keep the longest phrase. No fuzzy or semantic matching.
     *
     * @return array<string, mixed>
     */
    /**
     * Lexical candidates, not matches: managed keywords of at least three words whose every word occurs in the message
     * and that share one adjacent word pair with it. One bounded query; callers must label these as candidates.
     *
     * @param list<string> $words lower-cased message words
     * @param list<int> $exclude keyword ids already matched verbatim
     * @return array<string, mixed>
     */
    private function tokenCoveredKeywords(int $siteId, KeywordUiInventoryQuery $inventory, array $words, array $exclude): array
    {
        $bigrams = [];
        for ($i = 0; $i + 1 < count($words); $i++) {
            if (mb_strlen($words[$i]) > 1 && mb_strlen($words[$i + 1]) > 1) {
                $bigrams[$words[$i].' '.$words[$i + 1]] = true;
            }
        }
        $bigrams = array_slice(array_keys($bigrams), 0, self::TOKEN_MAX_BIGRAMS);
        if ($bigrams === []) {
            return ['status' => 'not_found', 'match' => 'all_keyword_words_in_message', 'scanned' => 0, 'scan_truncated' => false, 'items' => []];
        }
        $vocabulary = array_flip($words);
        $rows = $inventory->baseQuery($siteId)
            ->where(static function ($query) use ($bigrams): void {
                foreach ($bigrams as $bigram) {
                    \App\Support\Database\AccentInsensitiveLike::where($query, \App\Support\Database\AccentInsensitiveLike::raw('LOWER(phrase)'), '%'.strtr($bigram, ['!' => '!!', '%' => '!%', '_' => '!_']).'%', 'or', escape: '!');
                }
            })
            ->whereNotIn('id', $exclude === [] ? [0] : $exclude)
            ->orderBy('id')->limit(self::TOKEN_MAX_ROWS)->get(['id', 'phrase']);
        $candidates = [];
        $seen = [];
        $collapsed = 0;
        foreach ($rows as $keyword) {
            $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $keyword->phrase), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $tokens = array_values(array_unique($tokens));
            if (count($tokens) < self::TOKEN_MIN_WORDS) {
                continue;
            }
            foreach ($tokens as $token) {
                if (! isset($vocabulary[$token])) {
                    continue 2;
                }
            }
            $normalized = implode(' ', $tokens);
            if (isset($seen[$normalized])) {
                $collapsed++; // same words, different case/punctuation: keep the lowest id (rows are ordered by id)
                continue;
            }
            $seen[$normalized] = true;
            $candidates[] = ['id' => (int) $keyword->id, 'phrase' => (string) $keyword->phrase, 'word_count' => count($tokens)];
        }
        usort($candidates, static fn (array $a, array $b): int => [$b['word_count'], $a['id']] <=> [$a['word_count'], $b['id']]);

        return [
            'status' => $candidates === [] ? 'not_found' : 'candidates',
            'match' => 'all_keyword_words_in_message',
            'scanned' => $rows->count(),
            'scan_truncated' => $rows->count() >= self::TOKEN_MAX_ROWS,
            'duplicates_collapsed' => $collapsed,
            'items' => array_map(static fn (array $c): array => [
                'keyword_ref' => 'keyword:'.$c['id'],
                'phrase' => $c['phrase'],
                'word_count' => $c['word_count'],
                'match' => 'all_keyword_words_in_message',
            ], array_slice($candidates, 0, self::MENTION_MAX_RESULTS)),
        ];
    }

    private function mentions(int $siteId, KeywordUiInventoryQuery $inventory, string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(mb_substr($text, 0, 600)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $grams = [];
        $count = count($words);
        for ($i = 0; $i < $count; $i++) {
            for ($len = self::MENTION_MIN_WORDS; $len <= self::MENTION_MAX_WORDS && $i + $len <= $count; $len++) {
                $gram = implode(' ', array_slice($words, $i, $len));
                $grams[$gram] ??= [$i, $len];
            }
        }
        $grams = array_slice($grams, 0, 400, true);
        $matches = [];
        if ($grams !== []) {
            foreach ($inventory->baseQuery($siteId)->whereIn('phrase', array_map('strval', array_keys($grams)))
                ->orderBy('id')->limit(100)->get(['id', 'phrase']) as $keyword) {
                $key = mb_strtolower(trim((string) $keyword->phrase));
                if (! isset($grams[$key])) {
                    continue; // collation-equal but not the literal phrase (e.g. accents) — not a mention
                }
                [$position, $length] = $grams[$key];
                $matches[] = ['id' => (int) $keyword->id, 'phrase' => (string) $keyword->phrase, 'position' => $position, 'word_count' => $length];
            }
        }
        usort($matches, static fn (array $a, array $b): int => [$b['word_count'], $a['position'], $a['id']] <=> [$a['word_count'], $b['position'], $b['id']]);
        $selected = [];
        $taken = [];
        foreach ($matches as $match) {
            $span = range($match['position'], $match['position'] + $match['word_count'] - 1);
            if (array_intersect($span, $taken) !== []) {
                continue;
            }
            $taken = [...$taken, ...$span];
            $selected[] = $match;
            if (count($selected) >= self::MENTION_MAX_RESULTS) {
                break;
            }
        }

        return [
            'schema' => self::SCHEMA_INVENTORY,
            'site_ref' => 'site:'.$siteId,
            'generated_at' => now()->toIso8601String(),
            'items' => [],
            'mentions' => [
                'status' => $selected === [] ? 'not_found' : 'found',
                'search_mode' => 'exact_phrase_in_message',
                'candidate_ngrams' => count($grams),
                'matched' => count($matches),
                'items' => array_map(static fn (array $m): array => [
                    'keyword_ref' => 'keyword:'.$m['id'],
                    'phrase' => $m['phrase'],
                    'word_count' => $m['word_count'],
                    'position' => $m['position'],
                ], $selected),
                'rule' => 'longest_non_overlapping_exact_phrases_min_'.self::MENTION_MIN_WORDS.'_words',
                'token_candidates' => $this->tokenCoveredKeywords($siteId, $inventory, $words, array_column($selected, 'id')),
            ],
            'pagination' => ['page' => 1, 'per_page' => self::MENTION_MAX_RESULTS, 'total' => count($selected), 'total_pages' => 1],
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function landscape(int $siteId, array $query = [], ?string $accessToken = null): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = (int) ($query['per_page'] ?? self::DEFAULT_PER_PAGE);
        if ($perPage < 1) {
            $perPage = self::DEFAULT_PER_PAGE;
        }
        $perPage = min($perPage, self::MAX_PER_PAGE);

        $sort = strtolower(trim((string) ($query['sort'] ?? 'mcp')));
        if (! in_array($sort, self::SORT_ALLOWLIST, true)) {
            throw new InvalidArgumentException(
                'Invalid sort. Allowed: '.implode(', ', self::SORT_ALLOWLIST)
            );
        }

        $direction = strtolower(trim((string) ($query['direction'] ?? 'asc')));
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Invalid direction. Allowed: asc, desc');
        }

        $coverage = $this->optionalStringFilter($query, 'coverage');
        $status = $this->optionalStringFilter($query, 'status');
        $hasFocus = $this->optionalBoolFilter($query, 'has_focus_article');
        $name = $this->optionalStringFilter($query, 'name');

        // Landscape list stays compact — DNA belongs to Topic Detail.
        $language = trim((string) ($query['language'] ?? ''));
        $languageVariants = $language !== '' && $language !== 'all' ? [$language] : null;
        $dto = $this->landscape->forSite($siteId, false, $languageVariants);
        $topics = $dto->topics;

        if ($coverage !== null) {
            $topics = array_values(array_filter(
                $topics,
                static fn (KeywordLandscapeTopic $t): bool => $t->coverage === $coverage,
            ));
        }
        if ($status !== null) {
            $topics = array_values(array_filter(
                $topics,
                static fn (KeywordLandscapeTopic $t): bool => $t->status === $status,
            ));
        }
        if ($hasFocus !== null) {
            $topics = array_values(array_filter(
                $topics,
                static fn (KeywordLandscapeTopic $t): bool => $t->hasFocusArticle === $hasFocus,
            ));
        }
        if ($name !== null) {
            $needle = mb_strtolower($name, 'UTF-8');
            $topics = array_values(array_filter(
                $topics,
                static fn (KeywordLandscapeTopic $t): bool => mb_strtolower(trim($t->name), 'UTF-8') === $needle,
            ));
        }

        $topics = $this->sortTopics($topics, $sort, $direction);
        $coverageCounts = $this->coverageCounts($topics);
        $total = count($topics);
        $totalPages = $total === 0 ? 0 : (int) ceil($total / $perPage);
        $offset = ($page - 1) * $perPage;
        $pageTopics = array_slice($topics, $offset, $perPage);

        $tokenPath = $accessToken !== null && $accessToken !== ''
            ? '/api/v1/access/'.$accessToken
            : null;

        $rows = [];
        foreach ($pageTopics as $topic) {
            $row = $this->landscapeRow($topic, $tokenPath);
            if ($name !== null) {
                if ($total === 1) {
                    $detail = $this->topicDetail($siteId, 'topic:'.$topic->id, $accessToken);
                    $row = $detail['topic'] ?? $row;
                    $row['relationship_status'] = $detail === null ? 'unavailable' : 'available';
                }
            }
            $rows[] = $row;
        }

        return [
            'schema' => self::SCHEMA_LANDSCAPE,
            'site_ref' => 'site:'.$siteId,
            'generated_at' => now()->toIso8601String(),
            'source_updated_at' => $dto->sourceUpdatedAt,
            'data_language' => $language !== '' ? $language : null,
            'summary' => [
                'topic_count' => $dto->topicCount(),
                'coverage_counts' => $coverageCounts,
            ],
            'topics' => $rows,
            'field_definitions' => self::FIELD_DEFINITIONS,
            ...($name === null ? [] : ['lookup' => ['status' => match ($total) {
                0 => 'not_found',
                1 => 'found',
                default => 'ambiguous',
            }]]),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null  null when topic missing / cross-site
     */
    public function topicDetail(int $siteId, string $topicRef, ?string $accessToken = null): ?array
    {
        $topicId = $this->resolveTopicId($topicRef);
        if ($topicId <= 0) {
            return null;
        }

        $topic = $this->landscape->findTopic($siteId, $topicId, true);
        if (! $topic instanceof KeywordLandscapeTopic) {
            return null;
        }

        $tokenPath = $accessToken !== null && $accessToken !== ''
            ? '/api/v1/access/'.$accessToken
            : null;

        $row = $this->landscapeRow($topic, $tokenPath);
        $row['dna'] = array_values(array_map(
            static function (array $dna): array {
                return [
                    'phrase' => (string) ($dna['phrase'] ?? ''),
                    'weight' => (int) ($dna['weight'] ?? 0),
                ];
            },
            $topic->dna,
        ));
        $row['focus_articles'] = $this->loadFocusArticles($siteId, $topicId);
        $states = ['total' => count($row['focus_articles']), 'published' => 0, 'draft' => 0, 'other' => 0, 'unknown' => 0];
        foreach ($row['focus_articles'] as $focus) {
            $canonical = (string) ($focus['status'] ?? 'unknown');
            $bucket = match ($canonical) {
                ArticlePublicationStatus::PUBLISHED => 'published',
                'draft' => 'draft',
                'unknown' => 'unknown',
                default => 'other',
            };
            $states[$bucket]++;
        }
        $row['focus_article_states'] = $states;
        $row['has_published_focus_article'] = $states['published'] > 0;
        $row['has_draft_focus_article'] = $states['draft'] > 0;
        $row['topic_dna_terms_count'] = $row['dna_count'];
        $row['field_definitions'] = self::FIELD_DEFINITIONS;

        return [
            'schema' => self::SCHEMA_TOPIC,
            'site_ref' => 'site:'.$siteId,
            'generated_at' => now()->toIso8601String(),
            'topic' => $row,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function relationship(int $siteId, array $input): array
    {
        $keywordId = $this->relationship->resolveKeywordId($input);
        if ($keywordId <= 0) {
            throw new InvalidArgumentException('keyword_ref or keyword_id is required.');
        }

        $sections = null;
        if (array_key_exists('sections', $input)) {
            if (! is_array($input['sections'])) {
                throw new InvalidArgumentException('sections must be an array of allowlisted section names.');
            }
            /** @var list<string> $sections */
            $sections = array_values(array_filter(
                $input['sections'],
                static fn (mixed $s): bool => is_string($s) && trim($s) !== '',
            ));
        }

        $dto = $this->relationship->forKeyword($siteId, $keywordId);
        if ($dto === null) {
            return [
                'schema' => self::SCHEMA_RELATIONSHIP,
                'site_ref' => 'site:'.$siteId,
                'keyword_ref' => 'keyword:'.$keywordId,
                'available' => false,
                'relationship' => [],
                'generated_at' => now()->toIso8601String(),
            ];
        }

        $data = KeywordRelationshipSectionFilter::apply($dto->toArray(), $sections);

        return [
            'schema' => self::SCHEMA_RELATIONSHIP,
            'site_ref' => 'site:'.$siteId,
            'keyword_ref' => 'keyword:'.$keywordId,
            'available' => true,
            'source_updated_at' => $dto->sourceUpdatedAt,
            'generated_at' => $dto->generatedAt,
            'relationship' => $data,
        ];
    }

    public function resolveTopicId(string $topicRef): int
    {
        $ref = trim($topicRef);
        if ($ref === '') {
            return 0;
        }
        if (preg_match('/^topic:(\d+)$/i', $ref, $m) === 1) {
            return max(0, (int) $m[1]);
        }
        if (ctype_digit($ref)) {
            return max(0, (int) $ref);
        }

        return 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function landscapeRow(KeywordLandscapeTopic $topic, ?string $tokenPath): array
    {
        $topicRef = 'topic:'.$topic->id;
        $detailHref = $tokenPath !== null
            ? $tokenPath.'/keywords/topics/'.$topicRef
            : null;

        return [
            'topic_ref' => $topicRef,
            'id' => $topic->id,
            'name' => $topic->name,
            'mcp' => $topic->mcp,
            'mcp_percent' => (int) round($topic->mcp),
            'dna_count' => $topic->dnaCount,
            'article_count' => $topic->articleCount,
            'has_focus_article' => $topic->hasFocusArticle,
            'coverage' => $topic->coverage,
            'status' => $topic->status,
            'detail_href' => $detailHref,
        ];
    }

    /**
     * Counts the full filtered landscape, not the current page.
     *
     * @param  list<KeywordLandscapeTopic>  $topics
     * @return array{strong: int, medium: int, weak: int, other: int, counted: int, complete: true}
     */
    private function coverageCounts(array $topics): array
    {
        $counts = ['strong' => 0, 'medium' => 0, 'weak' => 0, 'other' => 0];
        foreach ($topics as $topic) {
            $level = strtolower(trim($topic->coverage));
            if (isset($counts[$level]) && $level !== 'other') {
                $counts[$level]++;
            } else {
                $counts['other']++;
            }
        }

        return $counts + ['counted' => count($topics), 'complete' => true];
    }

    /**
     * @param  list<KeywordLandscapeTopic>  $topics
     * @return list<KeywordLandscapeTopic>
     */
    private function sortTopics(array $topics, string $sort, string $direction): array
    {
        $sign = $direction === 'desc' ? -1 : 1;

        usort($topics, static function (KeywordLandscapeTopic $a, KeywordLandscapeTopic $b) use ($sort, $sign): int {
            $cmp = match ($sort) {
                'name' => strcmp(mb_strtolower($a->name, 'UTF-8'), mb_strtolower($b->name, 'UTF-8')),
                'article_count' => $a->articleCount <=> $b->articleCount,
                'dna_count' => $a->dnaCount <=> $b->dnaCount,
                default => $a->mcp <=> $b->mcp,
            };
            if ($cmp !== 0) {
                return $cmp * $sign;
            }
            $byName = strcmp(mb_strtolower($a->name, 'UTF-8'), mb_strtolower($b->name, 'UTF-8'));
            if ($byName !== 0) {
                return $byName;
            }

            return $a->id <=> $b->id;
        });

        return array_values($topics);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadFocusArticles(int $siteId, int $topicId): array
    {
        $bindings = $this->articleCounter->listFocusArticleBindingsForTopic($siteId, $topicId);
        if ($bindings === []) {
            return [];
        }

        $articleIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['article_id'],
            $bindings,
        )));
        $keywordIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['keyword_id'],
            $bindings,
        )));

        $articles = SeoArticle::query()
            ->where('site_id', $siteId)
            ->whereIn('id', $articleIds)
            ->get(['id', 'title', 'status', 'slug']);

        /** @var array<int, SeoArticle> $byId */
        $byId = [];
        foreach ($articles as $article) {
            $byId[(int) $article->id] = $article;
        }

        $phrases = Keyword::query()
            ->whereIn('id', $keywordIds)
            ->pluck('phrase', 'id')
            ->all();

        $out = [];
        foreach ($bindings as $binding) {
            $articleId = (int) $binding['article_id'];
            $keywordId = (int) $binding['keyword_id'];
            $article = $byId[$articleId] ?? null;
            if (! $article instanceof SeoArticle) {
                continue;
            }
            $slug = trim((string) ($article->slug ?? ''));
            $focusKeyword = trim((string) ($phrases[$keywordId] ?? ''));
            $out[] = [
                'article_ref' => 'article:'.$articleId,
                'title' => (string) ($article->title ?? ''),
                'slug' => $slug !== '' ? $slug : null,
                'status' => trim((string) ($article->status ?? '')) !== ''
                    ? ArticlePublicationStatus::canonical((string) $article->status)
                    : 'unknown',
                'stored_status' => trim((string) ($article->status ?? '')) !== '' ? (string) $article->status : null,
                'focus_keyword' => $focusKeyword !== '' ? $focusKeyword : null,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function optionalStringFilter(array $query, string $key): ?string
    {
        if (! array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
            return null;
        }
        if (! is_string($query[$key]) && ! is_numeric($query[$key])) {
            throw new InvalidArgumentException($key.' must be a string.');
        }

        return trim((string) $query[$key]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function optionalBoolFilter(array $query, string $key): ?bool
    {
        if (! array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
            return null;
        }
        $raw = $query[$key];
        if (is_bool($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $normalized = strtolower(trim($raw));
            if (in_array($normalized, ['1', 'true', 'yes'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false', 'no'], true)) {
                return false;
            }
        }
        if (is_int($raw)) {
            return $raw === 1;
        }

        throw new InvalidArgumentException($key.' must be true or false.');
    }
}
