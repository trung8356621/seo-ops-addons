<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Api\ExternalAgent\ExternalAgentContext;
use App\Models\ExternalAgentConnection;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use Omnichannel\Addons\ContentProjects\Enums\SeoProjectTaskStatus;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Services\BusinessFacts\ArticleFactCheck;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContext;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\WebsiteDirectionVersions;
use Omnichannel\Addons\ContentProjects\Services\Planning\PrepareLayerReader;
use RuntimeException;

/**
 * V0.5 WP9 — Native Manager content execution through the SAME External Agent article services
 * (no second generation implementation):
 *   queue        → Content Project items of a website/month with a business content state
 *   step-input   → ExternalAgentObjectDataService::getStepInput (outline, vocabulary, paid_writing, FS, post snippet:
 *                  canonical values + dry-compiled prompt; vocabulary/internal links/H1/FAQ/CTA rules unchanged)
 *   submit       → ExternalAgentResultWriteService::writeResult (receipt/idempotency, eligibility, length validator,
 *                  vocabulary merge, H1→title, document_version, FS/FAQ/Meta/CTA, Task completed, AI History)
 *
 * Authorization: the Core re-verified Manager-or-above and the effective website scope for this request; every
 * call is pinned to one website of that scope and to a Content Project Task (never a free article write).
 * No duplicate generation: an already generated / blocked / in-progress item is refused. Writing one again needs the
 * Manager's explicit `regenerate_existing` and is limited to a result nobody has sent for review, approved or synced.
 * Nothing here publishes or syncs to WordPress: written content waits for human review and the normal sync.
 */
final class NativeManagerGenerationService
{
    private const C = 'omi_seo_ai';

    public const STEPS = ['outline', 'vocabulary', 'paid_writing', 'featured_snippet', 'post_snippet'];

    /** Generation services are resolved on use: listing the queue or refusing a request never builds the write stack. */
    private function objects(): ExternalAgentObjectDataService
    {
        return app(ExternalAgentObjectDataService::class);
    }

    private function writer(): ExternalAgentResultWriteService
    {
        return app(ExternalAgentResultWriteService::class);
    }

    public function context(ExternalAgentManagerActor $actor, int $siteId): ExternalAgentContext
    {
        $connection = ExternalAgentConnection::query()->find($actor->connectionId);
        if (! $connection instanceof ExternalAgentConnection) {
            throw new RuntimeException('Connection not found.', 403);
        }

        return new ExternalAgentContext($connection, $siteId);
    }

