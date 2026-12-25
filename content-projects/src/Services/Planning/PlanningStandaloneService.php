<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;

/**
 * Single plans (Kế hoạch lẻ) as the overview plan sees them: a separate list, never part of its target or progress,
 * only compared with it so that one search is not written twice and staff are not booked twice. Read only.
 */
final class PlanningStandaloneService
{
    private const LIST_LIMIT = 50;

    private const DUPLICATE_LIMIT = 50;

    /**
     * @param  list<int>  $siteIds
     * @param  list<SeoContentPlan>  $overviewPlans current child plans of the session
     * @param  int|null  $free articles staff can still take this month after what the overview plan holds; null = unknown
     * @return array<string, mixed>
     */
    public function compare(int $ownerId, array $siteIds, array $overviewPlans, ?int $free): array
    {
        $plans = $this->activePlans($ownerId, $siteIds);
        $items = $this->liveItems($plans->pluck('id')->all(), $siteIds)->groupBy('plan_id');
        $rows = [];
        $waiting = 0;
        foreach ($plans as $plan) {
            $own = $items->get($plan->id, collect());
            $open = $own->filter(static fn (SeoContentPlanItem $i): bool => ! $i->task_id)->count();
            $waiting += $open;
            $rows[] = [
                'plan_ref' => (string) $plan->plan_ref,
                'title' => $plan->title,
                'status' => (string) $plan->status,
                'site_ids' => $own->pluck('site_id')->map(static fn ($id): int => (int) $id)->unique()->values()->all() ?: [(int) $plan->site_id],
                'items' => $own->count(),
                'handed_over' => $own->count() - $open,
                'waiting' => $open,
            ];
        }
        $duplicates = $this->duplicates($items->flatten(1), $plans, $overviewPlans, $siteIds);

        return [
            'available' => true,
            'total' => count($rows),
            'plans' => array_slice($rows, 0, self::LIST_LIMIT),
            'waiting' => $waiting,
            'capacity' => ['free' => $free, 'over' => $free === null ? null : max(0, $waiting - $free)],
            'duplicate_count' => count($duplicates),
            'duplicates' => array_slice($duplicates, 0, self::DUPLICATE_LIMIT),
        ];
    }

    /**
     * Searches the single plans of a website already hold: new child plans of the overview skip them.
     *
     * @return array<string, true> intent key => true
     */
    public function heldIntents(int $ownerId, int $siteId): array
    {
        $held = [];
        foreach ($this->liveItems($this->activePlans($ownerId, [$siteId])->pluck('id')->all(), [$siteId]) as $item) {
            $key = self::intent($item);
            if ($key !== '') {
                $held[$key] = true;
            }
        }

        return $held;
    }

    /**
     * @param  list<int>  $siteIds
     * @return Collection<int, SeoContentPlan>
     */
    private function activePlans(int $ownerId, array $siteIds): Collection
    {
        $seo = Schema::connection('omi_seo_ai');
        $q = SeoContentPlan::query()->whereIn('status', SeoContentPlan::ACTIVE_STATUSES)->orderByDesc('id')
            ->where(static fn ($w) => $w->whereIn('site_id', $siteIds)->orWhereHas('items', static fn ($i) => $i->whereIn('site_id', $siteIds)));
        if ($seo->hasColumn('seo_content_plans', 'planning_session_id')) {
            $q->whereNull('planning_session_id');
        }
        if ($seo->hasColumn('seo_content_plans', 'owner_user_id')) {
            $q->where(static fn ($w) => $w->whereNull('owner_user_id')->orWhereIn('owner_user_id', [0, $ownerId]));
        }

        return $q->get();
    }

    /**
     * @param  list<int>  $planIds
     * @param  list<int>  $siteIds
     * @return Collection<int, SeoContentPlanItem>
     */
    private function liveItems(array $planIds, array $siteIds): Collection
    {
        if ($planIds === []) {
            return collect();
        }

        return SeoContentPlanItem::query()->whereIn('plan_id', $planIds)->whereIn('site_id', $siteIds)
            ->whereNotIn('state', [SeoContentPlanItem::STATE_EXCLUDED, SeoContentPlanItem::STATE_QUARANTINED])
            ->orderBy('id')
            ->get(['id', 'plan_id', 'site_id', 'kind', 'object_type', 'object_id', 'state', 'task_id', 'original', 'proposal'])
            ->toBase();
    }

    /**
     * Same website and same search in a single plan and in the overview plan.
     *
     * @param  Collection<int, SeoContentPlanItem>  $items
     * @param  Collection<int, SeoContentPlan>  $plans
     * @param  list<SeoContentPlan>  $overviewPlans
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    private function duplicates(Collection $items, Collection $plans, array $overviewPlans, array $siteIds): array
    {
        if ($items->isEmpty() || $overviewPlans === []) {
            return [];
        }
        $overview = [];
        foreach ($this->liveItems(array_map(static fn (SeoContentPlan $p): int => (int) $p->id, $overviewPlans), $siteIds) as $item) {
            $key = self::intent($item);
            if ($key !== '') {
                $overview[(int) $item->site_id.'|'.$key] ??= $item;
            }
        }
        $titles = $plans->pluck('title', 'id');
        $out = [];
        foreach ($items as $item) {
            $match = $overview[(int) $item->site_id.'|'.self::intent($item)] ?? null;
            if ($match !== null) {
                $out[] = [
                    'site_id' => (int) $item->site_id,
                    'plan_title' => $titles[$item->plan_id] ?? null,
                    'standalone' => self::text($item),
                    'overview' => self::text($match),
                ];
            }
        }

        return $out;
    }

    private static function intent(SeoContentPlanItem $item): string
    {
        return PlanningCandidatePoolService::intentKey(self::text($item));
    }

    private static function text(SeoContentPlanItem $item): string
    {
        foreach ([$item->proposal['primary_keyword'] ?? null, $item->original['phrase'] ?? null, $item->original['focus_keyword'] ?? null, $item->proposal['title'] ?? null, $item->original['title'] ?? null] as $text) {
            if (is_string($text) && trim($text) !== '') {
                return trim($text);
            }
        }

        return '';
    }
}
