<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningMarketResearchReadiness;

/**
 * Step 1.5 readiness for the Prepare/Planning gate and the compact snapshot read used by downstream steps
 * (Website Direction, Master Strategy, Planning).
 *
 * A website is ready only when its Owner cluster has a current approved snapshot that covers it, was built on the
 * cluster's current Industry Context revision and is not older than the configured max age. Anything else is
 * reported with a reason — never a silent PASS. Unreadable state throws so the gate fails closed.
 */
final class MarketResearchReadiness implements PlanningMarketResearchReadiness
{
    public const REASONS = [
        'market_research_industry_required' => 'Website chưa gắn Industry Context nên chưa thể nghiên cứu thị trường.',
        'market_research_required' => 'Market Research chưa được thực hiện cho cụm website.',
        'market_research_in_progress' => 'Market Research đang chờ agent nghiên cứu.',
        'market_research_review_pending' => 'Market Research đã có kết quả, chờ Owner duyệt.',
        'market_research_site_not_covered' => 'Snapshot Market Research hiện hành chưa bao gồm website này (website mới vào cụm).',
        'market_research_stale_industry_context' => 'Industry Context đã đổi sau khi duyệt Market Research; cần refresh.',
        'market_research_expired' => 'Snapshot Market Research đã quá hạn; nên refresh. Các quyết định hiện có vẫn giữ hiệu lực.',
    ];

    /** Readiness reasons meaning "no research report approved by the Owner" (Website Direction cannot be confirmed). */
    public const UNAPPROVED = ['market_research_required', 'market_research_in_progress', 'market_research_review_pending'];

    /** Days before expiry when research is reported as "aging". */
    public const AGING_DAYS = 30;

    public function __construct(
        private readonly MarketResearchService $research,
        private readonly MarketResearchClusterResolver $clusters,
    ) {}

    public function site(int $ownerId, int $siteId): array
    {
        if (! MarketResearchService::ready()) {
            throw new \RuntimeException('market_research_tables_missing');
        }
        $site = $this->clusters->site($siteId);
        if ($site === null || ($ownerId > 0 && $site['owner_id'] !== $ownerId)) {
            throw new \RuntimeException('market_research_site_unreadable');
        }
        $key = $site['industry_context_key'];
        if ($key === null) {
            return $this->row(false, 'no_industry', ['market_research_industry_required']);
        }
        $owner = $site['owner_id'];
        $snapshot = $this->research->currentSnapshotRow($owner, $key);
        $open = $this->research->openSessionRow($owner, $key);
        $openState = $open !== null ? ($open->status === MarketResearchContract::STATUS_REVIEW ? 'review_pending' : 'in_progress') : null;
        if ($snapshot === null) {
            return $this->row(false, $openState ?? 'not_started', [$openState === 'review_pending' ? 'market_research_review_pending' : ($openState === 'in_progress' ? 'market_research_in_progress' : 'market_research_required')], null, null, $open?->ref);
        }
        $reasons = [];
        $siteIds = array_map('intval', (array) (json_decode((string) $snapshot->site_ids, true) ?: []));
        if (! in_array($siteId, $siteIds, true)) {
            $reasons[] = 'market_research_site_not_covered';
        }
        if ($snapshot->industry_core_revision_id !== null && $site['core_revision_id'] !== null && (int) $snapshot->industry_core_revision_id !== $site['core_revision_id']) {
            $reasons[] = 'market_research_stale_industry_context';
        }
        // Expired research is an explicit warning, never an invalidation (Owner decision O3): the snapshot stays the
        // research in effect and existing decisions built on it stay valid until the Owner refreshes.
        $warnings = [];
        $maxAge = MarketResearchFeature::maxAgeDays();
        $freshness = 'fresh';
        if ($maxAge > 0) {
            $expires = \Illuminate\Support\Carbon::parse((string) $snapshot->approved_at)->addDays($maxAge);
            if ($expires->isPast()) {
                $warnings[] = 'market_research_expired';
                $freshness = 'expired';
            } elseif ($expires->copy()->subDays(self::AGING_DAYS)->isPast()) {
                $freshness = 'aging';
            }
        }
        $state = $reasons === [] ? ($warnings === [] ? 'approved' : 'expired') : (in_array('market_research_site_not_covered', $reasons, true) ? 'not_covered' : 'stale');

        return ['warnings' => $warnings, 'freshness' => $freshness] + $this->row($reasons === [], $state, $reasons, (string) $snapshot->ref, (string) $snapshot->approved_at, $open?->ref, (int) $snapshot->version);
    }

