<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;
use App\Models\SiteMeta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Planning GSC foundation. Reads persisted daily facts. Sync is explicit, never on page open.
 * Reuses the canonical periodKey write path when the Search Intelligence sync service exists.
 */
final class PlanningGscService
{
    /** @var callable|null */
    private $syncMonth;

    public function setSyncMonthHandler(?callable $handler): void
    {
        $this->syncMonth = $handler;
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function statusForSites(int $ownerId, array $siteIds, ?int $filterSiteId = null): array
    {
        $window = PlanningGscCoverage::rollingWindow();
        $sites = [];
        $blocking = [];
        foreach ($siteIds as $siteId) {
            $row = $this->statusForSite($ownerId, (int) $siteId, $window);
            $sites[] = $row;
            if (! $row['blank'] && in_array($row['coverage']['status'], ['error', 'unsynced', 'snapshot_only'], true)) {
                $blocking[] = (int) $siteId;
            }
        }
        $visible = $filterSiteId !== null
            ? array_values(array_filter($sites, static fn (array $s): bool => (int) $s['site_id'] === $filterSiteId))
            : $sites;
        $activeRun = null;
        if (class_exists(PlanningGscRunService::class)) {
            $activeRun = app(PlanningGscRunService::class)->activeSummary($ownerId);
        }

        return [
            'window' => $window,
            'sites' => $visible,
            'all_sites' => $sites,
            'active_run' => $activeRun,
            'connection' => $this->connectionSummary($sites),
            'owner_totals' => [
                'site_count' => count($sites),
                'blank' => count(array_filter($sites, static fn (array $s): bool => $s['blank'] === true)),
                'ready' => count(array_filter($sites, static fn (array $s): bool => $s['coverage']['status'] === 'ready')),
                'blocked' => count($blocking),
            ],
            'cluster_blocked' => $blocking !== [],
            'blocking_site_ids' => $blocking,
            'filter_site_id' => $filterSiteId,
            'auto_sync_on_open' => false,
        ];
    }

    /**
     * @param  array{start: string, end: string, complete_end: string}  $window
     * @return array<string, mixed>
     */
    public function statusForSite(int $ownerId, int $siteId, array $window): array
    {
        try {
            return $this->readStatusForSite($ownerId, $siteId, $window);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.gsc.site_status_failed', [
                'site_id' => $siteId,
                'error' => $e->getMessage(),
            ]);
            $state = [];
            try {
                $state = $this->state($ownerId, $siteId);
            } catch (\Throwable $stateError) {
                \Illuminate\Support\Facades\Log::warning('planning.gsc.state_read_failed', [
                    'site_id' => $siteId,
                    'error' => $stateError->getMessage(),
                ]);
            }
            $blank = (bool) ($state['blank'] ?? false);

            $connection = $this->connectionDetail($ownerId, $siteId);

            return [
                'site_id' => $siteId,
                'blank' => $blank,
                'blank_reason' => $state['blank_reason'] ?? null,
                'permission' => 'unavailable',
                'permission_label' => PlanningGscCopy::permission('unavailable'),
                'connection' => $connection,
                'snapshot' => ['present' => false, 'updated_at' => null, 'query_count' => null],
                'daily' => ['present_days' => null, 'updated_at' => null],
                'coverage' => [
                    'status' => 'error',
                    'status_label' => PlanningGscCopy::coverage('error', $blank),
                    'missing_days' => null,
                    'short_of_twelve_months' => false,
                ],
                'metrics' => ['clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null, 'updated_at' => null, 'available' => false],
                'last_sync_status' => 'error',
                'last_sync_status_label' => PlanningGscCopy::syncStatus('error'),
                'last_sync_at' => null,
                'last_sync_error' => PlanningGscCopy::error($e->getMessage()),
                'limitation' => 'Không đọc được dữ liệu GSC của website này.',
                'read_error' => PlanningGscCopy::error($e->getMessage()),
            ];
        }
    }

