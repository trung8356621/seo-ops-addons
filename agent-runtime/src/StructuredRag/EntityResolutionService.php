<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\StructuredRag;

use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalExecutor;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalSource;
use Omnichannel\Addons\AgentRuntime\Retrieval\RetrievalStep;

/**
 * V2.5 entity-type resolution and relationship-aware dependent retrieval over SEO Access.
 *
 * - A typed reference is already resolved by Query Understanding and never looked up here.
 * - An explicit type in the current message is looked up first and never silently replaced: if it has no match,
 *   other sources are checked and any cross-type match is reported with its own status.
 * - An unknown type is looked up in a bounded way across keyword (exact + contains), topic name and article title.
 *   Discovery order is keyword, topic, article, contains candidates, but order never picks a winner: several exact
 *   matches return `ambiguous` with stable references.
 * - `not_found` is only reported after every applicable source answered; an unavailable source gives `unresolved`.
 * - Dependent steps follow stored relations only (keyword → topic → focus articles), with fixed caps.
 */
final class EntityResolutionService
{
    public const CANDIDATE_LIMIT = 10;

    public const MAX_MENTIONED_KEYWORDS = 2;

    public const MAX_DEPENDENT_TOPICS = 2;

    private const TYPES = ['keyword', 'topic', 'article'];

    /** Business-demand cues that mark the sentence carrying the question's subject (V2.5.1, R4-02). */
    private const DEMAND_CUE = '/(?:báo giá|đặt hàng|đặt may|nhu cầu|phục vụ|\bquote\b|\border\b|\bdemand\b)/iu';

    /** Relationship-instruction verbs: words after them describe what to join, not the subject. */
    private const INSTRUCTION_VERB = '/(?:ghép|nối|gắn với|liên kết với|thuộc cụm|\bmatch\b|\bjoin\b|\blink\b)/iu';

    public function __construct(private readonly RetrievalExecutor $retrieval) {}

    /** Null when the understanding carries no entity that needs resolution. */
    public function resolve(AgentProjectScope $scope, QueryUnderstanding $understanding, string $message): ?EntityResolutionResult
    {
        $parameters = $understanding->parameters;
        if (is_string($parameters['entity_query'] ?? null) && trim($parameters['entity_query']) !== '') {
            return $this->resolveQuery($scope, $understanding);
        }
        if (($parameters['entity_mention_discovery'] ?? false) === true) {
            return $this->resolveMentions($scope, $understanding, $message);
        }

        return null;
    }

