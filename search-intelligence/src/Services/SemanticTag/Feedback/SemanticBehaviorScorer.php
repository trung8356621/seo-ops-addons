<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read side of Semantic Behavioral Learning V1: explainable Beta-smoothed scores.
 *
 *   mean        = (P + a) / (P + N + 2a)          P / N = weighted positive / negative evidence, a = prior
 *   behavioral  = 2 · mean − 1                     in (−1, 1); 0 at cold start
 *   confidence  = n / (n + k)                      n = distinct articles with evidence
 *   adjustment  = behavioral · confidence · max_adjust · level_weight   (0 while n < min_evidence)
 *   final       = base + adjustment                only when mode = "apply"; "shadow" reports, never re-ranks
 *
 * Context: the most specific row wins — focus keyword context, then keyword-group context; site level ("*")
 * only for anchor → target preferences, at half weight. Tag context is never scored site-wide (no global
 * blacklist). Article-local rows ("a:<id>") are memory for that article only and never scored elsewhere.
 * Scores are ranking nudges, not calibrated probabilities. Hard guards are applied before and never overridden.
 */
final class SemanticBehaviorScorer
{
    private const CONNECTION = 'omi_seo_ai';

    public const MODE_OFF = 'off';

    public const MODE_SHADOW = 'shadow';

    public const MODE_APPLY = 'apply';

    public static function mode(): string
    {
        $mode = strtolower((string) config('semantic_tags.behavior_ranking', self::MODE_SHADOW));

        return in_array($mode, [self::MODE_OFF, self::MODE_SHADOW, self::MODE_APPLY], true) ? $mode : self::MODE_SHADOW;
    }

    /**
     * @return array{behavioral: float, confidence: float, adjustment: float, evidence: int, eligible: bool}
     */
    public static function score(float $positive, float $negative, int $articles, float $levelWeight = 1.0): array
    {
        $a = max(0.1, (float) config('semantic_tags.behavior_prior', 2.0));
        $k = max(0.1, (float) config('semantic_tags.behavior_confidence_k', 5.0));
        $max = max(0.0, (float) config('semantic_tags.behavior_max_adjust', 0.15));
        $min = max(1, (int) config('semantic_tags.behavior_min_evidence', 3));
        $p = max(0.0, $positive);
        $n = max(0.0, $negative);
        $articles = max(0, $articles);
        $mean = ($p + $a) / ($p + $n + 2 * $a);
        $behavioral = 2 * $mean - 1;
        $confidence = $articles / ($articles + $k);
        $eligible = $articles >= $min;
        $adjustment = $eligible ? $behavioral * $confidence * $max * $levelWeight : 0.0;

        return [
            'behavioral' => round($behavioral, 4),
            'confidence' => round($confidence, 4),
            'adjustment' => round($adjustment, 4),
            'evidence' => $articles,
            'eligible' => $eligible,
        ];
    }

