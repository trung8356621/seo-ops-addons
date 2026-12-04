<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services\SeoAudit\Agent;

use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\Content\Support\ArticleSeoInventoryPolicy;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry;
use Omnichannel\Addons\Seo\Support\SeoScoringStatus;

/**
 * Pure eligibility + ordering for the audit ranking universe (V2.5). No database access.
 *
 * Inputs are per-article facts already loaded in bounded batches: stored seo_score (null = unscored, 0 = real score),
 * article meta prefixes and the set of articles that are the focus article of a non-empty keyword.
 */
final class AuditRankingUniverse
{
    public const EXCLUSION_REASONS = ['page', 'protected_wp_object', 'missing_focus_keyword', 'scoring_not_completed', 'unscored'];

    /**
     * @param list<int> $scopeIds
     * @param array<int, float|null> $scores
     * @param array<int, array<string, string>> $metas
     * @param array<int, true> $keywordFocus
     * @return array{eligible: list<array{id: int, score: float, violations: bool}>, excluded: array<string, int>, audited: int, scored: int, zero: int, with_violations: int, with_focus: int, below_threshold: int}
     */
    public static function classify(array $scopeIds, array $scores, array $metas, array $keywordFocus): array
    {
        $excluded = array_fill_keys(self::EXCLUSION_REASONS, 0);
        $eligible = [];
        $audited = $scored = $zero = $withViolations = $withFocus = $belowThreshold = 0;
        foreach ($scopeIds as $id) {
            $meta = $metas[$id] ?? [];
            $score = $scores[$id] ?? null;
            $status = $meta[SeoScoringStatus::META_KEY_STATUS] ?? null;
            $hasViolations = array_key_exists(SeoScoringRulesRegistry::META_KEY_VIOLATIONS, $meta);
            $hasFocus = trim((string) ($meta['seo_focus_keyword'] ?? '')) !== '' || isset($keywordFocus[$id]);
            $pending = in_array($status, [SeoScoringStatus::STATUS_PENDING, SeoScoringStatus::STATUS_PROCESSING, SeoScoringStatus::STATUS_FAILED], true);
            // Same rule as SeoScoringStatus::hasBeenAnalyzed: violation details are optional evidence, not a gate.
            $analyzed = ! $pending && ($status === SeoScoringStatus::STATUS_COMPLETED || $hasViolations || $score !== null);
            $audited += $analyzed ? 1 : 0;
            $scored += $score !== null ? 1 : 0;
            $zero += $score !== null && (float) $score === 0.0 ? 1 : 0;
            $withViolations += $hasViolations ? 1 : 0;
            $withFocus += $hasFocus ? 1 : 0;
            $wpPostType = strtolower(trim((string) ($meta[ArticleContentClassification::META_WP_POST_TYPE] ?? '')));

            $reason = match (true) {
                $wpPostType === 'page' => 'page',
                ArticleSeoInventoryPolicy::isSystemWpPostType($wpPostType !== '' ? $wpPostType : null) => 'protected_wp_object',
                ! $hasFocus => 'missing_focus_keyword',
                $pending => 'scoring_not_completed',
                $score === null || ! $analyzed => 'unscored',
                default => null,
            };
            if ($reason !== null) {
                $excluded[$reason]++;
                continue;
            }
            $eligible[] = ['id' => (int) $id, 'score' => (float) $score, 'violations' => $hasViolations];
            $belowThreshold += $score < SeoScoringRulesRegistry::AUDIT_LOW_SCORE_THRESHOLD ? 1 : 0;
        }

        return [
            'eligible' => $eligible,
            'excluded' => $excluded,
            'audited' => $audited,
            'scored' => $scored,
            'zero' => $zero,
            'with_violations' => $withViolations,
            'with_focus' => $withFocus,
            'below_threshold' => $belowThreshold,
        ];
    }

    /**
     * Deterministic order: score in the requested direction, then article id ascending.
     *
     * @param list<array{id: int, score: float, violations: bool}> $eligible
     * @return list<array{id: int, score: float, violations: bool}>
     */
    public static function order(array $eligible, bool $highest): array
    {
        usort($eligible, static function (array $a, array $b) use ($highest): int {
            $cmp = $highest ? $b['score'] <=> $a['score'] : $a['score'] <=> $b['score'];

            return $cmp !== 0 ? $cmp : $a['id'] <=> $b['id'];
        });

        return $eligible;
    }
}