    /**
     * Content Project items for one website (current month by default) with their business content state.
     *
     * @param  list<int>  $taskIds
     * @return array<string, mixed>
     */
    public function queue(int $siteId, ?string $month, array $taskIds = [], int $limit = 200): array
    {
        $month = $month !== null && preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? $month : now()->format('Y-m');
        $q = DB::connection(self::C)->table('seo_project_tasks as t')
            ->join('seo_projects as p', 'p.id', '=', 't.project_id')
            ->whereNull('t.archived_at')->whereNull('t.deleted_at')
            ->whereNotIn('t.status', [SeoProjectTaskStatus::Cancelled->value, SeoProjectTaskStatus::Archived->value])
            ->where(static fn ($w) => $w->where('t.site_id', $siteId)->orWhere(static fn ($l) => $l->whereNull('t.site_id')->where('p.site_id', $siteId)));
        if ($taskIds !== []) {
            $q->whereIn('t.id', array_slice(array_map('intval', $taskIds), 0, 500));
        } else {
            $start = $month.'-01';
            $q->whereBetween('p.month', [$start, date('Y-m-t', (int) strtotime($start))]); // portable (MySQL/PostgreSQL date column)
        }
        $rows = $q->orderBy('p.id')->orderBy('t.id')->limit(max(1, min(500, $limit)))
            ->get(['t.id', 't.project_id', 't.article_id', 't.type', 't.status', 't.keyword', 't.title', 't.post_type', 't.embed_links', 'p.name as project', 'p.user_id as staff_id', 'p.month as project_month']);

        $ids = $rows->pluck('id')->map(static fn ($v) => (int) $v)->all();
        $eligibility = ExternalAgentItemEligibility::classifyMany($ids);
        $articleIds = $rows->pluck('article_id')->filter()->map(static fn ($v) => (int) $v)->unique()->values()->all();
        $articles = $articleIds === [] ? collect() : SeoArticle::query()->with(['wordpressLink', 'seoProfile'])->whereIn('id', $articleIds)->get()->keyBy('id');

        $types = app(PlanItemContentType::class)->forTasks($rows);
        $context = app(PlanItemContext::class)->forTasks($ids);
        $staff = $this->staff($rows->pluck('staff_id')->all());
        $images = app(NativeProductImageService::class)->states($articleIds);
        $pictures = app(NativeArticleImageService::class)->states($articleIds);

        $items = [];
        $counts = [];
        foreach ($rows as $r) {
            $article = $r->article_id ? $articles->get((int) $r->article_id) : null;
            $el = $eligibility[(int) $r->id] ?? ['state' => ExternalAgentItemEligibility::NOT_ELIGIBLE, 'reason' => 'unknown'];
            $state = $this->contentState((string) $r->status, $el, $article instanceof SeoArticle ? $article : null);
            $counts[$state] = ($counts[$state] ?? 0) + 1;
            $items[] = [
                'task_id' => (int) $r->id,
                'project_id' => (int) $r->project_id,
                'project' => (string) $r->project,
                'month' => substr((string) $r->project_month, 0, 7),
                'staff' => $staff[(int) $r->staff_id] ?? null,
                'type' => (string) $r->type,
                'content_type' => $types[(int) $r->id]['content_type'],
                'post_type' => $types[(int) $r->id]['post_type'],
                'links' => self::links($r->embed_links),
                'keyword' => (string) ($r->keyword ?? ''),
                'title' => (string) (($article?->title ?: $r->title) ?? ''),
                'article_id' => $r->article_id ? (int) $r->article_id : null,
                'seo_score' => $article?->seoProfile?->seo_score !== null ? (float) $article->seoProfile->seo_score : null,
                'state' => $state,
                'eligibility' => $el['state'],
                'eligibility_reason' => $el['reason'],
                'review_status' => $article instanceof SeoArticle ? (string) ($article->review_status ?? '') : null,
                // Only an approved article can lose its approval; the check reads the whole article.
                'approval' => $article instanceof SeoArticle && (string) $article->review_status === 'approved' ? (app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseState::class)->of($article)['approval'] ?? null) : null,
                'sync_status' => $article instanceof SeoArticle ? $this->syncStatus($article) : null,
                // Apart from `state`: an article is written and reviewed whether or not it has images yet.
                'images' => $types[(int) $r->id]['content_type'] === PlanItemContentType::PRODUCT ? ($images[(int) $r->article_id] ?? ['state' => 'none', 'count' => 0, 'reason' => null]) : null,
                'article_images' => $r->article_id && $types[(int) $r->id]['content_type'] !== PlanItemContentType::PRODUCT ? ($pictures[(int) $r->article_id] ?? ['state' => 'none', 'placed' => 0, 'total' => 0, 'open' => 0]) : null,
            ] + array_diff_key($context[(int) $r->id], ['prepare' => true]); // the sources of an Idea are read per item, not for a whole month
        }

        return ['site_id' => $siteId, 'month' => $month, 'counts' => $counts, 'items' => $items];
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, array{id: int, name: string}>
     */
    private function staff(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids === [] ? [] : User::query()->whereIn('id', $ids)->get(['id', 'name'])->keyBy('id')->map(static fn (User $u): array => ['id' => (int) $u->id, 'name' => (string) $u->name])->all();
    }

    /** Number of internal links planned for an item. */
    private static function links(mixed $embedLinks): int
    {
        $links = is_string($embedLinks) ? json_decode($embedLinks, true) : $embedLinks;

        return is_array($links) ? count($links) : 0;
    }

    /** @return list<array{url: string, anchor: string}> the planned internal links, for the step that writes the text */
    public static function plannedLinks(mixed $embedLinks): array
    {
        $out = [];
        foreach ((array) (is_string($embedLinks) ? json_decode($embedLinks, true) : $embedLinks) as $link) {
            $url = is_array($link) ? trim((string) ($link['target_url'] ?? $link['url'] ?? '')) : '';
            if ($url !== '') {
                $out[] = ['url' => $url, 'anchor' => trim((string) ($link['anchor'] ?? ''))];
            }
        }

        return $out;
    }

