<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\SplitDraftContentProjectCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Draft\SplitDraftContentProjectService;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskUniqueWriter;
use Throwable;

/**
 * Step 3 — system-managed transfer of a plan's Ideas into Content Projects, using the existing business logic:
 *   Plan-specific Draft (SeoProject status=draft, kind=agent_plan; never the Shared Draft)
 *   → reviewed Draft items through the canonical SeoProjectTaskUniqueWriter (idempotent by source_key)
 *   → SplitDraftContentProjectService::split (the same Publish used by SEO Audit).
 * Provenance: SeoContentProjectItemOrigin source_type=agent_plan per task. Re-running is safe: items that already
 * have a task are reused; items already moved are recognised as transferred. Technical errors are recorded on
 * the item and retried by the next run; the Manager is never asked to repair single transfers.
 */
final class ContentPlanPublisher
{
    public function __construct(
        private readonly ContentPlanService $plans,
        private readonly SeoProjectTaskUniqueWriter $writer,
        private readonly SplitDraftContentProjectService $splitter,
    ) {}

    /**
     * @param  list<int>  $writerIds
     * @return array{status: int, body: array<string, mixed>}
     */
    public function publish(SeoContentPlan $plan, string $month, array $writerIds, int $actorId): array
    {
        if (! empty($plan->planning_session_id) || (string) ($plan->source ?? '') === 'planning_v2') {
            // Planning V2 plans are assigned only through the Owner-approved Work Plan, never by this legacy publisher.
            return ['status' => 409, 'body' => ['error' => ['code' => 'work_plan_only', 'message' => 'Kế hoạch Planning V2 chỉ giao qua bảng phân công đã được Owner duyệt.']]];
        }
        if (! in_array($plan->status, [SeoContentPlan::STATUS_IDEAS, SeoContentPlan::STATUS_PUBLISHING], true)) {
            return ['status' => 409, 'body' => ['error' => ['code' => 'publish_not_allowed', 'message' => 'Publish starts from Step 2 (or resumes Step 3).']]];
        }
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'invalid_month', 'message' => 'month must be YYYY-MM.']]];
        }
        $writerIds = array_values(array_unique(array_filter(array_map('intval', $writerIds), static fn (int $v): bool => $v > 0)));
        if ($writerIds === []) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'writers_required', 'message' => 'Choose at least one writer.']]];
        }
        $transferable = $plan->items()->whereIn('state', [SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_FAILED])->count()
            + $plan->items()->where('state', SeoContentPlanItem::STATE_TRANSFERRED)->count();
        if ($transferable === 0) {
            return ['status' => 422, 'body' => ['error' => ['code' => 'nothing_to_publish', 'message' => 'No Ideas to publish (all excluded or quarantined). Cancel the plan instead.']]];
        }

        // Step 3 starts: from here on Cancel is no longer offered.
        $meta = $plan->meta ?? [];
        $meta['publish'] = ['month' => $month, 'writer_ids' => $writerIds, 'runs' => (int) ($meta['publish']['runs'] ?? 0) + 1];
        $plan->forceFill(['status' => SeoContentPlan::STATUS_PUBLISHING, 'publish_started_at' => $plan->publish_started_at ?? now(), 'meta' => $meta])->save();

        $draft = $this->ensureDraft($plan, $actorId);
        $created = 0;
        $technical = 0;
        foreach ($plan->items()->whereIn('state', [SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_FAILED])->orderBy('id')->get() as $item) {
            try {
                if ($this->stage($plan, $draft, $item, $actorId)) {
                    $created++;
                }
            } catch (Throwable $e) {
                $technical++;
                $item->forceFill(['state' => SeoContentPlanItem::STATE_FAILED, 'transfer_error' => mb_substr(class_basename($e).': '.$e->getMessage(), 0, 500)])->save();
                Log::warning('content_plan.publish.stage_failed', ['plan' => $plan->plan_ref, 'item' => $item->id, 'error' => $e->getMessage()]);
            }
        }

        $staged = SeoProjectTask::query()->where('project_id', $draft->id)->whereNull('archived_at')->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $split = ['moved_count' => 0, 'unallocated_count' => 0, 'capacity_exhausted' => false, 'execution_project_ids' => []];
        if ($staged !== []) {
            try {
                $split = $this->splitter->split($draft->fresh(), SplitDraftContentProjectCommand::MODE_ALL, null, [], $actorId, $writerIds, $month.'-01');
            } catch (Throwable $e) {
                $technical++;
                Log::warning('content_plan.publish.split_failed', ['plan' => $plan->plan_ref, 'error' => $e->getMessage()]);
                $split['error'] = $e->getMessage();
            }
        }

        $this->reconcile($plan, $draft);
        $fresh = $plan->fresh();
        $pending = $fresh->items()->whereIn('state', [SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_FAILED])->count();
        $meta = $fresh->meta ?? [];
        $meta['publish'] = array_merge($meta['publish'] ?? [], [
            'last_run_at' => now()->toIso8601String(),
            'staged' => $created,
            'moved' => (int) ($split['moved_count'] ?? 0),
            'waiting_capacity' => (int) ($split['unallocated_count'] ?? 0),
            'pending' => $pending,
            'technical_retries' => $technical,
            'last_error' => isset($split['error']) ? mb_substr((string) $split['error'], 0, 500) : null,
            'execution_project_ids' => array_values(array_unique(array_merge($meta['publish']['execution_project_ids'] ?? [], $split['execution_project_ids'] ?? []))),
        ]);
        $fresh->forceFill(['meta' => $meta])->save();

        if ($pending === 0) {
            $this->plans->complete($fresh);
        }

        return ['status' => 200, 'body' => ['plan' => $this->plans->present($fresh->fresh()), 'publish' => $meta['publish']]];
    }

    private function ensureDraft(SeoContentPlan $plan, int $actorId): SeoProject
    {
        if ($plan->draft_project_id) {
            $existing = SeoProject::query()->find($plan->draft_project_id);
            if ($existing instanceof SeoProject) {
                return $existing;
            }
        }
        $draft = SeoProject::query()->create([
            'name' => 'Agent Plan '.$plan->plan_ref,
            'site_id' => $plan->site_id,
            'month' => SeoProject::draftCompatibilityMonth(),
            'status' => SeoProject::STATUS_DRAFT,
            'kind' => SeoProject::KIND_AGENT_PLAN,
            'user_id' => $actorId > 0 ? $actorId : null,
            'total_tasks' => 0,
            'description' => null,
            'meta' => ['content_plan_ref' => $plan->plan_ref, 'planning_source' => 'agent_plan'],
        ] + SeoProject::projectTypeAttributes(PlanningContentService::projectType($plan)));
        $plan->forceFill(['draft_project_id' => $draft->id])->save();

        return $draft;
    }

    /** Creates (or finds) the reviewed Draft item of one Idea. Returns true when a new task was created. */
    private function stage(SeoContentPlan $plan, SeoProject $draft, SeoContentPlanItem $item, int $actorId): bool
    {
        if ($item->task_id) {
            $task = SeoProjectTask::query()->find($item->task_id);
            if ($task instanceof SeoProjectTask) {
                return false;
            }
        }
        $p = $item->proposal ?? [];
        $title = trim((string) ($p['title'] ?? ''));
        $content = app(PlanItemContentType::class)->handover($item);
        $secondary = self::brief($item, $content['note']);
        $attrs = [
            'project_id' => (int) $draft->id,
            'site_id' => (int) $plan->site_id,
            'status' => SeoProjectTask::STATUS_PENDING,
            'target_date' => now()->startOfMonth()->format('Y-m-d'),
            'title' => $title !== '' ? $title : null,
            'secondary_description' => $secondary !== '' ? $secondary : null,
            'post_type' => $content['post_type'],
            'embed_links' => app(InternalLinkTargetService::class)->current((int) $plan->site_id, $item->embed_links, $item->object_type === 'article' ? (int) $item->object_id : 0) ?: null,
        ];
        if ($item->kind === SeoContentPlanItem::KIND_REWRITE) {
            $article = SeoArticle::query()->where('site_id', $plan->site_id)->find($item->object_id);
            if (! $article instanceof SeoArticle) {
                throw new \RuntimeException('Article '.$item->object_id.' no longer exists on this website.');
            }
            $articleTitle = trim((string) $article->title);
            $attrs += [
                'type' => SeoProjectTask::TYPE_REWRITE,
                'article_id' => (int) $article->id,
                'source_content' => $articleTitle !== '' ? $articleTitle : 'article:'.$article->id,
                'keyword' => PlanItemContext::keyword($item, $articleTitle),
            ];
            $attrs = array_merge($attrs, self::rewrite($item, $secondary));
        } else {
            $phrase = trim((string) ($item->original['phrase'] ?? $p['primary_keyword'] ?? ''));
            $attrs += [
                'type' => SeoProjectTask::TYPE_CREATE,
                'article_id' => null,
                'source_content' => $phrase,
                'keyword' => PlanItemContext::keyword($item, $phrase),
                'description' => $content['description'],
                'loai_san_pham' => $content['product_type'],
            ];
        }
        if (! Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'embed_links')) {
            unset($attrs['embed_links']);
        }

        $context = app(PlanItemContext::class)->forItem($item);
        $month = (string) (($plan->meta ?? [])['publish']['month'] ?? now()->format('Y-m'));

        return DB::connection('omi_seo_ai')->transaction(function () use ($attrs, $item, $draft, $plan, $actorId, $content, $context, $month): bool {
            $task = $this->writer->createOrReturnExisting($attrs, (int) $item->id);
            $task->forceFill(['planning_reviewed_at' => now(), 'planning_reviewed_by' => $actorId > 0 ? $actorId : null])->save();
            if (! SeoContentProjectItemOrigin::query()->where('project_task_id', $task->id)->exists()) {
                $origin = SeoContentProjectItemOrigin::query()->create([
                    'project_id' => (int) $draft->id,
                    'project_task_id' => (int) $task->id,
                    'source_type' => SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN,
                    'source_article_id' => $item->object_type === 'article' ? (int) $item->object_id : null,
                    'reason_codes' => array_merge(['content_plan:'.$plan->plan_ref], $content['codes'], PlanItemContext::codes($context)),
                    'source_fingerprint' => hash('sha256', 'agent_plan|'.$plan->plan_ref.'|'.$item->ref()),
                    'created_at' => now(),
                ]);
                app(PlanItemContext::class)->attribute($task, $origin, $item, $context, $month, SeoContentProjectItemOrigin::SOURCE_AGENT_PLAN);
            }
            $item->forceFill(['task_id' => (int) $task->id, 'transfer_error' => null])->save();
            // Link Pool: the match is now bound to the real task (matched ≠ fulfilled).
            SeoInternalLinkRequirement::query()->where('matched_plan_item_id', $item->id)
                ->where('status', SeoInternalLinkRequirement::STATUS_MATCHED)->update(['matched_task_id' => (int) $task->id]);

            return (bool) $task->wasRecentlyCreated;
        });
    }

    /**
     * What a rewrite adds to its task: why the page is rewritten and how much of it may change. Rewrite keeps topic and
     * direction; Full Rewrite follows the new keyword/title. Same article ID → same URL/slug (O8). An item without a
     * chosen mode keeps the default of the task.
     *
     * @return array<string, string|null>
     */
    public static function rewrite(SeoContentPlanItem $item, string $secondary): array
    {
        $p = $item->proposal ?? [];
        $out = ['rewrite_notes' => mb_substr(trim((string) ($p['reason'] ?? '')), 0, 2000) ?: null];
        $mode = (string) ($p['rewrite_mode'] ?? '');
        if (in_array($mode, [SeoProjectTask::REWRITE_MODE_CONTENT, SeoProjectTask::REWRITE_MODE_KEYWORD], true)
            && Schema::connection('omi_seo_ai')->hasColumn('seo_project_tasks', 'rewrite_mode')) {
            $out['rewrite_mode'] = $mode;
        }
        if (($p['treatment'] ?? null) === 'full_rewrite') {
            $out['secondary_description'] = mb_substr('Viết lại toàn bộ theo hướng mới (giữ nguyên bài và URL).'.($secondary !== '' ? "\n".$secondary : ''), 0, 8000);
        }

        return $out;
    }

    /** The brief a writer gets from an Idea: what it covers, how to write it, what the Owner added, which approved topic and sources it follows. */
    public static function brief(SeoContentPlanItem $item, string $note = ''): string
    {
        $p = $item->proposal ?? [];
        $brief = trim((string) ($p['description'] ?? ''));
        $direction = trim((string) ($p['writing_direction'] ?? ''));
        $extra = trim((string) ($item->instruction ?? ''));

        return mb_substr(implode("\n", array_values(array_filter([$note, $brief, $direction !== '' && $direction !== $brief ? 'Hướng viết: '.$direction : '', $extra !== '' ? 'Yêu cầu thêm: '.$extra : '', ...PlanItemContext::prepareLines($item)]))), 0, 8000);
    }

    /** Items whose task left the plan Draft are transferred. */
    private function reconcile(SeoContentPlan $plan, SeoProject $draft): void
    {
        foreach ($plan->items()->whereNotNull('task_id')->whereIn('state', [SeoContentPlanItem::STATE_IDEA, SeoContentPlanItem::STATE_FAILED])->get() as $item) {
            $task = SeoProjectTask::query()->find($item->task_id);
            if ($task instanceof SeoProjectTask && (int) $task->project_id !== (int) $draft->id) {
                $item->forceFill(['state' => SeoContentPlanItem::STATE_TRANSFERRED, 'transfer_error' => null])->save();
            }
        }
    }
}