    private function resolveQuery(AgentProjectScope $scope, QueryUnderstanding $understanding): EntityResolutionResult
    {
        $parameters = $understanding->parameters;
        $query = trim((string) $parameters['entity_query']);
        $explicit = ($parameters['entity_type_source'] ?? null) === 'explicit' && in_array($parameters['entity_type'] ?? null, self::TYPES, true)
            ? (string) $parameters['entity_type'] : null;

        $warnings = [];
        $sources = [];
        $evaluated = [];
        $first = $explicit !== null ? [$explicit] : self::TYPES;
        $this->lookup($scope, $first, $query, $sources, $evaluated, $warnings);

        $crossTypeChecked = false;
        if ($explicit !== null && $evaluated[$explicit]['exact_count'] === 0 && $evaluated[$explicit]['contains_count'] === 0
            && $evaluated[$explicit]['status'] === 'ok') {
            $this->lookup($scope, array_values(array_diff(self::TYPES, [$explicit])), $query, $sources, $evaluated, $warnings);
            $crossTypeChecked = true;
        }

        [$status, $selected, $reason, $limitations] = $this->decide($explicit, $evaluated, $crossTypeChecked);
        $candidates = $this->candidates($evaluated, $status);

        $keep = [];
        $dependent = [];
        if ($selected !== null) {
            $keep[] = $sources[$selected['type']];
            $dependent = $this->dependentSteps($selected, $sources[$selected['type']], $understanding);
            if ($selected['type'] === 'keyword' && $dependent === []
                && (array) ($sources['keyword']->data['lookup']['relationship']['topics'] ?? []) === []) {
                $limitations[] = 'resolved_keyword_has_no_topic_membership';
            }
            $parameters['entity_type'] = $selected['type'];
            $parameters[$selected['type'].'_ref'] = $selected['ref'];
        } else {
            foreach ($sources as $source) {
                $keep[] = $source;
            }
        }
        if ($dependent !== []) {
            $bundle = $this->retrieval->executeSteps($scope, $dependent);
            $warnings = [...$warnings, ...$bundle->warnings];
            foreach ($bundle->sources as $source) {
                if ($source instanceof RetrievalSource) {
                    $keep[] = $source;
                }
            }
        }

        $trace = [
            'explicit_type' => $explicit,
            'inferred_type' => $explicit === null ? ($selected['type'] ?? 'unknown') : null,
            'entity_query' => $query,
            'lookup_sources' => array_values(array_map(static fn (array $e): array => [
                'type' => $e['type'],
                'resource' => $e['resource'],
                'search_mode' => $e['search_mode'],
                'status' => $e['status'],
                'exact_count' => $e['exact_count'],
                'contains_count' => $e['contains_count'],
            ], $evaluated)),
            'search_mode' => $explicit !== null ? 'explicit_type_first' : 'bounded_discovery_keyword_topic_article',
            'cross_type_checked' => $crossTypeChecked,
            'candidate_counts' => array_map(static fn (array $e): int => $e['exact_count'] + $e['contains_count'], $evaluated),
            'status' => $status,
            'selected' => $selected === null ? null : ['ref' => $selected['ref'], 'type' => $selected['type'], 'label' => $selected['label'], 'reason' => $reason],
            'candidates' => $candidates,
            'dependent_steps' => array_map(static fn (RetrievalStep $s): string => $s->resource.(($s->topicRef ?? $s->articleRef) !== null ? ':'.($s->topicRef ?? $s->articleRef) : ''), $dependent),
            'limitations' => $limitations,
        ];

        return new EntityResolutionResult($status, $trace, $parameters, $keep, array_values(array_unique($warnings)), true);
    }