    /**
     * Business content state (WP9): awaiting → writing → ready_for_review → approved/awaiting_sync → synced, or failed.
     * Read-only interpretation of the existing Task status, generation eligibility, Article review and WordPress link.
     *
     * @param  array{state: string, reason?: string}  $el
     */
    public function contentState(string $taskStatus, array $el, ?SeoArticle $article): string
    {
        if ($taskStatus === SeoProjectTaskStatus::Failed->value) {
            return 'failed';
        }
        if ($el['state'] === ExternalAgentItemEligibility::IN_PROGRESS || in_array($taskStatus, [SeoProjectTaskStatus::Writing->value, SeoProjectTaskStatus::Processing->value], true)) {
            return 'writing';
        }
        if ($el['state'] === ExternalAgentItemEligibility::GENERATED || $taskStatus === SeoProjectTaskStatus::Completed->value || $taskStatus === SeoProjectTaskStatus::Reviewing->value) {
            if (! $article instanceof SeoArticle) {
                return 'ready_for_review';
            }
            $review = (string) ($article->review_status ?? '');
            if ($review !== 'approved') {
                return 'ready_for_review';
            }

            return $this->syncStatus($article) === 'synced' ? 'synced' : 'awaiting_sync';
        }
        if ($el['state'] === ExternalAgentItemEligibility::BLOCKED) {
            return 'blocked';
        }
        if ($el['state'] === ExternalAgentItemEligibility::VARIABLES_INCOMPLETE) {
            return 'needs_input';
        }

        return $el['state'] === ExternalAgentItemEligibility::ELIGIBLE ? 'awaiting' : 'not_eligible';
    }

    private function syncStatus(SeoArticle $article): string
    {
        $link = $article->wordpressLink;
        $status = trim((string) ($link?->sync_status ?? ''));
        if ($status === '') {
            $status = (int) ($link?->wp_post_id ?? 0) > 0 ? 'synced' : 'unsynced';
        }

        return $status;
    }

    /**
     * Item read for one Task: eligibility and the specialized steps SEO-OPS requires (FAQ / Featured Snippet / Meta /
     * CTA decided by the workflow configuration, same view as External Agent). An item that rewrites an existing
     * article also carries that article (`rewrite_source`), once it may be written.
     *
     * @return array<string, mixed>
     */
    public function item(int $siteId, int $taskId, bool $regenerate = false): array
    {
        $task = $this->task($siteId, $taskId);
        if ($regenerate) {
            $this->assertRegenerable($task);
        }
        $article = $task->article_id ? SeoArticle::query()->find((int) $task->article_id) : null;
        $el = ExternalAgentItemEligibility::classify((int) $task->id, $regenerate);
        // Before document_version is read: a body that was only on WordPress is stored now.
        $writable = $el['state'] === ExternalAgentItemEligibility::ELIGIBLE;
        $source = $writable ? app(RewriteSourceContext::class)->build($task, $article) : null;
        $type = app(PlanItemContentType::class)->forTask($task);
        try {
            $svc = app(ExternalAgentSpecializedFeatureService::class);
            $specialized = $svc->publicView($svc->resolve($task, $article instanceof SeoArticle ? $article : null));
        } catch (\Throwable $e) {
            $specialized = ['source' => 'error', 'error' => $e->getMessage(), 'any_required' => null];
        }
        if ($regenerate && $source === null && ($specialized['faq']['decision'] ?? null) === ExternalAgentSpecializedFeatureService::DECISION_MATERIALIZE_EXISTING) {
            throw new RuntimeException('REGENERATE_KEEPS_OLD_FAQ: bài đang có FAQ của lần viết trước và FAQ này sẽ được giữ lại. Xóa FAQ trong trình soạn thảo rồi viết lại.', 409);
        }

        $facts = app(BusinessFactVersions::class)->promptVariables(Site::query()->find($siteId))['business_facts_ref'] ?? null;

        return [
            'task_id' => (int) $task->id, 'project_id' => (int) $task->project_id, 'type' => (string) $task->type,
            'keyword' => (string) ($task->keyword ?? ''), 'title' => (string) (($article?->title ?: $task->title) ?? ''),
            'article_id' => $article instanceof SeoArticle ? (int) $article->id : null,
            'document_version' => $article instanceof SeoArticle ? (int) ($article->document_version ?? 0) : null,
            'eligibility' => $el, 'specialized_features' => $specialized, 'website' => $this->website($siteId),
            // null: no confirmed facts, everything works as before. The prompts of the steps carry the facts themselves.
            'business_facts' => $facts,
            // The same null can mean “nobody confirmed any” or “could not be read”: the Manager is told which one.
            'business_facts_state' => $facts !== null ? 'ok' : (app(PrepareLayerReader::class)->layer($siteId, 'business_facts')['status'] === PrepareLayerReader::UNREADABLE ? 'unreadable' : 'none'),
            'rewrite_source' => $source, 'content_type' => $type['content_type'], 'post_type' => $type['post_type'],
            'staff' => $this->staff([$task->project?->user_id])[(int) $task->project?->user_id] ?? null, 'links' => self::links($task->embed_links),
            'planned_links' => self::plannedLinks($task->embed_links),
            'description' => NativeProductImageService::brief($task) ?: null, 'concept' => NativeProductImageService::concept($task) ?: null, 'needs_concept' => NativeProductImageService::needsConcept($task),
        ] + app(PlanItemContext::class)->forTasks([(int) $task->id])[(int) $task->id];
    }

