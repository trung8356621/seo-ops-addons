<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanPublisher;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\InternalLinkTargetService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContext;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskUniqueWriter;
use Omnichannel\Addons\ContentProjects\Services\WriterMonthlyCapacityGate;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectExecutionLimits;

/**
 * Direct execution: Plan Item → execution Content Project. Never creates Shared Draft or Private Draft.
 * Does not call AddContentProjectItemsHandler (missing cap/metadata) or ContentPlanPublisher (draft then split).
 */
final class PlanningExecutionService
{
    public function __construct(
        private readonly PlanningContentService $plans,
        private readonly PlanningCapacityService $capacity,
        private readonly WriterMonthlyCapacityGate $gate,
        private readonly SeoProjectTaskUniqueWriter $writer,
        private readonly PlanItemContext $context,
    ) {}

    /**
     * @param  list<int>  $allowedSiteIds
     * @param  list<int>  $writerIds
     * @param  list<string>|null  $itemRefs
     * @return array<string, mixed>
     */
    public function preview(int $ownerId, string $planRef, array $allowedSiteIds, string $month, array $writerIds, ?array $itemRefs = null): array
    {
        $plan = $this->plans->requirePlan($ownerId, $planRef, $allowedSiteIds);
        [$items, $refused] = $this->eligibleItems($plan, $allowedSiteIds, $itemRefs);
        $snap = $this->capacity->snapshot($ownerId, $month, $writerIds);
        $this->capacity->assertUsageAvailable($snap);
        $remaining = [];
        foreach ($snap['writers'] as $writer) {
            if (($writer['counted'] ?? false) === true) {
                $remaining[(int) $writer['id']] = (int) $writer['remaining'];
            }
        }
        // Only eligible staff of this Owner (existing Project/Employee mapping), never an arbitrary user id.
        $eligible = $this->capacity->writerIdsForOwner($ownerId);
        $writerIds = array_values(array_filter($writerIds, static fn (int $id): bool => isset($remaining[$id]) && in_array($id, $eligible, true)));
        $scope = [];
        sort($writerIds);
        $seed = crc32($plan->plan_ref.'|'.$month.'|'.implode(',', $writerIds));
        $assigned = [];
        $rejected = $refused;
        $packLoad = [];
        $writerIndex = 0;
        foreach ($items as $item) {
            if ($writerIds === []) {
                $rejected[] = $this->reject($item, 'no_writer_capacity');
                continue;
            }
            $placed = false;
            for ($i = 0; $i < count($writerIds); $i++) {
                $wid = $writerIds[($writerIndex + $i + ($seed % count($writerIds))) % count($writerIds)];
                if (($remaining[$wid] ?? 0) <= 0) {
                    continue;
                }
                $scopeKey = $wid.'|'.(int) $item->site_id;
                $scope[$scopeKey] ??= $this->capacity->staffRefusal($ownerId, $wid, (int) $item->site_id, $eligible);
                if ($scope[$scopeKey] !== null) {
                    continue;
                }
                $packKey = $wid.'|'.$month;
                $packLoad[$packKey] = ($packLoad[$packKey] ?? 0) + 1;
                $remaining[$wid]--;
                $assigned[] = [
                    'item_id' => (int) $item->id,
                    'ref' => $item->ref(),
                    'site_id' => (int) $item->site_id,
                    'kind' => $item->kind,
                    'writer_id' => $wid,
                    'month' => $month,
                    'title' => $item->proposal['title'] ?? ($item->original['title'] ?? $item->ref()),
                ];
                $placed = true;
                $writerIndex++;
                break;
            }
            if (! $placed) {
                $outOfScope = $writerIds !== [] && array_filter($writerIds, fn (int $w): bool => ($scope[$w.'|'.(int) $item->site_id] ?? null) === null) === [];
                $rejected[] = $this->reject($item, $outOfScope ? 'writer_out_of_scope' : 'capacity_exhausted');
            }
        }

        $hash = $this->hashPreview($plan, $month, $writerIds, $assigned, $rejected);

        return [
            'plan_ref' => $plan->plan_ref,
            'month' => $month,
            'writer_ids' => $writerIds,
            'assigned' => $assigned,
            'rejected' => $rejected,
            'capacity' => $snap,
            'pack_limit' => ContentProjectExecutionLimits::MAX_EXECUTION_PROJECT_ITEMS,
            'preview_hash' => $hash,
            'creates_draft' => false,
            'publishes_wordpress' => false,
        ];
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function confirm(int $ownerId, string $planRef, array $allowedSiteIds, string $month, array $writerIds, string $previewHash, int $actorId, ?array $itemRefs = null): array
    {
        $plan = $this->plans->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $created = [];
        $projects = [];
        $replayed = null;

        $result = DB::connection('omi_seo_ai')->transaction(function () use ($ownerId, $planRef, $allowedSiteIds, $month, $writerIds, $previewHash, $actorId, $itemRefs, $plan, &$created, &$projects, &$replayed): array {
            $lock = DB::connection('omi_seo_ai')->table('seo_planning_execution_confirms')->where('confirm_hash', $previewHash)->lockForUpdate()->first();
            if ($lock !== null) {
                $replayed = json_decode((string) $lock->result, true) ?: ['replayed' => true];
                $replayed['replayed'] = true;

                return $replayed;
            }
            SeoContentPlan::query()->where('id', $plan->id)->lockForUpdate()->first();
            $preview = $this->preview($ownerId, $planRef, $allowedSiteIds, $month, $writerIds, $itemRefs);
            if (! hash_equals($preview['preview_hash'], $previewHash)) {
                throw new \RuntimeException('STALE_PREVIEW: Preview đã cũ. Làm mới trước khi giao bài.');
            }
            $buckets = [];
            foreach ($preview['assigned'] as $row) {
                $buckets[(int) $row['writer_id']][] = $row;
            }
            foreach ($buckets as $writerId => $rows) {
                try {
                    $gate = $this->gate->assertCanAccept((int) $writerId, $month.'-01', count($rows));
                } catch (\Throwable $e) {
                    throw new \RuntimeException('CAPACITY_UNAVAILABLE: Không xác định được năng lực Writer '.$writerId.'.');
                }
                if (($gate['ok'] ?? false) !== true) {
                    throw new \RuntimeException('CAPACITY: Writer '.$writerId.' không còn đủ chỗ.');
                }
                foreach (array_chunk($rows, ContentProjectExecutionLimits::MAX_EXECUTION_PROJECT_ITEMS) as $chunk) {
                    $project = $this->openExecutionProject((int) $writerId, $month, count($chunk), $actorId, PlanningContentService::projectType($plan));
                    $projects[] = (int) $project->id;
                    foreach ($chunk as $row) {
                        $created[] = $this->assignItem($plan, $project, $row, $month, $actorId, $previewHash);
                    }
                    $project->forceFill(['total_tasks' => $project->tasks()->count()])->save();
                }
            }
            $plan->forceFill(['status' => SeoContentPlan::STATUS_PUBLISHING])->save();
            $this->releaseFinishedStandalone($plan);
            $payload = [
                'plan_ref' => $plan->plan_ref,
                'created' => $created,
                'project_ids' => array_values(array_unique($projects)),
                'rejected' => $preview['rejected'],
                'confirm_hash' => $previewHash,
                'creates_draft' => false,
                'draft_projects' => SeoProject::query()->where('status', SeoProject::STATUS_DRAFT)->whereIn('id', $projects ?: [0])->count(),
            ];
            DB::connection('omi_seo_ai')->table('seo_planning_execution_confirms')->insert([
                'confirm_hash' => $previewHash,
                'owner_user_id' => $ownerId,
                'plan_id' => $plan->id,
                'result' => json_encode($payload),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $payload;
        });

        return $result;
    }

    /**
     * A standalone plan without an item left to hand over holds nothing back: the live tasks keep their keywords and
     * pages. A month plan keeps its holds until its period is over (PlanningSessionService).
     */
    private function releaseFinishedStandalone(SeoContentPlan $plan): void
    {
        $open = [SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_FAILED];
        if (! $plan->planning_session_id && ! $plan->items()->whereNull('task_id')->whereIn('state', $open)->exists()) {
            $plan->items()->whereNotNull('task_id')->update(['reservation_key' => null]);
        }
    }

    /**
     * Cancel an unstarted execution project created by Planning V2 and return items to the plan.
     *
     * @return array<string, mixed>
     */
    public function cancelUnstartedProject(int $ownerId, int $projectId, array $allowedSiteIds): array
    {
        $project = SeoProject::query()->find($projectId);
        if (! $project instanceof SeoProject) {
            throw new \InvalidArgumentException('Không tìm thấy Content Project.');
        }
        if ((string) $project->status === SeoProject::STATUS_DRAFT) {
            throw new \InvalidArgumentException('Luồng mới không dùng Draft.');
        }
        $meta = is_array($project->meta) ? $project->meta : [];
        if (($meta['planning_source'] ?? '') !== 'planning_v2') {
            throw new \InvalidArgumentException('Chỉ hủy project do Planning V2 giao trực tiếp.');
        }
        $started = $project->tasks()->whereNotIn('status', [SeoProjectTask::STATUS_PENDING, SeoProjectTask::STATUS_CANCELLED])->exists();
        if ($started || $project->archived_at) {
            throw new \InvalidArgumentException('Project đã chạy hoặc đã archive, không trả item về plan.');
        }

        $restored = [];
        DB::connection('omi_seo_ai')->transaction(function () use ($project, $ownerId, $allowedSiteIds, &$restored): void {
            $records = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')
                ->where('project_id', $project->id)
                ->where('owner_user_id', $ownerId)
                ->get();
            foreach ($records as $record) {
                if (! in_array((int) $record->site_id, $allowedSiteIds, true)) {
                    throw new \InvalidArgumentException('Task thuộc website ngoài phạm vi.');
                }
                $item = SeoContentPlanItem::query()->find($record->plan_item_id);
                if ($item instanceof SeoContentPlanItem) {
                    // A finished standalone plan let go of its holds: take them back unless another plan has them now.
                    $key = SeoContentPlanItem::reservationKey((int) $item->site_id, (string) $item->object_type, (int) $item->object_id);
                    $taken = SeoContentPlanItem::query()->where('reservation_key', $key)->whereKeyNot($item->id)->exists();
                    $item->forceFill([
                        'task_id' => null,
                        'state' => SeoContentPlanItem::STATE_IDEA,
                        'reservation_key' => $item->reservation_key ?? ($taken ? null : $key),
                    ])->save();
                    $restored[] = (int) $item->id;
                }
                if ($record->task_id) {
                    SeoProjectTask::query()->where('id', $record->task_id)->delete();
                }
                DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('id', $record->id)->update([
                    'status' => 'returned',
                    'task_id' => null,
                    'project_id' => null,
                    'updated_at' => now(),
                ]);
                $this->shiftQuota((int) $record->plan_id, (int) $record->site_id, (string) $record->kind, (string) $record->month, assigned: -1, reserved: 1);
            }
            $project->tasks()->delete();
            $project->delete();
        });

        return ['project_id' => $projectId, 'restored_item_ids' => $restored, 'depends_on_source_draft' => false];
    }

    /**
     * Why an open plan item may not become a task now, by item id (absent = it may). The server decides, whatever the
     * client shows: the Idea must be approved, and no live task may already do the same work.
     *
     * @param  iterable<SeoContentPlanItem>  $items
     * @return array<int, string> not_approved | keyword_open_task | article_open_task
     */
    public function refusals(iterable $items): array
    {
        $live = [];
        $out = [];
        $articles = [];
        foreach ($items as $item) {
            $id = (int) $item->id;
            $siteId = (int) $item->site_id;
            if ($item->kind === SeoContentPlanItem::KIND_REWRITE) {
                $articles[(int) $item->object_id][] = $id;
            } else {
                $live[$siteId] ??= app(ContentProjectKeywordGuard::class)->liveTasks($siteId);
                if (isset($live[$siteId][ContentProjectKeywordGuard::key(self::itemKeyword($item))])) {
                    $out[$id] = 'keyword_open_task';
                }
            }
            if (empty($item->approved_at)) {
                $out[$id] ??= 'not_approved';
            }
        }
        foreach (array_chunk(array_keys($articles), 500) as $chunk) {
            foreach (SeoProjectTask::query()->whereIn('article_id', $chunk)->whereNull('archived_at')
                ->where('status', '!=', SeoProjectTask::STATUS_CANCELLED)->pluck('article_id') as $articleId) {
                foreach ($articles[(int) $articleId] as $id) {
                    $out[$id] = 'article_open_task';
                }
            }
        }

        return $out;
    }

    public static function refusalLabel(string $reason): string
    {
        return match ($reason) {
            'not_approved' => 'Idea chưa được duyệt',
            'keyword_open_task' => 'Từ khóa đã có bài viết mới trên website này',
            'article_open_task' => 'Bài viết này đang được làm ở một mục khác',
            default => $reason,
        };
    }

    private static function itemKeyword(SeoContentPlanItem $item): string
    {
        $title = trim((string) (($item->proposal ?? [])['title'] ?? ($item->original ?? [])['title'] ?? $item->ref()));

        return ContentProjectKeywordGuard::keywordOf(PlanItemContext::keyword($item, $title), $title);
    }

    /**
     * @param list<int> $allowedSiteIds
     * @param list<string>|null $itemRefs
     * @return array{0: list<SeoContentPlanItem>, 1: list<array<string, mixed>>} items to assign, refused items
     */
    private function eligibleItems(SeoContentPlan $plan, array $allowedSiteIds, ?array $itemRefs): array
    {
        $items = [];
        foreach ($plan->items()->orderBy('id')->get() as $item) {
            if (! in_array((int) $item->site_id, $allowedSiteIds, true)) {
                continue;
            }
            if ($itemRefs !== null && ! in_array($item->ref(), $itemRefs, true) && ! in_array((string) $item->id, $itemRefs, true)) {
                continue;
            }
            if ($item->task_id) {
                continue;
            }
            if (! in_array($item->state, [SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_CANDIDATE], true)) {
                continue;
            }
            $items[] = $item;
        }
        $refusals = $this->refusals($items);
        $refused = [];
        foreach ($items as $i => $item) {
            if (isset($refusals[(int) $item->id])) {
                $refused[] = $this->reject($item, $refusals[(int) $item->id]);
                unset($items[$i]);
            }
        }

        return [array_values($items), $refused];
    }

    private function reject(SeoContentPlanItem $item, string $reason): array
    {
        return [
            'item_id' => (int) $item->id,
            'ref' => $item->ref(),
            'site_id' => (int) $item->site_id,
            'kind' => $item->kind,
            'reason' => $reason,
        ];
    }

    private function hashPreview(SeoContentPlan $plan, string $month, array $writerIds, array $assigned, array $rejected): string
    {
        return hash('sha256', json_encode([
            'plan' => $plan->plan_ref,
            'updated' => (string) $plan->updated_at,
            // One more after every confirm: items returned to the plan get a new hash, never the replay of the old one.
            'confirms' => DB::connection('omi_seo_ai')->table('seo_planning_execution_confirms')->where('plan_id', $plan->id)->count(),
            'month' => $month,
            'writers' => $writerIds,
            'assigned' => $assigned,
            'rejected' => $rejected,
        ]));
    }

    private function openExecutionProject(int $writerId, string $month, int $incoming, int $actorId, string $projectType = SeoProject::PROJECT_TYPE_STANDALONE): SeoProject
    {
        $monthDate = $month.'-01';
        $type = SeoProject::projectTypeAttributes($projectType);
        $existing = SeoProject::query()
            ->where('user_id', $writerId)
            ->where('month', $monthDate)
            ->where('status', SeoProject::STATUS_PENDING)
            ->whereNull('archived_at')
            ->whereNull('site_id')
            ->where($type) // monthly and standalone work never share a project
            ->orderBy('id')
            ->get();
        foreach ($existing as $project) {
            $meta = is_array($project->meta) ? $project->meta : [];
            if (($meta['planning_source'] ?? '') !== 'planning_v2') {
                continue;
            }
            $count = $project->tasks()->whereNull('archived_at')->count();
            if ($count + $incoming <= ContentProjectExecutionLimits::MAX_EXECUTION_PROJECT_ITEMS) {
                return $project;
            }
        }

        return SeoProject::query()->create([
            'name' => SeoProject::defaultNameFromMonth($monthDate),
            'site_id' => null,
            'month' => $monthDate,
            'status' => SeoProject::STATUS_PENDING,
            'kind' => SeoProject::KIND_MONTHLY,
            'user_id' => $writerId,
            'total_tasks' => 0,
            'source_draft_project_id' => null,
            'meta' => ['planning_source' => 'planning_v2', 'created_by' => $actorId],
        ] + $type);
    }

    /** @param array<string, mixed> $row */
    private function assignItem(SeoContentPlan $plan, SeoProject $project, array $row, string $month, int $actorId, string $hash): array
    {
        $item = SeoContentPlanItem::query()->find($row['item_id']);
        if (! $item instanceof SeoContentPlanItem) {
            throw new \RuntimeException('Plan item biến mất khi confirm.');
        }
        if ($item->task_id) {
            return ['item_id' => (int) $item->id, 'task_id' => (int) $item->task_id, 'replayed' => true];
        }
        $proposal = $item->proposal ?? [];
        $title = trim((string) ($proposal['title'] ?? $row['title'] ?? $item->ref()));
        $keyword = PlanItemContext::keyword($item, $title);
        $content = app(PlanItemContentType::class)->handover($item);
        $context = $this->context->forItem($item);
        $brief = ContentPlanPublisher::brief($item, $content['note']);
        $attrs = [
            'project_id' => (int) $project->id,
            'site_id' => (int) $item->site_id,
            'status' => SeoProjectTask::STATUS_PENDING,
            'type' => $item->kind === SeoContentPlanItem::KIND_REWRITE ? SeoProjectTask::TYPE_REWRITE : SeoProjectTask::TYPE_CREATE,
            'source_content' => $title !== '' ? $title : $item->ref(),
            'title' => $title,
            'keyword' => $keyword,
            'source_key' => 'planning_v2:'.$item->id,
            'target_date' => $month.'-01',
            'planning_month' => $month.'-01',
            'planning_reviewed_at' => now(),
            'planning_reviewed_by' => $actorId,
            'embed_links' => app(InternalLinkTargetService::class)->current((int) $item->site_id, $item->embed_links ?? $item->required_links, $item->object_type === 'article' ? (int) $item->object_id : 0) ?: null,
            'post_type' => $content['post_type'],
            'description' => $content['description'],
            'loai_san_pham' => $content['product_type'],
            'secondary_description' => $brief ?: null,
            'article_id' => $item->kind === SeoContentPlanItem::KIND_REWRITE ? (int) $item->object_id : null,
        ];
        if ($item->kind === SeoContentPlanItem::KIND_REWRITE) {
            $attrs = array_merge($attrs, ContentPlanPublisher::rewrite($item, $brief));
        }
        if (! Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'embed_links')) {
            unset($attrs['embed_links']);
        }
        try {
            $task = $this->writer->createOrReturnExisting($attrs, (int) $item->id);
        } catch (ValidationException $e) {
            // Taken between preview and confirm (Web or another Agent): the whole hand-over is rolled back.
            throw new \RuntimeException('ITEM_TAKEN: Không giao được '.$item->ref().' ('.$keyword.'): '.implode(' ', array_merge([], ...array_values($e->errors()))).'. Tải lại rồi giao lại.');
        }
        $origin = null;
        if (Schema::connection('omi_seo_ai')->hasTable('seo_content_project_item_origins')) {
            $origin = SeoContentProjectItemOrigin::query()->firstOrCreate(
                ['project_task_id' => $task->id],
                [
                    'project_id' => $project->id,
                    'source_type' => 'planning_v2',
                    'source_article_id' => $attrs['article_id'],
                    'reason_codes' => array_merge(['content_plan:'.$plan->plan_ref], $content['codes'], PlanItemContext::codes($context)),
                    'source_fingerprint' => hash('sha256', 'planning_v2:'.$item->id),
                    'created_at' => now(),
                ],
            );
        }
        $this->context->attribute($task, $origin, $item, $context, $month, 'planning_v2');
        $item->forceFill(['task_id' => $task->id, 'state' => SeoContentPlanItem::STATE_TRANSFERRED])->save();
        // Link Pool: the match now belongs to the real task (matched is not yet fulfilled).
        if ($item->embed_links) {
            SeoInternalLinkRequirement::query()->where('matched_plan_item_id', $item->id)
                ->where('status', SeoInternalLinkRequirement::STATUS_MATCHED)->update(['matched_task_id' => (int) $task->id]);
        }
        DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->updateOrInsert(
            ['plan_item_id' => $item->id],
            [
                'owner_user_id' => (int) ($plan->owner_user_id ?? 0),
                'plan_id' => $plan->id,
                'task_id' => $task->id,
                'project_id' => $project->id,
                'article_id' => $task->article_id,
                'site_id' => $item->site_id,
                'kind' => $item->kind,
                'month' => $month,
                'status' => 'assigned',
                'confirm_hash' => $hash,
                'updated_at' => now(),
                'created_at' => now(),
            ],
        );
        $this->shiftQuota((int) $plan->id, (int) $item->site_id, (string) $item->kind, $month, assigned: 1, reserved: -1);

        return ['item_id' => (int) $item->id, 'task_id' => (int) $task->id, 'project_id' => (int) $project->id, 'site_id' => (int) $item->site_id];
    }

    private function shiftQuota(int $planId, int $siteId, string $kind, string $month, int $assigned, int $reserved): void
    {
        $plan = SeoContentPlan::query()->find($planId);
        if (! $plan || ! $plan->planning_session_id) {
            return;
        }
        $row = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
            ->where('session_id', $plan->planning_session_id)
            ->where('site_id', $siteId)
            ->where('kind', $kind)
            ->where('month', $month)
            ->first();
        if (! $row) {
            return;
        }
        DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->where('id', $row->id)->update([
            'assigned' => max(0, (int) $row->assigned + $assigned),
            'reserved' => max(0, (int) $row->reserved + $reserved),
            'updated_at' => now(),
        ]);
    }
}