    private function resolveMentions(AgentProjectScope $scope, QueryUnderstanding $understanding, string $message): EntityResolutionResult
    {
        $bundle = $this->retrieval->executeSteps($scope, [new RetrievalStep('keyword_inventory', ['mentioned_in' => mb_substr($message, 0, 600)])]);
        $warnings = $bundle->warnings;
        $source = $bundle->sources[0] ?? null;
        $mentions = $source instanceof RetrievalSource && $source->status === 'ok' && is_array($source->data['mentions']['items'] ?? null)
            ? $source->data['mentions']['items'] : [];
        $tokenCandidates = $source instanceof RetrievalSource && $source->status === 'ok' && is_array($source->data['mentions']['token_candidates']['items'] ?? null)
            ? $source->data['mentions']['token_candidates']['items'] : [];
        $parameters = $understanding->parameters;
        $base = [
            'explicit_type' => null,
            'inferred_type' => 'keyword',
            'entity_query' => null,
            'lookup_sources' => [[
                'type' => 'keyword',
                'resource' => 'keyword_inventory',
                'search_mode' => 'exact_phrase_in_message',
                'status' => $source instanceof RetrievalSource ? $source->status : 'unavailable',
                'exact_count' => count($mentions),
                'contains_count' => 0,
                'token_candidate_count' => count($tokenCandidates),
                'token_candidate_rule' => 'all_keyword_words_in_message_min_3_words',
            ]],
            'search_mode' => 'managed_keyword_mention',
        ];
        if (! $source instanceof RetrievalSource || $source->status !== 'ok') {
            return new EntityResolutionResult('unresolved', $base + ['status' => 'unresolved', 'selected' => null, 'candidates' => [], 'limitations' => ['mention_lookup_unavailable']], $parameters, [], $warnings, false);
        }
        if ($mentions === [] && $tokenCandidates === []) {
            return new EntityResolutionResult('not_found', $base + ['status' => 'not_found', 'selected' => null, 'candidates' => [], 'limitations' => ['no_managed_keyword_mentioned']], $parameters, [], $warnings, false);
        }

        // V2.5.1 (R4-02): an implicit mention needs evidence of its role. Only mentions inside the subject clause
        // (the sentence carrying the business demand, before any relationship instruction) can narrow the plan;
        // the rest are kept as optional evidence and never fetched or expanded.
        $clause = $this->subjectClause($message);
        $optional = [];
        $primary = [];
        foreach ($mentions as $mention) {
            if ($this->mentionInClause($mention, $clause)) {
                $primary[] = $mention;
            } else {
                $optional[] = $mention + ['match' => 'exact_phrase_in_message'];
            }
        }
        $primaryCandidates = [];
        foreach ($tokenCandidates as $candidate) {
            $words = $this->words((string) ($candidate['phrase'] ?? ''));
            // Unordered coverage: every word in the subject clause and at least one in the demand object.
            if ($words !== [] && array_diff($words, array_keys($clause['words'])) === [] && array_intersect($words, array_keys($clause['object_words'])) !== []) {
                $primaryCandidates[] = $candidate;
            } else {
                $optional[] = $candidate + ['match' => 'all_keyword_words_in_message'];
            }
        }
        $base['subject_clause'] = ['rule' => $clause['rule'], 'word_span' => [$clause['from'], $clause['to']], 'demand_object_from' => $clause['anchor']];
        $base['optional_mentions'] = array_map(static fn (array $m): array => [
            'ref' => (string) $m['keyword_ref'],
            'type' => 'keyword',
            'label' => (string) ($m['phrase'] ?? ''),
            'match' => (string) $m['match'],
            'reason' => 'outside_subject_clause',
        ], array_slice($optional, 0, self::CANDIDATE_LIMIT));
        if ($primary === [] && $primaryCandidates === []) {
            return new EntityResolutionResult('not_found', $base + ['status' => 'not_found', 'selected' => null, 'candidates' => [], 'limitations' => ['no_managed_keyword_in_subject_clause']], $parameters, [], $warnings, false);
        }
        $mentions = $primary;
        $tokenCandidates = $primaryCandidates;

        // Verbatim mentions first; lexical token-coverage candidates only fill the remaining bounded slots.
        $selected = array_map(static fn (array $m): array => $m + ['match' => 'exact_phrase_in_message'], array_slice($mentions, 0, self::MAX_MENTIONED_KEYWORDS));
        foreach ($tokenCandidates as $candidate) {
            if (count($selected) >= self::MAX_MENTIONED_KEYWORDS) {
                break;
            }
            $selected[] = $candidate + ['match' => 'all_keyword_words_in_message'];
        }
        $usedCandidates = count($selected) > min(count($mentions), self::MAX_MENTIONED_KEYWORDS);
        $steps = [];
        foreach ($selected as $mention) {
            $steps[] = new RetrievalStep('keyword_inventory', ['keyword_ref' => (string) $mention['keyword_ref']]);
        }
        $keywordBundle = $this->retrieval->executeSteps($scope, $steps);
        $warnings = [...$warnings, ...$keywordBundle->warnings];
        $keep = [$source];
        $topicRefs = [];
        foreach ($keywordBundle->sources as $keywordSource) {
            if (! $keywordSource instanceof RetrievalSource) {
                continue;
            }
            $keep[] = $keywordSource;
            foreach ((array) ($keywordSource->data['lookup']['relationship']['topics'] ?? []) as $topic) {
                $ref = is_array($topic) ? (string) ($topic['topic_ref'] ?? '') : '';
                if (preg_match('/^topic:[1-9]\d*$/', $ref) === 1) {
                    $topicRefs[$ref] = true;
                }
            }
        }
        $topicSteps = array_map(static fn (string $ref): RetrievalStep => new RetrievalStep('topics', [], $ref), array_slice(array_keys($topicRefs), 0, self::MAX_DEPENDENT_TOPICS));
        if ($topicSteps !== []) {
            $topicBundle = $this->retrieval->executeSteps($scope, $topicSteps);
            $warnings = [...$warnings, ...$topicBundle->warnings];
            foreach ($topicBundle->sources as $topicSource) {
                if ($topicSource instanceof RetrievalSource) {
                    $keep[] = $topicSource;
                }
            }
        }
        $limitations = count($mentions) > self::MAX_MENTIONED_KEYWORDS ? ['mentioned_keywords_truncated'] : [];
        if ($usedCandidates) {
            $limitations[] = $mentions === [] ? 'no_verbatim_keyword_mention_using_token_coverage_candidates' : 'token_coverage_candidate_added';
        }
        if (count($topicRefs) > count($topicSteps)) {
            $limitations[] = 'dependent_topics_truncated';
        }
        if ($topicRefs === []) {
            $limitations[] = 'mentioned_keyword_has_no_topic_membership';
        }
        $status = $mentions === [] ? 'lexical_candidates' : (count($selected) === 1 ? 'resolved' : 'multiple_mentions');
        if ($mentions !== []) {
            // Only a verbatim mention becomes the plan's keyword; candidates stay evidence with their match label.
            $parameters['entity_type'] = 'keyword';
            $parameters['keyword_ref'] = (string) $mentions[0]['keyword_ref'];
        }

        return new EntityResolutionResult($status, $base + [
            'status' => $status,
            'selected' => array_map(static fn (array $m): array => [
                'ref' => (string) $m['keyword_ref'],
                'type' => 'keyword',
                'label' => (string) ($m['phrase'] ?? ''),
                'match' => (string) $m['match'],
                'reason' => $m['match'] === 'exact_phrase_in_message'
                    ? 'managed_keyword_phrase_found_verbatim_in_message'
                    : 'lexical_candidate_every_keyword_word_in_message_not_confirmed',
            ], $selected),
            'candidates' => array_map(static fn (array $c): array => [
                'ref' => (string) $c['keyword_ref'],
                'type' => 'keyword',
                'label' => (string) ($c['phrase'] ?? ''),
                'match' => 'all_keyword_words_in_message',
            ], $tokenCandidates),
            'dependent_steps' => [
                ...array_map(static fn (array $m): string => 'keyword_inventory:'.$m['keyword_ref'], $selected),
                ...array_map(static fn (RetrievalStep $s): string => 'topics:'.$s->topicRef, $topicSteps),
            ],
            'relationship_chain' => 'keyword_lookup → keyword_reference → confirmed_topic_membership → topic_focus_articles',
            'limitations' => $limitations,
        ], $parameters, $keep, array_values(array_unique($warnings)), true);
    }