    /**
     * Website Direction confirmation gate. enforce: every website needs a ready snapshot (else blocked, drafts stay
     * editable); advisory: blocked while no report is approved (UNAPPROVED), other gaps are warnings; off: allowed.
     * Unreadable state blocks only in enforce mode.
     *
     * @param  list<int>  $siteIds
     * @return array{mode: string, allowed: bool, blocked: array<int, list<string>>, warnings: array<int, list<string>>, snapshot_ref: ?string}
     */
    public function directionGate(int $ownerId, array $siteIds): array
    {
        $mode = MarketResearchFeature::gateMode();
        $out = ['mode' => $mode, 'allowed' => true, 'blocked' => [], 'warnings' => [], 'snapshot_ref' => null];
        if ($mode === 'off') {
            return $out;
        }
        foreach ($siteIds as $sid) {
            try {
                $row = $this->site($ownerId, (int) $sid);
            } catch (\Throwable) {
                $row = ['ready' => false, 'reasons' => ['market_research_unavailable'], 'version' => null];
            }
            $out['snapshot_ref'] ??= $row['version'] ?? null;
            if (($row['warnings'] ?? []) !== []) {
                $out['warnings'][(int) $sid] = array_values(array_unique(array_merge($out['warnings'][(int) $sid] ?? [], (array) $row['warnings'])));
            }
            if (($row['ready'] ?? false) !== true) {
                $reasons = array_values((array) ($row['reasons'] ?? [])) ?: ['market_research_required'];
                // Owner rule (Prepare V2 FlaUI P1, 2026-12-21): a new Direction is never confirmed on research the
                // Owner has not approved, in advisory mode too. Other readiness gaps (stale Industry Context, a site
                // outside the snapshot, unreadable state) keep the mode's behaviour. Red findings of an approved
                // report never block: the snapshot exists and its eligible findings flow down.
                if ($mode === 'enforce' || array_intersect($reasons, self::UNAPPROVED) !== []) {
                    $out['blocked'][(int) $sid] = $reasons;
                } else {
                    $out['warnings'][(int) $sid] = $reasons;
                }
            }
        }
        $out['allowed'] = $out['blocked'] === [];

        return $out;
    }

    /**
     * Compact current snapshot for a website (downstream consumers). Never throws.
     *
     * @return array<string, mixed>
     */
    public function compactForSite(int $siteId): array
    {
        try {
            if (! MarketResearchService::ready()) {
                return ['available' => false, 'reason' => 'not_migrated'];
            }
            $site = $this->clusters->site($siteId);
            if ($site === null || $site['industry_context_key'] === null) {
                return ['available' => false, 'reason' => 'no_industry'];
            }

            return $this->compactForCluster($site['owner_id'], $site['industry_context_key'], $siteId);
        } catch (\Throwable $e) {
            return ['available' => false, 'reason' => 'read_failed'];
        }
    }

    /** @return array<string, mixed> */
    public function compactForCluster(int $ownerId, string $key, ?int $siteId = null): array
    {
        try {
            if (! MarketResearchService::ready()) {
                return ['available' => false, 'reason' => 'not_migrated'];
            }
            $snapshot = $this->research->currentSnapshotRow($ownerId, $key);
            if ($snapshot === null) {
                $open = $this->research->openSessionRow($ownerId, $key);

                return ['available' => false, 'reason' => $open !== null ? 'not_approved' : 'not_started', 'open_session_ref' => $open?->ref];
            }
            $readiness = $siteId !== null ? $this->site($ownerId, $siteId) : null;

            return ['available' => true, 'readiness' => $readiness] + $this->research->compactContent($snapshot);
        } catch (\Throwable) {
            return ['available' => false, 'reason' => 'read_failed'];
        }
    }

    /**
     * @param  list<string>  $reasons
     * @return array{ready: bool, state: string, reasons: list<string>, version: ?string, confirmed_at: ?string, snapshot_version: ?int, open_session_ref: ?string}
     */
    private function row(bool $ready, string $state, array $reasons, ?string $snapshotRef = null, ?string $approvedAt = null, ?string $openRef = null, ?int $version = null): array
    {
        return [
            'ready' => $ready,
            'state' => $state,
            'reasons' => $reasons,
            'version' => $snapshotRef,
            'confirmed_at' => $approvedAt,
            'snapshot_version' => $version,
            'open_session_ref' => $openRef,
            'warnings' => [],
            'freshness' => null,
            'expires_at' => $approvedAt !== null && MarketResearchFeature::maxAgeDays() > 0 ? \Illuminate\Support\Carbon::parse($approvedAt)->addDays(MarketResearchFeature::maxAgeDays())->toIso8601String() : null,
        ];
    }
}
