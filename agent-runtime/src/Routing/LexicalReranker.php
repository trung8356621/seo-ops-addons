<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Routing;

/**
 * V1.4 research (policy rerank_lexical): re-orders the already retrieved top candidates by
 * cosine + weight * IDF-weighted lexical overlap between the user's message and the tool's own cards.
 *
 * It only chooses among candidates the embedding retrieved; it never adds a tool, and it never changes
 * the score used by the min_score / out-of-scope / execution gates. Vocabulary = folded unigrams and
 * bigrams of every card; IDF is computed over tools, so words shared by many tools weigh almost nothing.
 */
final class LexicalReranker
{
    /** @var array<string, array<string, true>> */
    private array $vocab = [];

    /** @var array<string, float> */
    private array $idf = [];

    public function __construct(ToolCardCatalog $catalog)
    {
        $df = [];
        foreach ($catalog->tools() as $key => $tool) {
            $grams = [];
            foreach (['vi', 'en'] as $language) {
                foreach ((array) ($tool['cards_'.$language] ?? []) as $card) {
                    $grams += self::grams((string) $card);
                }
            }
            $this->vocab[$key] = $grams;
            foreach ($grams as $gram => $_) {
                $df[$gram] = ($df[$gram] ?? 0) + 1;
            }
        }
        $n = max(1, count($this->vocab));
        foreach ($df as $gram => $count) {
            $this->idf[$gram] = log($n / $count);
        }
    }

    /** Share (0..1) of the message's IDF mass that also appears in the tool's cards. */
    public function overlap(string $message, string $tool): float
    {
        $grams = self::grams($message);
        $total = 0.0;
        $hit = 0.0;
        foreach ($grams as $gram => $_) {
            $weight = $this->idf[(string) $gram] ?? 0.0;
            $total += $weight;
            if (isset($this->vocab[$tool][(string) $gram])) {
                $hit += $weight;
            }
        }

        return $total > 0 ? $hit / $total : 0.0;
    }

    /**
     * Best eligible candidate by cosine + weight * overlap; null when none is eligible.
     *
     * @param  list<array{tool: string, skill: string, score: float, simulated: bool, reject: bool}>  $candidates
     * @return array{tool: string, skill: string, score: float, simulated: bool, reject: bool}|null
     */
    public function pick(string $message, array $candidates, float $weight): ?array
    {
        $best = null;
        $bestScore = -INF;
        foreach ($candidates as $candidate) {
            if ($candidate['reject'] || $candidate['simulated']) {
                continue;
            }
            $score = $candidate['score'] + $weight * $this->overlap($message, $candidate['tool']);
            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @return array<string, true> */
    private static function grams(string $text): array
    {
        preg_match_all('/[a-z0-9]+/', InputNormalizer::fold($text), $m);
        $tokens = $m[0];
        $grams = [];
        foreach ($tokens as $i => $token) {
            $grams[$token] = true;
            if (isset($tokens[$i + 1])) {
                $grams[$token.'_'.$tokens[$i + 1]] = true;
            }
        }

        return $grams;
    }
}
