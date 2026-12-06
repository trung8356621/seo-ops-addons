<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * Skill Retrieval V1 decision engine (engine "tool_card_v1").
 *
 * Order: execution intent -> precise regex (deterministic) -> tool-card retrieval through the existing
 * Semantic Engine endpoint /v1/tool-intents/weighted-match (same model, no new engine code), with the
 * Conversation Context Resolver deciding between standalone routing and inheriting the previous skill.
 * Returns a decision array; LocalAgentToolRouter turns it into a LocalToolRoute through the same
 * catalog authority as before. The user's original message is never rewritten for downstream use.
 *
 * Options (experiments only; production uses the defaults):
 *   input: 'A' raw | 'B1' normalized query | 'B' normalized query + diacritic-folded card copies (default)
 *   languages: card languages, default ['vi','en']
 *   context: bool (default true), execution: bool (default true), deterministic: bool (default true)
 *   canonical (V1.2 research, default 'off'): 'replace' | 'concat' | 'dual' | 'gated' — runtime canonical-English
 *     routing query for VI / mixed READ routing (QueryCanonicalizer); clearly English input is never rewritten.
 *     'gated' = dual, but the out-of-scope / no-match decision is taken on the original query alone.
 */
final class SkillRetrievalV1
{
    private readonly InputNormalizer $normalizer;

    private readonly ExecutionIntentDetector $execution;

    private readonly ConversationContextResolver $context;

    private ?LexicalReranker $reranker = null;

    /**
     * Wave 2 invariant, folded: analysis / recommendation questions never land on a deterministic
     * biz.* fact table (they keep the analytical route: semantic operation + Structured RAG).
     */
    private const ANALYTICAL_FOLDED = '/\b(?:vi sao|tai sao|phan tich|so sanh|de xuat|goi y|ke hoach|chien luoc|uu tien|nguyen nhan|ly do|anh huong|ap dung|cai nao|nen (?:viet|sua|lam|xu ly|uu tien|toi uu|cai thien)|why|analy[sz]e|compare|recommend|prioriti[sz]e)\b/u';

    /**
     * V1.2 OOS guard (policy knowledge_guard): definitional / general-knowledge questions ("canonical tag là gì",
     * "what is schema markup") with no anchor on the site's own data are out of scope, whatever the catalog size.
     */
    private const KNOWLEDGE_FOLDED = '/\b(?:la gi|nghia la gi|la sao|dung de lam gi|de lam gi|khac gi|khac nhau|giai thich|dinh nghia|what is|what\'s|what are|what does|meaning of|difference between|how does|explain|define)\b/u';

    private const SITE_ANCHOR_FOLDED = '/\b(?:site|web|website|cua (?:minh|toi|ben minh|chung ta)|ben minh|our|my|bai (?:nao|viet nao)|nhung bai|bao nhieu|liet ke|list|hien tai|dang co|which|how many)\b/u';

    /** @var list<array<string, mixed>> */
    public array $calls = [];

    /** @param array<string, mixed> $options */
    public function __construct(
        private readonly WeightedRouteEvaluator $evaluator,
        private readonly ToolCardCatalog $catalog,
        private readonly array $options = [],
        private readonly ?QueryCanonicalizer $canonicalizer = null,
    ) {
        $this->normalizer = new InputNormalizer($catalog->lexicon());
        $this->execution = ExecutionIntentDetector::fromCatalog($catalog);
        $this->context = ConversationContextResolver::fromCatalog($catalog);
    }

