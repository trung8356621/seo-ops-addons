<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\IdeaTakenBack;
use Omnichannel\Addons\ContentProjects\Services\AgentRun\IdeaUseGate;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;

/**
 * Multi-site content plans on existing seo_content_plans / items.
 * Legacy single-site plans stay readable. NEW and REWRITE are separate groups. Improve stays legacy.
 */
final class PlanningContentService
{
    public function __construct(
        private readonly ContentPlanCandidateService $candidates,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function list(int $ownerId, array $siteIds, ?int $filterSiteId, ?int $sessionId = null, ?string $scope = null): array
    {
        $q = SeoContentPlan::query()->whereIn('site_id', $siteIds)->orderByDesc('id')->limit(100);
        if ($filterSiteId !== null) {
            $q->where(function ($inner) use ($filterSiteId): void {
                $inner->where('site_id', $filterSiteId)
                    ->orWhereHas('items', static fn ($items) => $items->where('site_id', $filterSiteId));
            });
        }
        if ($sessionId !== null && Schema::connection('omi_seo_ai')->hasColumn('seo_content_plans', 'planning_session_id')) {
            $q->where('planning_session_id', $sessionId);
        }
        $out = [];
        foreach ($q->get() as $plan) {
            if (Schema::connection('omi_seo_ai')->hasColumn('seo_content_plans', 'owner_user_id')
                && $plan->owner_user_id
                && (int) $plan->owner_user_id !== $ownerId) {
                continue;
            }
            $presented = $this->present($plan);
            if ($scope === 'standalone' && $presented['plan_kind'] === 'child') {
                continue; // Child plans belong to their Owner-wide session, never to Kế hoạch lẻ.
            }
            if ($scope === 'child' && $presented['plan_kind'] !== 'child') {
                continue;
            }
            $out[] = $presented;
        }

        return $out;
    }

    /**
     * child: belongs to a Planning Session (planning_session_id). standalone: Planning V2 plan without session.
     * legacy: anything older; kept readable, never re-assigned to a session.
     */
    public static function planKind(SeoContentPlan $plan): string
    {
        if ($plan->planning_session_id) {
            return 'child';
        }

        return ($plan->source ?? '') === 'planning_v2' ? 'standalone' : 'legacy';
    }

    /** project_type of the Content Projects a plan is handed over to: the overview plan is monthly, any other is standalone. */
    public static function projectType(SeoContentPlan $plan): string
    {
        return self::planKind($plan) === 'child' ? SeoProject::PROJECT_TYPE_MONTHLY : SeoProject::PROJECT_TYPE_STANDALONE;
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(int $ownerId, array $allowedSiteIds, array $input, int $actorId): array
    {
        if (($input['standalone'] ?? false) === true) {
            return $this->createStandalone($ownerId, $allowedSiteIds, $input, $actorId);
        }
        $sessionId = (int) ($input['session_id'] ?? 0);
        $sessionRef = (string) ($input['session_ref'] ?? '');
        $sessionQuery = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId);
        $session = $sessionId > 0
            ? $sessionQuery->where('id', $sessionId)->first()
            : ($sessionRef !== '' ? $sessionQuery->where('session_ref', $sessionRef)->first() : null);
        if ($session === null || (string) $session->status !== 'approved') {
            throw new \InvalidArgumentException('Cần phiên tổng quan đã duyệt trước khi tạo kế hoạch nội dung.');
        }
        $group = (string) ($input['plan_group'] ?? 'new');
        if (! in_array($group, ['new', 'rewrite'], true)) {
            throw new \InvalidArgumentException('plan_group phải là new hoặc rewrite.');
        }
        $siteIds = array_values(array_intersect(array_map('intval', (array) ($input['site_ids'] ?? $allowedSiteIds)), $allowedSiteIds));
        if ($siteIds === []) {
            throw new \InvalidArgumentException('Chọn ít nhất một website trong phạm vi.');
        }
        $primary = $siteIds[0];
        $plan = SeoContentPlan::query()->create([
            'plan_ref' => 'cp_'.Str::lower(Str::ulid()->toBase32()),
            'site_id' => $primary,
            'language' => $this->candidates->lang(isset($input['data_language']) ? (string) $input['data_language'] : null),
            'status' => SeoContentPlan::STATUS_CANDIDATES,
            'source' => 'planning_v2',
            'requested_count' => (int) ($input['count'] ?? 0),
            'rewrite_percent' => $group === 'rewrite' ? 100 : 0,
            'article_scope' => (string) ($input['article_scope'] ?? SeoContentPlan::SCOPE_OUTSIDE),
            'title' => mb_substr(trim((string) ($input['title'] ?? '')), 0, 300) ?: strtoupper($group).' '.$session->period_start,
            'created_by' => $actorId,
            'owner_user_id' => $ownerId,
            'planning_session_id' => (int) $session->id,
            'planning_revision' => (int) $session->current_revision,
            'plan_group' => $group,
            'meta' => [
                'planning_v2' => true,
                'site_ids' => $siteIds,
                'period_start' => $session->period_start,
                'period_end' => $session->period_end,
            ],
        ]);

        return $this->present($plan->fresh());
    }

    /**
     * Kế hoạch lẻ: independent of any Planning Session; shares Owner capacity at execution time.
     * Not independent of Prepare: every website in the Owner scope must have finished it, whoever calls this service.
     *
     * @param  list<int>  $allowedSiteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function createStandalone(int $ownerId, array $allowedSiteIds, array $input, int $actorId): array
    {
        app(PlanningPrepareGate::class)->assertReady($ownerId, $allowedSiteIds, 'plan-create');
        $group = (string) ($input['plan_group'] ?? 'new');
        if (! in_array($group, ['new', 'rewrite'], true)) {
            throw new \InvalidArgumentException('Loại kế hoạch phải là Viết mới hoặc Viết lại.');
        }
        $siteIds = array_values(array_intersect(array_map('intval', (array) ($input['site_ids'] ?? [])), $allowedSiteIds));
        if ($siteIds === []) {
            throw new \InvalidArgumentException('Chọn ít nhất một website trong phạm vi.');
        }
        $title = mb_substr(trim((string) ($input['title'] ?? '')), 0, 300);
        if ($title === '') {
            throw new \InvalidArgumentException('Nhập tên kế hoạch.');
        }
        $plan = SeoContentPlan::query()->create([
            'plan_ref' => 'cp_'.Str::lower(Str::ulid()->toBase32()),
            'site_id' => $siteIds[0],
            'language' => $this->candidates->lang(isset($input['data_language']) ? (string) $input['data_language'] : null),
            'status' => SeoContentPlan::STATUS_CANDIDATES,
            'source' => 'planning_v2',
            'requested_count' => max(0, (int) ($input['count'] ?? 0)),
            'rewrite_percent' => $group === 'rewrite' ? 100 : 0,
            'article_scope' => (string) ($input['article_scope'] ?? SeoContentPlan::SCOPE_OUTSIDE),
            'title' => $title,
            'created_by' => $actorId,
            'owner_user_id' => $ownerId,
            'planning_session_id' => null,
            'planning_revision' => null,
            'plan_group' => $group,
            'meta' => ['planning_v2' => true, 'standalone' => true, 'site_ids' => $siteIds],
        ]);

        return $this->present($plan->fresh());
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public function addItems(int $ownerId, string $planRef, array $allowedSiteIds, array $items, int $actorId): array
    {
        $plan = $this->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $added = 0;
        $rejected = [];
        $liveKeywords = [];
        foreach ($items as $item) {
            $siteId = (int) ($item['site_id'] ?? 0);
            if (! in_array($siteId, $allowedSiteIds, true)) {
                $rejected[] = ['reason' => 'wrong_site', 'item' => $item];
                continue;
            }
            $kind = (string) ($item['kind'] ?? $plan->plan_group ?? 'new');
            if (! in_array($kind, [SeoContentPlanItem::KIND_NEW, SeoContentPlanItem::KIND_REWRITE], true)) {
                $rejected[] = ['reason' => 'improve_kept_legacy', 'item' => $item];
                continue;
            }
            $objectType = (string) ($item['object_type'] ?? ($kind === 'rewrite' ? 'article' : 'keyword'));
            $objectId = (int) ($item['object_id'] ?? 0);
            if ($objectId <= 0) {
                $rejected[] = ['reason' => 'missing_object', 'item' => $item];
                continue;
            }
            $block = $this->duplicateReason($ownerId, $siteId, $objectType, $objectId, (int) $plan->id);
            if ($block === null && $kind === SeoContentPlanItem::KIND_NEW && $objectType === 'keyword') {
                // Same rule as Web Assign and the hand-over: a keyword with an open new-article task is taken.
                $liveKeywords[$siteId] ??= app(ContentProjectKeywordGuard::class)->liveTasks($siteId);
                $phrase = (string) DB::connection('omi_seo_ai')->table('keywords')->where('id', $objectId)->value('phrase');
                $block = isset($liveKeywords[$siteId][ContentProjectKeywordGuard::key($phrase)]) ? 'open_task' : null;
            }
            if ($block !== null) {
                $rejected[] = ['reason' => $block, 'item' => $item];
                continue;
            }
            $key = SeoContentPlanItem::reservationKey($siteId, $objectType, $objectId);
            $from = [$item['evidence']['idea_cluster_ref'] ?? null, $item['original']['cluster_ref'] ?? null];
            try {
                app(IdeaUseGate::class)->use($from, static fn () => SeoContentPlanItem::query()->create([
                    'plan_id' => $plan->id,
                    'site_id' => $siteId,
                    'kind' => $kind,
                    'object_type' => $objectType,
                    'object_id' => $objectId,
                    'reservation_key' => $key,
                    'state' => SeoContentPlanItem::STATE_CANDIDATE,
                    'original' => $item['original'] ?? $item,
                    // The Prepare of an Idea is written by the server only (ContentPlanService::saveIdeas).
                    'proposal' => is_array($item['proposal'] ?? null) ? array_diff_key($item['proposal'], [PlanItemContext::PREPARE => true]) : null,
                    'instruction' => $item['brief'] ?? null,
                    'evidence' => $item['evidence'] ?? null,
                    'required_links' => $item['required_links'] ?? null,
                ]));
                $added++;
                $this->bumpReserved($plan, $siteId, $kind, 1);
            } catch (IdeaTakenBack $e) {
                $rejected[] = ['reason' => 'idea_taken_back', 'message' => $e->getMessage(), 'item' => $item];
            } catch (\Throwable $e) {
                $rejected[] = ['reason' => 'reservation_conflict', 'message' => $e->getMessage(), 'item' => $item];
            }
        }

        return ['plan' => $this->present($plan->fresh()), 'added' => $added, 'rejected' => $rejected];
    }

    public function approveItem(int $ownerId, string $planRef, array $allowedSiteIds, string $itemRef, int $actorId): array
    {
        $plan = $this->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $item = $this->findItem($plan, $itemRef);
        $why = $this->approvalBlock($plan, $item);
        if ($why !== null) {
            throw new \InvalidArgumentException($why);
        }
        $this->markApproved($item, $actorId);

        return $this->present($plan->fresh());
    }

    /**
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function candidates(int $ownerId, string $planRef, array $allowedSiteIds, string $query = ''): array
    {
        $plan = $this->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $siteIds = array_values(array_map('intval', (array) (($plan->meta['site_ids'] ?? null) ?: $allowedSiteIds)));
        $siteIds = array_values(array_intersect($siteIds, $allowedSiteIds));
        $group = (string) ($plan->plan_group ?? 'new');
        $items = [];
        $errors = [];
        foreach ($siteIds as $siteId) {
            try {
                $rows = $group === 'rewrite'
                    ? $this->candidates->rewriteCandidates($siteId, $plan->language, (string) ($plan->article_scope ?: SeoContentPlan::SCOPE_OUTSIDE), 40)
                    : $this->candidates->newCandidates($siteId, $plan->language, 40);
                foreach ($rows as $row) {
                    $row['site_id'] = $siteId;
                    $items[] = $row;
                }
            } catch (\Throwable $e) {
                $errors[] = ['site_id' => $siteId, 'error' => $e->getMessage()];
            }
        }
        $query = mb_strtolower(trim($query));
        if ($query !== '') {
            $items = array_values(array_filter($items, static function (array $row) use ($query): bool {
                $hay = mb_strtolower((string) ($row['phrase'] ?? $row['title'] ?? ''));

                return str_contains($hay, $query);
            }));
        }
        $quota = $this->quotaShortage($plan);

        return ['plan_ref' => $plan->plan_ref, 'group' => $group, 'items' => $items, 'errors' => $errors, 'quota' => $quota];
    }

    /**
     * One pass over the plan. An unknown reference refuses the whole call (nothing approved); an item that cannot be
     * approved any more (excluded, quarantined, already handed over) is skipped and reported.
     *
     * @param  list<int>  $allowedSiteIds
     * @param  list<string>  $itemRefs
     * @param  int|null  $onlySite  the website the caller is looking at: items of another website are unknown
     * @return array<string, mixed>
     */
    public function approveBulk(int $ownerId, string $planRef, array $allowedSiteIds, array $itemRefs, int $actorId, ?int $onlySite = null): array
    {
        $plan = $this->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $byRef = [];
        foreach ($plan->items()->orderBy('id')->get() as $item) {
            if ($onlySite !== null && (int) $item->site_id !== $onlySite) {
                continue;
            }
            $byRef[$item->ref()] ??= $item;
            $byRef[(string) $item->id] = $item;
        }
        $targets = [];
        foreach (array_unique(array_map('strval', $itemRefs)) as $ref) {
            if (! isset($byRef[$ref])) {
                throw new \InvalidArgumentException('Không tìm thấy Plan Item.');
            }
            $targets[$ref] = $byRef[$ref];
        }
        $approved = 0;
        $skipped = [];
        DB::connection('omi_seo_ai')->transaction(function () use ($targets, $plan, $actorId, &$approved, &$skipped): void {
            foreach ($targets as $ref => $item) {
                $why = $this->approvalBlock($plan, $item);
                if ($why !== null) {
                    $skipped[] = ['ref' => (string) $ref, 'reason' => $why];
                    continue;
                }
                $this->markApproved($item, $actorId);
                $approved++;
            }
        });

        return ['approved' => $approved, 'skipped' => $skipped, 'plan' => $this->present($plan->fresh())];
    }

    private function markApproved(SeoContentPlanItem $item, int $actorId): void
    {
        $item->forceFill(['state' => SeoContentPlanItem::STATE_IDEA, 'approved_at' => now(), 'approved_by' => $actorId])->save();
    }

    /** Why an item cannot be approved; null when it can. */
    private function approvalBlock(SeoContentPlan $plan, SeoContentPlanItem $item): ?string
    {
        if ($plan->status === SeoContentPlan::STATUS_CANCELLED) {
            return 'Kế hoạch đã hủy, chỉ xem.';
        }

        return match ((string) $item->state) {
            SeoContentPlanItem::STATE_EXCLUDED => 'Bài đã bị loại. Đưa lại trước khi duyệt.',
            SeoContentPlanItem::STATE_QUARANTINED => 'Bài đang cách ly.',
            SeoContentPlanItem::STATE_TRANSFERRED => 'Bài đã chuyển sang Content Project.',
            default => $item->task_id ? 'Bài đã chuyển sang Content Project.' : null,
        };
    }

    /** @param list<int> $allowedSiteIds */
    public function removeItem(int $ownerId, string $planRef, array $allowedSiteIds, string $itemRef): array
    {
        $plan = $this->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $item = $this->findItem($plan, $itemRef);
        if ($item->task_id) {
            throw new \InvalidArgumentException('Item đã giao không xóa khỏi plan.');
        }
        $siteId = (int) $item->site_id;
        $kind = (string) $item->kind;
        $item->delete();
        $this->bumpReserved($plan, $siteId, $kind, -1);

        return $this->present($plan->fresh());
    }

    /** @return array<string, mixed> */
    public function quotaShortage(SeoContentPlan $plan): array
    {
        if (! $plan->planning_session_id) {
            return ['available' => false, 'rows' => []];
        }
        $rows = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
            ->where('session_id', $plan->planning_session_id)
            ->get();
        $out = [];
        foreach ($rows as $row) {
            $used = (int) $row->reserved + (int) $row->assigned + (int) $row->completed;
            $short = max(0, (int) $row->target - $used);
            $out[] = [
                'site_id' => (int) $row->site_id,
                'month' => $row->month,
                'kind' => $row->kind,
                'target' => (int) $row->target,
                'used' => $used,
                'shortage' => $short,
            ];
        }

        return ['available' => true, 'rows' => $out, 'short' => array_values(array_filter($out, static fn (array $r): bool => $r['shortage'] > 0))];
    }

    public function saveProposal(int $ownerId, string $planRef, array $allowedSiteIds, string $itemRef, array $proposal): array
    {
        $plan = $this->requirePlan($ownerId, $planRef, $allowedSiteIds);
        $item = $this->findItem($plan, $itemRef);
        $kept = array_flip([...PlanItemContentType::PROPOSAL_KEYS, PlanItemContext::PREPARE]);
        $item->forceFill([
            // The content type is chosen in the Idea editor, where its data is checked. The Prepare of the Idea is the server's.
            'proposal' => array_intersect_key($item->proposal ?? [], $kept) + array_diff_key($proposal, $kept),
            'state' => $item->state === SeoContentPlanItem::STATE_CANDIDATE ? SeoContentPlanItem::STATE_IDEA : $item->state,
        ])->save();

        return $this->present($plan->fresh());
    }

    public function present(SeoContentPlan $plan): array
    {
        $items = $plan->items()->orderBy('id')->get()->map(function (SeoContentPlanItem $item): array {
            return [
                'id' => (int) $item->id,
                'ref' => $item->ref(),
                'site_id' => (int) $item->site_id,
                'kind' => $item->kind,
                'object_type' => $item->object_type,
                'object_id' => (int) $item->object_id,
                'state' => $item->state,
                'proposal' => $item->proposal,
                'original' => $item->original,
                'brief' => $item->instruction,
                'evidence' => $item->evidence ?? null,
                'required_links' => $item->required_links ?? $item->embed_links,
                'embed_links' => $item->embed_links,
                'task_id' => $item->task_id,
                'approved_at' => $item->approved_at ?? null,
                'urgency' => $item->urgency,
                'regen_count' => (int) ($item->regen_count ?? 0),
                'reservation_key' => $item->reservation_key,
            ];
        })->all();
        $groups = ['new' => [], 'rewrite' => [], 'legacy_improve' => []];
        foreach ($items as $item) {
            if ($item['kind'] === 'new') {
                $groups['new'][] = $item;
            } elseif ($item['kind'] === 'rewrite') {
                $groups['rewrite'][] = $item;
            } else {
                $groups['legacy_improve'][] = $item;
            }
        }

        return [
            'plan_ref' => $plan->plan_ref,
            'id' => (int) $plan->id,
            'site_id' => (int) $plan->site_id,
            'title' => $plan->title,
            'status' => $plan->status,
            'source' => $plan->source,
            'plan_group' => $plan->plan_group ?? null,
            'planning_session_id' => $plan->planning_session_id ?? null,
            'planning_revision' => $plan->planning_revision ?? null,
            'plan_kind' => self::planKind($plan),
            'created_at' => $plan->created_at?->toIso8601String(),
            'completed_at' => $plan->completed_at?->toIso8601String(),
            'cancelled_at' => $plan->cancelled_at?->toIso8601String(),
            'data_language' => $plan->language ?? 'all',
            'legacy' => ($plan->source ?? '') !== 'planning_v2',
            'items' => $items,
            'groups' => $groups,
            'meta' => $plan->meta,
        ];
    }

    /**
     * One plan with the topic cluster and content type of every item, for the plan detail screen (same clusters as the staff plan).
     *
     * @param  list<int>  $allowedSiteIds
     * @return array<string, mixed>
     */
    public function detail(int $ownerId, string $planRef, array $allowedSiteIds): array
    {
        $out = $this->present($this->requirePlan($ownerId, $planRef, $allowedSiteIds));
        $labels = app(PlanningWorkBreakdownService::class)->clusterLabels($out['items']);
        $types = app(PlanItemContentType::class)->forItems(SeoContentPlanItem::query()->where('plan_id', $out['id'])->get(['id', 'site_id', 'object_type', 'object_id', 'proposal']));
        foreach ($out['items'] as $i => $item) {
            $out['items'][$i] += ($labels[$item['id']] ?? ['cluster' => null, 'cluster_source' => 'none']) + ($types[$item['id']] ?? []);
        }
        $handed = $this->handedTo(array_values(array_filter(array_map(static fn (array $i): int => (int) ($i['task_id'] ?? 0), $out['items']))));
        foreach ($out['items'] as $i => $item) {
            $out['items'][$i]['handed_to'] = $handed[(int) ($item['task_id'] ?? 0)] ?? null;
        }

        return $out;
    }

    /**
     * Who has the task of a handed-over article now: the employee of the Content Project the task is in, also after it
     * was moved to another project there.
     *
     * @param  list<int>  $taskIds
     * @return array<int, array{staff_id: int, staff_name: string|null, project_id: int, project_name: string}>
     */
    private function handedTo(array $taskIds): array
    {
        if ($taskIds === [] || ! Schema::connection('omi_seo_ai')->hasTable('seo_projects')) {
            return [];
        }
        $tasks = SeoProjectTask::query()->whereIn('id', $taskIds)->pluck('project_id', 'id');
        $projects = DB::connection('omi_seo_ai')->table('seo_projects')->whereIn('id', $tasks->filter()->unique()->values()->all())->get(['id', 'name', 'user_id'])->keyBy('id');
        $names = \App\Models\User::query()->whereIn('id', $projects->pluck('user_id')->filter()->unique()->values()->all())->get(['id', 'name', 'email'])
            ->mapWithKeys(static fn ($u): array => [(int) $u->id => trim((string) $u->name) !== '' ? (string) $u->name : (string) $u->email]);
        $out = [];
        foreach ($tasks as $taskId => $projectId) {
            $project = $projects->get((int) $projectId);
            if ($project !== null) {
                $out[(int) $taskId] = ['staff_id' => (int) $project->user_id, 'staff_name' => $names->get((int) $project->user_id), 'project_id' => (int) $project->id, 'project_name' => (string) $project->name];
            }
        }

        return $out;
    }

    /** @param list<int> $allowedSiteIds */
    public function requirePlan(int $ownerId, string $planRef, array $allowedSiteIds): SeoContentPlan
    {
        $plan = SeoContentPlan::query()->where('plan_ref', $planRef)->first();
        if (! $plan instanceof SeoContentPlan) {
            throw new \InvalidArgumentException('Không tìm thấy kế hoạch nội dung.');
        }
        if (! in_array((int) $plan->site_id, $allowedSiteIds, true)
            && ! $plan->items()->whereIn('site_id', $allowedSiteIds)->exists()) {
            throw new \InvalidArgumentException('Kế hoạch ngoài phạm vi website.');
        }
        if (Schema::connection('omi_seo_ai')->hasColumn('seo_content_plans', 'owner_user_id')
            && $plan->owner_user_id
            && (int) $plan->owner_user_id !== $ownerId) {
            throw new \InvalidArgumentException('Kế hoạch thuộc Owner khác.');
        }

        return $plan;
    }

    private function findItem(SeoContentPlan $plan, string $itemRef): SeoContentPlanItem
    {
        $item = $plan->items()->get()->first(static fn (SeoContentPlanItem $i): bool => $i->ref() === $itemRef || (string) $i->id === $itemRef);
        if (! $item instanceof SeoContentPlanItem) {
            throw new \InvalidArgumentException('Không tìm thấy Plan Item.');
        }

        return $item;
    }

    private function duplicateReason(int $ownerId, int $siteId, string $objectType, int $objectId, int $planId): ?string
    {
        unset($ownerId);
        if ($objectType === 'keyword') {
            try {
                $outdated = $this->outdatedKeywordIds($siteId);
                if (in_array($objectId, $outdated, true)) {
                    return 'outdated';
                }
            } catch (\Throwable $e) {
                throw new \RuntimeException('Không kiểm tra được từ khóa outdated: '.$e->getMessage());
            }
        }
        if (Schema::connection('omi_seo_ai')->hasTable('seo_content_quarantines')
            && DB::connection('omi_seo_ai')->table('seo_content_quarantines')
                ->where('site_id', $siteId)->where('object_type', $objectType)->where('object_id', $objectId)->exists()) {
            return 'quarantined';
        }
        $reserved = SeoContentPlanItem::query()
            ->where('reservation_key', SeoContentPlanItem::reservationKey($siteId, $objectType, $objectId))
            ->where('plan_id', '!=', $planId)
            ->exists();
        if ($reserved) {
            return 'reserved_other_plan';
        }
        if (Schema::connection('omi_seo_ai')->hasTable('seo_project_tasks')) {
            $open = DB::connection('omi_seo_ai')->table('seo_project_tasks as t')
                ->join('seo_projects as p', 'p.id', '=', 't.project_id')
                ->where('t.site_id', $siteId)
                ->whereNull('t.archived_at')
                ->whereNotIn('t.status', ['cancelled', 'completed'])
                ->where('p.status', '!=', 'draft');
            if ($objectType === 'article') {
                $open->where('t.article_id', $objectId);
            }
            if ($objectType === 'article' && $open->exists()) {
                return 'open_task';
            }
        }

        return null;
    }

    /** @return list<int> */
    private function outdatedKeywordIds(int $siteId): array
    {
        $scope = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class);
        if (method_exists($scope, 'outdatedKeywordIds')) {
            return $scope->outdatedKeywordIds($siteId);
        }
        if (! class_exists(\Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService::class)
            || ! \Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService::ready()) {
            return [];
        }

        return DB::connection('omi_seo_ai')->table('seo_object_assessments')
            ->where('site_id', $siteId)
            ->where('object_type', 'keyword')
            ->where('field', 'system_tags')
            ->whereNull('superseded_at')
            ->where('value', 'like', '%OUTDATED%')
            ->pluck('object_id')
            ->map(static fn ($v): int => (int) $v)
            ->unique()
            ->values()
            ->all();
    }

    private function bumpReserved(SeoContentPlan $plan, int $siteId, string $kind, int $delta): void
    {
        if (! $plan->planning_session_id) {
            return;
        }
        $month = substr((string) (($plan->meta['period_start'] ?? now()->format('Y-m'))), 0, 7);
        $row = DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')
            ->where('session_id', $plan->planning_session_id)
            ->where('site_id', $siteId)
            ->where('kind', $kind)
            ->where('month', $month)
            ->first();
        if ($row) {
            DB::connection('omi_seo_ai')->table('seo_planning_quota_ledger')->where('id', $row->id)->update([
                'reserved' => max(0, (int) $row->reserved + $delta),
                'updated_at' => now(),
            ]);
        }
    }
}