    /**
     * @param  array{start: string, end: string, complete_end: string}  $window
     * @return array<string, mixed>
     */
    private function readStatusForSite(int $ownerId, int $siteId, array $window): array
    {
        $state = $this->state($ownerId, $siteId);
        $blank = (bool) ($state['blank'] ?? false);
        $error = $state['last_sync_error'] ?? null;
        $present = $this->presentDates($siteId, $window['start'], $window['end']);
        $empty = array_values(array_unique(array_merge(
            $this->syncedEmptyDates($state),
            $this->inferredEmptyDates($ownerId, $siteId, $window, $present),
        )));
        $snapshot = $this->snapshotMeta($siteId);
        $snapshotOnly = $present === [] && $snapshot !== null;
        $coverage = PlanningGscCoverage::summarize(
            $window['start'],
            $window['end'],
            $present,
            $empty,
            $snapshotOnly,
            is_string($error) ? $error : null,
            $blank,
        );
        $metrics = $this->aggregate($siteId, $window['start'], $window['end']);
        $connection = $this->connectionDetail($ownerId, $siteId);
        $permission = $this->permissionFromConnection($connection);
        $coverage['status_label'] = PlanningGscCopy::coverage((string) ($coverage['status'] ?? ''), $blank);
        $translatedError = PlanningGscCopy::error(is_string($error) ? $error : null);

        return [
            'site_id' => $siteId,
            'blank' => $blank,
            'blank_reason' => $state['blank_reason'] ?? null,
            'permission' => $permission,
            'permission_label' => PlanningGscCopy::permission($permission),
            'connection' => $connection,
            'snapshot' => [
                'present' => $snapshot !== null,
                'updated_at' => $snapshot['synced_at'] ?? $snapshot['updated_at'] ?? null,
                'query_count' => is_array($snapshot['queries'] ?? null) ? count($snapshot['queries']) : null,
            ],
            'daily' => [
                'present_days' => count($present),
                'updated_at' => $metrics['updated_at'],
            ],
            'coverage' => $coverage,
            'metrics' => $metrics,
            'last_sync_status' => $state['last_sync_status'] ?? null,
            'last_sync_status_label' => PlanningGscCopy::syncStatus(isset($state['last_sync_status']) ? (string) $state['last_sync_status'] : null),
            'last_sync_at' => $state['last_sync_at'] ?? null,
            'last_sync_error' => $translatedError,
            'limitation' => $coverage['short_of_twelve_months'] && $coverage['status'] !== 'error'
                ? 'Dữ liệu ngắn hơn 12 tháng hoặc còn khoảng thiếu. Đây là hạn chế dữ liệu, không phải lỗi job trừ khi trạng thái là error.'
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function markBlank(int $ownerId, int $siteId, string $reason, int $actorId): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('Blank cần lý do Owner chọn rõ ràng.');
        }
        $window = PlanningGscCoverage::rollingWindow();
        $present = $this->presentDates($siteId, $window['start'], $window['end']);
        if ($present !== []) {
            throw new \InvalidArgumentException('Chỉ đánh dấu Blank cho site mới chưa có dữ liệu GSC.');
        }
        $this->upsertState($ownerId, $siteId, [
            'blank' => true,
            'blank_reason' => mb_substr($reason, 0, 1000),
            'blank_by' => $actorId,
            'blank_at' => now(),
        ]);

        return $this->statusForSite($ownerId, $siteId, $window);
    }

    /**
     * Explicit Owner/Manager sync. Does not run because a page was opened.
     *
     * @return array<string, mixed>
     */
    public function syncSite(int $ownerId, int $siteId, int $actorId): array
    {
        $window = PlanningGscCoverage::rollingWindow();
        $months = PlanningGscCoverage::monthKeys($window['start'], $window['end']);
        $status = $this->statusForSite($ownerId, $siteId, $window);
        $missingMonths = [];
        foreach ($months as $month) {
            if ($this->monthNeedsSync($ownerId, $siteId, $month, $window)) {
                $missingMonths[] = $month;
            }
        }

        $runRef = 'gsc_'.Str::lower(Str::ulid()->toBase32());
        $this->insertRun($ownerId, $siteId, $runRef, $window, $missingMonths, $actorId);

        if ($this->activeRunExists($siteId, $runRef)) {
            $message = 'Website này đang được đồng bộ. Thử lại sau.';
            $this->finishRun($runRef, 'skipped_duplicate', $message);

            return [
                'run_ref' => $runRef,
                'status' => 'skipped_duplicate',
                'status_label' => PlanningGscCopy::syncStatus('skipped_duplicate'),
                'message' => $message,
                'site' => $status,
            ];
        }

        $blocked = $this->syncBlockReason($ownerId, $siteId);
        if ($blocked !== null) {
            $this->upsertState($ownerId, $siteId, [
                'last_sync_status' => 'error',
                'last_sync_error' => $blocked,
                'last_sync_at' => now(),
            ]);
            $this->finishRun($runRef, 'error', $blocked);

            return [
                'run_ref' => $runRef,
                'status' => 'error',
                'status_label' => PlanningGscCopy::syncStatus('error'),
                'message' => $blocked,
                'requested_months' => $missingMonths,
                'periods' => [],
                'site' => $this->statusForSite($ownerId, $siteId, $window),
            ];
        }

        $periodResults = [];
        $failed = null;
        foreach ($missingMonths as $month) {
            try {
                $result = $this->syncOneMonth($siteId, $actorId, $month);
                $periodResults[] = ['month' => $month] + $result;
                if (($result['ok'] ?? false) !== true) {
                    $failed = PlanningGscCopy::error((string) ($result['message'] ?? 'sync_failed')) ?? 'Đồng bộ tháng '.$month.' không thành công.';
                    break;
                }
                $this->rememberEmptyMonth($ownerId, $siteId, $month, $window, $result);
            } catch (\Throwable $e) {
                $failed = PlanningGscCopy::error($e->getMessage()) ?? 'Đồng bộ tháng '.$month.' không thành công.';
                $periodResults[] = ['month' => $month, 'ok' => false, 'message' => $failed];
                break;
            }
        }

        $state = $this->state($ownerId, $siteId);
        $this->upsertState($ownerId, $siteId, [
            'last_sync_status' => $failed === null ? 'ok' : 'error',
            'last_sync_error' => $failed,
            'last_sync_at' => now(),
            'coverage' => json_encode([
                'periods' => $periodResults,
                'synced_empty_dates' => $this->syncedEmptyDates($state),
            ]),
        ]);
        $this->finishRun($runRef, $failed === null ? 'ok' : 'error', $failed, $periodResults);

        return [
            'run_ref' => $runRef,
            'status' => $failed === null ? 'ok' : 'error',
            'status_label' => PlanningGscCopy::syncStatus($failed === null ? 'ok' : 'error'),
            'message' => $failed,
            'requested_months' => $missingMonths,
            'periods' => $periodResults,
            'site' => $this->statusForSite($ownerId, $siteId, $window),
        ];
    }