    public function catalog(): ToolCardCatalog
    {
        return $this->catalog;
    }

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  callable(string): ?LocalToolRoute  $deterministic
     * @return array<string, mixed>
     */
    public function decide(string $message, array $history, callable $deterministic, int $depth = 0): array
    {
        $standalone = $this->decideStandalone($message, $deterministic);
        if (($this->options['context'] ?? true) !== true || $depth >= 2) {
            return $standalone;
        }
        $previous = $this->context->previousTurn($history);
        if ($previous === null) {
            return $standalone;
        }
        if ($this->context->hasSwitchMarker($message)) {
            return [...$standalone, 'context' => ['mode' => 'standalone_switch']];
        }
        $marker = $this->context->hasFollowupMarker($message);
        // A follow-up marker ("chỉ lấy...", "còn...", "those") raises the bar a standalone retrieval must clear to switch skill.
        $bar = (float) ($marker ? $this->policy('standalone_score_with_marker', 0.82) : $this->policy('standalone_score', 0.72));
        $strong = in_array($standalone['kind'], ['deterministic', 'execution', 'execution_unsupported'], true)
            || (($standalone['kind'] === 'tool') && (float) $standalone['score'] >= $bar);
        if ($strong) {
            return [...$standalone, 'context' => ['mode' => 'standalone_strong']];
        }
        if (! $marker && ! $this->context->isShort($message)) {
            return [...$standalone, 'context' => ['mode' => 'standalone_no_marker']];
        }
        $prior = $this->decide($previous['previous_user'], $previous['earlier'], $deterministic, $depth + 1);
        $priorSkill = $this->decisionSkill($prior);
        if ($priorSkill === null) {
            return [...$standalone, 'context' => ['mode' => 'standalone_prior_unrouted']];
        }
        $query = $this->represent($previous['previous_user'].' '.$message);
        $candidates = $this->retrieve($query, static fn (string $key, array $tool): bool => ($tool['skill'] ?? null) === $priorSkill
            && ($tool['family'] ?? '') !== 'EXECUTE' && ($tool['simulated'] ?? false) !== true && ($tool['reject'] ?? false) !== true);
        if ($candidates === []) {
            return [...$standalone, 'context' => ['mode' => 'standalone_no_candidate']];
        }

        return ['kind' => 'tool', 'tool' => $candidates[0]['tool'], 'score' => $candidates[0]['score'], 'candidates' => $candidates,
            'query' => $query, 'context' => ['mode' => 'followup_inherit', 'prior_skill' => $priorSkill, 'prior_kind' => $prior['kind']],
            'standalone' => ['kind' => $standalone['kind'], 'tool' => $standalone['tool'] ?? null, 'score' => $standalone['score'] ?? null]];
    }

