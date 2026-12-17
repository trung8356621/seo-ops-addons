<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Jobs\PlanningGscSyncJob;

/**
 * Starts and tracks a background Planning GSC sync. The HTTP request only creates the run.
 */
final class PlanningGscRunService
{
    public const STALE_SECONDS = 360;

    public function __construct(private readonly PlanningGscService $gsc) {}

    private function gsc(): PlanningGscService
    {
        return app(PlanningGscService::class);
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function start(int $ownerId, array $siteIds, int $actorId, bool $retryFailedOnly = false): array
    {
        $this->recoverStale($ownerId);
        $active = $this->activeBatch($ownerId);
        if ($active !== null) {
            return $this->present($active) + [
                'accepted' => false,
                'message' => 'Đồng bộ đang chạy trên máy chủ. Đang theo dõi tiến độ hiện tại.',
                'gsc' => $this->gsc()->statusForSites($ownerId, $siteIds),
            ];
        }

        $status = $this->gsc()->statusForSites($ownerId, $siteIds);
        if (($status['connection']['needs_connect'] ?? false) === true) {
            throw new \InvalidArgumentException('Chưa kết nối Google Search Console.');
        }
        if (($status['connection']['needs_mapping'] ?? false) === true) {
            throw new \InvalidArgumentException('Chưa cấu hình đủ property Search Console. Đồng bộ 12 tháng đang khóa.');
        }

        $targets = [];
        foreach ($siteIds as $siteId) {
            $siteId = (int) $siteId;
            $site = null;
            foreach ($status['all_sites'] as $row) {
                if ((int) $row['site_id'] === $siteId) {
                    $site = $row;
                    break;
                }
            }
            if ($site === null || ($site['blank'] ?? false) === true) {
                continue;
            }
            if (($site['connection']['can_sync'] ?? false) !== true) {
                continue;
            }
            $months = $this->gsc()->monthsNeedingSync($ownerId, $siteId);
            if ($months === []) {
                continue;
            }
            $targets[] = [
                'site_id' => $siteId,
                'status' => 'pending',
                'months' => $months,
                'months_total' => count($months),
                'months_done' => 0,
                'current_month' => null,
                'message' => '',
            ];
        }

        if ($targets === []) {
            throw new \InvalidArgumentException($retryFailedOnly
                ? 'Không có phần lỗi hoặc phần thiếu để thử lại.'
                : 'Các website đã có đủ dữ liệu 12 tháng. Không cần đồng bộ lại.');
        }

        $runRef = 'gscb_'.Str::lower(Str::ulid()->toBase32());
        $monthsTotal = array_sum(array_map(static fn (array $row): int => (int) $row['months_total'], $targets));
        $progress = [
            'sites' => $targets,
            'months_total' => $monthsTotal,
            'months_done' => 0,
            'current_site_id' => null,
            'current_month' => null,
            'success_sites' => 0,
            'error_sites' => 0,
            'pending_sites' => count($targets),
            'running_sites' => 0,
        ];

        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->insert([
            'run_ref' => $runRef,
            'owner_user_id' => $ownerId,
            'status' => 'queued',
            'retry_failed_only' => $retryFailedOnly,
            'site_ids' => json_encode(array_map(static fn (array $row): int => (int) $row['site_id'], $targets)),
            'progress' => json_encode($progress),
            'requested_by' => $actorId,
            'heartbeat_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PlanningGscSyncJob::dispatch($runRef);

        $batch = $this->batch($runRef);

        return $this->present($batch) + [
            'accepted' => true,
            'message' => 'Đã tạo lần đồng bộ nền. Có thể đóng Desktop, tiến độ vẫn được lưu.',
            'gsc' => $this->gsc()->statusForSites($ownerId, $siteIds),
        ];
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function status(int $ownerId, array $siteIds, ?string $runRef = null): array
    {
        $this->recoverStale($ownerId);
        $batch = $runRef ? $this->batch($runRef) : ($this->activeBatch($ownerId) ?? $this->latestBatch($ownerId));
        if ($batch === null || (int) $batch->owner_user_id !== $ownerId) {
            return [
                'run_ref' => null,
                'status' => 'idle',
                'status_label' => 'Không có lần đồng bộ đang chạy',
                'message' => 'Không có lần đồng bộ đang chạy.',
                'progress' => null,
                'gsc' => $this->gsc()->statusForSites($ownerId, $siteIds),
            ];
        }

        return $this->present($batch) + [
            'gsc' => $this->gsc()->statusForSites($ownerId, $siteIds),
        ];
    }

    public function processNext(string $runRef): bool
    {
        $batch = $this->batch($runRef);
        if ($batch === null || ! in_array((string) $batch->status, ['queued', 'running'], true)) {
            return false;
        }

        $progress = $this->progressOf($batch);
        $next = $this->nextWork($progress);
        if ($next === null) {
            $this->finishBatch($batch, $progress);

            return false;
        }

        [$index, $month] = $next;
        $siteId = (int) $progress['sites'][$index]['site_id'];
        $progress['sites'][$index]['status'] = 'running';
        $progress['sites'][$index]['current_month'] = $month;
        $progress['current_site_id'] = $siteId;
        $progress['current_month'] = $month;
        $progress['running_sites'] = 1;
        $progress['pending_sites'] = count(array_filter($progress['sites'], static fn (array $row): bool => ($row['status'] ?? '') === 'pending'));
        $this->saveProgress($runRef, 'running', $progress, null, null, true);

        try {
            $result = $this->gsc()->syncMonthNow((int) $batch->owner_user_id, $siteId, (int) ($batch->requested_by ?? 0), $month);
        } catch (\Throwable $e) {
            $result = ['ok' => false, 'message' => $e->getMessage()];
        }

        $ok = ($result['ok'] ?? false) === true;
        $message = PlanningGscCopy::error((string) ($result['message'] ?? '')) ?? (string) ($result['message'] ?? '');
        $progress['sites'][$index]['months_done'] = (int) $progress['sites'][$index]['months_done'] + ($ok ? 1 : 0);
        $progress['months_done'] = (int) $progress['months_done'] + ($ok ? 1 : 0);
        if (! $ok) {
            $progress['sites'][$index]['status'] = 'error';
            $progress['sites'][$index]['message'] = $message !== '' ? $message : 'Đồng bộ tháng '.$month.' không thành công.';
            $progress['sites'][$index]['technical_error'] = mb_substr((string) ($result['message'] ?? ''), 0, 500);
            $this->gsc()->markSiteSyncFinished((int) $batch->owner_user_id, $siteId, false, (string) $progress['sites'][$index]['message']);
            } else {
                $months = array_values(array_map('strval', $progress['sites'][$index]['months'] ?? []));
                if ((int) $progress['sites'][$index]['months_done'] >= count($months)) {
                    $progress['sites'][$index]['status'] = 'ok';
                    $progress['sites'][$index]['message'] = 'Đồng bộ xong';
                    $progress['sites'][$index]['current_month'] = null;
                    $this->gsc()->markSiteSyncFinished((int) $batch->owner_user_id, $siteId, true, null);
                } else {
                    $progress['sites'][$index]['status'] = 'pending';
                    $progress['sites'][$index]['current_month'] = null;
                }
            }

        $progress['success_sites'] = count(array_filter($progress['sites'], static fn (array $row): bool => ($row['status'] ?? '') === 'ok'));
        $progress['error_sites'] = count(array_filter($progress['sites'], static fn (array $row): bool => ($row['status'] ?? '') === 'error'));
        $progress['pending_sites'] = count(array_filter($progress['sites'], static fn (array $row): bool => in_array(($row['status'] ?? ''), ['pending', 'running'], true)));
        $progress['running_sites'] = 0;
        $progress['current_site_id'] = null;
        $progress['current_month'] = null;

        if ($this->nextWork($progress) === null) {
            $fresh = $this->batch($runRef);
            $this->saveProgress($runRef, 'running', $progress, null, null, false);
            if ($fresh !== null) {
                $this->finishBatch($fresh, $progress);
            }

            return false;
        }

        $this->saveProgress($runRef, 'running', $progress, null, null, false);

        return true;
    }

    public function recoverStale(int $ownerId): void
    {
        if (! $this->batchTableReady()) {
            return;
        }
        $cutoff = now()->subSeconds(self::STALE_SECONDS);
        $rows = DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')
            ->where('owner_user_id', $ownerId)
            ->whereIn('status', ['queued', 'running'])
            ->where(function ($query) use ($cutoff): void {
                $query->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', $cutoff);
            })
            ->get();
        foreach ($rows as $row) {
            DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->where('id', $row->id)->update([
                'status' => 'stale',
                'error' => 'Lần đồng bộ bị dừng giữa chừng. Dữ liệu đã lấy vẫn được giữ. Bấm Thử lại phần lỗi.',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_gsc_sync_runs')) {
            return;
        }
        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_runs')
            ->where('owner_user_id', $ownerId)
            ->where('status', 'running')
            ->where('updated_at', '<', $cutoff)
            ->update([
                'status' => 'stale',
                'error' => 'Lần đồng bộ bị dừng giữa chừng. Dữ liệu đã lấy vẫn được giữ.',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** @return array<string, mixed>|null */
    public function activeSummary(int $ownerId): ?array
    {
        if (! $this->batchTableReady()) {
            return null;
        }
        $this->recoverStale($ownerId);
        $batch = $this->activeBatch($ownerId) ?? $this->latestBatch($ownerId);
        if ($batch === null) {
            return null;
        }

        return $this->present($batch);
    }

    private function batchTableReady(): bool
    {
        return Schema::connection('omi_seo_ai')->hasTable('seo_planning_gsc_sync_batches');
    }

    private function batch(string $runRef): ?object
    {
        if (! $this->batchTableReady()) {
            return null;
        }

        return DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->where('run_ref', $runRef)->first();
    }

    private function activeBatch(int $ownerId): ?object
    {
        if (! $this->batchTableReady()) {
            return null;
        }

        return DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')
            ->where('owner_user_id', $ownerId)
            ->whereIn('status', ['queued', 'running'])
            ->orderByDesc('id')
            ->first();
    }

    private function latestBatch(int $ownerId): ?object
    {
        if (! $this->batchTableReady()) {
            return null;
        }

        return DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')
            ->where('owner_user_id', $ownerId)
            ->orderByDesc('id')
            ->first();
    }

    /** @return array<string, mixed> */
    private function progressOf(object $batch): array
    {
        $progress = json_decode((string) ($batch->progress ?? ''), true);

        return is_array($progress) ? $progress : ['sites' => [], 'months_total' => 0, 'months_done' => 0];
    }

    /**
     * @param  array<string, mixed>  $progress
     * @return array{0: int, 1: string}|null
     */
    private function nextWork(array $progress): ?array
    {
        foreach (($progress['sites'] ?? []) as $index => $site) {
            if (! in_array(($site['status'] ?? ''), ['pending', 'running'], true)) {
                continue;
            }
            $months = array_values(array_map('strval', $site['months'] ?? []));
            $done = (int) ($site['months_done'] ?? 0);
            if ($done < count($months)) {
                return [(int) $index, $months[$done]];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $progress */
    private function saveProgress(string $runRef, string $status, array $progress, ?string $error, ?string $technical, bool $started): void
    {
        $fields = [
            'status' => $status,
            'progress' => json_encode($progress),
            'error' => $error,
            'technical_error' => $technical,
            'heartbeat_at' => now(),
            'updated_at' => now(),
        ];
        if ($started) {
            $fields['started_at'] = now();
        }
        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->where('run_ref', $runRef)->update($fields);
    }

    /** @param array<string, mixed> $progress */
    private function finishBatch(object $batch, array $progress): void
    {
        $errors = (int) ($progress['error_sites'] ?? 0);
        $success = (int) ($progress['success_sites'] ?? 0);
        $status = $errors === 0 ? 'ok' : ($success > 0 ? 'partial' : 'error');
        $message = match ($status) {
            'ok' => 'Đồng bộ 12 tháng hoàn thành toàn bộ.',
            'partial' => 'Đồng bộ hoàn thành một phần. Có thể thử lại phần lỗi.',
            default => 'Đồng bộ thất bại. Có thể thử lại phần lỗi.',
        };
        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_batches')->where('id', $batch->id)->update([
            'status' => $status,
            'progress' => json_encode($progress),
            'error' => $status === 'ok' ? null : $message,
            'heartbeat_at' => now(),
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function present(?object $batch): array
    {
        if ($batch === null) {
            return [];
        }
        $progress = $this->progressOf($batch);
        $status = (string) $batch->status;

        return [
            'run_ref' => (string) $batch->run_ref,
            'status' => $status,
            'status_label' => PlanningGscCopy::syncStatus($status),
            'message' => (string) ($batch->error ?: PlanningGscCopy::syncStatus($status)),
            'technical_error' => $batch->technical_error,
            'progress' => $progress,
            'heartbeat_at' => $batch->heartbeat_at,
            'started_at' => $batch->started_at,
            'finished_at' => $batch->finished_at,
            'active' => in_array($status, ['queued', 'running'], true),
        ];
    }
}