    /**
     * What this website is for, as the Owner approved it (Website Direction + active Master Strategy). A bare keyword
     * ("đệm lưng Airmesh") can mean another product; the ZIP flow gets this from the website's own writing skill.
     *
     * @return array{domain: ?string, direction: ?string, strategy: list<string>}
     */
    private function website(int $siteId): array
    {
        $safe = static function (callable $read): mixed {
            try {
                return $read();
            } catch (\Throwable) {
                return null;
            }
        };
        $strategy = $safe(static fn () => app(MasterStrategyService::class)->active($siteId));
        $names = array_column((array) ($strategy['body']['directions'] ?? $strategy['directions'] ?? []), 'name');

        return [
            'domain' => $safe(static fn () => Site::query()->whereKey($siteId)->value('domain')),
            'direction' => mb_substr(trim((string) ($safe(static fn () => app(WebsiteDirectionVersions::class)->active($siteId)['direction'] ?? '') ?? '')), 0, 1200) ?: null,
            'strategy' => array_slice(array_values(array_filter(array_map(static fn ($n) => mb_substr(trim((string) $n), 0, 200), $names))), 0, 12),
        ];
    }

    /**
     * One generation step for a Content Project Task (read-only dry compile with the internal builders).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function stepInput(ExternalAgentContext $context, int $siteId, array $input): array
    {
        $task = $this->task($siteId, (int) ($input['task_id'] ?? 0));
        $step = strtolower(trim((string) ($input['step'] ?? '')));
        if (! in_array($step, self::STEPS, true)) {
            throw new InvalidArgumentException('step must be one of: '.implode(', ', self::STEPS).'.');
        }
        $regenerate = ($input['regenerate_existing'] ?? false) === true;
        if ($regenerate) {
            $this->assertRegenerable($task);
        }
        $args = ['step' => $step, 'task_id' => (int) $task->id, 'include_compiled_prompt' => true, 'regenerate_existing' => $regenerate];
        foreach (['outline', 'vocabulary', 'article_body', 'featured_snippet', 'internal_vocabulary_snapshot'] as $k) {
            if (isset($input[$k]) && is_string($input[$k])) {
                $args[$k] = $input[$k];
            }
        }

        return $this->objects()->getStepInput($context, $args);
    }

    /**
     * Writes the Agent's article for one Content Project Task through the External Agent result service.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submit(ExternalAgentContext $context, int $siteId, array $input, ?int $userId): array
    {
        $task = $this->task($siteId, (int) ($input['task_id'] ?? 0));
        // Strict guard first: a generated item only with the Manager's explicit request; blocked / not eligible never.
        $regenerate = ($input['regenerate_existing'] ?? false) === true;
        if ($regenerate) {
            $this->assertRegenerable($task);
        }
        ExternalAgentItemEligibility::assertGenerationAllowed((int) $task->id, bulk: true, regenerateExisting: $regenerate);
        $requestId = trim((string) ($input['request_id'] ?? ''));
        if (preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $requestId) !== 1) {
            throw new InvalidArgumentException('request_id is required (8–120 chars, letters/digits/._:-).');
        }
        $payload = [
            'request_id' => $requestId,
            'result_target' => array_filter(['task_id' => (int) $task->id, 'project_id' => (int) $task->project_id, 'site_id' => $siteId]),
            'outline' => (string) ($input['outline'] ?? ''),
            'vocabulary' => (string) ($input['vocabulary'] ?? ''),
            'article_body' => (string) ($input['article_body'] ?? ''),
            'regenerate_existing' => $regenerate,
            // The article of a new-content item is this item's own result: its Meta Description goes with it.
            // The Meta Description of a rewritten article belongs to the live page and stays protected.
            'replace_generated_meta' => $regenerate && ! in_array(SeoProjectTask::normalizeType((string) $task->type), SeoProjectTask::typesRequiringExistingArticle(), true),
        ];
        foreach (['specialized', 'specialized_features_fingerprint', 'prompt_bundle_sha256', 'prompt_bundle_version', 'expected_document_version', 'provider', 'model', 'prompt_sha256', 'steps', 'source_prompt', 'business_facts'] as $k) {
            if (array_key_exists($k, $input)) {
                $payload[$k] = $input[$k];
            }
        }

        $result = $this->writer()->writeResult($context, $payload);
        app(ArticleFactCheck::class)->refresh((int) ($result['article_id'] ?? 0));

        return $result + ['native_manager' => ['actor_id' => $userId, 'task_id' => (int) $task->id, 'delivery' => 'content_project_review']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function conceptSave(int $siteId, array $input): array
    {
        return app(NativeProductImageService::class)->saveConcept($this->task($siteId, (int) ($input['task_id'] ?? 0)), (string) ($input['concept'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function imageInput(int $siteId, array $input): array
    {
        return app(NativeProductImageService::class)->input($this->task($siteId, (int) ($input['task_id'] ?? 0)), (string) ($input['kind'] ?? ''),
            filter_var($input['redo'] ?? false, FILTER_VALIDATE_BOOLEAN), filter_var($input['for_existing_images'] ?? false, FILTER_VALIDATE_BOOLEAN),
            mb_substr(trim(strip_tags((string) ($input['description'] ?? ''))), 0, 500));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function imageSubmit(int $siteId, array $input, ?int $userId): array
    {
        return app(NativeProductImageService::class)->submit($this->task($siteId, (int) ($input['task_id'] ?? 0)), $input, $userId);
    }

    /** Checks of a written article and changes to single sections of it. @return array<string, mixed> */
    public function auditRead(int $siteId, array $input): array
    {
        return app(NativeArticleAuditService::class)->read($this->task($siteId, (int) ($input['task_id'] ?? 0)));
    }