    /** @param callable(string): ?LocalToolRoute $deterministic @return array<string, mixed> */
    public function decideStandalone(string $message, callable $deterministic): array
    {
        $v13 = (bool) $this->policy('exec_v13', false);
        $isExecution = ($this->options['execution'] ?? true) === true
            && ($v13 ? $this->execution->isExecutionV13($message) : $this->execution->isExecution($message));
        if ($isExecution && $v13 && ($target = $this->execution->executionTarget($message)) !== null) {
            // V1.3: object-led draft / publish request ("bài 'X' về nháp", "unpublish the X post"): the execution card is
            // chosen lexically; it still only offers guidance / asks for confirmation downstream.
            return ['kind' => 'execution', 'tool' => $target, 'score' => 1.0, 'candidates' => [], 'query' => $this->represent($message), 'lexical' => true];
        }
        if (! $isExecution && $this->isContentCoverageRead($message)) {
            return ['kind' => 'tool', 'tool' => 'keywords.landscape', 'score' => 1.0, 'candidates' => [],
                'query' => $this->represent($message), 'lexical' => true, 'coverage_read' => true];
        }
        if (! $isExecution && ($this->options['deterministic'] ?? true) === true) {
            $route = $deterministic($message);
            if ($route instanceof LocalToolRoute) {
                $decision = ['kind' => 'deterministic', 'route' => $route, 'tool' => $route->capability, 'score' => 1.0, 'candidates' => []];
                if (($this->options['multi'] ?? true) === true) {
                    $decision['secondary'] = $this->secondary($message, $this->decisionSkill($decision));
                }

                return $decision;
            }
        }
        $query = $this->represent($message);
        $min = (float) $this->policy('min_score', 0.5);
        if ($isExecution) {
            // An execution request is answered by an EXECUTE card only when that card is the best match overall;
            // otherwise it is refused inside the closest skill. It never falls through to a read tool.
            // Execution decisions always use the user's own wording: the canonical rewrite never picks an EXECUTE card.
            $all = $this->retrieve($query);
            if ($all === [] || $all[0]['score'] < $min || $this->rejected($all)) {
                return ['kind' => 'none', 'execution' => true, 'candidates' => $all, 'query' => $query];
            }
            $topCard = $this->catalog->tool($all[0]['tool']) ?? [];
            $runnerUp = (float) ($all[1]['score'] ?? 0.0);
            // V1.3: an EXECUTE card needs an article object in the request ("fix lỗi CSS navbar" is not a publish).
            $objectOk = ! $v13 || $this->execution->hasArticleObject($message);
            if ($objectOk && ($topCard['family'] ?? '') === 'EXECUTE' && $all[0]['score'] >= (float) $this->policy('execution_min_score', 0.55)
                && ($all[0]['score'] - $runnerUp) >= (float) $this->policy('execution_margin', 0.0)) {
                return ['kind' => 'execution', 'tool' => $all[0]['tool'], 'score' => $all[0]['score'], 'candidates' => $all, 'query' => $query];
            }
            foreach ($all as $candidate) {
                if (! $candidate['reject'] && ! $candidate['simulated'] && ($this->catalog->tool($candidate['tool'])['family'] ?? '') !== 'EXECUTE') {
                    return ['kind' => 'execution_unsupported', 'skill' => $candidate['skill'], 'module' => $this->catalog->tool($candidate['tool'])['module'] ?? null,
                        'candidates' => $all, 'query' => $query];
                }
            }

            return ['kind' => 'execution_unsupported', 'skill' => $all[0]['skill'], 'module' => $topCard['module'] ?? null, 'candidates' => $all, 'query' => $query];
        }
        $folded = InputNormalizer::fold($message);
        if ((bool) $this->policy('knowledge_guard', false) && preg_match(self::KNOWLEDGE_FOLDED, $folded) === 1 && preg_match(self::SITE_ANCHOR_FOLDED, $folded) !== 1) {
            return ['kind' => 'none', 'reject' => true, 'knowledge' => true, 'candidates' => [], 'query' => $query];
        }
        $analytical = preg_match(self::ANALYTICAL_FOLDED, $folded) === 1;
        [$candidates, $query] = $this->retrieveMessage($message, $query, static fn (string $key, array $tool): bool => ($tool['family'] ?? '') !== 'EXECUTE'
            && ! ($analytical && str_starts_with($key, 'biz.')));

        $decision = $this->classify($candidates, $query);
        $gate = $this->policy('lexical_gate', null);
        if ($decision['kind'] === 'tool' && is_array($gate)) {
            // V1.4 (policy lexical_gate): a weighted tool also needs some of the message's distinctive words in that
            // tool's cards, unless the cosine alone is high. Checked on the cosine winner, before reranking. Catches off-topic text whose embedding is close to
            // everything (diacritic-free chat, generic "write me a post" requests).
            $this->reranker ??= new LexicalReranker($this->catalog);
            $overlap = $this->reranker->overlap($message, (string) $decision['tool']);
            if ($overlap < (float) ($gate['min_overlap'] ?? 0.0) && (float) $decision['score'] < (float) ($gate['bypass_score'] ?? 1.0)) {
                return ['kind' => 'none', 'reject' => true, 'lexical_gate' => round($overlap, 3), 'candidates' => $candidates, 'query' => $query];
            }
        }
        $rerank = (float) $this->policy('rerank_lexical', 0.0);
        if ($decision['kind'] === 'tool' && $rerank > 0) {
            // V1.4 (policy rerank_lexical): the gates above decided "a tool"; the lexical reranker only picks which
            // retrieved candidate. The reported score stays the cosine of the chosen candidate.
            $this->reranker ??= new LexicalReranker($this->catalog);
            $picked = $this->reranker->pick($message, $candidates, $rerank);
            if ($picked !== null && $picked['tool'] !== $decision['tool']) {
                $decision['tool'] = $picked['tool'];
                $decision['score'] = $picked['score'];
                $decision['reranked'] = true;
            }
        }
        if ($decision['kind'] === 'tool' && ($this->options['multi'] ?? true) === true) {
            $decision['secondary'] = $this->secondary($message, $this->decisionSkill($decision));
        }

        return $decision;
    }

