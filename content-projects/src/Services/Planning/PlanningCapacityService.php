<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
     * @return array<string, mixed>
     */
    public function snapshot(int $ownerId, string $month, array $writerIds = []): array
    {
        $settings = $this->ownerSettings($ownerId);
        $ids = $writerIds !== [] ? $writerIds : $this->writerIdsForOwner($ownerId);
        $defaultArticles = $settings['projects_per_writer_month'] * self::ARTICLES_PER_PROJECT;
        $writers = [];
        $teamCapacity = 0;
        $teamUsed = 0;
        $teamRemaining = 0;

        $usageAvailable = true;
        $usageError = null;
        $used = [];
        $names = $this->writerNames($ids);
        try {
            $used = $this->monthly->itemCountsByUserId($ids, $month.'-01');
        } catch (\Throwable $e) {
            $usageAvailable = false;
            $usageError = 'Không đọc được capacity đã dùng. Không được coi Writer còn toàn bộ chỗ.';
            unset($e);
        }

        foreach ($ids as $id) {
            $override = $this->settings->overrideForUserId($id);
            $capacity = $override !== null ? $override : $defaultArticles;
            $usedCount = $usageAvailable ? (int) ($used[$id] ?? 0) : null;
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
                ];
                continue;
            }
            $remaining = $usageAvailable ? max(0, $capacity - (int) $usedCount) : null;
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
            ];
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
        ];
    }

    public function assertUsageAvailable(array $snapshot): void
    {
        if (($snapshot['usage_available'] ?? false) !== true || ($snapshot['confirm_blocked'] ?? false) === true) {
            throw new \RuntimeException('CAPACITY_UNAVAILABLE: '.((string) ($snapshot['usage_error'] ?? 'Chưa xác định được năng lực còn lại.')));
        }
    }

    /** @return list<int> */
    public function writerIdsForOwner(int $ownerId): array
    {
        if ($ownerId <= 0) {
            return [];
        }

        return User::query()
            ->where('parent_id', $ownerId)
            ->where('role', User::ROLE_STAFF)
            ->where('status', User::STATUS_NORMAL)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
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
