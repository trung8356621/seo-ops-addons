<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage;

/**
 * Proactive Market Research automation, run by `market-research:maintain` (scheduled) and after approvals:
 *
 *  - Refresh notices per Owner cluster: research missing, review pending, snapshot expiring/expired, Industry
 *    Context changed, website not covered, Website Direction not yet reviewed against the current snapshot
 *    (impact review only: a direction is never invalidated by new research).
 *    Notices are deduplicated, resolved automatically when the condition clears and can be dismissed by the Owner.
 *    They never change research or downstream state.
 *  - Drive export retry: no "Drive connected" event exists, so pending/drive_unavailable/failed exports are
 *    re-dispatched once GoogleDriveStorage::status() reports the Owner's Drive available again.
 */
final class MarketResearchNoticeService
{
    private const C = 'omi_seo_ai';

    public const EXPIRING_DAYS = 30;

    public const REVIEW_PENDING_DAYS = 3;

    public const MAX_EXPORT_ATTEMPTS = 12;

    public const KINDS = [
        'research_missing' => 'Cụm website chưa có Market Research đã duyệt.',
        'review_pending' => 'Kết quả Market Research đang chờ Owner duyệt.',
        'snapshot_expiring' => 'Snapshot Market Research sắp hết hạn; nên refresh.',
        'snapshot_expired' => 'Snapshot Market Research đã hết hạn; cần refresh.',
        'industry_context_changed' => 'Industry Context đã đổi sau khi duyệt Market Research; cần refresh.',
        'site_not_covered' => 'Website mới vào cụm chưa được Market Research bao phủ.',
        // Impact review, never an invalidation: the Owner keeps the direction or confirms a changed one.
        'direction_review_suggested' => 'Có Market Research mới hơn định hướng website hiện hành. Xem lại: giữ định hướng hoặc xác nhận thay đổi. Định hướng hiện tại vẫn có hiệu lực.',
        'drive_export_pending' => 'Còn bản lưu Market Research chưa đẩy lên Google Drive.',
    ];

    /** @var (callable(int $ownerId): array<string, mixed>)|null */
    private $driveStatusSource = null;

    public function __construct(
        private readonly MarketResearchService $research,
        private readonly MarketResearchReadiness $readiness,
        private readonly MarketResearchClusterResolver $clusters,
        private readonly MarketResearchExportService $exports,
    ) {}

    public function setDriveStatusSource(?callable $source): void
    {
        $this->driveStatusSource = $source;
    }