    /** Concept-level read intent: a topic/group/content area has insufficient article/content coverage. */
    private function isContentCoverageRead(string $message): bool
    {
        $folded = InputNormalizer::fold($message);
        $hasSubject = preg_match('/\b(?:nhom|cum|chu de|topics?|groups?|mang|linh vuc|content areas?)\b/u', $folded) === 1;
        $hasContent = preg_match('/\b(?:bai|bai viet|noi dung|articles?|posts?|content)\b/u', $folded) === 1;
        $hasGap = preg_match('/\b(?:thieu|chua du|khong du|chua co du|khong co du|not enough|do not have enough|does not have enough|insufficient|missing|lacks?|lacking|too few|needs? more)\b/u', $folded) === 1;

        return $hasSubject && $hasContent && $hasGap;
    }

    /** @param list<array{tool: string, skill: string, score: float, simulated: bool}> $candidates @return array<string, mixed> */
    private function classify(array $candidates, string $query): array
    {
        $min = (float) $this->policy('min_score', 0.5);
        if ($candidates === [] || $candidates[0]['score'] < $min) {
            return ['kind' => 'none', 'candidates' => $candidates, 'query' => $query];
        }
        $top = $candidates[0];
        if ($this->rejected($candidates)) {
            return ['kind' => 'none', 'reject' => true, 'candidates' => $candidates, 'query' => $query];
        }
        if ($top['simulated']) {
            // V1.2 (policy simulated_margin): a not-yet-implemented catalog item must win clearly; a near-tie means the
            // query matches nothing in particular (diacritic-free text inflates every similarity) -> no tool.
            $simMargin = (float) $this->policy('simulated_margin', 0.0);
            if ($simMargin > 0 && ($top['score'] - (float) ($candidates[1]['score'] ?? 0.0)) < $simMargin) {
                return ['kind' => 'none', 'reject' => true, 'candidates' => $candidates, 'query' => $query];
            }

            return ['kind' => 'simulated', 'tool' => $top['tool'], 'score' => $top['score'], 'candidates' => $candidates, 'query' => $query];
        }
        $margin = (float) $this->policy('clarify_margin', 0.0);
        $second = $candidates[1] ?? null;
        if ($margin > 0 && $second !== null && $second['skill'] !== $top['skill'] && ($top['score'] - $second['score']) < $margin) {
            return ['kind' => 'ambiguous', 'candidates' => $candidates, 'query' => $query];
        }

        return ['kind' => 'tool', 'tool' => $top['tool'], 'score' => $top['score'], 'candidates' => $candidates, 'query' => $query];
    }

    /**
     * Out of scope when the reject class is the best match, or is within reject_margin of the best tool
     * (diacritic-free text inflates every similarity, so a near-tie with "general request" means no tool).
     *
     * @param  list<array{tool: string, skill: string, score: float, simulated: bool, reject: bool}>  $candidates
     */
    private function rejected(array $candidates): bool
    {
        if ($candidates === []) {
            return false;
        }
        if ($candidates[0]['reject']) {
            return true;
        }
        $margin = (float) $this->policy('reject_margin', 0.0);
        foreach ($candidates as $candidate) {
            if ($candidate['reject']) {
                return $margin > 0 && ($candidates[0]['score'] - $candidate['score']) <= $margin;
            }
        }

        return false;
    }