    /**
     * Sync the rolling 12-month window for every connected and mapped website.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function syncConnectedSites(int $ownerId, array $siteIds, int $actorId, bool $retryFailedOnly = false): array
    {
        $results = [];
        foreach ($siteIds as $siteId) {
            $siteId = (int) $siteId;
            $window = PlanningGscCoverage::rollingWindow();
            $status = $this->statusForSite($ownerId, $siteId, $window);
            if (($status['blank'] ?? false) === true) {
                $results[] = [
                    'site_id' => $siteId,
                    'status' => 'skipped',
                    'status_label' => PlanningGscCopy::syncStatus('skipped'),
                    'message' => 'Website đang Blank. Không đồng bộ.',
                    'site' => $status,
                ];
                continue;
            }
            if ($retryFailedOnly && ($status['last_sync_status'] ?? null) !== 'error') {
                $results[] = [
                    'site_id' => $siteId,
                    'status' => 'skipped',
                    'status_label' => PlanningGscCopy::syncStatus('skipped'),
                    'message' => 'Website này không có lỗi cần thử lại.',
                    'site' => $status,
                ];
                continue;
            }
            if ($this->syncMonth === null && ($status['connection']['can_sync'] ?? false) !== true) {
                $message = (string) ($status['connection']['block_reason'] ?? 'Website chưa sẵn sàng để đồng bộ.');
                $results[] = [
                    'site_id' => $siteId,
                    'status' => 'error',
                    'status_label' => PlanningGscCopy::syncStatus('error'),
                    'message' => $message,
                    'site' => $status,
                ];
                continue;
            }
            $results[] = ['site_id' => $siteId] + $this->syncSite($ownerId, $siteId, $actorId);
        }

        $failed = array_values(array_filter($results, static fn (array $row): bool => ($row['status'] ?? '') === 'error'));

        return [
            'status' => $failed === [] ? 'ok' : 'error',
            'status_label' => $failed === [] ? 'Đã đồng bộ các website đủ điều kiện' : 'Còn website đồng bộ lỗi',
            'sites' => $results,
            'failed_site_ids' => array_map(static fn (array $row): int => (int) $row['site_id'], $failed),
            'gsc' => $this->statusForSites($ownerId, $siteIds),
        ];
    }

    /**
     * Retry only the failed/missing month range. Upsert path must not duplicate facts.
     *
     * @return array<string, mixed>
     */
    public function retrySite(int $ownerId, int $siteId, int $actorId): array
    {
        return $this->syncSite($ownerId, $siteId, $actorId);
    }