    /**
     * Behavioral scores for (subject, object) pairs in the source article's contexts.
     *
     * @param  list<string>  $contexts  most specific first (f:…, g:…); article-local keys are ignored
     * @param  list<array{0: string, 1: string}>  $pairs
     * @return array<string, array{behavioral: float, confidence: float, adjustment: float, evidence: int, eligible: bool, context: string}>  key "subject\x1fobject"
     */
    public function scores(int $siteId, string $language, string $kind, array $contexts, array $pairs, bool $siteFallback = false): array
    {
        $contexts = array_values(array_filter($contexts, static fn (string $c): bool => $c !== '' && ! str_starts_with($c, 'a:')));
        if ($kind === SemanticFeedbackSignal::KIND_TAG_CONTEXT) {
            $siteFallback = false; // never a site-wide tag verdict
        }
        $levels = $siteFallback ? [...$contexts, '*'] : $contexts;
        if ($pairs === [] || $levels === [] || ! SemanticFeedbackRecorder::available()) {
            return [];
        }
        $hashes = [];
        foreach ($pairs as [$subject, $object]) {
            foreach ($levels as $level) {
                $hashes[SemanticFeedbackRecorder::identity($siteId, $language, $kind, $level, (string) $subject, (string) $object)] = true;
            }
        }
        try {
            $rows = [];
            foreach (array_chunk(array_keys($hashes), 500) as $chunk) {
                foreach (DB::connection(self::CONNECTION)->table('seo_semantic_feedback_stats')->whereIn('identity_hash', $chunk)
                    ->where('evidence_articles', '>', 0)
                    ->get(['context_key', 'subject_key', 'object_key', 'positive', 'negative', 'evidence_articles']) as $row) {
                    $rows[$row->subject_key."\x1f".$row->object_key][(string) $row->context_key] = $row;
                }
            }
        } catch (Throwable $e) {
            report($e);

            return [];
        }
        $out = [];
        foreach ($rows as $key => $byContext) {
            foreach ($levels as $level) {
                $row = $byContext[$level] ?? null;
                if ($row === null) {
                    continue;
                }
                $out[$key] = self::score((float) $row->positive, (float) $row->negative, (int) $row->evidence_articles, $level === '*' ? 0.5 : 1.0)
                    + ['context' => $level];
                break; // most specific level with evidence wins
            }
        }

        return $out;
    }

    /**
     * What this article's editors already decided (article-local rows): dismissed tags, custom tags and phrase
     * edits. Lets the editor restore its working context after a refresh / new tab. Not used for other articles.
     *
     * @return array{dismissed_tags: list<array{key: string, label: string}>, custom_tags: list<array{key: string, label: string, phrases: list<string>}>, phrase_edits: list<array{tag_key: string, phrase: string, state: string}>}
     */
    public function articleMemory(int $siteId, string $language, int $articleId): array
    {
        $memory = ['dismissed_tags' => [], 'custom_tags' => [], 'phrase_edits' => []];
        if ($siteId <= 0 || $articleId <= 0 || ! SemanticFeedbackRecorder::available()) {
            return $memory;
        }
        try {
            $rows = DB::connection(self::CONNECTION)->table('seo_semantic_feedback_stats as s')
                ->join('seo_semantic_feedback_evidence as e', 'e.stat_id', '=', 's.id')
                ->where('s.site_id', $siteId)->where('s.language', $language)
                ->where('s.context_key', 'a:'.$articleId)->where('e.article_id', $articleId)
                ->orderBy('e.id')
                ->limit(1000)
                ->get(['s.kind', 's.subject_key', 's.subject_label', 's.object_key', 's.object_label', 'e.state']);
        } catch (Throwable $e) {
            report($e);

            return $memory;
        }
        $custom = [];
        foreach ($rows as $row) {
            if ($row->kind === SemanticFeedbackSignal::KIND_TAG_CONTEXT && $row->state === 'dismissed') {
                $memory['dismissed_tags'][] = ['key' => (string) $row->subject_key, 'label' => (string) $row->subject_label];
            } elseif ($row->kind === SemanticFeedbackSignal::KIND_TAG_CONTEXT && $row->state === 'custom') {
                $custom[(string) $row->subject_key] = ['key' => (string) $row->subject_key, 'label' => (string) $row->subject_label, 'phrases' => []];
            } elseif ($row->kind === SemanticFeedbackSignal::KIND_TAG_PHRASE) {
                $memory['phrase_edits'][] = ['tag_key' => (string) $row->subject_key, 'phrase' => (string) $row->object_label, 'state' => (string) $row->state];
            }
        }
        foreach ($memory['phrase_edits'] as $edit) {
            if (isset($custom[$edit['tag_key']]) && $edit['state'] !== 'neg') {
                $custom[$edit['tag_key']]['phrases'][] = $edit['phrase'];
            }
        }
        $memory['custom_tags'] = array_values($custom);

        return $memory;
    }
}
