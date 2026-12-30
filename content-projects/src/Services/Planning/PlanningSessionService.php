<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Omnichannel\Addons\Content\Support\SystemDateTime;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;

/**
 * Owner-level planning sessions. Multiple drafts may coexist.
 * Confirm freezes a revision. Edits create a new revision and never overwrite history.
 * Drafts do not hold writer capacity.
 * A session that ends (cancelled, replaced, or its last month is over) gives back the keywords and articles its plans
 * still hold; tasks, KPI, Ideas and projects that came out of it stay as they are.
 */
final class PlanningSessionService
{
    public function __construct(
        private readonly PlanningCapacityService $capacity,
        private readonly PlanningGscService $gsc,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function list(int $ownerId, array $siteIds, ?int $filterSiteId = null): array
    {
        $rows = DB::connection('omi_seo_ai')->table('seo_planning_sessions')
            ->where('owner_user_id', $ownerId)
            ->orderByDesc('id')
            ->limit(100)
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $presented = $this->present($row, $siteIds);
            if ($filterSiteId !== null) {
                $allocSites = array_map(static fn ($a) => (int) ($a['site_id'] ?? 0), $presented['allocations'] ?? []);
                if ($allocSites !== [] && ! in_array($filterSiteId, $allocSites, true)) {
                    continue;
                }
            }
            $out[] = $presented;
        }

        return $out;
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(int $ownerId, array $allowedSiteIds, array $input, int $actorId): array
    {
        $start = (string) ($input['period_start'] ?? now()->format('Y-m'));
        $end = (string) ($input['period_end'] ?? $start);
        $months = PlanningMath::monthsBetween($start, $end);
        if ($months === []) {
            throw new \InvalidArgumentException('Kỳ kế hoạch phải là YYYY-MM và start <= end.');
        }
        $weights = $this->normalizeWeights($allowedSiteIds, (array) ($input['site_weights'] ?? $this->capacity->ownerSettings($ownerId)['site_weights']));
        $settings = $this->capacity->ownerSettings($ownerId);
        $newPercent = (int) ($input['new_percent'] ?? $settings['new_percent']);
        $rewritePercent = (int) ($input['rewrite_percent'] ?? $settings['rewrite_percent']);
        if ($newPercent + $rewritePercent !== 100) {
            throw new \InvalidArgumentException('NEW/REWRITE phải tổng 100, hỗ trợ 0 và 100.');
        }

        $monthSnapshots = [];
        $totalCapacity = 0;
        foreach ($months as $month) {
            $snap = $this->capacity->snapshot($ownerId, $month);
            $this->capacity->assertUsageAvailable($snap);
            $monthSnapshots[$month] = $snap;
            $totalCapacity += (int) $snap['team_capacity'];
        }
        $overlap = $this->overlappingApproved($ownerId, $start, $end, null);
        // 'remaining' plans only what is still free each month, so work already assigned is not counted twice.
        $basis = ($input['capacity_basis'] ?? 'capacity') === 'remaining' ? 'remaining' : 'capacity';
        if ($basis === 'remaining') {
            $totalCapacity = 0;
            foreach ($monthSnapshots as $snap) {
                $totalCapacity += max(0, (int) ($snap['team_remaining'] ?? 0));
            }
        }
        $allocations = $this->buildAllocations($weights, $months, $monthSnapshots, $newPercent, $rewritePercent, $basis);
        $gsc = $this->gsc->immutableSnapshot($ownerId, $allowedSiteIds);
        $ref = 'ps_'.Str::lower(Str::ulid()->toBase32());
        $expired = $this->expiredHolding($ownerId); // before the transaction, as in approve()

        DB::connection('omi_seo_ai')->transaction(function () use ($ownerId, $actorId, $input, $start, $end, $newPercent, $rewritePercent, $totalCapacity, $basis, $overlap, $allocations, $monthSnapshots, $gsc, $ref, $expired): void {
            $this->closeExpired($ownerId, $expired);
            $id = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->insertGetId([
                'session_ref' => $ref,
                'owner_user_id' => $ownerId,
                'title' => mb_substr(trim((string) ($input['title'] ?? '')), 0, 300) ?: ('Kế hoạch '.$start),
                'period_start' => $start,
                'period_end' => $end,
                'status' => 'draft',
                'current_revision' => 1,
                'created_by' => $actorId,
                'meta' => json_encode(['new_percent' => $newPercent, 'rewrite_percent' => $rewritePercent, 'capacity_total' => $totalCapacity, 'capacity_basis' => $basis, 'overlap_session_ids' => $overlap]),
                'previous_session_id' => isset($input['previous_session_id']) ? (int) $input['previous_session_id'] : ($overlap[0] ?? null),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')->insert([
                'session_id' => $id,
                'revision' => 1,
                'status' => 'draft',
                'allocations' => json_encode($allocations),
                'capacity_snapshot' => json_encode($monthSnapshots),
                'gsc_snapshot' => json_encode($gsc),
                'agent_proposal' => isset($input['agent_proposal']) ? json_encode($input['agent_proposal']) : null,
                'change_reason' => 'created',
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return $this->show($ownerId, $ref, $allowedSiteIds);
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function revise(int $ownerId, string $sessionRef, array $allowedSiteIds, array $input, int $actorId): array
    {
        $session = $this->requireSession($ownerId, $sessionRef);
        if ((string) $session->status === 'cancelled') {
            throw new \InvalidArgumentException('Phiên đã hủy không sửa được.');
        }
        $current = $this->revision($session);
        $allocations = $input['allocations'] ?? json_decode((string) $current->allocations, true);
        if (! is_array($allocations)) {
            throw new \InvalidArgumentException('allocations không hợp lệ.');
        }
        $this->assertAllocations($allocations, $allowedSiteIds);
        $next = (int) $session->current_revision + 1;
        DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')->insert([
            'session_id' => $session->id,
            'revision' => $next,
            'status' => 'draft',
            'allocations' => json_encode($allocations),
            'capacity_snapshot' => $current->capacity_snapshot,
            'gsc_snapshot' => $current->gsc_snapshot,
            'agent_proposal' => isset($input['agent_proposal']) ? json_encode($input['agent_proposal']) : $current->agent_proposal,
            'change_reason' => mb_substr((string) ($input['reason'] ?? 'revised'), 0, 1000),
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $session->id)->update([
            'current_revision' => $next,
            'status' => 'draft',
            'updated_at' => now(),
        ]);

        return $this->show($ownerId, $sessionRef, $allowedSiteIds);
    }

    /**
     * Sessions that approving this one replaces.
     *
     * @return list<int>
     */
    public function replacedBy(object $session): array
    {
        return array_values(array_unique(array_filter([
            (int) $session->previous_session_id,
            ...$this->overlappingApproved((int) $session->owner_user_id, (string) $session->period_start, (string) $session->period_end, (int) $session->id),
        ])));
    }

    /**
     * Confirm freezes the current revision. Replacing an approved session does not double-count assigned work.
     *
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function approve(int $ownerId, string $sessionRef, array $allowedSiteIds, int $actorId, string $reason = ''): array
    {
        $session = $this->requireSession($ownerId, $sessionRef);
        $revision = $this->revision($session);
        $allocations = json_decode((string) $revision->allocations, true) ?: [];
        $this->assertAllocations($allocations, $allowedSiteIds);

        // Read before the transaction: its first statement must be the lock. MySQL freezes what a transaction sees at
        // its first plain read, and would miss the work of a hand-over it then waits for.
        $replaceIds = $this->replacedBy($session);

        DB::connection('omi_seo_ai')->transaction(function () use ($session, $revision, $allocations, $actorId, $reason, $ownerId, $replaceIds): void {
            // A hand-over holds its session row until it ends: its tasks exist before the counts are carried over.
            $locked = $this->lockSessions($ownerId, [...$replaceIds, (int) $session->id]);
            if (in_array($locked[(int) $session->id] ?? null, ['cancelled', 'superseded'], true)) {
                throw new \InvalidArgumentException('Phiên đã đóng, không duyệt được. Lập kế hoạch mới.');
            }
            foreach ($replaceIds as $oldId) {
                if (($locked[$oldId] ?? null) === 'approved') {
                    DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $oldId)->update(['status' => 'superseded', 'updated_at' => now()]);
                    $this->releasePlans($oldId);
                }
            }
            DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')
                ->where('id', $revision->id)
                ->update(['status' => 'approved', 'updated_at' => now()]);
            DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $session->id)->update([
                'status' => 'approved',
                'approved_by' => $actorId,
                'approved_at' => now(),
                'approve_reason' => mb_substr($reason, 0, 1000) ?: null,
                'updated_at' => now(),
            ]);
            $this->writeQuotaTargets($ownerId, (int) $session->id, $allocations);
            $this->carryAssignedWork($replaceIds, (int) $session->id);
        });

        return $this->show($ownerId, $sessionRef, $allowedSiteIds);
    }

    /** @param list<int> $allowedSiteIds */
    public function show(int $ownerId, string $sessionRef, array $allowedSiteIds): array
    {
        return $this->present($this->requireSession($ownerId, $sessionRef), $allowedSiteIds);
    }

    public function cancel(int $ownerId, string $sessionRef): array
    {
        $id = (int) $this->requireSession($ownerId, $sessionRef)->id;
        $status = DB::connection('omi_seo_ai')->transaction(function () use ($ownerId, $id): string {
            $status = $this->lockSessions($ownerId, [$id])[$id] ?? '';
            if ($status === 'approved') {
                throw new \InvalidArgumentException('Phiên đã duyệt không hủy trực tiếp; tạo phiên thay thế.');
            }
            if (! in_array($status, ['cancelled', 'superseded'], true)) {
                $status = 'cancelled';
                DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
            }
            $this->releasePlans($id);

            return $status;
        });

        return ['session_ref' => $sessionRef, 'status' => $status];
    }

    /** @return list<int> sessions of this Owner whose last month is over and whose plans still hold keywords */
    private function expiredHolding(int $ownerId): array
    {
        $month = now()->setTimezone(SystemDateTime::timezone())->format('Y-m');
        $ids = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)
            ->where('period_end', '<', $month)->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        return $ids === [] ? [] : SeoContentPlan::query()->whereIn('planning_session_id', $ids)->whereIn('status', SeoContentPlan::ACTIVE_STATUSES)
            ->distinct()->pluck('planning_session_id')->map(static fn ($id): int => (int) $id)->all();
    }

    /**
     * They stop holding keywords. An approved one keeps its status and shows as completed; a draft that was never
     * approved is cancelled.
     *
     * @param  list<int>  $holding
     */
    private function closeExpired(int $ownerId, array $holding): void
    {
        foreach ($this->lockSessions($ownerId, $holding) as $id => $status) {
            if ($status === 'draft') {
                DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            }
            $this->releasePlans($id);
        }
    }

    /**
     * Always in id order, so two callers cannot wait for each other.
     *
     * @param  list<int>  $ids
     * @return array<int, string> session id => status under the lock
     */
    private function lockSessions(int $ownerId, array $ids): array
    {
        return $ids === [] ? [] : DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)
            ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('status', 'id')->map(static fn ($s): string => (string) $s)->all();
    }

    /**
     * Gives back what the session's plans still hold. Runs in the caller's transaction, after the session is locked; a
     * second run finds no active plan. Nothing is deleted: a plan that already gave work out ends as completed (its
     * tasks keep their keywords busy by themselves), one that gave out nothing as cancelled.
     */
    private function releasePlans(int $sessionId): void
    {
        $service = app(ContentPlanService::class);
        foreach (SeoContentPlan::query()->where('planning_session_id', $sessionId)->whereIn('status', SeoContentPlan::ACTIVE_STATUSES)
            ->orderBy('id')->lockForUpdate()->get() as $plan) {
            if ($plan->status === SeoContentPlan::STATUS_PUBLISHING || $plan->items()->whereNotNull('task_id')->exists()) {
                $service->complete($plan);
            } else {
                $service->cancel($plan);
            }
        }
    }

    /** @param list<int> $allowedSiteIds */
    private function present(object $session, array $allowedSiteIds): array
    {
        $revision = $this->revision($session);
        $history = DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')
            ->where('session_id', $session->id)
            ->orderBy('revision')
            ->get(['revision', 'status', 'change_reason', 'created_at', 'created_by']);

        return [
            'id' => (int) $session->id,
            'session_ref' => $session->session_ref,
            'title' => $session->title,
            'period_start' => $session->period_start,
            'period_end' => $session->period_end,
            'status' => $session->status,
            'current_revision' => (int) $session->current_revision,
            'previous_session_id' => $session->previous_session_id,
            'approved_by' => $session->approved_by,
            'approved_at' => $session->approved_at,
            'approve_reason' => $session->approve_reason,
            'allocations' => json_decode((string) $revision->allocations, true) ?: [],
            'capacity_snapshot' => json_decode((string) $revision->capacity_snapshot, true) ?: [],
            'gsc_snapshot' => json_decode((string) $revision->gsc_snapshot, true) ?: [],
            'agent_proposal' => json_decode((string) ($revision->agent_proposal ?? ''), true),
            'history' => $history,
            'quota' => $this->quotaRows((int) $session->id),
            'holds_writer_capacity' => false,
            'allowed_site_ids' => $allowedSiteIds,
        ];
    }

    private function requireSession(int $ownerId, string $sessionRef): object
    {
        $row = DB::connection('omi_seo_ai')->table('seo_planning_sessions')
            ->where('owner_user_id', $ownerId)
            ->where('session_ref', $sessionRef)
            ->first();
        if ($row === null) {
            throw new \InvalidArgumentException('Không tìm thấy phiên kế hoạch.');
        }

        return $row;
    }

    private function revision(object $session): object
    {
        $row = DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')
            ->where('session_id', $session->id)
            ->where('revision', $session->current_revision)
            ->first();
        if ($row === null) {
            throw new \RuntimeException('Revision hiện tại bị thiếu.');
        }

        return $row;
    }

    /**
     * @param  list<int>  $siteIds
     * @param  array<string|int, mixed>  $weights
     * @return array<int, float>
     */
    private function normalizeWeights(array $siteIds, array $weights): array
    {
        $out = [];
        foreach ($siteIds as $siteId) {
            $out[$siteId] = isset($weights[$siteId]) || isset($weights[(string) $siteId])
                ? (float) ($weights[$siteId] ?? $weights[(string) $siteId])
                : 0.0;
        }
        if (array_sum($out) <= 0 && $siteIds !== []) {
            $equal = 100 / count($siteIds);
            foreach ($siteIds as $siteId) {
                $out[$siteId] = $equal;
            }
        }
        $sum = array_sum($out);
        if (abs($sum - 100.0) > 0.05) {
            throw new \InvalidArgumentException('Tỷ trọng website phải tổng 100%.');
        }

        return $out;
    }

    /**
     * @param  array<int, float>  $weights
     * @param  list<string>  $months
     * @param  array<string, array<string, mixed>>  $monthSnapshots
     * @return list<array<string, mixed>>
     */
    private function buildAllocations(array $weights, array $months, array $monthSnapshots, int $newPercent, int $rewritePercent, string $basis = 'capacity'): array
    {
        $rows = [];
        foreach ($months as $month) {
            $capacity = $basis === 'remaining'
                ? max(0, (int) ($monthSnapshots[$month]['team_remaining'] ?? 0))
                : (int) ($monthSnapshots[$month]['team_capacity'] ?? 0);
            // Month first keeps the exact Settings mix for the month (e.g. 360 → 288/72), then each kind goes to websites by weight.
            $split = PlanningMath::allocate($capacity, ['new' => $newPercent, 'rewrite' => $rewritePercent]);
            $newBySite = PlanningMath::allocate((int) $split['new'], $weights);
            $rewriteBySite = PlanningMath::allocate((int) $split['rewrite'], $weights);
            foreach (array_keys($weights) as $siteId) {
                $siteNew = (int) ($newBySite[$siteId] ?? 0);
                $siteRewrite = (int) ($rewriteBySite[$siteId] ?? 0);
                $rows[] = [
                    'site_id' => (int) $siteId,
                    'month' => $month,
                    'weight' => $weights[$siteId] ?? 0,
                    'target' => $siteNew + $siteRewrite,
                    'new' => $siteNew,
                    'rewrite' => $siteRewrite,
                    'horizon' => count($months) <= 1 ? 'short' : (count($months) <= 3 ? 'medium' : 'long'),
                ];
            }
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $allocations @param list<int> $allowedSiteIds */
    private function assertAllocations(array $allocations, array $allowedSiteIds): void
    {
        foreach ($allocations as $row) {
            $siteId = (int) ($row['site_id'] ?? 0);
            if (! in_array($siteId, $allowedSiteIds, true)) {
                throw new \InvalidArgumentException('Allocation chứa website ngoài phạm vi.');
            }
            if ((int) ($row['new'] ?? 0) + (int) ($row['rewrite'] ?? 0) !== (int) ($row['target'] ?? 0)) {
                throw new \InvalidArgumentException('NEW + REWRITE phải bằng chỉ tiêu site.');
            }
        }
    }

    /** @param list<array<string, mixed>> $allocations */
    private function writeQuotaTargets(int $ownerId, int $sessionId, array $allocations): void
    {
        foreach ($allocations as $row) {
            foreach (['new', 'rewrite'] as $kind) {
                $existing = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
                    ->where('session_id', $sessionId)
                    ->where('site_id', (int) $row['site_id'])
                    ->where('month', (string) $row['month'])
                    ->where('kind', $kind)
                    ->first();
                $payload = [
                    'owner_user_id' => $ownerId,
                    'target' => (int) ($row[$kind] ?? 0),
                    'updated_at' => now(),
                ];
                if ($existing) {
                    DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->where('id', $existing->id)->update($payload);
                } else {
                    DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->insert($payload + [
                        'session_id' => $sessionId,
                        'site_id' => (int) $row['site_id'],
                        'month' => (string) $row['month'],
                        'kind' => $kind,
                        'reserved' => 0,
                        'assigned' => 0,
                        'completed' => 0,
                        'created_at' => now(),
                    ]);
                }
            }
        }
    }

    /** @return list<int> */
    private function overlappingApproved(int $ownerId, string $start, string $end, ?int $exceptId): array
    {
        $q = DB::connection('omi_seo_ai')->table('seo_planning_sessions')
            ->where('owner_user_id', $ownerId)
            ->where('status', 'approved')
            ->where('period_start', '<=', $end)
            ->where('period_end', '>=', $start);
        if ($exceptId) {
            $q->where('id', '!=', $exceptId);
        }

        return $q->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @param list<int> $fromSessionIds */
    private function carryAssignedWork(array $fromSessionIds, int $toSessionId): void
    {
        if ($fromSessionIds === []) {
            return;
        }
        $old = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->whereIn('session_id', $fromSessionIds)->get();
        foreach ($old as $row) {
            $target = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
                ->where('session_id', $toSessionId)
                ->where('site_id', $row->site_id)
                ->where('month', $row->month)
                ->where('kind', $row->kind)
                ->first();
            if (! $target) {
                continue;
            }
            DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->where('id', $target->id)->update([
                'reserved' => (int) $target->reserved + (int) $row->reserved,
                'assigned' => (int) $target->assigned + (int) $row->assigned,
                'completed' => (int) $target->completed + (int) $row->completed,
                'updated_at' => now(),
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function quotaRows(int $sessionId): array
    {
        return DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
            ->where('session_id', $sessionId)
            ->orderBy('month')->orderBy('site_id')
            ->get()
            ->map(static fn ($r): array => (array) $r)
            ->all();
    }
}