    /** @param  array<string, mixed>  $input @return array<string, mixed> */
    public function auditApply(int $siteId, array $input, ?int $userId): array
    {
        return app(NativeArticleAuditService::class)->apply($this->task($siteId, (int) ($input['task_id'] ?? 0)), $input, $userId);
    }

    /** Images of an article: read | preview | plan | submit | decide. @param  array<string, mixed>  $input @return array<string, mixed> */
    public function articleImages(string $action, int $siteId, array $input, ?int $userId): array
    {
        $svc = app(NativeArticleImageService::class);
        $task = $this->task($siteId, (int) ($input['task_id'] ?? 0));

        return match ($action) {
            'read' => $svc->read($task),
            'preview' => $svc->preview($task, $input),
            'plan' => $svc->plan($task, $input),
            'submit' => $svc->submit($task, $input, $userId),
            'decide' => $svc->decide($task, $input, $userId),
        };
    }

    /** Writing a result again is for the Manager's own correction: never over a person's review, approval or sync. */
    private function assertRegenerable(SeoProjectTask $task): void
    {
        $article = $task->article_id ? SeoArticle::query()->with('wordpressLink')->find((int) $task->article_id) : null;
        $review = $article instanceof SeoArticle ? (string) ($article->review_status ?? '') : '';
        if ((string) $task->status !== SeoProjectTaskStatus::Completed->value || ! $article instanceof SeoArticle || ! in_array($review, ['', 'draft'], true)) {
            throw new RuntimeException('REGENERATE_NOT_ALLOWED: chỉ viết lại được bài Agent đã viết xong và chưa gửi duyệt.', 409);
        }
    }

    private function task(int $siteId, int $taskId): SeoProjectTask
    {
        if ($taskId <= 0) {
            throw new InvalidArgumentException('task_id is required.');
        }
        $task = SeoProjectTask::query()->with('project')->find($taskId);
        if (! $task instanceof SeoProjectTask || $task->archived_at !== null) {
            throw new RuntimeException("Task {$taskId} was not found.", 404);
        }
        $taskSite = (int) ($task->site_id ?? $task->project?->site_id ?? 0);
        if ($taskSite !== $siteId) {
            throw new RuntimeException("Task {$taskId} is outside the selected website.", 403);
        }

        return $task;
    }
}
