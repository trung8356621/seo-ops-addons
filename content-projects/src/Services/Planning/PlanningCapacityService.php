<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectStaffAvailabilityService;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectExecutionLimits;

/**
 * One capacity source for dashboard, preview and confirm.
 * Writer monthly capacity is article slots. Execution pack size stays 30.
 * Writer capacity 0 is excluded. Personal override is kept. Do not multiply 30 twice.
 */
final class PlanningCapacityService
{
    public const ARTICLES_PER_PROJECT = 30;

    public function __construct(
        private readonly ContentProjectWriterCapacitySettingsService $settings,
        private readonly ContentProjectWriterMonthlyCapacityService $monthly,
    ) {}

    /** @return array<string, mixed> */
    public function ownerSettings(int $ownerId): array
    {
        $defaults = [
            'projects_per_writer_month' => 1,
            'new_percent' => 80,
            'rewrite_percent' => 20,
            'site_weights' => [],
            'articles_per_project' => self::ARTICLES_PER_PROJECT,
            'execution_pack_limit' => ContentProjectExecutionLimits::MAX_EXECUTION_PROJECT_ITEMS,
        ];
        if ($ownerId <= 0 || ! Schema::connection('omi_seo_ai')->hasTable('seo_planning_settings')) {
            return $defaults;
        }
        $row = DB::connection('omi_seo_ai')->table('seo_planning_settings')->where('owner_user_id', $ownerId)->first();
        if ($row === null) {
            return $defaults;
        }

        return [
            'projects_per_writer_month' => max(0, (int) $row->projects_per_writer_month),
            'new_percent' => max(0, min(100, (int) $row->new_percent)),
            'rewrite_percent' => max(0, min(100, (int) $row->rewrite_percent)),
            'site_weights' => json_decode((string) ($row->site_weights ?? '[]'), true) ?: [],
            'articles_per_project' => self::ARTICLES_PER_PROJECT,
            'execution_pack_limit' => ContentProjectExecutionLimits::MAX_EXECUTION_PROJECT_ITEMS,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveOwnerSettings(int $ownerId, array $input, int $actorId): array
    {
        $new = max(0, min(100, (int) ($input['new_percent'] ?? 80)));
        $rewrite = max(0, min(100, (int) ($input['rewrite_percent'] ?? (100 - $new))));
        if ($new + $rewrite !== 100) {
            throw new \InvalidArgumentException('Tỷ lệ NEW + REWRITE phải bằng 100.');
        }
        $projects = max(0, min(20, (int) ($input['projects_per_writer_month'] ?? 1)));
        $weights = [];
        foreach ((array) ($input['site_weights'] ?? []) as $siteId => $weight) {
            $id = (int) $siteId;
            if ($id > 0) {
                $weights[(string) $id] = max(0, (float) $weight);
            }
        }
        if ($weights !== []) {
            $sum = array_sum($weights);
            if (abs($sum - 100.0) > 0.01) {
                throw new \InvalidArgumentException('Tỷ trọng website phải tổng 100%.');
            }
        }

        DB::connection('omi_seo_ai')->table('seo_planning_settings')->updateOrInsert(
            ['owner_user_id' => $ownerId],
            [
                'projects_per_writer_month' => $projects,
                'new_percent' => $new,
                'rewrite_percent' => $rewrite,
                'site_weights' => json_encode($weights),
                'updated_by' => $actorId,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );

        return $this->ownerSettings($ownerId);
    }

    /**
     * @param  list<int>  $writerIds optional explicit writers for tests
     * @param  int|null  $articlesPerWriter  trial plan only: articles each writer does this month, in place of the
     *                                       default and of personal levels. Settings are not written.
     *                                       A writer whose personal level is 0 was taken out on purpose and stays out.
     * @return array<string, mixed>
     */
    public function snapshot(int $ownerId, string $month, array $writerIds = [], ?int $articlesPerWriter = null): array
    {
        $settings = $this->ownerSettings($ownerId);
        $ids = $writerIds !== [] ? $writerIds : $this->writerIdsForOwner($ownerId);
        $defaultArticles = $this->settings->ownerCapacity($ownerId) ?? $this->settings->defaultMonthlyCapacity();
        $writers = [];
        $teamCapacity = 0;
        $teamUsed = 0;
        $teamRemaining = 0;

        $usageAvailable = true;
        $usageError = null;
        $used = [];
        $names = $this->writerNames($ids);
        try {
            $used = $this->monthly->itemBreakdownByUserId($ids, $month.'-01');
        } catch (\Throwable $e) {
            $usageAvailable = false;
            $usageError = 'Không đọc được capacity đã dùng. Không được coi Writer còn toàn bộ chỗ.';
            unset($e);
        }

        foreach ($ids as $id) {
            $override = $this->settings->overrideForUserId($id);
            $capacity = $override !== null ? $override : $defaultArticles;
            if ($articlesPerWriter !== null && $override !== 0) {
                $capacity = $articlesPerWriter;
            }
            $ledger = $usageAvailable ? ($used[$id] ?? []) : [];
            $usedCount = $usageAvailable ? (int) ($ledger['total'] ?? 0) : null;
            // Assigned, waiting for review and approved all hold a slot; approved articles are also tracked apart.
            $work = [
                'reviewed' => $usageAvailable ? (int) ($ledger['reviewed'] ?? 0) : null,
                'in_review' => $usageAvailable ? (int) ($ledger['in_review'] ?? 0) : null,
                'used_new' => $usageAvailable ? (int) ($ledger['new'] ?? 0) : null,
                'used_rewrite' => $usageAvailable ? (int) ($ledger['rewrite'] ?? 0) : null,
            ];
            if ($capacity <= 0) {
                $writers[] = [
                    'id' => $id,
                    'name' => $names[$id] ?? ('Writer '.$id),
                    'capacity' => 0,
                    'used' => $usedCount,
                    'remaining' => 0,
                    'counted' => false,
                    'override' => $override,
                    'usage_available' => $usageAvailable,
                    'remaining_new' => 0,
                    'remaining_rewrite' => 0,
                ] + $work;
                continue;
            }
            $remaining = $usageAvailable ? max(0, $capacity - (int) $usedCount) : null;
            $quotaNew = (int) round($capacity * (int) $settings['new_percent'] / 100);
            $quota = ['new' => $quotaNew, 'rewrite' => $capacity - $quotaNew];
            $teamCapacity += $capacity;
            if ($usageAvailable) {
                $teamUsed += (int) $usedCount;
                $teamRemaining += (int) $remaining;
            }
            $writers[] = [
                'id' => $id,
                'name' => $names[$id] ?? ('Writer '.$id),
                'capacity' => $capacity,
                'used' => $usedCount,
                'remaining' => $remaining,
                'counted' => $usageAvailable,
                'override' => $override,
                'usage_available' => $usageAvailable,
                'quota_new' => $quota['new'],
                'quota_rewrite' => $quota['rewrite'],
                'remaining_new' => $usageAvailable ? max(0, min((int) $remaining, $quota['new'] - (int) $work['used_new'])) : null,
                'remaining_rewrite' => $usageAvailable ? max(0, min((int) $remaining, $quota['rewrite'] - (int) $work['used_rewrite'])) : null,
            ] + $work;
        }

        return [
            'month' => $month,
            'settings' => $settings,
            'writers' => $writers,
            'team_capacity' => $teamCapacity,
            'team_used' => $usageAvailable ? $teamUsed : null,
            'team_remaining' => $usageAvailable ? $teamRemaining : null,
            'usage_available' => $usageAvailable,
            'confirm_blocked' => ! $usageAvailable,
            'usage_error' => $usageError,
            'pack_limit' => ContentProjectExecutionLimits::MAX_EXECUTION_PROJECT_ITEMS,
            'source' => 'planning_capacity_v2',
            'staff' => $writerIds === [] ? $this->staffReport($ownerId, $writers, $articlesPerWriter ?? $defaultArticles) : null,
        ];
    }

    public function assertUsageAvailable(array $snapshot): void
    {
        if (($snapshot['usage_available'] ?? false) !== true || ($snapshot['confirm_blocked'] ?? false) === true) {
            throw new \RuntimeException('CAPACITY_UNAVAILABLE: '.((string) ($snapshot['usage_error'] ?? 'Chưa xác định được năng lực còn lại.')));
        }
    }

    /**
     * Staff Planning may assign: the existing Project/Employee mapping of Content Projects
     * (role staff, status normal, not a system user, SEO role content_manager, parent = Owner).
     *
     * @return list<int>
     */
    public function writerIdsForOwner(int $ownerId): array
    {
        if ($ownerId <= 0) {
            return [];
        }

        return app(ContentProjectStaffAvailabilityService::class)->assignableStaffQueryForOwner($ownerId)
            ->reorder('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Why an employee may not take an item of this website now (null = allowed): the existing Project/Employee
     * mapping (eligible staff of this Owner) and the website scope of that account (sites of its account owner).
     * Planning never moves an item to an employee outside that scope.
     */
    public function staffRefusal(int $ownerId, int $staffId, int $siteId, ?array $eligible = null): ?string
    {
        $eligible ??= $this->writerIdsForOwner($ownerId);
        if (! in_array($staffId, $eligible, true)) {
            return 'staff_not_eligible';
        }
        $user = User::query()->find($staffId);
        if (! $user instanceof User) {
            return 'staff_missing';
        }
        try {
            if (! app(\App\Core\Sites\SiteAccess::class)->canAccessSite($siteId, $user)) {
                return 'site_out_of_staff_scope';
            }
        } catch (\Throwable) {
            return 'site_scope_unknown';
        }

        return null;
    }

    /**
     * Why each account of the Owner is or is not counted, and capacity against the Owner's staffing target.
     * Read only. Never creates or changes staff.
     *
     * @param  list<array<string, mixed>>  $writers snapshot writers
     * @return array<string, mixed>
     */
    public function staffReport(int $ownerId, array $writers, int $defaultArticles): array
    {
        $eligible = array_flip($this->writerIdsForOwner($ownerId));
        $byId = [];
        foreach ($writers as $w) {
            $byId[(int) $w['id']] = $w;
        }
        $accounts = [];
        try {
            $roles = app(\App\Core\Permissions\SeoRoleAssignment::class);
            $users = User::query()->where('parent_id', $ownerId)->orderBy('id')->get();
            foreach ($users as $user) {
                $id = (int) $user->id;
                $reasons = [];
                if ((string) $user->role !== User::ROLE_STAFF) {
                    $reasons[] = 'role:'.(string) $user->role;
                }
                if ((string) $user->status !== User::STATUS_NORMAL) {
                    $reasons[] = 'status:'.(string) $user->status;
                }
                if ((bool) ($user->is_system ?? false)) {
                    $reasons[] = 'system_user';
                }
                if ((string) $user->role === User::ROLE_STAFF && ! $roles->userHasRole($user, User::SEO_ROLE_CONTENT_MANAGER)) {
                    $reasons[] = 'missing_content_manager_role';
                }
                if (isset($eligible[$id]) && (int) ($byId[$id]['capacity'] ?? 0) <= 0) {
                    $reasons[] = 'capacity_zero';
                }
                $accounts[] = [
                    'id' => $id,
                    'name' => (string) ($user->name ?? ('#'.$id)),
                    'role' => (string) $user->role,
                    'status' => (string) $user->status,
                    'eligible' => isset($eligible[$id]),
                    'counted' => isset($eligible[$id]) && (int) ($byId[$id]['capacity'] ?? 0) > 0,
                    'reasons' => $reasons,
                ];
            }
        } catch (\Throwable $e) {
            return ['available' => false, 'error' => 'Không đọc được danh sách tài khoản: '.$e->getMessage()];
        }
        $counted = count(array_filter($accounts, static fn (array $a): bool => $a['counted']));
        $capacity = array_sum(array_map(static fn (array $w): int => (int) ($w['capacity'] ?? 0), array_filter($writers, static fn (array $w): bool => (int) ($w['capacity'] ?? 0) > 0)));
        $target = config('seo-content-ai.planning_v2.target_staff');
        $targetStaff = is_numeric($target) && (int) $target > 0 ? (int) $target : null;
        $targetArticles = $targetStaff !== null ? $targetStaff * $defaultArticles : null;

        return [
            'available' => true,
            'source' => 'content_project_staff_mapping',
            'accounts' => $accounts,
            'eligible_staff' => count($eligible),
            'counted_staff' => $counted,
            'capacity_articles' => $capacity,
            'target_staff' => $targetStaff,
            'target_articles' => $targetArticles,
            'shortfall_staff' => $targetStaff !== null ? max(0, $targetStaff - $counted) : null,
            'shortfall_articles' => $targetArticles !== null ? max(0, $targetArticles - $capacity) : null,
            'note' => $targetStaff !== null && $counted < $targetStaff
                ? 'Chỉ '.$counted.'/'.$targetStaff.' nhân viên đủ điều kiện: năng lực '.$capacity.' bài, thiếu '.max(0, (int) $targetArticles - $capacity).' bài so với mục tiêu. Kế hoạch dùng năng lực thật, không tạo nhân viên.'
                : null,
        ];
    }

    /** @param list<int> $ids @return array<int, string> */
    private function writerNames(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (User::query()->whereIn('id', $ids)->get(['id', 'name', 'email']) as $user) {
            $name = trim((string) $user->name);
            $out[(int) $user->id] = $name !== '' ? $name : (string) $user->email;
        }

        return $out;
    }
}
