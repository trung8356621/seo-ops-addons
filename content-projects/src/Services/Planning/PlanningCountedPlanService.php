<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;

/**
 * Articles of a month plan that were handed over through standalone plans still belong to the target of that month.
 * The session only records which plans count: plans, Content Projects, tasks and execution records are not touched, so
 * the KPI of the employees (one execution record per article) stays what it is.
 */
final class PlanningCountedPlanService
{
    private const C = 'omi_seo_ai';

    /** @return list<int> plans whose articles count towards this month, besides the child plans of the session */
    public static function idsFor(mixed $meta, ?string $month = null): array
    {
        $meta = is_array($meta) ? $meta : (json_decode((string) $meta, true) ?: []);
        $byMonth = (array) ($meta['counted_plans'] ?? []);
        $rows = $month !== null ? (array) ($byMonth[$month] ?? []) : array_merge([], ...array_map(static fn ($r): array => (array) $r, array_values($byMonth)));

        return array_values(array_unique(array_map(static fn ($r): int => (int) ($r['plan_id'] ?? 0), $rows)));
    }

    /**
     * Without $apply only checks and reports. Running it again counts nothing twice.
     *
     * @param  list<string>  $planRefs
     * @return array<string, mixed>
     */
    public function count(string $sessionRef, string $month, array $planRefs, ?int $actorId, bool $apply = false): array
    {
        return DB::connection(self::C)->transaction(function () use ($sessionRef, $month, $planRefs, $actorId, $apply): array {
            $db = DB::connection(self::C);
            $session = $db->table('seo_planning_sessions')->where('session_ref', $sessionRef)->lockForUpdate()->first();
            if ($session === null || in_array((string) $session->status, ['cancelled', 'superseded'], true)) {
                throw new \InvalidArgumentException('Không tìm thấy phiên kế hoạch đang dùng: '.$sessionRef.'.');
            }
            $refs = array_values(array_unique($planRefs));
            $plans = $db->table('seo_content_plans')->whereIn('plan_ref', $refs)->orderBy('id')->get();
            if ($refs === [] || $plans->count() !== count($refs)) {
                throw new \InvalidArgumentException('Có kế hoạch lẻ không tồn tại.');
            }
            foreach ($plans as $plan) {
                if ((int) $plan->owner_user_id !== (int) $session->owner_user_id || $plan->planning_session_id !== null || (string) $plan->source !== 'planning_v2') {
                    throw new \InvalidArgumentException('Kế hoạch '.$plan->plan_ref.' không phải kế hoạch lẻ của cùng Owner.');
                }
            }
            foreach ($db->table('seo_planning_sessions')->where('owner_user_id', $session->owner_user_id)->where('id', '!=', $session->id)->whereNotIn('status', ['cancelled', 'superseded'])->get(['session_ref', 'meta']) as $other) {
                if (array_intersect(self::idsFor($other->meta), $plans->pluck('id')->map(static fn ($id): int => (int) $id)->all()) !== []) {
                    throw new \InvalidArgumentException('Kế hoạch lẻ đã được tính vào phiên '.$other->session_ref.'.');
                }
            }
            $revision = $db->table('seo_planning_session_revisions')->where('session_id', $session->id)->where('revision', $session->current_revision)->first();
            $target = [];
            foreach ((array) json_decode((string) ($revision->allocations ?? '[]'), true) as $row) {
                if ((string) ($row['month'] ?? '') === $month) {
                    foreach (['new', 'rewrite'] as $kind) {
                        $target[(int) $row['site_id']][$kind] = (int) ($row[$kind] ?? 0);
                    }
                }
            }
            if ($target === []) {
                throw new \InvalidArgumentException('Tháng '.$month.' không thuộc phiên kế hoạch.');
            }
            $meta = json_decode((string) $session->meta, true) ?: [];
            $before = self::idsFor($meta, $month);
            $newIds = array_values(array_diff($plans->pluck('id')->map(static fn ($id): int => (int) $id)->all(), $before));
            $own = $db->table('seo_content_plans')->where('planning_session_id', $session->id)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $counts = static function (array $ids) use ($db, $month): array {
                $out = [];
                foreach ($db->table('seo_planning_execution_records')->whereIn('plan_id', $ids)->where('month', $month)->whereIn('status', ['assigned', 'completed', 'archived_incomplete'])
                    ->selectRaw('site_id, kind, COUNT(*) AS n')->groupBy('site_id', 'kind')->get() as $r) {
                    $out[(int) $r->site_id][(string) $r->kind] = (int) $r->n;
                }

                return $out;
            };
            foreach ($counts(array_merge($own, $before, $newIds)) as $siteId => $kinds) {
                foreach ($kinds as $kind => $n) {
                    if ($n > (int) ($target[$siteId][$kind] ?? 0)) {
                        throw new \RuntimeException('Website '.$siteId.' ('.$kind.') sẽ có '.$n.' bài, nhiều hơn mục tiêu '.(int) ($target[$siteId][$kind] ?? 0).'. Không tính.');
                    }
                }
            }
            $sum = static fn (array $c): array => ['new' => array_sum(array_column($c, 'new')), 'rewrite' => array_sum(array_column($c, 'rewrite'))];
            if ($apply && $newIds !== []) {
                foreach ($newIds as $id) {
                    $meta['counted_plans'][$month][] = ['plan_id' => $id, 'at' => now()->toIso8601String(), 'by' => $actorId];
                }
                $db->table('seo_planning_sessions')->where('id', $session->id)->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }

            return [
                'session_ref' => $sessionRef,
                'month' => $month,
                'applied' => $apply,
                'plans_added' => $newIds,
                'plans_already_counted' => array_values(array_intersect($before, $plans->pluck('id')->map(static fn ($id): int => (int) $id)->all())),
                'articles_added' => $sum($counts($newIds)),
                'target' => $sum($target),
                'assigned_after' => $sum($counts(array_merge($own, $before, $newIds))),
            ];
        });
    }
}
