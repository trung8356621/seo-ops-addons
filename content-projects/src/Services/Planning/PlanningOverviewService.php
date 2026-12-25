<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;

final class PlanningOverviewService
{
    public function __construct(
        private readonly PlanningCapacityService $capacity,
        private readonly PlanningGscService $gsc,
        private readonly PlanningSessionService $sessions,
        private readonly PlanningContentService $plans,
        private readonly PlanningArchiveService $archive,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function bootstrap(int $ownerId, array $siteIds, ?int $filterSiteId): array
    {
        $sites = [];
        try {
            $sites = Site::query()->whereIn('id', $siteIds)->orderBy('id')->get(['id', 'domain'])
                ->map(static fn ($s): array => ['id' => (int) $s->id, 'domain' => (string) $s->domain])
                ->all();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.bootstrap.sites_failed', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Không đọc được danh sách website: '.$e->getMessage());
        }

        return [
            'feature' => PlanningFeature::describe(),
            'owner_user_id' => $ownerId,
            'sites' => $sites,
            'filter_site_id' => $filterSiteId,
            'filter_changes_owner_totals' => false,
        ];
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function overview(int $ownerId, array $siteIds, ?int $filterSiteId, string $month): array
    {
        $capacity = $this->capacity->snapshot($ownerId, $month);
        $gsc = $this->gsc->statusForSites($ownerId, $siteIds, $filterSiteId);
        $sessions = $this->sessions->list($ownerId, $siteIds, $filterSiteId);
        // The overview plan and the single plans are counted apart.
        $isChild = static fn (array $p): bool => ($p['plan_kind'] ?? '') === 'child';
        $all = $this->plans->list($ownerId, $siteIds, $filterSiteId);
        $plans = array_values(array_filter($all, $isChild));
        $ownerPlans = $filterSiteId === null ? $all : $this->plans->list($ownerId, $siteIds, null);
        $ownerChild = count(array_filter($ownerPlans, $isChild));
        $progress = $this->archive->progress($ownerId);
        $approved = array_values(array_filter($sessions, static fn (array $s): bool => ($s['status'] ?? '') === 'approved'));
        $allocations = $approved[0]['allocations'] ?? [];
        $chart = [];
        foreach ($gsc['sites'] as $site) {
            $chart[] = [
                'site_id' => $site['site_id'],
                'clicks' => $site['metrics']['available'] ? $site['metrics']['clicks'] : null,
                'impressions' => $site['metrics']['available'] ? $site['metrics']['impressions'] : null,
            ];
        }
        $settings = $this->capacity->ownerSettings($ownerId);

        return [
            'month' => $month,
            'filter_site_id' => $filterSiteId,
            'owner_totals' => [
                'capacity' => $capacity['team_capacity'],
                'used' => $capacity['team_used'],
                'remaining' => $capacity['team_remaining'],
                'sessions' => count($this->sessions->list($ownerId, $siteIds, null)),
                'plans' => $ownerChild,
                'standalone_plans' => count($ownerPlans) - $ownerChild,
                'new_percent' => $settings['new_percent'],
                'rewrite_percent' => $settings['rewrite_percent'],
                'gsc_ready' => $gsc['owner_totals']['ready'] ?? 0,
                'completion_rate' => $progress['completion_rate'] ?? null,
            ],
            'allocations' => $allocations,
            'chart' => $chart,
            'writers' => $capacity['writers'],
            'filtered' => [
                'sessions' => count($sessions),
                'plans' => count($plans),
                'standalone_plans' => count($all) - count($plans),
            ],
            'capacity' => $capacity,
            'gsc' => $gsc,
            'progress' => $progress,
            'next_action' => $this->nextAction($gsc, $sessions, $plans),
            'lifecycle' => $this->lifecycle($ownerId, $siteIds),
            'settings' => $this->capacity->ownerSettings($ownerId),
        ];
    }

    /** @return array<string, mixed>|null */
    private function lifecycle(int $ownerId, array $siteIds): ?array
    {
        try {
            return app(PlanningAutomationService::class)->lifecycle($ownerId, $siteIds);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.overview.lifecycle_failed', ['error' => $e->getMessage()]);

            return ['phase' => 'unknown', 'error' => 'Không đọc được trạng thái kế hoạch.'];
        }
    }

    /** @param array<string, mixed> $gsc @param list<array<string, mixed>> $sessions @param list<array<string, mixed>> $plans */
    private function nextAction(array $gsc, array $sessions, array $plans): string
    {
        if (($gsc['cluster_blocked'] ?? false) === true) {
            if (($gsc['connection']['needs_connect'] ?? false) === true) {
                return 'Kết nối Google Search Console, rồi kiểm tra lại kết nối.';
            }
            if (($gsc['connection']['needs_mapping'] ?? false) === true) {
                return 'Cấu hình property Search Console cho website còn thiếu.';
            }

            return 'Đồng bộ 12 tháng cho các website đã kết nối.';
        }
        $approved = array_values(array_filter($sessions, static fn (array $s): bool => ($s['status'] ?? '') === 'approved'));
        if ($approved === []) {
            return 'Tạo và duyệt phiên Kế hoạch tổng quan.';
        }
        if ($plans === []) {
            return 'Tạo Kế hoạch nội dung NEW hoặc REWRITE từ phiên đã duyệt.';
        }

        return 'Duyệt Plan Item rồi xem trước giao bài trực tiếp.';
    }
}