    /**
     * Word span of the subject clause, using the same tokenizer as the SEO Access mention lookup so that
     * `position` (word index) values are comparable. When the sentence carries a demand cue, the demand object
     * starts at that cue (`anchor`): words before it frame the speaker or buyer ("tôi đang quản lý …").
     *
     * @return array{from: int, to: int, anchor: int, words: array<string, true>, object_words: array<string, true>, all: list<string>, rule: string}
     */
    private function subjectClause(string $message): array
    {
        $text = mb_strtolower(mb_substr($message, 0, 600));
        $sentences = preg_split('/(?<=[.!?;])\s+|\R+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
        $spans = [];
        $offset = 0;
        $all = [];
        foreach ($sentences as $sentence) {
            $words = $this->words($sentence);
            $spans[] = [$offset, count($words), $sentence];
            $offset += count($words);
            $all = [...$all, ...$words];
        }
        $pick = null;
        $rule = 'first_sentence';
        $cue = null;
        foreach ($spans as $span) {
            if (preg_match(self::DEMAND_CUE, $span[2], $found, PREG_OFFSET_CAPTURE) === 1) {
                $pick = $span;
                $cue = (int) $found[0][1];
                $rule = 'first_sentence_with_demand_cue';
                break;
            }
        }
        $pick ??= $spans[0] ?? [0, 0, ''];
        [$from, $count, $sentence] = $pick;
        $to = $from + $count - 1;
        $anchor = $cue === null ? $from : $from + count($this->words(substr($sentence, 0, $cue)));
        if (preg_match(self::INSTRUCTION_VERB, $sentence, $match, PREG_OFFSET_CAPTURE) === 1) {
            $to = min($to, $from + count($this->words(substr($sentence, 0, (int) $match[0][1]))) - 1);
            $rule .= '_before_relationship_instruction';
        }
        $words = [];
        $objectWords = [];
        for ($i = $from; $i <= $to; $i++) {
            if (isset($all[$i])) {
                $words[$all[$i]] = true;
                if ($i >= $anchor) {
                    $objectWords[$all[$i]] = true;
                }
            }
        }

        return ['from' => $from, 'to' => $to, 'anchor' => $anchor, 'words' => $words, 'object_words' => $objectWords, 'all' => $all, 'rule' => $rule];
    }

    /**
     * A verbatim mention counts only inside the demand object: from the cue to the end of the subject clause.
     *
     * @param array{from: int, to: int, anchor: int, all: list<string>} $clause
     */
    private function mentionInClause(array $mention, array $clause): bool
    {
        $phrase = $this->words((string) ($mention['phrase'] ?? ''));
        $length = (int) ($mention['word_count'] ?? count($phrase));
        $position = isset($mention['position']) ? (int) $mention['position'] : null;
        if ($position === null && $phrase !== []) {
            // Legacy payload without a word index: first occurrence, as the SEO Access n-gram index does.
            $last = count($clause['all']) - count($phrase);
            for ($i = 0; $i <= $last; $i++) {
                if (array_slice($clause['all'], $i, count($phrase)) === $phrase) {
                    $position = $i;
                    break;
                }
            }
        }

        return $position !== null && $length > 0 && $position >= $clause['anchor'] && $position + $length - 1 <= $clause['to'];
    }

    /** @return list<string> */
    private function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param list<string> $types
     * @param array<string, RetrievalSource> $sources
     * @param array<string, array<string, mixed>> $evaluated
     * @param list<string> $warnings
     */
    private function lookup(AgentProjectScope $scope, array $types, string $query, array &$sources, array &$evaluated, array &$warnings): void
    {
        $steps = array_map(fn (string $type): RetrievalStep => $this->lookupStep($type, $query), $types);
        $bundle = $this->retrieval->executeSteps($scope, $steps);
        $warnings = [...$warnings, ...$bundle->warnings];
        foreach ($types as $index => $type) {
            $source = $bundle->sources[$index] ?? null;
            $source = $source instanceof RetrievalSource ? $source : new RetrievalSource($steps[$index]->resource, 'unavailable', 'lookup:'.$type, [], 'no_source_returned');
            $sources[$type] = $source;
            $evaluated[$type] = $this->evaluate($type, $source);
        }
    }

    private function lookupStep(string $type, string $query): RetrievalStep
    {
        $query = mb_substr($query, 0, 160);

        return match ($type) {
            'keyword' => new RetrievalStep('keyword_inventory', ['phrase' => $query, 'search_mode' => 'exact_and_contains', 'per_page' => (string) self::CANDIDATE_LIMIT]),
            'topic' => new RetrievalStep('topics', ['name' => $query]),
            default => new RetrievalStep('articles', ['search' => $query, 'limit' => (string) self::CANDIDATE_LIMIT, 'projection' => 'article_identity']),
        };
    }

    /** @return array<string, mixed> */
    private function evaluate(string $type, RetrievalSource $source): array
    {
        $base = [
            'type' => $type,
            'resource' => $source->name,
            'search_mode' => match ($type) {
                'keyword' => 'exact_and_contains',
                'topic' => 'exact_name',
                default => 'title_contains_exact_first',
            },
            'status' => $source->status,
            'exact_count' => 0,
            'contains_count' => 0,
            'exact' => [],
            'contains' => [],
        ];
        if ($source->status !== 'ok') {
            return $base;
        }
        $data = $source->data;
        if ($type === 'keyword') {
            $exact = [];
            foreach ((array) ($data['items'] ?? []) as $item) {
                if (is_array($item) && isset($item['keyword_ref'])) {
                    $exact[] = ['ref' => (string) $item['keyword_ref'], 'type' => 'keyword', 'label' => (string) ($item['phrase'] ?? '')];
                }
            }
            $exactRefs = array_column($exact, 'ref');
            $contains = [];
            foreach ((array) ($data['contains_candidates']['items'] ?? []) as $item) {
                if (is_array($item) && isset($item['keyword_ref']) && ! in_array($item['keyword_ref'], $exactRefs, true)) {
                    $contains[] = ['ref' => (string) $item['keyword_ref'], 'type' => 'keyword', 'label' => (string) ($item['phrase'] ?? '')];
                }
            }
            $exactTotal = (int) ($data['pagination']['total'] ?? count($exact));
            $containsMatched = max(0, (int) ($data['contains_candidates']['matched'] ?? count($contains)) - $exactTotal);

            return ['exact_count' => $exactTotal, 'contains_count' => $containsMatched, 'exact' => $exact, 'contains' => $contains] + $base;
        }
        if ($type === 'topic') {
            $exact = [];
            foreach ((array) ($data['topics'] ?? []) as $topic) {
                if (is_array($topic) && isset($topic['topic_ref'])) {
                    $exact[] = ['ref' => (string) $topic['topic_ref'], 'type' => 'topic', 'label' => (string) ($topic['name'] ?? '')];
                }
            }

            return ['exact_count' => (int) ($data['pagination']['total'] ?? count($exact)), 'exact' => $exact] + $base;
        }

        $exact = [];
        $contains = [];
        foreach ((array) ($data['articles'] ?? []) as $article) {
            if (! is_array($article) || ! isset($article['article_ref'])) {
                continue;
            }
            $row = ['ref' => (string) $article['article_ref'], 'type' => 'article', 'label' => (string) ($article['title'] ?? ''), 'status' => $article['status'] ?? null];
            if (($article['title_match'] ?? null) === 'exact') {
                $exact[] = $row;
            } else {
                $contains[] = $row;
            }
        }
        $exactTotal = (int) ($data['selection']['title_match']['exact'] ?? count($exact));
        $total = (int) ($data['pagination']['total'] ?? (count($exact) + count($contains)));

        return ['exact_count' => $exactTotal, 'contains_count' => max(0, $total - $exactTotal), 'exact' => $exact, 'contains' => $contains] + $base;
    }

    /**
     * @param array<string, array<string, mixed>> $evaluated
     * @return array{0: string, 1: array{ref: string, type: string, label: string}|null, 2: string|null, 3: list<string>}
     */
    private function decide(?string $explicit, array $evaluated, bool $crossTypeChecked): array
    {
        $unavailable = array_keys(array_filter($evaluated, static fn (array $e): bool => $e['status'] !== 'ok'));
        $limitations = array_map(static fn (string $type): string => 'lookup_source_unavailable:'.$type, $unavailable);

        if ($explicit !== null) {
            $own = $evaluated[$explicit];
            if ($own['exact_count'] === 1 && isset($own['exact'][0])) {
                return ['resolved', $own['exact'][0], 'exact_match_in_explicit_type', $limitations];
            }
            if ($own['exact_count'] > 1) {
                return ['ambiguous', null, null, [...$limitations, 'multiple_exact_matches']];
            }
            if ($explicit === 'article' && $own['contains_count'] === 1 && isset($own['contains'][0])) {
                return ['resolved', $own['contains'][0], 'single_title_candidate_in_explicit_type', $limitations];
            }
            if ($own['contains_count'] > 0) {
                return ['ambiguous', null, null, [...$limitations, 'contains_candidates_only_no_exact_match']];
            }
            if ($own['status'] !== 'ok') {
                return ['unresolved', null, null, $limitations];
            }
            if ($crossTypeChecked) {
                $others = array_filter($evaluated, static fn (array $e): bool => $e['type'] !== $explicit);
                $otherExact = array_merge(...array_values(array_map(static fn (array $e): array => $e['exact'], $others)));
                $otherExactCount = array_sum(array_map(static fn (array $e): int => $e['exact_count'], $others));
                $otherContains = array_sum(array_map(static fn (array $e): int => $e['contains_count'], $others));
                $note = 'explicit_type_not_found:'.$explicit;
                if ($otherExactCount === 1 && isset($otherExact[0])) {
                    return ['resolved_other_type', $otherExact[0], 'explicit_type_not_found_single_exact_match_in_other_type', [...$limitations, $note]];
                }
                if ($otherExactCount > 1 || $otherContains > 0) {
                    return ['explicit_type_not_found', null, null, [...$limitations, $note]];
                }
                if ($unavailable !== []) {
                    return ['unresolved', null, null, [...$limitations, $note]];
                }
            }

            return ['not_found', null, null, $limitations];
        }

        $exact = array_merge(...array_values(array_map(static fn (array $e): array => $e['exact'], $evaluated)));
        $exactCount = array_sum(array_map(static fn (array $e): int => $e['exact_count'], $evaluated));
        if ($exactCount === 1 && isset($exact[0])) {
            return ['resolved', $exact[0], 'single_exact_match_across_sources', $limitations];
        }
        if ($exactCount > 1) {
            $typesWithExact = count(array_filter($evaluated, static fn (array $e): bool => $e['exact_count'] > 0));

            return ['ambiguous', null, null, [...$limitations, $typesWithExact > 1 ? 'exact_match_in_multiple_entity_types' : 'multiple_exact_matches']];
        }
        if (array_sum(array_map(static fn (array $e): int => $e['contains_count'], $evaluated)) > 0) {
            return ['ambiguous', null, null, [...$limitations, 'contains_candidates_only_no_exact_match']];
        }

        return [$unavailable === [] ? 'not_found' : 'unresolved', null, null, $limitations];
    }

    /**
     * @param array<string, array<string, mixed>> $evaluated
     * @return list<array<string, mixed>>
     */
    private function candidates(array $evaluated, string $status): array
    {
        if (in_array($status, ['resolved', 'not_found'], true)) {
            return [];
        }
        $out = [];
        foreach ($evaluated as $e) {
            foreach ($e['exact'] as $row) {
                $out[] = $row + ['match' => 'exact'];
            }
        }
        foreach ($evaluated as $e) {
            foreach ($e['contains'] as $row) {
                $out[] = $row + ['match' => 'contains'];
            }
        }

        return array_slice($out, 0, self::CANDIDATE_LIMIT * 2);
    }

    /**
     * @param array{ref: string, type: string, label: string} $selected
     * @return list<RetrievalStep>
     */
    private function dependentSteps(array $selected, RetrievalSource $source, QueryUnderstanding $understanding): array
    {
        if ($selected['type'] === 'article') {
            return [new RetrievalStep('articles', [], null, $selected['ref'])];
        }
        if ($selected['type'] !== 'keyword') {
            return []; // topic name lookup with one match already returns the topic detail with focus articles
        }
        $needsTopics = ($understanding->resolvedContext['relationship_required'] ?? false) === true || $understanding->requiresAnalysis;
        if (! $needsTopics) {
            return [];
        }
        $refs = [];
        foreach ((array) ($source->data['lookup']['relationship']['topics'] ?? []) as $topic) {
            $ref = is_array($topic) ? (string) ($topic['topic_ref'] ?? '') : '';
            if (preg_match('/^topic:[1-9]\d*$/', $ref) === 1) {
                $refs[$ref] = true;
            }
        }

        return array_map(static fn (string $ref): RetrievalStep => new RetrievalStep('topics', [], $ref), array_slice(array_keys($refs), 0, self::MAX_DEPENDENT_TOPICS));
    }
}
