<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\SearchIntelligence\Support\GscIntelligence\GscMonthlyPeriod;

/**
 * Shared GSC sync path. Snapshot success is not daily-metrics success.
 * Legacy snapshot readers keep the previous ok/message/query_count contract.
 */
final class GscCanonicalSyncService
{
    public function __construct(
        private readonly GoogleSearchConsoleSyncService $sync,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function syncMonth(int $siteId, int $userId, string $periodKey): array
    {
        $periodKey = GscMonthlyPeriod::normalize($periodKey);
        $lock = Cache::lock('gsc-canonical-sync:'.$siteId, 180);
        if (! $lock->get()) {
            return [
                'ok' => false,
                'snapshot_ok' => false,
                'daily_ok' => false,
                'daily_status' => 'busy',
                'message' => 'Website này đang có job sync GSC. Thử lại sau.',
                'query_count' => 0,
                'period_key' => $periodKey,
            ];
        }
        try {
            $result = $this->sync->syncSiteWithDetails($siteId, $userId, $periodKey);
            $snapshotOk = (bool) ($result['ok'] ?? false);
            $daily = $this->dailyStatus($siteId, $periodKey, $snapshotOk);

            return $result + [
                'snapshot_ok' => $snapshotOk,
                'daily_ok' => $daily['ok'],
                'daily_status' => $daily['status'],
                'daily_facts_count' => $daily['count'],
                'period_key' => $periodKey,
                'snapshot_equals_daily' => false,
                'permission_error' => $this->isPermissionError((string) ($result['message'] ?? '')),
            ];
        } catch (\Throwable $e) {
            Log::error('gsc.canonical.sync_failed', ['site_id' => $siteId, 'period' => $periodKey, 'error' => $e->getMessage()]);

            return [
                'ok' => false,
                'snapshot_ok' => false,
                'daily_ok' => false,
                'daily_status' => 'error',
                'message' => $e->getMessage(),
                'query_count' => 0,
                'period_key' => $periodKey,
                'snapshot_equals_daily' => false,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * Callers that previously omitted periodKey still get a snapshot, then daily facts for the current month.
     *
     * @return array<string, mixed>
     */
    public function syncSnapshotAndCurrentMonth(int $siteId, int $userId): array
    {
        return $this->syncMonth($siteId, $userId, now()->format('Y-m'));
    }

    /** @return array{ok: bool, status: string, count: int} */
    public function dailyStatus(int $siteId, string $periodKey, bool $snapshotOk): array
    {
        if (! $snapshotOk) {
            return ['ok' => false, 'status' => 'snapshot_failed', 'count' => 0];
        }
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_gsc_daily_metrics')) {
            return ['ok' => false, 'status' => 'daily_table_missing', 'count' => 0];
        }
        [$start, $end] = GscMonthlyPeriod::bounds($periodKey);
        try {
            $count = (int) DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
                ->where('site_id', $siteId)
                ->whereBetween('metric_date', [$start, $end])
                ->count();
        } catch (\Throwable $e) {
            Log::warning('gsc.canonical.daily_read_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return ['ok' => false, 'status' => 'daily_read_error', 'count' => 0];
        }
        if ($count <= 0) {
            return ['ok' => false, 'status' => 'daily_missing', 'count' => 0];
        }

        return ['ok' => true, 'status' => 'daily_ok', 'count' => $count];
    }

    private function isPermissionError(string $message): bool
    {
        $hay = mb_strtolower($message);

        return str_contains($hay, 'credential')
            || str_contains($hay, 'mapping')
            || str_contains($hay, 'permission')
            || str_contains($hay, 'reauth')
            || str_contains($hay, '403');
    }
}