    public static function ready(): bool
    {
        try {
            return MarketResearchService::ready() && Schema::connection(self::C)->hasTable('seo_market_research_notices');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Scans clusters (all known ones, or one Owner's) and returns counters.
     *
     * @param  list<int>|null  $siteIds  extra websites to consider (e.g. every Industry-Context bound site)
     * @return array<string, int>
     */
    public function scan(?int $ownerId = null, ?array $siteIds = null): array
    {
        $stats = ['clusters' => 0, 'opened' => 0, 'resolved' => 0, 'exports_requeued' => 0];
        if (! self::ready()) {
            return $stats;
        }
        $clusters = $this->knownClusters($ownerId, $siteIds);
        foreach ($clusters as [$owner, $key, $sites]) {
            $stats['clusters']++;
            try {
                $active = $this->clusterConditions($owner, $key, $sites);
                [$opened, $resolved] = $this->sync($owner, $key, $active);
                $stats['opened'] += $opened;
                $stats['resolved'] += $resolved;
            } catch (\Throwable $e) {
                Log::warning('market_research.notice.scan_failed', ['owner' => $owner, 'key' => $key, 'error' => $e->getMessage()]);
            }
        }
        $owners = array_values(array_unique(array_map(static fn (array $c): int => $c[0], $clusters)));
        foreach ($this->ownersWithPendingExports($ownerId) as $owner) {
            $stats['exports_requeued'] += $this->retryExportsIfDriveAvailable($owner);
            if (! in_array($owner, $owners, true)) {
                $owners[] = $owner;
            }
        }

        return $stats;
    }

    /** Re-dispatches unfinished exports when the Owner's Drive is available. @return int dispatched */
    public function retryExportsIfDriveAvailable(int $ownerId): int
    {
        $status = $this->driveStatus($ownerId);
        $db = DB::connection(self::C);
        $pending = $db->table('seo_market_research_exports')->where('owner_user_id', $ownerId)
            ->whereIn('status', ['pending', 'failed', 'drive_unavailable'])->where('attempts', '<', self::MAX_EXPORT_ATTEMPTS)->count();
        $key = '*'; // Owner-level notice (not tied to one cluster)
        if ($pending === 0) {
            $this->resolveWhere($ownerId, '*', 'drive_export_pending');

            return 0;
        }
        if (($status['available'] ?? false) !== true) {
            $this->upsert($ownerId, $key, 'drive_export_pending', 'info', self::KINDS['drive_export_pending'].' Kết nối lại Google Drive để tự đẩy '.$pending.' bản lưu.', ['pending' => $pending, 'drive_status' => $status['status'] ?? null], hash('sha256', $ownerId.'|drive_export_pending'));

            return 0;
        }
        $ids = $this->exports->retryOwner($ownerId);
        Log::info('market_research.export.retried_after_reconnect', ['owner' => $ownerId, 'count' => count($ids)]);

        return count($ids);
    }

    /** Called after an approval: resolves notices the new snapshot answers and opens direction_review_suggested ones. */
    public function afterApproval(int $ownerId, string $key, int $snapshotId): void
    {
        if (! self::ready()) {
            return;
        }
        $snap = DB::connection(self::C)->table('seo_market_research_snapshots')->where('id', $snapshotId)->first();
        $sites = $snap !== null ? array_map('intval', (array) (json_decode((string) $snap->site_ids, true) ?: [])) : [];
        $this->sync($ownerId, $key, $this->clusterConditions($ownerId, $key, $sites));
    }

    /** After a direction keep/confirm: re-evaluates the cluster so a settled review suggestion resolves. */
    public function afterDirectionDecision(int $ownerId, string $key): void
    {
        if (! self::ready() || $ownerId <= 0) {
            return;
        }
        $snap = $this->research->currentSnapshotRow($ownerId, $key);
        $sites = $snap !== null ? array_map('intval', (array) (json_decode((string) $snap->site_ids, true) ?: [])) : [];
        $this->sync($ownerId, $key, $this->clusterConditions($ownerId, $key, $sites));
    }

    /**
     * @param  list<int>  $scope
     * @return list<array<string, mixed>>
     */
    public function forOwner(int $ownerId, array $scope, bool $all = false): array
    {
        if (! self::ready()) {
            return [];
        }
        $keys = [];
        foreach ($scope as $sid) {
            $site = $this->clusters->site($sid);
            if ($site !== null && $site['industry_context_key'] !== null && ($ownerId <= 0 || $site['owner_id'] === $ownerId)) {
                $keys[(string) $site['industry_context_key']] = true;
            }
        }
        $keys['*'] = true;

        return DB::connection(self::C)->table('seo_market_research_notices')
            ->when($ownerId > 0, fn ($q) => $q->where('owner_user_id', $ownerId))
            ->whereIn('industry_context_key', array_keys($keys))
            ->when(! $all, fn ($q) => $q->where('status', 'open'))
            ->orderByDesc('updated_at')->limit(200)->get()
            ->map(static fn ($n): array => [
                'notice_id' => (int) $n->id,
                'kind' => $n->kind,
                'severity' => $n->severity,
                'industry_context_key' => $n->industry_context_key,
                'message' => $n->message,
                'context' => json_decode((string) $n->context, true),
                'status' => $n->status,
                'created_at' => (string) $n->created_at,
                'updated_at' => (string) $n->updated_at,
            ])->all();
    }

    /**
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    public function dismiss(int $noticeId, int $ownerId, array $scope, int $actorId): array
    {
        $visible = array_column($this->forOwner($ownerId, $scope, true), null, 'notice_id');
        if (! isset($visible[$noticeId])) {
            throw new MarketResearchException('market_research_notice_not_found', 'Không tìm thấy thông báo.', 404);
        }
        DB::connection(self::C)->table('seo_market_research_notices')->where('id', $noticeId)->where('status', 'open')
            ->update(['status' => 'dismissed', 'dismissed_by' => $actorId, 'updated_at' => now()]);

        return ['notice_id' => $noticeId, 'status' => 'dismissed'];
    }

    /**
     * @param  list<int>  $sites
     * @return list<array{kind: string, severity: string, message: string, context: array<string, mixed>, dedupe: string}>
     */
    private function clusterConditions(int $owner, string $key, array $sites): array
    {
        $out = [];
        $add = static function (string $kind, string $severity, array $context, string $identity) use (&$out, $owner, $key): void {
            $out[] = ['kind' => $kind, 'severity' => $severity, 'message' => self::KINDS[$kind], 'context' => $context, 'dedupe' => hash('sha256', $owner.'|'.$key.'|'.$kind.'|'.$identity)];
        };
        $snapshot = $this->research->currentSnapshotRow($owner, $key);
        $open = $this->research->openSessionRow($owner, $key);
        if ($open !== null && $open->status === MarketResearchContract::STATUS_REVIEW && $open->submitted_at !== null
            && Carbon::parse((string) $open->submitted_at)->addDays(self::REVIEW_PENDING_DAYS)->isPast()
            && $this->research->draftChange($open)['has_changes']) {
            $add('review_pending', 'info', ['session_ref' => $open->ref, 'submitted_at' => (string) $open->submitted_at], (string) $open->ref);
        }
        if ($snapshot === null) {
            if ($open === null) {
                $add('research_missing', MarketResearchFeature::gateMode() === 'enforce' ? 'warning' : 'info', ['site_ids' => $sites], 'none');
            }

            return $out;
        }
        $approved = Carbon::parse((string) $snapshot->approved_at);
        $maxAge = MarketResearchFeature::maxAgeDays();
        if ($maxAge > 0) {
            $expires = $approved->copy()->addDays($maxAge);
            if ($expires->isPast()) {
                $add('snapshot_expired', 'warning', ['snapshot_ref' => $snapshot->ref, 'expired_at' => $expires->toIso8601String()], (string) $snapshot->ref);
            } elseif ($expires->copy()->subDays(self::EXPIRING_DAYS)->isPast()) {
                $add('snapshot_expiring', 'info', ['snapshot_ref' => $snapshot->ref, 'expires_at' => $expires->toIso8601String()], (string) $snapshot->ref);
            }
        }
        $covered = array_map('intval', (array) (json_decode((string) $snapshot->site_ids, true) ?: []));
        foreach (array_unique(array_merge($sites, $covered)) as $sid) {
            try {
                $site = $this->clusters->site((int) $sid);
            } catch (\Throwable) {
                continue;
            }
            if ($site === null || $site['industry_context_key'] !== $key) {
                continue;
            }
            if (! in_array((int) $sid, $covered, true)) {
                $add('site_not_covered', 'warning', ['site_id' => (int) $sid, 'snapshot_ref' => $snapshot->ref], $snapshot->ref.'|'.$sid);
            }
            if ($snapshot->industry_core_revision_id !== null && $site['core_revision_id'] !== null && (int) $snapshot->industry_core_revision_id !== (int) $site['core_revision_id']) {
                $add('industry_context_changed', 'warning', ['snapshot_ref' => $snapshot->ref, 'snapshot_revision' => (int) $snapshot->industry_core_revision_id, 'current_revision' => (int) $site['core_revision_id']], $snapshot->ref.'|'.$site['core_revision_id']);
            }
            $confirmed = $site['direction_confirmed_at'] ?? null;
            if (is_string($confirmed) && $confirmed !== '') {
                $review = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\WebsiteDirectionVersions::class)->reviewState((int) $sid, (string) $snapshot->ref, (string) $snapshot->approved_at, $confirmed);
                if ($review['state'] === 'review_suggested') {
                    $add('direction_review_suggested', 'info', ['site_id' => (int) $sid, 'direction_confirmed_at' => $confirmed, 'direction_version' => $review['version'], 'reviewed_snapshot_ref' => $review['reviewed_snapshot_ref'], 'snapshot_ref' => $snapshot->ref, 'snapshot_approved_at' => $approved->toIso8601String(), 'impact_review' => ['website_direction'], 'invalidates' => []], $snapshot->ref.'|'.$sid);
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array{kind: string, severity: string, message: string, context: array<string, mixed>, dedupe: string}>  $active
     * @return array{0: int, 1: int}
     */
    private function sync(int $owner, string $key, array $active): array
    {
        $opened = 0;
        foreach ($active as $n) {
            $opened += $this->upsert($owner, $key, $n['kind'], $n['severity'], $n['message'], $n['context'], $n['dedupe']);
        }
        $keep = array_map(static fn (array $n): string => $n['dedupe'], $active);
        $resolved = DB::connection(self::C)->table('seo_market_research_notices')
            ->where('owner_user_id', $owner)->where('industry_context_key', $key)->where('status', 'open')
            ->when($keep !== [], fn ($q) => $q->whereNotIn('dedupe_key', $keep))
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);

        return [$opened, $resolved];
    }

    /** @param array<string, mixed> $context */
    private function upsert(int $owner, string $key, string $kind, string $severity, string $message, array $context, string $dedupe): int
    {
        $db = DB::connection(self::C);
        $row = $db->table('seo_market_research_notices')->where('dedupe_key', $dedupe)->first();
        $ctx = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($row !== null) {
            // Dismissed stays dismissed for the same condition; a resolved one re-opens if it recurs.
            $update = ['context' => $ctx, 'message' => $message, 'severity' => $severity, 'updated_at' => now()];
            if ($row->status === 'resolved') {
                $update += ['status' => 'open', 'resolved_at' => null];
            }
            $db->table('seo_market_research_notices')->where('id', $row->id)->update($update);

            return $row->status === 'resolved' ? 1 : 0;
        }
        try {
            $db->transaction(fn () => $db->table('seo_market_research_notices')->insert([
                'owner_user_id' => $owner,
                'industry_context_key' => mb_substr($key, 0, 191),
                'kind' => $kind,
                'dedupe_key' => $dedupe,
                'severity' => $severity,
                'message' => mb_substr($message, 0, 1000),
                'context' => $ctx,
                'status' => 'open',
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (\Illuminate\Database\QueryException) {
            return 0; // concurrent scan inserted it
        }
        Log::info('market_research.notice.opened', ['owner' => $owner, 'key' => $key, 'kind' => $kind]);

        return 1;
    }

    private function resolveWhere(int $owner, string $key, string $kind): void
    {
        DB::connection(self::C)->table('seo_market_research_notices')->where('owner_user_id', $owner)->where('industry_context_key', $key)
            ->where('kind', $kind)->where('status', 'open')->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Clusters with research history, plus clusters of the given websites.
     *
     * @param  list<int>|null  $siteIds
     * @return list<array{0: int, 1: string, 2: list<int>}>
     */
    private function knownClusters(?int $ownerId, ?array $siteIds): array
    {
        $db = DB::connection(self::C);
        $out = [];
        foreach (['seo_market_research_sessions', 'seo_market_research_snapshots'] as $table) {
            $rows = $db->table($table)->when($ownerId !== null, fn ($q) => $q->where('owner_user_id', $ownerId))
                ->select('owner_user_id', 'industry_context_key')->distinct()->limit(5000)->get();
            foreach ($rows as $r) {
                $out[$r->owner_user_id.'|'.$r->industry_context_key] = [(int) $r->owner_user_id, (string) $r->industry_context_key, []];
            }
        }
        foreach ((array) $siteIds as $sid) {
            try {
                $site = $this->clusters->site((int) $sid);
            } catch (\Throwable) {
                continue;
            }
            if ($site === null || $site['industry_context_key'] === null || ($ownerId !== null && $site['owner_id'] !== $ownerId)) {
                continue;
            }
            $k = $site['owner_id'].'|'.$site['industry_context_key'];
            $out[$k] ??= [$site['owner_id'], (string) $site['industry_context_key'], []];
            $out[$k][2][] = (int) $sid;
        }

        return array_values($out);
    }

    /** @return list<int> */
    private function ownersWithPendingExports(?int $ownerId): array
    {
        $pending = DB::connection(self::C)->table('seo_market_research_exports')
            ->when($ownerId !== null, fn ($q) => $q->where('owner_user_id', $ownerId))
            ->whereIn('status', ['pending', 'failed', 'drive_unavailable'])
            ->distinct()->limit(1000)->pluck('owner_user_id')->map('intval')->all();
        // Owners with an open Drive notice too, so it resolves once nothing is pending.
        $noticed = DB::connection(self::C)->table('seo_market_research_notices')
            ->when($ownerId !== null, fn ($q) => $q->where('owner_user_id', $ownerId))
            ->where('kind', 'drive_export_pending')->where('status', 'open')
            ->distinct()->limit(1000)->pluck('owner_user_id')->map('intval')->all();

        return array_values(array_unique(array_merge($pending, $noticed)));
    }

    /** @return array<string, mixed> */
    private function driveStatus(int $ownerId): array
    {
        try {
            if ($this->driveStatusSource !== null) {
                return ($this->driveStatusSource)($ownerId);
            }
            if (! interface_exists(GoogleDriveStorage::class) || ! app()->bound(GoogleDriveStorage::class)) {
                return ['available' => false, 'status' => 'not_installed'];
            }
            $s = app(GoogleDriveStorage::class)->status($ownerId);

            return ['available' => (bool) ($s['available'] ?? false), 'status' => (string) ($s['status'] ?? 'unknown')];
        } catch (\Throwable) {
            return ['available' => false, 'status' => 'error'];
        }
    }
}
