<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Persist plan_item_id, task_id, result article_id before live article_id can disappear after archive.
 * Completed count uses archive records, not live tasks. Cancelled/unfinished items are excluded.
 */
final class PlanningArchiveService
{
    public function recordArchive(int $taskId, ?int $articleId, string $statusBefore): void
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_execution_records')) {
            return;
        }
        $row = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('task_id', $taskId)->first();
        if ($row === null) {
            return;
        }
        $completed = in_array($statusBefore, ['completed', 'reviewing'], true) && $articleId;
        DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('id', $row->id)->update([
            'article_id' => $articleId ?: $row->article_id,
            'status_before_archive' => $statusBefore,
            'status' => $completed ? 'completed' : ($statusBefore === 'cancelled' ? 'cancelled' : 'archived_incomplete'),
            'updated_at' => now(),
        ]);
        if ($completed) {
            $plan = DB::connection('omi_seo_ai')->table('seo_content_plans')->where('id', $row->plan_id)->first();
            if ($plan && $plan->planning_session_id) {
                $ledger = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
                    ->where('session_id', $plan->planning_session_id)
                    ->where('site_id', $row->site_id)
                    ->where('kind', $row->kind)
                    ->where('month', $row->month)
                    ->first();
                if ($ledger) {
                    DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->where('id', $ledger->id)->update([
                        'completed' => (int) $ledger->completed + 1,
                        'assigned' => max(0, (int) $ledger->assigned - 1),
                        'updated_at' => now(),
                    ]);
                }
            }
        }
    }

    /** @return array<string, mixed> */
    public function progress(int $ownerId, ?int $sessionId = null): array
    {
        if (! Schema::connection('omi_seo_ai')->hasTable('seo_planning_execution_records')) {
            return ['available' => false];
        }
        $q = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('owner_user_id', $ownerId);
        if ($sessionId) {
            $planIds = DB::connection('omi_seo_ai')->table('seo_content_plans')->where('planning_session_id', $sessionId)->pluck('id')->all();
            $counted = PlanningCountedPlanService::idsFor(DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $sessionId)->value('meta'));
            $q->whereIn('plan_id', array_merge($planIds, $counted));
        }
        $rows = $q->get();
        $completed = $rows->where('status', 'completed')->count();
        $assigned = $rows->whereIn('status', ['assigned', 'completed', 'archived_incomplete'])->count();
        $cancelled = $rows->where('status', 'cancelled')->count();

        return [
            'available' => true,
            'assigned_or_done' => $assigned,
            'completed' => $completed,
            'cancelled' => $cancelled,
            'completion_rate' => $assigned > 0 ? round(($completed / $assigned) * 100, 2) : 0,
            'production_progress' => ['completed' => $completed, 'open' => $rows->where('status', 'assigned')->count()],
            'seo_effect' => ['note' => 'Hiệu quả SEO tách khỏi tiến độ sản xuất; không tính ROI giả.'],
        ];
    }
}
