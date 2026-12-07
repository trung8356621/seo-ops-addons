<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use App\Models\User;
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
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SitePlanning\SitePlanningReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Statistics\UserStatisticsReadModel;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;

/**
 * Desktop SEO Audit menu (Manual Plan): statistics + the common SEO Audit Draft + the existing Publish.
 * It reuses the Web read models and command handlers; it does not discover candidates or generate Ideas, and it
 * never shows Agent Plan lifecycle (Agent Plans have their own Plan Draft and never enter this Draft).
 */
final class SeoAuditDesktopService
{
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
     * Common Draft (Manual Plan), limited to the Manager's effective websites.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function drafts(array $siteIds, array $filters): array
    {
        $draft = $this->drafts->findCanonicalSharedDraft();
        if (! $draft instanceof SeoProject) {
            return ['rows' => [], 'counts' => ['all' => 0, 'unreviewed' => 0, 'reviewed' => 0]];
        }
        $allowed = array_flip($siteIds);
        $data = $this->draftItems->forProject($draft, array_intersect_key($filters, array_flip(['domain', 'review', 'type', 'planning_month'])));
        $rows = array_values(array_filter($data['rows'], static fn (array $r): bool => isset($allowed[(int) ($r['site_id'] ?? 0)])));
        $origins = SeoContentProjectItemOrigin::query()->whereIn('project_task_id', array_map(static fn ($r): int => (int) ($r['id'] ?? $r['task_id'] ?? 0), $rows))->pluck('source_type', 'project_task_id')->all();
        $embed = SeoProjectTask::query()->whereIn('id', array_map(static fn ($r): int => (int) ($r['id'] ?? $r['task_id'] ?? 0), $rows))->pluck('embed_links', 'id')->all();
        foreach ($rows as &$r) {
            $tid = (int) ($r['id'] ?? $r['task_id'] ?? 0);
            $r['planning_source'] = ($origins[$tid] ?? null) === SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN ? 'agent_plan' : 'manual_plan';
            $r['embed_links'] = is_array($embed[$tid] ?? null) ? $embed[$tid] : [];
        }
        unset($r);
        $reviewed = count(array_filter($rows, static fn ($r): bool => ! empty($r['planning_reviewed'])));

        return ['rows' => $rows, 'counts' => ['all' => count($rows), 'reviewed' => $reviewed, 'unreviewed' => count($rows) - $reviewed]];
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

        return $this->result($this->bus->dispatch(new ArchiveProjectItemsCommand((int) $draft->id, $ids, $note, false, null, ArchiveProjectItemsCommand::REASON_USER_REJECT), ActorContext::user($actorId)));
    }

    /**
     * Existing Publish (SplitDraftContentProjectHandler) for selected reviewed Draft rows.
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $taskIds
     * @param  list<int>  $writerIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function publish(array $siteIds, array $taskIds, array $writerIds, string $month, bool $dryRun, User $user): array
    {
        $draft = $this->drafts->findCanonicalSharedDraft();
        $ids = array_values(array_filter(array_map('intval', $taskIds), fn (int $id): bool => $this->draftTask($siteIds, $id) !== null));
        if (! $draft instanceof SeoProject || $ids === []) {
            return $this->notFound();
        }
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'invalid_month', 'message' => 'month must be YYYY-MM.']]];
        }
        if (! $dryRun) {
            SeoAuditPublishMonthPreference::set($month.'-01', $user);
        }

        return $this->result($this->bus->dispatch(
            new SplitDraftContentProjectCommand((int) $draft->id, SplitDraftContentProjectCommand::MODE_SELECTED, null, $ids, $dryRun, array_map('intval', $writerIds), $month.'-01'),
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