    /**
     * Propose Search Console properties for the Owner websites.
     * Refresh reads the current Google account property list and does not sync metrics.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function mappingPreview(int $ownerId, array $siteIds, bool $refreshFromGoogle = true): array
    {
        $connection = $this->ownerConnection($ownerId);
        if ($connection === null) {
            return [
                'ok' => false,
                'message' => 'Chưa kết nối Google Search Console.',
                'properties' => [],
                'sites' => [],
                'configure_path' => '/seo/settings/api',
                'gsc' => $this->statusForSites($ownerId, $siteIds),
            ];
        }

        $service = app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class);
        if (! $service->isConnected($connection)) {
            return [
                'ok' => false,
                'message' => 'Kết nối Google Search Console hiện không dùng được. Token chưa sẵn sàng.',
                'properties' => [],
                'sites' => [],
                'configure_path' => '/seo/settings/api/google-search-console/'.(int) $connection->id.'/edit',
                'gsc' => $this->statusForSites($ownerId, $siteIds),
            ];
        }

        try {
            $properties = $refreshFromGoogle
                ? $service->syncPropertiesMetadata($connection)
                : $service->availableProperties($connection->fresh() ?? $connection);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $this->propertyListError($e->getMessage()),
                'properties' => [],
                'sites' => [],
                'configure_path' => '/seo/settings/api/google-search-console/'.(int) $connection->id.'/edit',
                'gsc' => $this->statusForSites($ownerId, $siteIds),
            ];
        }

        $matcher = app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleDomainMatcherService::class);
        $rows = [];
        foreach ($siteIds as $siteId) {
            $site = Site::query()->find((int) $siteId);
            $domain = $site instanceof Site ? (string) $site->domain : '';
            $detail = $this->connectionDetail($ownerId, (int) $siteId);
            $candidates = $domain !== '' ? $this->exactPropertyCandidates($matcher, $domain, $properties) : [];
            $match = $domain !== '' ? $matcher->findBestPropertyForSite($domain, $properties) : null;
            $status = 'unmatched';
            $suggested = null;
            if (($detail['mapping'] ?? '') === 'mapped') {
                $status = 'mapped';
                $suggested = $detail['property_url'] ?? null;
            } elseif (count($candidates) > 1) {
                $status = 'ambiguous';
                $suggested = is_array($match) && ($match['status'] ?? '') === 'matched' ? (string) $match['property_url'] : null;
            } elseif (count($candidates) === 1) {
                $status = 'suggested';
                $suggested = $candidates[0];
            }
            $rows[] = [
                'site_id' => (int) $siteId,
                'domain' => $domain,
                'status' => $status,
                'status_label' => match ($status) {
                    'mapped' => 'Đã cấu hình property',
                    'suggested' => 'Có property phù hợp, chờ Owner xác nhận',
                    'ambiguous' => 'Có nhiều property phù hợp, Owner cần chọn',
                    default => 'Không tìm thấy property khớp đúng domain',
                },
                'suggested_property' => $suggested,
                'candidates' => $candidates,
                'current_property' => $detail['property_url'] ?? null,
            ];
        }

        $suggestedCount = count(array_filter($rows, static fn (array $row): bool => $row['status'] === 'suggested'));
        $ambiguousCount = count(array_filter($rows, static fn (array $row): bool => $row['status'] === 'ambiguous'));

        return [
            'ok' => true,
            'message' => 'Đã đọc '.count($properties).' property. '.$suggestedCount.' website có đề xuất, '.$ambiguousCount.' website cần Owner chọn.',
            'connection_id' => (int) $connection->id,
            'properties' => $properties,
            'sites' => $rows,
            'configure_path' => '/seo/settings/api/google-search-console/'.(int) $connection->id.'/edit',
            'gsc' => $this->statusForSites($ownerId, $siteIds),
        ];
    }

    /**
     * Save Owner-confirmed mappings. Does not sync Search Console metrics.
     *
     * @param  list<int>  $siteIds
     * @param  list<array<string, mixed>>  $mappings
     * @return array<string, mixed>
     */
    public function confirmMappings(int $ownerId, array $siteIds, array $mappings): array
    {
        $connection = $this->ownerConnection($ownerId);
        if ($connection === null) {
            throw new \InvalidArgumentException('Chưa kết nối Google Search Console.');
        }
        $service = app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class);
        if (! $service->isConnected($connection)) {
            throw new \InvalidArgumentException('Kết nối Google Search Console hiện không dùng được.');
        }
        $properties = $service->availableProperties($connection);
        if ($properties === []) {
            $properties = $service->syncPropertiesMetadata($connection);
        }
        $matcher = app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleDomainMatcherService::class);
        $saved = [];
        foreach ($mappings as $mapping) {
            $siteId = (int) ($mapping['site_id'] ?? 0);
            $propertyUrl = trim((string) ($mapping['property_url'] ?? ''));
            if (! in_array($siteId, $siteIds, true)) {
                throw new \InvalidArgumentException('Website ngoài phạm vi.');
            }
            $site = Site::query()->find($siteId);
            if (! $site instanceof Site) {
                throw new \InvalidArgumentException('Không tìm thấy website.');
            }
            if ($propertyUrl === '' || ! in_array($propertyUrl, $properties, true)) {
                throw new \InvalidArgumentException('Property không nằm trong danh sách tài khoản Google hiện tại.');
            }
            if ($matcher->normalizeHost($propertyUrl) !== $matcher->normalizeHost((string) $site->domain)) {
                throw new \InvalidArgumentException('Property không khớp đúng domain của website '.$site->domain.'.');
            }
            $service->mapSiteProperty($connection, $siteId, $propertyUrl);
            $saved[] = ['site_id' => $siteId, 'property_url' => $propertyUrl];
        }
        if ($saved === []) {
            throw new \InvalidArgumentException('Chưa chọn property nào để xác nhận.');
        }

        $gsc = $this->statusForSites($ownerId, $siteIds);

        return [
            'ok' => true,
            'message' => 'Đã lưu mapping cho '.count($saved).' website. Chưa đồng bộ số liệu.',
            'saved' => $saved,
            'ready_to_sync' => (int) ($gsc['connection']['ready_to_sync'] ?? 0),
            'gsc' => $gsc,
        ];
    }

    private function ownerConnection(int $ownerId): ?\Omnichannel\Addons\SearchIntelligence\Models\SeoGscMasterConnection
    {
        if (! class_exists(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class)) {
            return null;
        }

        return app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class)->resolveForUser($ownerId);
    }

    /**
     * @param  list<string>  $properties
     * @return list<string>
     */
    private function exactPropertyCandidates(object $matcher, string $domain, array $properties): array
    {
        $siteHost = $matcher->normalizeHost($domain);
        $candidates = [];
        foreach ($properties as $propertyUrl) {
            if (! is_string($propertyUrl) || trim($propertyUrl) === '') {
                continue;
            }
            if ($matcher->normalizeHost($propertyUrl) === $siteHost) {
                $candidates[] = $propertyUrl;
            }
        }

        return array_values(array_unique($candidates));
    }

    private function propertyListError(string $message): string
    {
        $lower = mb_strtolower($message);
        if (str_contains($lower, 'reauth') || str_contains($lower, 'invalid_grant') || str_contains($lower, 'unauthorized') || str_contains($lower, '401')) {
            return 'Google Search Console cần cấp quyền lại. Token hiện tại không dùng được.';
        }

        return 'Không đọc được danh sách property Google Search Console.';
    }

    /** @return array<string, mixed> */
    public function immutableSnapshot(int $ownerId, array $siteIds): array
    {
        $status = $this->statusForSites($ownerId, $siteIds);
        $sites = [];
        foreach ($status['sites'] as $site) {
            $sites[] = [
                'site_id' => $site['site_id'],
                'blank' => $site['blank'],
                'blank_reason' => $site['blank_reason'],
                'coverage' => $site['coverage'],
                'metrics' => $site['metrics'],
                'source' => 'seo_gsc_daily_metrics+planning_state',
                'captured_at' => now()->toIso8601String(),
            ];
        }

        return [
            'window' => $status['window'],
            'sites' => $sites,
            'captured_at' => now()->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function syncOneMonth(int $siteId, int $actorId, string $month): array
    {
        if ($this->syncMonth !== null) {
            return ($this->syncMonth)($siteId, $actorId, $month);
        }
        if (class_exists(\Omnichannel\Addons\SearchIntelligence\Services\GscCanonicalSyncService::class)) {
            return app(\Omnichannel\Addons\SearchIntelligence\Services\GscCanonicalSyncService::class)
                ->syncMonth($siteId, $actorId, $month);
        }
        if (class_exists(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleSyncService::class)) {
            return app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleSyncService::class)
                ->syncSiteWithDetails($siteId, $actorId, $month);
        }

        return ['ok' => false, 'message' => 'GSC sync service unavailable', 'query_count' => 0];
    }

    /** @return list<string> */
    public function monthsNeedingSync(int $ownerId, int $siteId): array
    {
        $window = PlanningGscCoverage::rollingWindow();
        $months = [];
        foreach (PlanningGscCoverage::monthKeys($window['start'], $window['end']) as $month) {
            if ($this->monthNeedsSync($ownerId, $siteId, $month, $window)) {
                $months[] = $month;
            }
        }

        return $months;
    }

    /** @return array<string, mixed> */
    public function syncMonthNow(int $ownerId, int $siteId, int $actorId, string $month): array
    {
        $blocked = $this->syncBlockReason($ownerId, $siteId);
        if ($blocked !== null) {
            return ['ok' => false, 'message' => $blocked, 'query_count' => 0];
        }
        $window = PlanningGscCoverage::rollingWindow();
        $result = $this->syncOneMonth($siteId, $actorId, $month);
        if (($result['ok'] ?? false) === true) {
            $this->rememberEmptyMonth($ownerId, $siteId, $month, $window, $result);
        }
        $this->upsertState($ownerId, $siteId, [
            'last_sync_status' => 'running',
            'last_sync_error' => null,
            'last_sync_at' => now(),
        ]);

        return $result;
    }

    public function markSiteSyncFinished(int $ownerId, int $siteId, bool $ok, ?string $error): void
    {
        $this->upsertState($ownerId, $siteId, [
            'last_sync_status' => $ok ? 'ok' : 'error',
            'last_sync_error' => $ok ? null : $error,
            'last_sync_at' => now(),
        ]);
    }

    /** @param array{start: string, end: string, complete_end: string} $window */
    private function monthNeedsSync(int $ownerId, int $siteId, string $month, array $window): bool
    {
        [$from, $to] = $this->monthBoundsClamped($month, $window);
        if ($from > $to) {
            return false;
        }
        $present = $this->presentDates($siteId, $from, $to);
        $empty = array_values(array_intersect(
            array_unique(array_merge(
                $this->syncedEmptyDates($this->state($ownerId, $siteId)),
                $this->inferredEmptyDates($ownerId, $siteId, $window, $this->presentDates($siteId, $window['start'], $window['end'])),
            )),
            $this->datesBetween($from, $to),
        ));
        $covered = array_unique(array_merge($present, $empty));
        $expected = (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;

        return count($covered) < $expected;
    }

    /**
     * @param  array{start: string, end: string, complete_end: string}  $window
     * @param  array<string, mixed>  $result
     */
    private function rememberEmptyMonth(int $ownerId, int $siteId, string $month, array $window, array $result): void
    {
        [$from, $to] = $this->monthBoundsClamped($month, $window);
        if ($from > $to) {
            return;
        }
        $present = $this->presentDates($siteId, $from, $to);
        $queryCount = (int) ($result['query_count'] ?? 0);
        $dailyCount = (int) ($result['daily_facts_count'] ?? count($present));
        if ($present !== [] || ($queryCount > 0 && $dailyCount > 0)) {
            return;
        }
        if ($queryCount > 0 && $present === []) {
            return;
        }
        $state = $this->state($ownerId, $siteId);
        $empty = array_values(array_unique(array_merge($this->syncedEmptyDates($state), $this->datesBetween($from, $to))));
        $coverage = $state['coverage'] ?? null;
        if (is_string($coverage)) {
            $coverage = json_decode($coverage, true);
        }
        $periods = is_array($coverage['periods'] ?? null) ? $coverage['periods'] : (is_array($coverage) && array_is_list($coverage) ? $coverage : []);
        $this->upsertState($ownerId, $siteId, [
            'coverage' => json_encode([
                'periods' => $periods,
                'synced_empty_dates' => $empty,
            ]),
        ]);
    }

    /**
     * @param  array{start: string, end: string, complete_end: string}  $window
     * @param  list<string>  $present
     * @return list<string>
     */
    private function inferredEmptyDates(int $ownerId, int $siteId, array $window, array $present): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_gsc_sync_runs')) {
            return [];
        }
        $run = DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_runs')
            ->where('owner_user_id', $ownerId)
            ->where('site_id', $siteId)
            ->where('status', 'ok')
            ->orderByDesc('id')
            ->first();
        if ($run === null) {
            return [];
        }
        $periods = json_decode((string) ($run->periods ?? ''), true);
        if (! is_array($periods)) {
            return [];
        }
        $presentMap = array_fill_keys($present, true);
        $empty = [];
        foreach ($periods as $period) {
            if (! is_array($period) || ($period['ok'] ?? false) !== true) {
                continue;
            }
            $facts = (int) ($period['daily_facts_count'] ?? -1);
            $queries = (int) ($period['query_count'] ?? -1);
            if ($facts !== 0 || $queries !== 0) {
                continue;
            }
            $month = (string) ($period['month'] ?? $period['period_key'] ?? '');
            if ($month === '') {
                continue;
            }
            [$from, $to] = $this->monthBoundsClamped($month, $window);
            foreach ($this->datesBetween($from, $to) as $day) {
                if (! isset($presentMap[$day])) {
                    $empty[] = $day;
                }
            }
        }

        return array_values(array_unique($empty));
    }

    /** @return list<string> */
    private function datesBetween(string $from, string $to): array
    {
        if ($from === '' || $to === '' || $from > $to) {
            return [];
        }
        $dates = [];
        $cursor = new \DateTimeImmutable($from);
        $last = new \DateTimeImmutable($to);
        while ($cursor <= $last) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }

        return $dates;
    }

    /** @return array{0: string, 1: string} */
    private function monthBoundsClamped(string $month, array $window): array
    {
        $from = $month.'-01';
        $to = (new \DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
        if ($from < $window['start']) {
            $from = $window['start'];
        }
        if ($to > $window['end']) {
            $to = $window['end'];
        }

        return [$from, $to];
    }

    /** @return list<string> */
    private function presentDates(int $siteId, string $start, string $end): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_gsc_daily_metrics')) {
            return [];
        }
        $q = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
            ->where('site_id', $siteId)
            ->whereBetween('metric_date', [$start, $end]);
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_gsc_daily_metrics', 'page')) {
            $q->where(function ($inner): void {
                $inner->whereNull('page')->orWhere('page', '');
            });
        }

        return $q->distinct()->orderBy('metric_date')->pluck('metric_date')
            ->map(static fn ($d): string => substr((string) $d, 0, 10))
            ->unique()->values()->all();
    }

    /** @return array<string, mixed> */
    private function aggregate(int $siteId, string $start, string $end): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_gsc_daily_metrics')) {
            return ['clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null, 'updated_at' => null, 'available' => false];
        }
        $q = DB::connection('omi_seo_ai')->table('seo_gsc_daily_metrics')
            ->where('site_id', $siteId)
            ->whereBetween('metric_date', [$start, $end]);
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_gsc_daily_metrics', 'page')) {
            $q->where(function ($inner): void {
                $inner->whereNull('page')->orWhere('page', '');
            });
        }
        $rows = $q->get(['clicks', 'impressions', 'position', 'updated_at']);
        if ($rows->isEmpty()) {
            return ['clicks' => null, 'impressions' => null, 'ctr' => null, 'position' => null, 'updated_at' => null, 'available' => false];
        }
        $clicks = 0;
        $impressions = 0;
        $weightRows = [];
        $updated = null;
        foreach ($rows as $row) {
            $clicks += (int) $row->clicks;
            $impressions += (int) $row->impressions;
            $weightRows[] = ['position' => $row->position, 'impressions' => (int) $row->impressions];
            $updated = $row->updated_at ?? $updated;
        }

        return [
            'clicks' => $clicks,
            'impressions' => $impressions,
            'ctr' => PlanningMath::ctr($clicks, $impressions),
            'position' => PlanningMath::weightedPosition($weightRows),
            'updated_at' => $updated,
            'available' => true,
            'zero' => $clicks === 0 && $impressions === 0,
        ];
    }

    /** @return array<string, mixed>|null */
    private function snapshotMeta(int $siteId): ?array
    {
        if (! Schema::hasTable('site_meta')) {
            return null;
        }
        try {
            $raw = SiteMeta::query()->where('site_id', $siteId)->where('meta_key', 'gsc_query_snapshot')->value('meta_value');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.gsc.snapshot_read_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);
            throw new \RuntimeException('Không đọc được snapshot GSC: '.$e->getMessage(), 0, $e);
        }
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string, mixed> $connection */
    private function permissionFromConnection(array $connection): string
    {
        $state = (string) ($connection['state'] ?? 'missing');
        if (in_array($state, ['missing', 'not_configured', 'unavailable'], true)) {
            return $state === 'unavailable' ? 'unavailable' : 'missing';
        }
        if ($state === 'reauthorization_required') {
            return 'permission_error';
        }
        if (($connection['mapping'] ?? '') !== 'mapped') {
            return 'mapping_required';
        }

        return $state === 'token_expired' ? 'token_expired' : 'connected';
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionDetail(int $ownerId, int $siteId): array
    {
        $connectPath = '/seo/settings/api';
        $empty = [
            'state' => 'missing',
            'state_label' => PlanningGscCopy::connection('missing'),
            'mapping' => 'missing',
            'mapping_label' => PlanningGscCopy::mapping('missing'),
            'property_url' => null,
            'connection_id' => null,
            'can_sync' => false,
            'needs_connect' => true,
            'needs_mapping' => false,
            'connect_path' => $connectPath,
            'configure_path' => $connectPath,
            'block_reason' => 'Chưa kết nối Google Search Console.',
        ];
        if (! class_exists(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class)
            || ! class_exists(\Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::class)) {
            $empty['state'] = 'unavailable';
            $empty['state_label'] = PlanningGscCopy::connection('unavailable');
            $empty['mapping'] = 'unavailable';
            $empty['mapping_label'] = PlanningGscCopy::mapping('unavailable');
            $empty['block_reason'] = 'Không đọc được kết nối Google Search Console.';

            return $empty;
        }

        try {
            $service = app(\Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService::class);
            $mapping = null;
            if (\Illuminate\Support\Facades\Schema::connection('mysql')->hasTable('seo_gsc_property_mappings')) {
                $mapping = \Omnichannel\Addons\SearchIntelligence\Models\SeoGscPropertyMapping::query()
                    ->where('site_id', $siteId)
                    ->orderByDesc('id')
                    ->first();
            }
            $connection = null;
            if ($mapping !== null) {
                $connection = $service->resolveByIdForUser($ownerId, (int) $mapping->gsc_connection_id);
            }
            $connection ??= $service->resolveForUser($ownerId);
            if ($connection === null) {
                return $empty;
            }

            $effective = $service->resolveEffectiveStatus($connection);
            $mapped = $mapping !== null && trim((string) ($mapping->property_url ?? '')) !== '';
            $editPath = '/seo/settings/api/google-search-console/'.(int) $connection->id.'/edit';
            $connected = $service->isConnected($connection);
            $needsConnect = ! $connected;
            $needsMapping = $connected && ! $mapped;
            $canSync = $connected && $mapped;
            $block = null;
            if ($needsConnect) {
                $block = PlanningGscCopy::connection($effective === 'not_configured' ? 'not_configured' : 'reauthorization_required');
            } elseif ($needsMapping) {
                $block = 'Chưa cấu hình property Search Console cho website này.';
            }

            return [
                'state' => $effective,
                'state_label' => PlanningGscCopy::connection($effective),
                'mapping' => $mapped ? 'mapped' : 'missing',
                'mapping_label' => PlanningGscCopy::mapping($mapped ? 'mapped' : 'missing'),
                'property_url' => $mapped ? (string) $mapping->property_url : null,
                'connection_id' => (int) $connection->id,
                'can_sync' => $canSync,
                'needs_connect' => $needsConnect,
                'needs_mapping' => $needsMapping,
                'connect_path' => $editPath,
                'configure_path' => $editPath,
                'block_reason' => $block,
            ];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.gsc.connection_read_failed', [
                'site_id' => $siteId,
                'error' => $e->getMessage(),
            ]);
            $empty['state'] = 'unavailable';
            $empty['state_label'] = PlanningGscCopy::connection('unavailable');
            $empty['mapping'] = 'unavailable';
            $empty['mapping_label'] = PlanningGscCopy::mapping('unavailable');
            $empty['block_reason'] = 'Không đọc được kết nối Google Search Console.';

            return $empty;
        }
    }

    /** @param list<array<string, mixed>> $sites @return array<string, mixed> */
    private function connectionSummary(array $sites): array
    {
        $missingConnection = 0;
        $missingMapping = 0;
        $ready = 0;
        $connectPath = '/seo/settings/api';
        $configurePath = '/seo/settings/api';
        $hasConnection = false;
        foreach ($sites as $site) {
            $connection = is_array($site['connection'] ?? null) ? $site['connection'] : [];
            if (($connection['needs_connect'] ?? true) === true) {
                $missingConnection++;
            }
            if (($connection['needs_mapping'] ?? false) === true) {
                $missingMapping++;
            }
            if (($connection['can_sync'] ?? false) === true) {
                $ready++;
            }
            if (! empty($connection['connection_id'])) {
                $hasConnection = true;
                $connectPath = (string) ($connection['connect_path'] ?? $connectPath);
                $configurePath = (string) ($connection['configure_path'] ?? $configurePath);
            }
        }

        return [
            'site_count' => count($sites),
            'missing_connection' => $missingConnection,
            'missing_mapping' => $missingMapping,
            'ready_to_sync' => $ready,
            'needs_connect' => $missingConnection > 0,
            'needs_mapping' => $missingMapping > 0,
            'connect_path' => $hasConnection ? $connectPath : '/seo/settings/api',
            'configure_path' => $hasConnection ? $configurePath : '/seo/settings/api',
            'connect_label' => 'Kết nối Google Search Console',
            'configure_label' => 'Cấu hình website',
            'recheck_label' => 'Kiểm tra lại kết nối',
            'sync_label' => 'Đồng bộ 12 tháng',
        ];
    }

    private function syncBlockReason(int $ownerId, int $siteId): ?string
    {
        if ($this->syncMonth !== null) {
            return null;
        }
        $detail = $this->connectionDetail($ownerId, $siteId);
        if (($detail['can_sync'] ?? false) === true) {
            return null;
        }

        return (string) ($detail['block_reason'] ?? 'Website chưa sẵn sàng để đồng bộ.');
    }

    /** @return array<string, mixed> */
    private function state(int $ownerId, int $siteId): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_gsc_site_states')) {
            return [];
        }
        $row = DB::connection('omi_seo_ai')->table('seo_planning_gsc_site_states')
            ->where('owner_user_id', $ownerId)->where('site_id', $siteId)->first();

        return $row ? (array) $row : [];
    }

    /** @param array<string, mixed> $state @return list<string> */
    private function syncedEmptyDates(array $state): array
    {
        $coverage = $state['coverage'] ?? null;
        if (is_string($coverage)) {
            $coverage = json_decode($coverage, true);
        }

        if (! is_array($coverage) || array_is_list($coverage)) {
            return [];
        }

        return is_array($coverage['synced_empty_dates'] ?? null) ? array_values(array_map('strval', $coverage['synced_empty_dates'])) : [];
    }

    /** @param array<string, mixed> $fields */
    private function upsertState(int $ownerId, int $siteId, array $fields): void
    {
        $fields['updated_at'] = now();
        $exists = DB::connection('omi_seo_ai')->table('seo_planning_gsc_site_states')
            ->where('owner_user_id', $ownerId)->where('site_id', $siteId)->exists();
        if ($exists) {
            DB::connection('omi_seo_ai')->table('seo_planning_gsc_site_states')
                ->where('owner_user_id', $ownerId)->where('site_id', $siteId)->update($fields);
        } else {
            DB::connection('omi_seo_ai')->table('seo_planning_gsc_site_states')->insert($fields + [
                'owner_user_id' => $ownerId,
                'site_id' => $siteId,
                'created_at' => now(),
            ]);
        }
    }

    /** @param list<string> $months */
    private function insertRun(int $ownerId, int $siteId, string $runRef, array $window, array $months, int $actorId): void
    {
        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_runs')->insert([
            'run_ref' => $runRef,
            'owner_user_id' => $ownerId,
            'site_id' => $siteId,
            'range_start' => $window['start'],
            'range_end' => $window['end'],
            'status' => 'running',
            'periods' => json_encode($months),
            'requested_by' => $actorId,
            'started_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function activeRunExists(int $siteId, string $exceptRef): bool
    {
        return DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_runs')
            ->where('site_id', $siteId)
            ->where('status', 'running')
            ->where('run_ref', '!=', $exceptRef)
            ->exists();
    }

    /** @param list<array<string, mixed>> $periods */
    private function finishRun(string $runRef, string $status, ?string $error, array $periods = []): void
    {
        DB::connection('omi_seo_ai')->table('seo_planning_gsc_sync_runs')->where('run_ref', $runRef)->update([
            'status' => $status,
            'error' => $error,
            'periods' => json_encode($periods),
            'finished_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
