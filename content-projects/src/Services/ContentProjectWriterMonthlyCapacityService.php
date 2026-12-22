<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;

use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectGlobalLegacyArchive;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext;
use App\Models\User;
use App\Services\Users\SeoOpsSystemUser;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Writer monthly workload / capacity.
 *
 * used_capacity(user, month) = ACTIVE execution items + ARCHIVED execution items.
 * Include archived projects — archive does NOT free capacity.
 * Archived slots count SeoProjectArchiveItem rows (canonical articles), not duplicate tasks.
 * Shared Planning Draft excluded.
 *
 * Effective capacity comes from {@see ContentProjectWriterCapacitySettingsService}
 * (per-user override ?? global default) — not from execution project packing limits.
 */
final class ContentProjectWriterMonthlyCapacityService
{
    public function __construct(
        private readonly ContentProjectStaffAvailabilityService $staff,
        private readonly ContentProjectWriterCapacitySettingsService $capacitySettings,
    ) {}

    /**
     * Total used slots (active + archived execution) keyed by user_id.
     *
     * @param  list<int>  $userIds
     * @return array<int, int> user_id => total item count
     */
    public function itemCountsByUserId(
        array $userIds,
        CarbonImmutable|Carbon|string|null $month = null,
    ): array {
        $breakdown = $this->itemBreakdownByUserId($userIds, $month);
        $counts = [];
        foreach ($breakdown as $userId => $row) {
            $counts[$userId] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * Monthly workload of each writer from the existing execution ledger (tasks of monthly Content Projects and the
     * canonical archive items of archived ones). One article counts ONCE per writer and month: several tasks or
     * archive rows for the same article (rework, re-archive) never add slots. Items without an article yet count
     * per task.
     *
     * - total: articles assigned this month (pending, in progress, waiting for review, approved, archived)
     * - reviewed: articles the employee actually approved (task completed or project archived), tracked apart
     * - in_review: articles waiting for the employee's review
     * - new / rewrite: by kind (task type; archived rows take the type of their task)
     *
     * @param  list<int>  $userIds
     * @return array<int, array{active: int, archived: int, total: int, reviewed: int, in_review: int, new: int, rewrite: int}>
     */
    public function itemBreakdownByUserId(
        array $userIds,
        CarbonImmutable|Carbon|string|null $month = null,
    ): array {
        $ids = $this->normalizeUserIds($userIds);
        $empty = ['active' => 0, 'archived' => 0, 'total' => 0, 'reviewed' => 0, 'in_review' => 0, 'new' => 0, 'rewrite' => 0];
        $counts = [];
        foreach ($ids as $id) {
            $counts[$id] = $empty;
        }

        if ($ids === []) {
            return $counts;
        }

        $monthDate = ContentProjectMonthContext::toDateString($month);

        // Active = live tasks on non-archived projects.
        $activeQuery = DB::connection('omi_seo_ai')
            ->table('seo_project_tasks as t')
            ->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->where('p.status', '!=', SeoProject::STATUS_DRAFT)
            ->where(function ($builder): void {
                $builder
                    ->where('p.kind', SeoProject::KIND_MONTHLY)
                    ->orWhereNull('p.kind');
            })
            ->whereDate('p.month', $monthDate)
            ->whereIn('p.user_id', $ids)
            ->whereNull('p.archived_at')
            ->whereNull('t.archived_at')
            ->where('t.status', '!=', SeoProjectTask::STATUS_CANCELLED);

        if (Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'deleted_at')) {
            $activeQuery->whereNull('t.deleted_at');
        }
        ContentProjectGlobalLegacyArchive::excludeFromProjectAlias($activeQuery, 'p');

        /** @var array<int, array<string, array{kind: string, state: string, active: bool}>> $articles */
        $articles = [];
        $rank = ['open' => 0, 'in_review' => 1, 'reviewed' => 2];
        $put = static function (array &$articles, int $userId, string $key, string $kind, string $state, bool $active) use ($rank): void {
            $prev = $articles[$userId][$key] ?? null;
            if ($prev === null) {
                $articles[$userId][$key] = ['kind' => $kind, 'state' => $state, 'active' => $active];

                return;
            }
            if ($rank[$state] > $rank[$prev['state']]) {
                $articles[$userId][$key]['state'] = $state;
            }
            if ($kind === 'rewrite') {
                $articles[$userId][$key]['kind'] = 'rewrite';
            }
            $articles[$userId][$key]['active'] = $prev['active'] || $active;
        };
        $kindOf = static fn (?string $type): string => in_array((string) $type, [SeoProjectTask::TYPE_REWRITE, SeoProjectTask::TYPE_IMPROVE], true) ? 'rewrite' : 'new';

        foreach ($activeQuery->get(['p.user_id as user_id', 't.id as task_id', 't.article_id as article_id', 't.type as type', 't.status as status']) as $row) {
            $userId = (int) ($row->user_id ?? 0);
            if (! array_key_exists($userId, $counts)) {
                continue;
            }
            $articleId = (int) ($row->article_id ?? 0);
            $key = $articleId > 0 ? 'a'.$articleId : 't'.(int) $row->task_id;
            $state = match ((string) $row->status) {
                SeoProjectTask::STATUS_COMPLETED => 'reviewed',
                SeoProjectTask::STATUS_REVIEWING => 'in_review',
                default => 'open',
            };
            $put($articles, $userId, $key, $kindOf($row->type), $state, true);
        }

        // Archived = canonical archive items (1 / article) of archived projects: the employee already approved them.
        $archivedQuery = DB::connection('omi_seo_ai')
            ->table('seo_project_archive_items as ai')
            ->join('seo_project_archives as a', 'a.id', '=', 'ai.seo_project_archive_id')
            ->join('seo_projects as p', 'p.id', '=', 'a.project_id')
            ->whereNull('a.restored_at')
            ->whereNotNull('p.archived_at')
            ->where('p.status', '!=', SeoProject::STATUS_DRAFT)
            ->where(function ($builder): void {
                $builder
                    ->where('p.kind', SeoProject::KIND_MONTHLY)
                    ->orWhereNull('p.kind');
            })
            ->whereDate('p.month', $monthDate)
            ->whereIn('p.user_id', $ids)
            ->whereNotNull('ai.article_id')
            ->where('ai.article_id', '>', 0);
        ContentProjectGlobalLegacyArchive::excludeFromProjectAlias($archivedQuery, 'p');
        $archivedRows = $archivedQuery->get(['p.user_id as user_id', 'p.id as project_id', 'ai.article_id as article_id']);
        $types = [];
        $projectIds = array_values(array_unique(array_map(static fn ($r): int => (int) $r->project_id, $archivedRows->all())));
        foreach (array_chunk($projectIds, 500) as $chunk) {
            foreach (DB::connection('omi_seo_ai')->table('seo_project_tasks')->whereIn('project_id', $chunk)->where('article_id', '>', 0)->get(['project_id', 'article_id', 'type']) as $t) {
                $types[(int) $t->project_id.'|'.(int) $t->article_id] = (string) $t->type;
            }
        }
        foreach ($archivedRows as $row) {
            $userId = (int) ($row->user_id ?? 0);
            if (! array_key_exists($userId, $counts)) {
                continue;
            }
            $put($articles, $userId, 'a'.(int) $row->article_id, $kindOf($types[(int) $row->project_id.'|'.(int) $row->article_id] ?? null), 'reviewed', false);
        }

        foreach ($articles as $userId => $rows) {
            $c = $empty;
            foreach ($rows as $a) {
                $c['total']++;
                $c[$a['active'] ? 'active' : 'archived']++;
                $c[$a['kind']]++;
                if ($a['state'] !== 'open') {
                    $c[$a['state']]++;
                }
            }
            $counts[$userId] = $c;
        }

        return $counts;
    }

    /**
     * Effective monthly capacity per user (override ?? global default).
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public function capacityByUserId(array $userIds): array
    {
        return $this->capacitySettings->capacitiesForUsers($userIds);
    }

    /**
     * remaining = effective_capacity - used_capacity (may be negative for overage reporting).
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public function remainingByUserId(
        array $userIds,
        CarbonImmutable|Carbon|string|null $month = null,
    ): array {
        $ids = $this->normalizeUserIds($userIds);
        $capacities = $this->capacityByUserId($ids);
        $used = $this->itemCountsByUserId($ids, $month);
        $remaining = [];
        foreach ($ids as $userId) {
            $capacity = (int) ($capacities[$userId] ?? 0);
            $total = (int) ($used[$userId] ?? 0);
            $remaining[$userId] = $capacity - $total;
        }

        return $remaining;
    }

    /**
     * Assignable staff with target-month workload for display.
     * System user is excluded. Capacity uses active + archived totals.
     *
     * @return array{
     *     month: string,
     *     month_label: string,
     *     month_display: string,
     *     default_capacity: int,
     *     team_capacity: int,
     *     writers: list<array{
     *         id: int,
     *         name: string,
     *         capacity: int,
     *         current: int,
     *         active: int,
     *         archived: int,
     *         remaining: int,
     *         assignable: bool
     *     }>
     * }
     */
    public function writerSelectorPayload(CarbonImmutable|Carbon|string|null $month = null): array
    {
        $normalized = ContentProjectMonthContext::normalize($month);
        $defaultCapacity = $this->capacitySettings->defaultMonthlyCapacity();
        $staff = $this->staff->listUnassigned($normalized, null, null);
        $userIds = $staff
            ->map(static fn (User $user): int => (int) $user->getKey())
            ->filter(static fn (int $id): bool => $id > 0 && ! SeoOpsSystemUser::isSystemUserId($id))
            ->values()
            ->all();

        $breakdown = $this->itemBreakdownByUserId($userIds, $normalized);
        $capacities = $this->capacityByUserId($userIds);
        $writers = [];
        $teamCapacity = 0;

        foreach ($staff as $user) {
            if (! $user instanceof User) {
                continue;
            }
            $id = (int) $user->getKey();
            if ($id <= 0 || SeoOpsSystemUser::isSystemUserId($id)) {
                continue;
            }

            $name = trim((string) ($user->name ?? ''));
            $email = trim((string) ($user->email ?? ''));
            $row = $breakdown[$id] ?? ['active' => 0, 'archived' => 0, 'total' => 0];
            $total = (int) $row['total'];
            $capacity = (int) ($capacities[$id] ?? $defaultCapacity);
            $remaining = $capacity - $total;
            $teamCapacity += $capacity;

            $writers[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : ($email !== '' ? $email : '#'.$id),
                'capacity' => $capacity,
                'current' => $total,
                'active' => (int) $row['active'],
                'archived' => (int) $row['archived'],
                'remaining' => $remaining,
                'assignable' => $capacity > 0 && $remaining > 0,
            ];
        }

        return [
            'month' => ContentProjectMonthContext::toDateString($normalized),
            'month_label' => ContentProjectMonthContext::display($normalized),
            'month_display' => 'Tháng '.ContentProjectMonthContext::display($normalized),
            'default_capacity' => $defaultCapacity,
            'team_capacity' => $teamCapacity,
            'writers' => $writers,
        ];
    }

    /**
     * Display names for known users (missing rows → #id).
     *
     * @param  list<int>  $userIds
     * @return array<int, string>
     */
    public function displayNamesByUserId(array $userIds): array
    {
        $ids = $this->normalizeUserIds($userIds);
        if ($ids === []) {
            return [];
        }

        $names = [];
        foreach ($ids as $id) {
            $names[$id] = '#'.$id;
        }

        $users = User::query()->whereIn('id', $ids)->get(['id', 'name', 'email']);
        foreach ($users as $user) {
            if (! $user instanceof User) {
                continue;
            }
            $id = (int) $user->getKey();
            $label = trim((string) ($user->name ?? ''));
            if ($label === '') {
                $label = trim((string) ($user->email ?? ''));
            }
            $names[$id] = $label !== '' ? $label : '#'.$id;
        }

        return $names;
    }

    /**
     * @param  list<int|string>  $userIds
     * @return list<int>
     */
    public function normalizeUserIds(array $userIds): array
    {
        $seen = [];
        $ids = [];
        foreach ($userIds as $raw) {
            $id = (int) $raw;
            if ($id <= 0 || isset($seen[$id]) || SeoOpsSystemUser::isSystemUserId($id)) {
                continue;
            }
            $seen[$id] = true;
            $ids[] = $id;
        }

        return $ids;
    }
}