    /**
     * Multi-skill requests ("chất lượng từ khóa và các bài thiếu meta"): each clause is retrieved on its own
     * and its best skill is reported as a secondary skill. Primary routing is unchanged.
     *
     * @return list<array{tool: string, skill: string, score: float}>
     */
    public function secondary(string $message, ?string $primarySkill): array
    {
        $clauses = preg_split('/\s*(?:[,;+&]|\s(?:và|va|and|với|voi|kèm|kem|đồng thời|dong thoi|rồi|roi|sau đó|sau do|then|also|plus)\s)\s*/iu', $message) ?: [];
        $clauses = array_values(array_filter(array_map('trim', $clauses), static fn (string $c): bool => count(preg_split('/\s+/u', $c) ?: []) >= 2));
        if (count($clauses) < 2) {
            return [];
        }
        $out = [];
        $seen = $primarySkill !== null ? [$primarySkill => true] : [];
        foreach (array_slice($clauses, 0, 3) as $clause) {
            $top = $this->retrieve($this->represent($clause), static fn (string $key, array $tool): bool => ($tool['family'] ?? '') !== 'EXECUTE'
                && ($tool['reject'] ?? false) !== true && ($tool['simulated'] ?? false) !== true)[0] ?? null;
            if ($top !== null && $top['score'] >= (float) $this->policy('min_score', 0.5) && ! isset($seen[$top['skill']])) {
                $seen[$top['skill']] = true;
                $out[] = ['tool' => $top['tool'], 'skill' => $top['skill'], 'score' => $top['score']];
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $decision */
    public function decisionSkill(array $decision): ?string
    {
        if (isset($decision['skill']) && is_string($decision['skill'])) {
            return $decision['skill'];
        }
        $tool = $decision['tool'] ?? null;

        return is_string($tool) ? $this->catalog->skillOf($tool) : null;
    }

    /** V1.3 (policy mask_titles): quoted article / product titles are removed from the routing query (they dilute the embedding). */
    private function maskTitles(string $message): string
    {
        if (! (bool) $this->policy('mask_titles', false)) {
            return $message;
        }
        $masked = trim(preg_replace('/\s+/u', ' ', preg_replace('/["\'‘’“”][^"\'‘’“”]{2,120}["\'‘’“”]/u', ' ', $message) ?? $message) ?? $message);

        return $masked !== '' ? $masked : $message;
    }

    public function represent(string $message): string
    {
        $message = $this->maskTitles($message);
        $mode = (string) ($this->options['input'] ?? 'B');
        if ($mode === 'A') {
            return trim($message);
        }
        $normalized = $this->normalizer->normalize($message);
        if ($mode === 'B' && InputNormalizer::fold($message) === mb_strtolower($message)) {
            // Message typed without diacritics: keep the whole query diacritic-free (expansions included).
            $normalized = InputNormalizer::fold($normalized);
        }

        return $normalized;
    }

    /**
     * Standalone retrieval for a user message, with the optional V1.2 canonical-English routing query.
     *
     * @param  (callable(string, array): bool)|null  $filter
     * @return array{0: list<array{tool: string, skill: string, score: float, simulated: bool, reject: bool}>, 1: string}
     */
    private function retrieveMessage(string $message, string $query, ?callable $filter = null): array
    {
        // Research only: externally produced canonical query (e.g. Bilingual Concept Matching "D"), keyed by the exact
        // user message. The out-of-scope / no-match decision is always taken on the original query.
        $external = $this->options['external'] ?? null;
        if (is_array($external) && isset($external['queries'][$message])) {
            $original = $this->retrieve($query, $filter);
            if ($this->classify($original, $query)['kind'] === 'none') {
                return [$original, $query];
            }
            $alt = $this->represent((string) $external['queries'][$message]);
            $other = $this->retrieve($alt, $filter);
            if (($external['mode'] ?? 'replace') === 'replace') {
                // Tool choice from the external query; if it clears nothing, the original ranking stands.
                $min = (float) $this->policy('min_score', 0.5);
                $usable = array_values(array_filter($other, static fn (array $c): bool => ! $c['reject']));

                return ($usable !== [] && $usable[0]['score'] >= $min) ? [$usable, $alt] : [$original, $query];
            }
            // rrf: reciprocal rank fusion of both rankings (reject class excluded: the gate already passed).
            $k = (float) ($external['rrf_k'] ?? 60);
            $fused = [];
            foreach ([$original, $other] as $list) {
                $rank = 0;
                foreach ($list as $c) {
                    if ($c['reject']) {
                        continue;
                    }
                    $rank++;
                    $t = $c['tool'];
                    $fused[$t] ??= [...$c, 'rrf' => 0.0];
                    $fused[$t]['rrf'] += 1.0 / ($k + $rank);
                    $fused[$t]['score'] = max($fused[$t]['score'], $c['score']);
                }
            }
            $fused = array_values($fused);
            usort($fused, static fn (array $a, array $b): int => [$b['rrf'], $b['score']] <=> [$a['rrf'], $a['score']]);

            return [$fused, $query.' ⊕ '.$alt];
        }
        $mode = (string) ($this->options['canonical'] ?? 'off');
        $message = $this->maskTitles($message);
        if ($mode === 'off' || $this->canonicalizer === null || $this->canonicalizer->language($message) === 'en') {
            return [$this->retrieve($query, $filter), $query];
        }
        $canonical = $this->canonicalizer->canonicalize($message);
        if ($mode === 'replace') {
            return [$this->retrieve($canonical, $filter), $canonical];
        }
        if ($mode === 'concat') {
            $joined = $query.' | '.$canonical;

            return [$this->retrieve($joined, $filter), $joined];
        }
        // dual / gated: both representations retrieved, best score per tool kept.
        $original = $this->retrieve($query, $filter);
        if ($mode === 'gated') {
            $gate = $this->classify($original, $query);
            if ($gate['kind'] === 'none') {
                return [$original, $query];
            }
        }
        $merged = [];
        foreach ([...$original, ...$this->retrieve($canonical, $filter)] as $candidate) {
            if (! isset($merged[$candidate['tool']]) || $merged[$candidate['tool']]['score'] < $candidate['score']) {
                $merged[$candidate['tool']] = $candidate;
            }
        }
        $merged = array_values($merged);
        usort($merged, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return [$merged, $query.' || '.$canonical];
    }

    /**
     * @param  (callable(string, array): bool)|null  $filter
     * @return list<array{tool: string, skill: string, score: float, simulated: bool, reject: bool}>
     */
    public function retrieve(string $query, ?callable $filter = null): array
    {
        $mode = (string) ($this->options['input'] ?? 'B');
        $languages = (array) ($this->options['languages'] ?? ['vi', 'en']);
        $folded = $mode === 'B' && (bool) $this->policy('folded_card_copies', true);
        $groups = $this->catalog->groups($languages, $folded, $filter);
        if ($groups === []) {
            return [];
        }
        $t = hrtime(true);
        $evaluation = $this->evaluator->evaluate($query, $groups);
        $this->calls[] = ['ms' => (hrtime(true) - $t) / 1e6, 'groups' => count($groups), 'status' => $evaluation->status];
        $out = [];
        foreach ($evaluation->candidates as $candidate) {
            $tool = (string) ($candidate['ref'] ?? '');
            $card = $this->catalog->tool($tool);
            if ($card === null) {
                continue;
            }
            if (is_string($card['alias_of'] ?? null) && $this->catalog->tool($card['alias_of']) !== null) {
                // Master Catalog shortcut onto an implemented tool: it votes for that tool.
                $tool = $card['alias_of'];
                $card = $this->catalog->tool($tool);
            }
            $score = round((float) ($candidate['semantic_relevance'] ?? 0), 4);
            if (isset($out[$tool]) && $out[$tool]['score'] >= $score) {
                continue;
            }
            $out[$tool] = ['tool' => $tool, 'skill' => (string) $card['skill'], 'score' => $score, 'simulated' => ($card['simulated'] ?? false) === true,
                'reject' => ($card['reject'] ?? false) === true];
        }
        $out = array_values($out);
        usort($out, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $out;
    }

    private function policy(string $key, mixed $default): mixed
    {
        return $this->options['policy'][$key] ?? $this->catalog->policy()[$key] ?? $default;
    }
}
