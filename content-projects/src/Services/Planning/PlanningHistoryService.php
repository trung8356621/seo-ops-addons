<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;

final class PlanningHistoryService
{
    public function __construct(
        private readonly PlanningSessionService $sessions,
        private readonly PlanningArchiveService $archive,
    ) {}

    /**
     * Compare two approved sessions with the same scope and equivalent windows.
     * Correlation is not treated as impact. No fake ROI.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function compare(int $ownerId, string $leftRef, string $rightRef, array $siteIds): array
    {
        $left = $this->sessions->show($ownerId, $leftRef, $siteIds);
        $right = $this->sessions->show($ownerId, $rightRef, $siteIds);
        $leftMonths = PlanningMath::monthsBetween($left['period_start'], $left['period_end']);
        $rightMonths = PlanningMath::monthsBetween($right['period_start'], $right['period_end']);
        $sameLength = count($leftMonths) === count($rightMonths);

        $weightDelta = [];
        $leftAlloc = [];
        foreach ($left['allocations'] ?? [] as $row) {
            $leftAlloc[(int) $row['site_id'].'|'.$row['month']] = $row;
        }
        foreach ($right['allocations'] ?? [] as $row) {
            $key = (int) $row['site_id'].'|'.$row['month'];
            $prev = $leftAlloc[$key] ?? null;
            $weightDelta[] = [
                'site_id' => (int) $row['site_id'],
                'month' => $row['month'],
                'left_weight' => $prev['weight'] ?? null,
                'right_weight' => $row['weight'] ?? null,
                'left_target' => $prev['target'] ?? null,
                'right_target' => $row['target'] ?? null,
            ];
        }

        $siteDelta = [];
        $leftGsc = $this->indexGsc($left['gsc_snapshot']['sites'] ?? []);
        $rightGsc = $this->indexGsc($right['gsc_snapshot']['sites'] ?? []);
        foreach ($siteIds as $siteId) {
            $a = $leftGsc[$siteId]['metrics'] ?? [];
            $b = $rightGsc[$siteId]['metrics'] ?? [];
            $siteDelta[] = [
                'site_id' => $siteId,
                'left_clicks' => $a['clicks'] ?? null,
                'right_clicks' => $b['clicks'] ?? null,
                'left_impressions' => $a['impressions'] ?? null,
                'right_impressions' => $b['impressions'] ?? null,
                'left_position' => $a['position'] ?? null,
                'right_position' => $b['position'] ?? null,
                'clicks_delta' => $this->delta($a['clicks'] ?? null, $b['clicks'] ?? null),
                'impressions_delta' => $this->delta($a['impressions'] ?? null, $b['impressions'] ?? null),
                'left_missing' => ($leftGsc[$siteId]['coverage']['missing_days'] ?? null),
                'right_missing' => ($rightGsc[$siteId]['coverage']['missing_days'] ?? null),
                'note' => 'Chênh lệch là tương quan theo snapshot đã lưu, không phải kết luận tác động.',
            ];
        }

        return [
            'left' => ['session_ref' => $leftRef, 'period' => [$left['period_start'], $left['period_end']], 'revision' => $left['current_revision']],
            'right' => ['session_ref' => $rightRef, 'period' => [$right['period_start'], $right['period_end']], 'revision' => $right['current_revision']],
            'equivalent_window' => $sameLength,
            'baseline_preserved' => true,
            'site_metrics' => $siteDelta,
            'weight_delta' => $weightDelta,
            'kpi' => [
                'left_clicks' => $this->sumMetric($leftGsc, 'clicks'),
                'right_clicks' => $this->sumMetric($rightGsc, 'clicks'),
                'left_impressions' => $this->sumMetric($leftGsc, 'impressions'),
                'right_impressions' => $this->sumMetric($rightGsc, 'impressions'),
                'left_ctr' => $this->ctr($leftGsc),
                'right_ctr' => $this->ctr($rightGsc),
                'left_position' => $this->weightedPosition($leftGsc),
                'right_position' => $this->weightedPosition($rightGsc),
                'left_window' => $left['gsc_snapshot']['window'] ?? null,
                'right_window' => $right['gsc_snapshot']['window'] ?? null,
                'left_has_snapshot' => ($left['gsc_snapshot']['sites'] ?? []) !== [],
                'right_has_snapshot' => ($right['gsc_snapshot']['sites'] ?? []) !== [],
            ],
            'production' => [
                'left' => $this->archive->progress($ownerId, $this->sessionId($ownerId, $leftRef)),
                'right' => $this->archive->progress($ownerId, $this->sessionId($ownerId, $rightRef)),
            ],
            'roi' => null,
            'roi_note' => 'Không tính ROI giả.',
        ];
    }

    /** @return array<string, mixed> */
    public function compatibilityChecklist(): array
    {
        return [
            'keep' => [
                'Technical Audit',
                'API Connections',
                'GSC connection',
                'URL Inspection',
                'Index Health',
                'Archive',
                'Staff workflow',
                'Legacy Content Plan publish via draft+split',
                'SEO Audit Planner / Shared Draft',
                'Idea Manager',
                'Performance Hub',
            ],
            'legacy_callers_kept' => [
                'article assign drawer',
                'external keywords',
                'draft.intake',
                'Plan V2',
                'Idea Manager',
                'MCP',
                'SEO menu / performance-hub navigation',
            ],
            'retire_after_acceptance' => [
                'Performance Hub UI',
                'SEO Audit Planner',
                'Idea Manager page',
                'SEO navigation currently keyed to performance-hub route',
            ],
            'electron_to_web' => 'Chưa migrate trong Task 02.',
        ];
    }

    private function sessionId(int $ownerId, string $ref): ?int
    {
        $id = DB::connection('omi_seo_ai')->table('seo_planning_sessions')
            ->where('owner_user_id', $ownerId)->where('session_ref', $ref)->value('id');

        return $id ? (int) $id : null;
    }

    /** @param list<array<string, mixed>> $sites */
    private function indexGsc(array $sites): array
    {
        $out = [];
        foreach ($sites as $site) {
            $out[(int) ($site['site_id'] ?? 0)] = $site;
        }

        return $out;
    }

    /** @param array<int, array<string, mixed>> $sites */
    private function sumMetric(array $sites, string $key): ?float
    {
        $sum = 0.0;
        $any = false;
        foreach ($sites as $site) {
            $value = $site['metrics'][$key] ?? null;
            if ($value === null) {
                continue;
            }
            $any = true;
            $sum += (float) $value;
        }

        return $any ? $sum : null;
    }

    /** @param array<int, array<string, mixed>> $sites CTR in percent from summed clicks / impressions. */
    private function ctr(array $sites): ?float
    {
        $clicks = $this->sumMetric($sites, 'clicks');
        $impr = $this->sumMetric($sites, 'impressions');

        return ($clicks === null || ! $impr) ? null : round($clicks / $impr * 100, 2);
    }

    /** @param array<int, array<string, mixed>> $sites Average position weighted by impressions. */
    private function weightedPosition(array $sites): ?float
    {
        $sum = 0.0;
        $weight = 0.0;
        foreach ($sites as $site) {
            $pos = $site['metrics']['position'] ?? null;
            $impr = (float) ($site['metrics']['impressions'] ?? 0);
            if ($pos === null || $impr <= 0) {
                continue;
            }
            $sum += (float) $pos * $impr;
            $weight += $impr;
        }

        return $weight > 0 ? round($sum / $weight, 2) : null;
    }

    private function delta(mixed $left, mixed $right): ?float
    {
        if ($left === null || $right === null) {
            return null;
        }

        return (float) $right - (float) $left;
    }
}
