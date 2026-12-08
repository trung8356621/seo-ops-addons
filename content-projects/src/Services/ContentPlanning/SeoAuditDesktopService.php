<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use App\Models\Site;
use App\Models\User;
use Carbon\Carbon;
use Omnichannel\Addons\ContentProjects\Enums\ContentProjectItemAction;
use Illuminate\Support\Facades\Cache;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ArchiveProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\SplitDraftContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\UpdateContentProjectItemCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectDraftPlanningItemsReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\PlanningDraftResolver;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SeoAuditPublishMonthPreference;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SmartDraftPublishPlanner;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SplitDraftContentProjectService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SitePlanning\SitePlanningReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Statistics\UserStatisticsReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectItemActionGuard;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectMonthContext;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;

/**
 * Desktop SEO Audit menu (Manual Plan): statistics + the common SEO Audit Draft + the existing Publish.
 * It reuses the Web read models and command handlers; it does not discover candidates or generate Ideas, and it
 * never shows Agent Plan lifecycle (Agent Plans have their own Plan Draft and never enter this Draft).
 */
final class SeoAuditDesktopService
{
    public const DEFAULT_PER_PAGE = 50;

    public function __construct(
        private readonly PlanningDraftResolver $drafts,
        private readonly ContentProjectDraftPlanningItemsReadModel $draftItems,
        private readonly ContentProjectCommandBus $bus,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function overview(array $siteIds, ?int $siteId, ?string $month, User $user): array
    {
        $publishMonth = SeoAuditPublishMonthPreference::get($user);
        $month = $month !== null && preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? $month : ($publishMonth !== '' ? substr($publishMonth, 0, 7) : now()->format('Y-m'));
        $out = ['month' => $month, 'publish_month' => $publishMonth !== '' ? substr($publishMonth, 0, 7) : null];
        $out['site_planning'] = $this->guard(function () use ($siteId, $month, $siteIds): array {
            $o = app(SitePlanningReadModel::class)->overview($siteId, $month.'-01');
            $o['rows'] = array_values(array_filter($o['rows'] ?? [], static fn ($r): bool => in_array((int) ($r['site_id'] ?? 0), $siteIds, true)));

            return $o;
        });
        $out['writers'] = $this->guard(fn (): array => app(UserStatisticsReadModel::class)->build($month.'-01'));
        $out['writer_capacity'] = $this->guard(fn (): array => app(ContentProjectWriterMonthlyCapacityService::class)->writerSelectorPayload($month.'-01'));
        $draft = $this->drafts->findCanonicalSharedDraft();
        $out['draft'] = ['available' => $draft instanceof SeoProject, 'counts' => $draft instanceof SeoProject ? $this->draftItems->forProject($draft)['counts'] : ['all' => 0, 'unreviewed' => 0, 'reviewed' => 0]];

        return $out;
    }

    /**
     * Common Draft (Manual Plan), limited to the Manager's effective websites, paginated on the server.
     * Same read model and filters as the Web Draft table (domain, review tab, content type) plus the Desktop
     * provenance filter (Manual Plan / Agent Plan). Tab counts follow the Web: domain + scope (+ source), before
     * the review/type filters.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function drafts(array $siteIds, array $filters): array
    {
        $perPage = max(10, min(200, (int) ($filters['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $empty = ['rows' => [], 'counts' => ['all' => 0, 'unreviewed' => 0, 'reviewed' => 0], 'type_counts' => [],
            'source_counts' => ['manual_plan' => 0, 'agent_plan' => 0], 'page' => 1, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1,
            'unassigned' => 0, 'sites' => $this->sites($siteIds)];
        $draft = $this->drafts->findCanonicalSharedDraft();
        if (! $draft instanceof SeoProject) {
            return $empty;
        }
        $allowed = array_flip($siteIds);
        $data = $this->draftItems->forProject($draft, array_intersect_key($filters, array_flip(['domain', 'planning_month'])));
        $unassigned = 0;
        $scoped = [];
        foreach ($data['rows'] as $r) {
            $sid = (int) ($r['site_id'] ?? 0);
            if ($sid <= 0) {
                $unassigned++;

                continue;
            }
            if (isset($allowed[$sid])) {
                $r['planning_source'] = self::planningSource($r);
                $scoped[] = $r;
            }
        }
        $sourceCounts = ['manual_plan' => 0, 'agent_plan' => 0];
        foreach ($scoped as $r) {
            $sourceCounts[$r['planning_source']]++;
        }
        $source = (string) ($filters['source'] ?? '');
        if (in_array($source, ['manual_plan', 'agent_plan'], true)) {
            $scoped = array_values(array_filter($scoped, static fn (array $r): bool => $r['planning_source'] === $source));
        }
        $reviewed = count(array_filter($scoped, static fn ($r): bool => ! empty($r['planning_reviewed'])));
        $counts = ['all' => count($scoped), 'reviewed' => $reviewed, 'unreviewed' => count($scoped) - $reviewed];

        $review = (string) ($filters['review'] ?? 'all');
        if ($review === 'reviewed' || $review === 'unreviewed') {
            $want = $review === 'reviewed';
            $scoped = array_values(array_filter($scoped, static fn ($r): bool => ! empty($r['planning_reviewed']) === $want));
        }
        $typeCounts = [];
        foreach ($scoped as $r) {
            $t = (string) ($r['type'] ?? '');
            $typeCounts[$t] = ($typeCounts[$t] ?? 0) + 1;
        }
        $type = (string) ($filters['type'] ?? 'all');
        if (in_array($type, [SeoProjectTask::TYPE_REWRITE, SeoProjectTask::TYPE_IMPROVE, SeoProjectTask::TYPE_CREATE], true)) {
            $scoped = array_values(array_filter($scoped, static fn ($r): bool => (string) ($r['type'] ?? '') === $type));
        }

        $total = count($scoped);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($lastPage, (int) ($filters['page'] ?? 1)));
        $offset = ($page - 1) * $perPage;
        $rows = array_slice($scoped, $offset, $perPage);
        $taskIds = array_map(static fn ($r): int => (int) ($r['id'] ?? $r['task_id'] ?? 0), $rows);
        $embed = $taskIds === [] ? [] : SeoProjectTask::query()->whereIn('id', $taskIds)->pluck('embed_links', 'id')->all();
        foreach ($rows as $i => &$r) {
            $tid = (int) ($r['id'] ?? $r['task_id'] ?? 0);
            $r['stt'] = $offset + $i + 1;
            $r['embed_links'] = is_array($embed[$tid] ?? null) ? $embed[$tid] : [];
        }
        unset($r);

        return ['rows' => $rows, 'counts' => $counts, 'type_counts' => $typeCounts, 'source_counts' => $sourceCounts,
            'page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage,
            'unassigned' => $unassigned, 'sites' => $this->sites($siteIds)];
    }

    /**
     * Provenance (Manual Plan / Agent Plan) comes from the item origin. The read model's `source_label`
     * only knows SEO Audit / AI Suggestion / Manual, so Agent Plan items get their own label here.
     *
     * @param  array<string, mixed>  $row
     */
    public static function planningSource(array $row): string
    {
        return ($row['source_type'] ?? null) === SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN ? 'agent_plan' : 'manual_plan';
    }

    /**
     * Web Publish modal state for the Desktop (SEO Audit Smart Publish): the same services and the same
     * composition as ContentProjectSeoAuditPlanner::draftSplitUiState() — monthly limit (auto formula or the
     * Manager's override), per-domain allocation (SmartDraftPublishPlanner::planAllSites), writer workload and
     * capacity, new allocations (SplitDraftContentProjectService::preview over the exact task ids that Publish
     * will move), domain summary and the stale-preview hash.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function publishPreview(array $siteIds, array $input): array
    {
        $month = (string) ($input['month'] ?? '');
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'invalid_month', 'message' => 'Vui lòng chọn Tháng Publish trước khi Publish.']]];
        }
        $draft = $this->drafts->findCanonicalSharedDraft();
        if (! $draft instanceof SeoProject) {
            return $this->notFound();
        }

        return ['status' => 200, 'body' => $this->smartState($draft, $siteIds, $month, $this->limitOverride($input), $this->writerIdsInput($input))];
    }

    /**
     * @param  list<int>  $siteIds
     * @param  list<int>|null  $writerIds  null = Web default (every eligible writer with capacity > 0)
     * @return array<string, mixed>
     */
    private function smartState(SeoProject $draft, array $siteIds, string $month, ?int $limitOverride, ?array $writerIds): array
    {
        $planner = app(SmartDraftPublishPlanner::class);
        $splitter = app(SplitDraftContentProjectService::class);
        $monthDate = Carbon::parse($month.'-01')->startOfMonth();
        $auto = $planner->resolveAutoMonthlyLimit($month);
        $effective = $limitOverride !== null ? max(1, $limitOverride) : ($auto['valid'] ? (int) $auto['limit'] : 0);
        $isCustom = $limitOverride !== null && (! $auto['valid'] || $limitOverride !== (int) ($auto['limit'] ?? 0));
        $sites = $this->sites($siteIds);
        $reviewedPool = $splitter->currentReviewedDraftItemCount($draft, null, null);

        $selector = app(ContentProjectWriterMonthlyCapacityService::class)->writerSelectorPayload($monthDate);
        $eligibleIds = [];
        foreach ($selector['writers'] as $w) {
            if ((int) ($w['id'] ?? 0) > 0 && (int) ($w['capacity'] ?? 0) > 0) {
                $eligibleIds[] = (int) $w['id'];
            }
        }
        $wanted = $writerIds === null ? $eligibleIds : $writerIds;
        $included = [];
        foreach ($selector['writers'] as $w) {
            $id = (int) ($w['id'] ?? 0);
            if ($id > 0 && in_array($id, $wanted, true)) {
                $included[] = $id;
            }
        }

        $state = [
            'month' => $month,
            'month_label' => ContentProjectMonthContext::display($month),
            'target_month_days' => (int) $monthDate->daysInMonth,
            'auto_limit' => $auto,
            'limit' => $effective,
            'is_custom' => $isCustom,
            'reviewed_count' => $reviewedPool,
            'total_missing' => $effective > 0 ? $planner->totalMissingForSites(array_keys($sites), $month, $effective) : null,
            'smart_publish' => null,
            'writers' => [],
            'included_writer_ids' => $included,
            'domain_rows' => [],
            'domain_count' => 0,
            'domain_warning' => null,
            'selected' => 0,
            'writer_count' => count($included),
            'can_create' => false,
            'preview_hash' => '',
            'blocked_reason' => null,
        ];
        if ($effective <= 0) {
            $state['blocked_reason'] = 'Chưa xác định được hạn mức tháng (thiếu Writer hoặc Site hợp lệ).';
            $state['writers'] = $this->writerRows($selector['writers'], $included, [], []);

            return $state;
        }

        $multi = $planner->planAllSites($draft, $sites, $month, $effective);
        $taskIds = array_values(array_map('intval', $multi['task_ids']));
        $allocationByUser = [];
        $projectsByUser = [];
        $positive = false;
        if ($taskIds !== [] && $included !== []) {
            try {
                $preview = $splitter->preview($draft, SplitDraftContentProjectCommand::MODE_SELECTED, null, $taskIds, $included, $month.'-01');
                foreach ($preview['allocations'] ?? [] as $row) {
                    $uid = (int) ($row['user_id'] ?? 0);
                    if ($uid > 0) {
                        $allocationByUser[$uid] = (int) ($row['item_count'] ?? 0);
                        $projectsByUser[$uid] = (int) ($row['project_count'] ?? 0);
                        $positive = $positive || $allocationByUser[$uid] > 0;
                    }
                }
            } catch (\Throwable) {
                $allocationByUser = [];
            }
        }
        $domain = $this->domainDistribution($taskIds, $monthDate);
        $state['smart_publish'] = $multi;
        $state['writers'] = $this->writerRows($selector['writers'], $included, $allocationByUser, $projectsByUser);
        $state['domain_rows'] = $domain['rows'];
        $state['domain_count'] = $domain['domain_count'];
        $state['domain_warning'] = $domain['warning'];
        $state['selected'] = (int) $multi['total_publish'];
        $state['can_create'] = $multi['can_publish'] && $included !== [] && $positive;
        $state['preview_hash'] = self::previewHash($multi);
        if ((int) $multi['total_approved'] <= 0) {
            $state['blocked_reason'] = 'Không có bài đã duyệt để tạo dự án.';
        } elseif (! $multi['can_publish']) {
            $state['blocked_reason'] = sprintf('Tất cả site trong tháng %s đã đạt hạn mức hoặc chưa có Draft đã duyệt phù hợp.', $multi['month_label']);
        } elseif ($included === []) {
            $state['blocked_reason'] = 'Giữ ít nhất một người phụ trách.';
        }

        return $state;
    }

    /**
     * Same writer row shape and arithmetic as the Web modal (InteractsWithDraftSplit::draftSplitUiState).
     *
     * @param  list<array<string, mixed>>  $writers
     * @param  list<int>  $included
     * @param  array<int, int>  $allocationByUser
     * @param  array<int, int>  $projectsByUser
     * @return list<array<string, mixed>>
     */
    private function writerRows(array $writers, array $included, array $allocationByUser, array $projectsByUser): array
    {
        $lookup = array_fill_keys($included, true);
        $rows = [];
        foreach ($writers as $w) {
            $id = (int) ($w['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $current = (int) ($w['current'] ?? 0);
            $capacity = max(0, (int) ($w['capacity'] ?? 0));
            $remaining = (int) ($w['remaining'] ?? ($capacity - $current));
            $in = isset($lookup[$id]);
            $new = $in ? (int) ($allocationByUser[$id] ?? 0) : 0;
            $rows[] = [
                'id' => $id,
                'name' => (string) ($w['name'] ?? ''),
                'current' => $current,
                'capacity' => $capacity,
                'remaining' => $remaining,
                'active' => (int) ($w['active'] ?? $current),
                'archived' => (int) ($w['archived'] ?? 0),
                'included' => $in,
                'new_allocation' => $new,
                'resulting' => $current + $new,
                'project_count' => $in ? (int) ($projectsByUser[$id] ?? 0) : 0,
                'assignable' => (bool) ($w['assignable'] ?? ($capacity > 0 && $remaining > 0)),
                'capacity_zero' => $capacity === 0,
                'capacity_full' => $capacity > 0 && $remaining <= 0,
            ];
        }

        return $rows;
    }

    /**
     * Same as InteractsWithDraftSplit::publishDomainDistributionPreview for the Smart Publish task ids.
     *
     * @param  list<int>  $ids
     * @return array{rows: list<array<string, mixed>>, domain_count: int, warning: array<string, mixed>|null}
     */
    private function domainDistribution(array $ids, Carbon $month): array
    {
        if ($ids === []) {
            return ['rows' => [], 'domain_count' => 0, 'warning' => null];
        }
        $counts = SeoProjectTask::query()->whereIn('id', $ids)
            ->selectRaw('COALESCE(site_id, 0) as site_id, COUNT(*) as item_count')
            ->groupByRaw('COALESCE(site_id, 0)')->orderByDesc('item_count')->get();
        $domains = Site::query()->whereIn('id', $counts->pluck('site_id')->map(static fn ($v): int => (int) $v)->filter()->values()->all())->pluck('domain', 'id')->all();
        $total = max(1, (int) $counts->sum('item_count'));
        $days = max(1, (int) $month->daysInMonth);
        $rows = [];
        $top = null;
        foreach ($counts as $row) {
            $sid = (int) $row->site_id;
            $count = (int) $row->item_count;
            if ($count < 1) {
                continue;
            }
            $domain = trim((string) ($domains[$sid] ?? '')) ?: ($sid > 0 ? '#'.$sid : '(no site)');
            $entry = ['site_id' => $sid, 'domain' => $domain, 'count' => $count, 'percent' => round($count / $total * 100, 1), 'articles_per_day' => round($count / $days, 1)];
            $rows[] = $entry;
            if ($top === null || $count > $top['count']) {
                $top = $entry;
            }
        }
        $warning = $top !== null && count($rows) >= 2 && $top['count'] >= 30 && $top['percent'] >= 60.0
            ? ['domain' => $top['domain'], 'count' => $top['count'], 'total' => $total, 'percent' => $top['percent'], 'articles_per_day' => $top['articles_per_day']]
            : null;

        return ['rows' => $rows, 'domain_count' => count($rows), 'warning' => $warning];
    }

    /**
     * Web Publish site list (ContentProjectSeoAuditPlanner::getSiteFilterOptionsProperty) within the connection scope.
     *
     * @param  list<int>  $siteIds
     * @return array<int, string>
     */
    private function sites(array $siteIds): array
    {
        $query = Site::query()->orderBy('domain');
        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $query->where('user_id', SeoAccessControl::accountSiteOwnerId());
        }

        return array_intersect_key($query->pluck('domain', 'id')->all(), array_flip($siteIds));
    }

    /** Same fingerprint as ContentProjectSeoAuditPlanner::computeSmartPublishPreviewHash. */
    public static function previewHash(array $smart): string
    {
        return hash('sha256', json_encode([
            'month' => (string) ($smart['month'] ?? ''),
            'limit' => (int) ($smart['limit'] ?? 0),
            'total_missing' => (int) ($smart['total_missing'] ?? 0),
            'task_ids' => array_values(array_map('intval', is_array($smart['task_ids'] ?? null) ? $smart['task_ids'] : [])),
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $input */
    private function limitOverride(array $input): ?int
    {
        $raw = $input['limit'] ?? null;

        return $raw !== null && $raw !== '' && (int) $raw > 0 ? (int) $raw : null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<int>|null
     */
    private function writerIdsInput(array $input): ?array
    {
        if (! array_key_exists('writer_ids', $input) || $input['writer_ids'] === null) {
            return null;
        }

        $raw = is_string($input['writer_ids']) ? explode(',', $input['writer_ids']) : (array) $input['writer_ids'];

        return array_values(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0));
    }

    /**
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $attributes
     * @return array{status: int, body: array<string, mixed>}
     */
    public function edit(array $siteIds, int $taskId, array $attributes, int $actorId): array
    {
        $task = $this->draftTask($siteIds, $taskId);
        if ($task === null) {
            return $this->notFound();
        }
        $result = $this->bus->dispatch(new UpdateContentProjectItemCommand($taskId, array_intersect_key($attributes, array_flip(['keyword', 'title', 'post_type']))), ActorContext::user($actorId, (int) $task->site_id));

        return $this->result($result);
    }

    /**
     * Same rule as the Web planner: a Draft row needs a website (site_id) before it can be reviewed.
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $taskIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function review(array $siteIds, array $taskIds, bool $reviewed, int $actorId): array
    {
        $n = 0;
        foreach ($taskIds as $id) {
            $task = $this->draftTask($siteIds, (int) $id);
            if ($task === null || (int) ($task->site_id ?? 0) <= 0) {
                continue;
            }
            $task->planning_reviewed_at = $reviewed ? now() : null;
            $task->planning_reviewed_by = $reviewed ? $actorId : null;
            $task->save();
            $n++;
        }

        return ['status' => 200, 'body' => ['changed' => $n]];
    }

    /**
     * Remove from the Draft = existing "user reject" archive, which records Article Quarantine (shared store).
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $taskIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function remove(array $siteIds, array $taskIds, ?string $note, int $actorId): array
    {
        $draft = $this->drafts->findCanonicalSharedDraft();
        $ids = array_values(array_filter(array_map('intval', $taskIds), fn (int $id): bool => $this->draftTask($siteIds, $id) !== null));
        if (! $draft instanceof SeoProject || $ids === []) {
            return $this->notFound();
        }

        // The archive command is all-or-nothing: one item the lifecycle guard refuses (e.g. a content-archived row,
        // status=archived without archived_at) used to fail the whole selection with a bare HTTP 422. Pre-check each
        // item with the same guard, archive the removable ones and report the others with a readable reason.
        $skipped = [];
        $removable = [];
        $guard = new ContentProjectItemActionGuard;
        foreach (SeoProjectTask::query()->where('project_id', $draft->id)->whereIn('id', $ids)->with('article')->get() as $task) {
            if (\Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskLifecycleService::isStaleArchivedDraftRow($task)) {
                $removable[] = (int) $task->id; // V0.5 WP2: completed by the shared archive handler (Web parity)

                continue;
            }
            try {
                $guard->assertCan(ContentProjectItemAction::Archive, $task, $task->relationLoaded('article') ? $task->article : null);
                $removable[] = (int) $task->id;
            } catch (\RuntimeException $e) {
                $skipped[] = ['task_id' => (int) $task->id, 'title' => (string) ($task->title ?? ''), 'reason' => self::removeReason($e->getMessage())];
            }
        }
        if ($removable === []) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'nothing_removable',
                'message' => sprintf('Không gỡ được %d mục đã chọn: %s', count($skipped), $skipped[0]['reason'] ?? 'không hợp lệ.')], 'skipped' => $skipped]];
        }

        $response = $this->result($this->bus->dispatch(new ArchiveProjectItemsCommand((int) $draft->id, $removable, $note, false, null, ArchiveProjectItemsCommand::REASON_USER_REJECT), ActorContext::user($actorId)));
        if ($response['status'] !== 200) {
            $message = (string) ($response['body']['result']['message'] ?? 'Gỡ khỏi Draft thất bại.');
            $response['body']['error'] = ['code' => (string) ($response['body']['result']['code'] ?? 'remove_failed'), 'message' => self::removeReason($message)];
        }
        $response['body']['removed'] = $response['status'] === 200 ? count($removable) : 0;
        $response['body']['skipped'] = $skipped;

        return $response;
    }

    /** Readable Vietnamese reason for a lifecycle refusal (the guard speaks engineering English). */
    private static function removeReason(string $message): string
    {
        return match (true) {
            str_contains($message, 'content-archived') => 'mục đã ở trạng thái lưu trữ nội dung (archived) nên không thể gỡ thêm.',
            str_contains($message, 'Generation is running') => 'mục đang được tạo nội dung.',
            str_contains($message, 'Publish') || str_contains($message, 'publish') => 'mục đang trong hàng đợi Publish.',
            default => $message,
        };
    }

    /**
     * Web SEO Audit Publish (Smart Publish): recompute the per-domain plan for the month and limit, reject a stale
     * preview (same hash and same lock key as the Web), then move exactly the planned reviewed items with the
     * existing SplitDraftContentProjectHandler (MODE_SELECTED on those task ids). `dry_run` previews only.
     * Legacy body with `task_ids` keeps the previous selected-item behaviour.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function publish(array $siteIds, array $input, User $user): array
    {
        $draft = $this->drafts->findCanonicalSharedDraft();
        $month = (string) ($input['month'] ?? '');
        $dryRun = ($input['dry_run'] ?? false) === true;
        $writerIds = $this->writerIdsInput($input) ?? [];
        if (! $draft instanceof SeoProject) {
            return $this->notFound();
        }
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'invalid_month', 'message' => 'month must be YYYY-MM.']]];
        }

        if (array_key_exists('task_ids', $input)) {
            $ids = array_values(array_filter(array_map('intval', (array) $input['task_ids']), fn (int $id): bool => $this->draftTask($siteIds, $id) !== null));
            if ($ids === []) {
                return $this->notFound();
            }

            return $this->split($draft, $ids, $writerIds, $month, $dryRun, $user);
        }

        if ($writerIds === []) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'writers_required', 'message' => 'Giữ ít nhất một người phụ trách.']]];
        }
        $lock = Cache::lock("smart_draft_publish:all:{$month}", 30);
        if (! $lock->get()) {
            return ['status' => 409, 'body' => ['error' => ['code' => 'publish_in_progress', 'message' => 'Đang có thao tác Publish đồng thời cho tháng này. Vui lòng thử lại.']]];
        }
        try {
            $state = $this->smartState($draft, $siteIds, $month, $this->limitOverride($input), $writerIds);
            $taskIds = $state['smart_publish']['task_ids'] ?? [];
            if ($taskIds === [] || (int) ($state['limit'] ?? 0) <= 0) {
                return ['status' => 422, 'body' => ['error' => ['code' => 'nothing_to_publish', 'message' => (string) ($state['blocked_reason'] ?? 'Không có bài để Publish.')], 'preview' => $state]];
            }
            $hash = (string) ($input['preview_hash'] ?? '');
            if ($hash === '' || ! hash_equals($state['preview_hash'], $hash)) {
                return ['status' => 409, 'body' => ['error' => ['code' => 'stale_preview', 'message' => 'Dữ liệu tháng hoặc danh sách nháp đã thay đổi kể từ lúc xem trước. Vui lòng kiểm tra lại số liệu mới và xác nhận lại.'], 'preview' => $state]];
            }

            return $this->split($draft, array_values(array_map('intval', $taskIds)), $writerIds, $month, $dryRun, $user);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int>  $writerIds
     * @return array{status: int, body: array<string, mixed>}
     */
    private function split(SeoProject $draft, array $ids, array $writerIds, string $month, bool $dryRun, User $user): array
    {
        if (! $dryRun) {
            SeoAuditPublishMonthPreference::set($month.'-01', $user);
        }

        return $this->result($this->bus->dispatch(
            new SplitDraftContentProjectCommand((int) $draft->id, SplitDraftContentProjectCommand::MODE_SELECTED, null, $ids, $dryRun, $writerIds, $month.'-01'),
            ActorContext::user((int) $user->id),
        ));
    }

    /** @param list<int> $siteIds */
    public function draftTask(array $siteIds, int $taskId): ?SeoProjectTask
    {
        $draft = $this->drafts->findCanonicalSharedDraft();
        if (! $draft instanceof SeoProject || $taskId <= 0) {
            return null;
        }
        $task = SeoProjectTask::query()->where('project_id', $draft->id)->whereNull('archived_at')->find($taskId);

        return $task instanceof SeoProjectTask && in_array((int) $task->site_id, $siteIds, true) ? $task : null;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function result(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionResult $r): array
    {
        return ['status' => $r->success ? 200 : 422, 'body' => ['result' => $r->toArray()]];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function notFound(): array
    {
        return ['status' => 404, 'body' => ['error' => ['code' => 'draft_item_not_found', 'message' => 'Draft item not found in your websites.']]];
    }

    /** @return array<string, mixed> */
    private function guard(callable $fn): array
    {
        try {
            return ['status' => 'ok'] + $fn();
        } catch (\Throwable $e) {
            report($e);

            return ['status' => 'unavailable', 'reason' => class_basename($e)];
        }
    }
}
