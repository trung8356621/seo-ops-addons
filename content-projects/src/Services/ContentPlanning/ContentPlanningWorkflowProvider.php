<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Api\ExternalAgent\Contracts\ExternalAgentManagerWorkflowProvider;
use App\Models\User;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2ApplyService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2ContextService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2HydrationService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\QuickFixBatchService;

/**
 * SEO-OPS business workflows for the Native Manager API (/manager/workflows/{workflow}/{action}).
 * The client (Core) is product-neutral: it authenticates, re-verifies Manager-or-above and passes the effective
 * website scope. Every action here re-checks website membership against that scope.
 */
final class ContentPlanningWorkflowProvider implements ExternalAgentManagerWorkflowProvider
{
    public function __construct(
        private readonly ContentPlanCandidateService $candidates,
        private readonly ContentPlanService $plans,
        private readonly ContentPlanPublisher $publisher,
        private readonly ContentQuarantineService $quarantine,
        private readonly InternalLinkPoolService $pool,
        private readonly SeoAuditDesktopService $seoAudit,
    ) {}

    /** Legacy content-plan writes that create, fill or publish a plan (removing, quarantining and cancelling stay open). */
    private const PLAN_WRITES = ['content-plans.create', 'content-plans.ideas', 'content-plans.edit', 'content-plans.include', 'content-plans.publish', 'link-pool.set-links'];

    public function workflows(): array
    {
        return ['content-plans', 'quarantine', 'keyword-store', 'link-pool', 'seo-audit', 'plan-v2', 'topic-groups', 'generation', 'foundation', 'industry', 'planning', 'market-research', 'api-evidence'];
    }

    public function handle(string $workflow, string $action, string $method, array $input, ExternalAgentManagerActor $actor): array
    {
        $key = $workflow.'.'.$action;
        $write = $method !== 'GET';
        if ($workflow === 'api-evidence') {
            // Shared API Capability and Evidence layer (owner-scoped). The handler returns its own error envelope.
            return app(\Omnichannel\Addons\ContentProjects\Services\ApiEvidence\ApiEvidenceWorkflow::class)
                ->handle($action, $method, $input, $actor);
        }
        if ($workflow === 'market-research') {
            // Prepare Step 1.5. The handler owns scope checks and returns its own error envelope.
            return app(\Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchWorkflow::class)
                ->handle($action, $method, $input, $actor);
        }
        if ($workflow === 'planning') {
            try {
                return app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkflow::class)
                    ->handle($action, $method, $input, $actor);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error('planning.workflow.failed', [
                    'action' => $action,
                    'error' => $e->getMessage(),
                ]);

                return ['status' => 500, 'body' => ['error' => ['code' => 'planning_failed', 'message' => 'Planning lỗi cục bộ: '.$e->getMessage()]]];
            }
        }
        $routes = [
            'content-plans.stats' => false, 'content-plans.list' => false, 'content-plans.show' => false, 'content-plans.history' => false, 'content-plans.writers' => false,
            'content-plans.create' => true, 'content-plans.ideas' => true, 'content-plans.edit' => true, 'content-plans.exclude' => true, 'content-plans.include' => true,
            'content-plans.quarantine' => true, 'content-plans.cancel' => true, 'content-plans.publish' => true,
            'quarantine.list' => false, 'quarantine.add' => true, 'quarantine.restore' => true,
            // The keyword store as the Manager reads it (KeywordStoreService): numbers first, lists by page.
            'keyword-store.overview' => false, 'keyword-store.site' => false, 'keyword-store.search' => false, 'keyword-store.show' => false,
            'link-pool.list' => false, 'link-pool.candidates' => false, 'link-pool.replenish' => true, 'link-pool.match-plan' => true,
            'link-pool.match-tasks' => true, 'link-pool.unmatch' => true, 'link-pool.verify' => true,
            'link-pool.targets' => false, 'link-pool.needs' => false, 'link-pool.set-links' => true,
            'seo-audit.overview' => false, 'seo-audit.drafts' => false, 'seo-audit.edit' => true, 'seo-audit.review' => true,
            'seo-audit.remove' => true, 'seo-audit.publish' => true, 'seo-audit.publish-preview' => false,
            // V0.4 Plan V2: bindings + ledger, system hydration, registry apply, Quick Fix batches.
            'plan-v2.context' => false, 'plan-v2.dependencies' => false, 'plan-v2.hydrate' => true, 'plan-v2.apply' => true,
            // V0.4 owner corrections: Topic Group readiness + idempotent preparation (existing analysis pipeline).
            'topic-groups.status' => false, 'topic-groups.prepare' => true,
            // V0.5 WP9: native content execution via the External Agent article services (step-input is a read-only
            // dry compile sent as POST because it carries the outline/vocabulary/body of the running item).
            'generation.queue' => false, 'generation.item' => false, 'generation.step-input' => true, 'generation.submit' => true,
            // Design of a new product and its images (made by a Native Agent on the Manager's computer).
            'generation.concept-save' => true, 'generation.image-input' => false, 'generation.image-submit' => true,
            // Checks and small corrections of a written article, and the images in its sections.
            'generation.audit-read' => false, 'generation.audit-apply' => true,
            'generation.article-images' => false, 'generation.article-image-preview' => false, 'generation.article-images-plan' => true, 'generation.article-image-submit' => true, 'generation.article-image-decide' => true,
            // V0.6 Keyword Foundation, Master Strategy, Growth scope, Quick Fix Anchor/Link.
            'foundation.status' => false, 'foundation.overview' => false, 'foundation.review' => false, 'foundation.scope' => false,
            'foundation.remediation' => false, 'foundation.strategy' => false, 'foundation.agent-context' => false, 'foundation.link-preview' => false,
            'foundation.metrics' => false,
            'foundation.start' => true, 'foundation.batch' => true, 'foundation.inventory-export' => false, 'foundation.retrieve' => true,
            'foundation.auto-allow-preview' => false, 'foundation.auto-allow' => true,
            'foundation.propose' => true, 'foundation.decide' => true, 'foundation.keyword-edit' => true, 'foundation.apply' => true,
            'foundation.retry' => true, 'foundation.verify' => true, 'foundation.merge-pending' => true,
            'foundation.semantic-groups' => true, 'foundation.tag-index' => false,
            // B1 V5.1 production wiring: Generate Tags plan/save + Tag Review (website-scoped, ownership re-checked).
            'foundation.tags-status' => false, 'foundation.tags-plan' => false, 'foundation.tags-scan' => true, 'foundation.tags-save' => true, 'foundation.tags-review' => false, 'foundation.tags-resolve' => true, 'foundation.tags-resolve-batch' => true, 'foundation.strategy-save' => true, 'foundation.strategy-activate' => true, 'foundation.strategy-close-draft' => true,
            // Topics that exchange websites: names its websites itself, all of them checked against the connection scope.
            'foundation.strategy-swap-preview' => true, 'foundation.strategy-swap' => true,
            'foundation.direction' => true, 'foundation.ratio' => true, 'foundation.link-apply' => true, 'foundation.link-sync' => true,
            'foundation.site-context' => false, 'foundation.topic-proposals' => false, 'foundation.synthesize' => true,
            // KF V5.2 Manager Review: Skill Map structure (read only) + manual Nghi vấn handling.
            'foundation.review-structure' => false, 'foundation.doubt-resolve' => true,
            'foundation.orientation-save' => true, 'foundation.orientation-confirm' => true, 'foundation.orientation-dismiss-additions' => true,
            'industry.overview' => false, 'industry.site-summaries' => false, 'industry.workspace' => false,
            'industry.group-proposal' => false, 'industry.site-status' => false, 'industry.payload' => false,
            'industry.prepare-seed' => false,
            'industry.skill-catalog' => false, 'industry.skill-catalog-scaffold' => false,
            'industry.skill-catalog-compile-prompt' => true,
            'industry.group-proposal-save' => true, 'industry.group-proposal-confirm' => true,
            'industry.bind-site' => true, 'industry.confirm-site' => true, 'industry.confirm-setup' => true, 'industry.persist' => true,
            'industry.activate' => true, 'industry.compile-prompt' => true, 'industry.generate' => true,
            'industry.skill-catalog-save' => true, 'industry.skill-catalog-activate' => true,
            'industry.summary' => false, 'industry.direction-context' => false, 'industry.direction-draft-save' => true, 'industry.direction-confirm' => true, 'industry.direction-keep' => true, 'industry.direction-history' => false,
            'plan-v2.quick-fix-start' => true, 'plan-v2.quick-fix-status' => false, 'plan-v2.quick-fix-retry' => true, 'plan-v2.quick-fix-cancel' => true,
        ];
        $facts = $workflow === 'industry' ? \Omnichannel\Addons\ContentProjects\Services\BusinessFacts\BusinessFactsWorkflow::ACTIONS : [];
        if (isset($facts[$action])) {
            $routes[$key] = $facts[$action];
        }
        if (! array_key_exists($key, $routes)) {
            return $this->error(404, 'unknown_action', 'Unknown workflow action.');
        }
        if ($routes[$key] !== $write) {
            return $this->error(405, 'method_not_allowed', $routes[$key] ? 'Use POST.' : 'Use GET.');
        }

        $siteIds = $actor->siteIds;
        $siteId = $this->siteId($input);
        $needsSite = ! isset($facts[$action]) && ! in_array($key, [
            'content-plans.list', 'content-plans.show', 'content-plans.ideas', 'content-plans.edit', 'content-plans.exclude', 'content-plans.include', 'content-plans.quarantine', 'content-plans.cancel', 'content-plans.publish', 'content-plans.writers',
            'quarantine.list', 'keyword-store.overview', 'keyword-store.search', 'link-pool.match-plan', 'foundation.strategy-swap-preview', 'foundation.strategy-swap',
            'seo-audit.overview', 'seo-audit.drafts', 'seo-audit.edit', 'seo-audit.review', 'seo-audit.remove', 'seo-audit.publish', 'seo-audit.publish-preview',
            'plan-v2.quick-fix-status', 'plan-v2.quick-fix-retry', 'plan-v2.quick-fix-cancel',
            'industry.overview', 'industry.site-summaries', 'industry.workspace', 'industry.group-proposal',
            'industry.prepare-seed', 'industry.skill-catalog', 'industry.skill-catalog-scaffold',
            'industry.skill-catalog-compile-prompt',
            'industry.group-proposal-save', 'industry.group-proposal-confirm', 'industry.persist', 'industry.activate', 'industry.compile-prompt', 'industry.generate',
            'industry.skill-catalog-save', 'industry.skill-catalog-activate', 'industry.confirm-setup',
            'industry.direction-context', 'industry.direction-draft-save', 'industry.direction-confirm', 'industry.direction-keep', 'industry.direction-history', 'industry.summary',
        ], true);
        if ($siteId !== null && ! in_array($siteId, $siteIds, true)) {
            return $this->error(403, 'external_agent_site_scope_denied', 'Requested site is outside this connection scope.');
        }
        if ($needsSite && $siteId === null) {
            return $this->error(422, 'site_required', 'site_id is required.');
        }
        $lang = isset($input['data_language']) ? (string) $input['data_language'] : null;
        $uid = $actor->userId;

        $plan = null;
        if (str_starts_with($key, 'content-plans.') && ! in_array($action, ['stats', 'list', 'history', 'create', 'writers'], true)
            || in_array($key, ['link-pool.match-plan', 'link-pool.targets', 'link-pool.set-links'], true)) {
            $plan = $this->plans->find((string) ($input['plan_ref'] ?? ''), $siteIds);
            if (! $plan instanceof SeoContentPlan) {
                return $this->error(404, 'plan_not_found', 'Content Plan not found in your websites.');
            }
        }

        if (str_starts_with($key, 'foundation.')) {
            return $this->foundation($action, $input, $actor, (int) $siteId);
        }
        if (str_starts_with($key, 'keyword-store.')) {
            return $this->keywordStore($action, $input, array_values(array_map('intval', $siteIds)), $siteId);
        }
        if (str_starts_with($key, 'industry.')) {
            return $this->industry($action, $input, $actor, $siteId);
        }
        // V0.6 Unlock Gate (D-127): growth workflows need a website whose Keyword Foundation is ready.
        if (in_array($key, ['content-plans.create', 'plan-v2.context', 'plan-v2.apply'], true) && $siteId !== null
            && ! app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->isUnlocked($siteId)) {
            return $this->error(423, 'foundation_required', 'Website chưa hoàn thành Keyword Initialization: Growth Agent đang khóa. Bắt đầu Initialization trong Keyword Foundation.');
        }

        // Same rule as Planning V2: a content plan is created, filled or published only when the whole cluster finished
        // Prepare, not just this website. Reads, removing items and cancelling stay open.
        if (in_array($key, self::PLAN_WRITES, true)) {
            try {
                if ($plan instanceof SeoContentPlan) {
                    app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkflow::class)->assertPlanSessionEligible($plan, (int) ($actor->accountOwnerId ?? 0));
                }
                app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareGate::class)->assertReady((int) ($actor->accountOwnerId ?? 0), array_values(array_map('intval', $siteIds)), $key);
            } catch (\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningPrepareBlockedException $e) {
                return ['status' => 423, 'body' => ['error' => ['code' => $e->errorCode(), 'message' => $e->getMessage()], 'prepare' => $e->readiness()]];
            }
        }

        if (str_starts_with($key, 'generation.')) {
            return $this->generation($action, $input, $actor, (int) $siteId);
        }

        return match ($key) {
            'content-plans.stats' => $this->ok(['stats' => $this->candidates->stats($siteId, $lang, (string) ($input['article_scope'] ?? '')),
                'allocation' => isset($input['count']) ? $this->candidates->allocation($siteId, $lang, (string) ($input['article_scope'] ?? ''), (int) $input['count'], (int) ($input['rewrite_percent'] ?? 50)) : null]),
            'content-plans.list' => $this->ok(['plans' => $this->plans->list($siteIds, $siteId, (int) ($input['limit'] ?? 50))]),
            'content-plans.show' => $this->ok(['plan' => $this->plans->present($plan), 'history' => $this->plans->history($siteId ?? (int) $plan->site_id, $plan->items()->when($siteId !== null, static fn ($q) => $q->where('site_id', $siteId))->get()->map->ref()->all(), (int) $plan->id)]),
            'content-plans.history' => $this->ok(['history' => $this->plans->history($siteId, array_slice((array) ($input['refs'] ?? []), 0, 500))]),
            'content-plans.writers' => $this->ok(['writers' => app(ContentProjectWriterMonthlyCapacityService::class)->writerSelectorPayload(((string) ($input['month'] ?? now()->format('Y-m'))).'-01')]),
            'content-plans.create' => $this->plans->create($siteId, $input, $uid),
            'content-plans.ideas' => $this->plans->saveIdeas($plan, array_values((array) ($input['ideas'] ?? [])), ($input['regen'] ?? false) === true, array_values((array) ($input['skill_versions'] ?? [])), $siteId, $uid, is_array($input['context'] ?? null) ? $input['context'] : null),
            'content-plans.edit' => $this->plans->editItem($plan, (string) ($input['ref'] ?? ''), (array) ($input['fields'] ?? []), $siteId),
            'content-plans.exclude' => $this->plans->setExcluded($plan, array_values((array) ($input['refs'] ?? [])), true, $siteId, is_array($input['reason'] ?? null) ? $input['reason'] : null, $uid),
            'content-plans.include' => $this->plans->setExcluded($plan, array_values((array) ($input['refs'] ?? [])), false, $siteId, null, $uid),
            'content-plans.quarantine' => $this->plans->quarantineItems($plan, array_values((array) ($input['refs'] ?? [])), isset($input['reason']) ? (string) $input['reason'] : null, $uid),
            'content-plans.cancel' => $this->plans->cancel($plan),
            'content-plans.publish' => $this->publisher->publish($plan, (string) ($input['month'] ?? ''), array_values((array) ($input['writer_ids'] ?? [])), $uid),

            'quarantine.list' => $this->ok($this->quarantine->list($siteId !== null ? [$siteId] : $siteIds, isset($input['object_type']) ? (string) $input['object_type'] : null, (int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 50))),
            'quarantine.add' => $this->ok($this->quarantine->quarantine($siteId, (string) ($input['object_type'] ?? 'article'), array_values((array) ($input['ids'] ?? [])), isset($input['reason']) ? (string) $input['reason'] : null, $uid,
                ($input['block'] ?? false) === true ? \Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine::SOURCE_MANAGER_BLOCK : \Omnichannel\Addons\ContentProjects\Models\SeoContentQuarantine::SOURCE_CONTENT_PLAN)),
            'quarantine.restore' => $this->ok($this->quarantine->restore($siteId, (string) ($input['object_type'] ?? 'article'), array_values((array) ($input['ids'] ?? [])), $uid)),

            'link-pool.list' => $this->ok($this->pool->list($siteId, isset($input['status']) ? (string) $input['status'] : null)),
            'link-pool.candidates' => $this->ok($this->pool->candidates($siteId, $lang, (int) ($input['limit'] ?? 300))),
            'link-pool.replenish' => $this->pool->replenish($siteId, $lang, array_values((array) ($input['entries'] ?? [])), $uid),
            'link-pool.match-plan' => $this->pool->matchPlan($plan, array_values((array) ($input['matches'] ?? []))),
            'link-pool.match-tasks' => $this->pool->matchTasks($siteId, array_values((array) ($input['matches'] ?? []))),
            'link-pool.targets' => $this->plans->linkTargets($plan, (int) $siteId, array_values(array_filter(is_array($input['refs'] ?? null) ? $input['refs'] : explode(',', (string) ($input['refs'] ?? '')))), (int) ($input['per_item'] ?? 6)),
            'link-pool.needs' => $this->plans->linkNeeds(array_values(array_filter(array_map(fn (string $r): ?SeoContentPlan => $this->plans->find(trim($r), $siteIds), array_slice(explode(',', (string) ($input['plan_refs'] ?? '')), 0, 20)))), (int) $siteId),
            'link-pool.set-links' => $this->plans->setLinks($plan, (int) $siteId, (string) ($input['ref'] ?? ''), array_values((array) ($input['links'] ?? [])), $uid),
            'link-pool.unmatch' => $this->pool->unmatch($siteId, array_map('intval', (array) ($input['requirement_ids'] ?? []))),
            'link-pool.verify' => $this->pool->verify($siteId),

            'seo-audit.overview' => $this->ok($this->seoAudit->overview($siteIds, $siteId, isset($input['month']) ? (string) $input['month'] : null, $this->user($uid))),
            'seo-audit.drafts' => $this->ok($this->seoAudit->drafts($siteId !== null ? [$siteId] : $siteIds, $input)),
            'seo-audit.edit' => $this->seoAudit->edit($siteIds, (int) ($input['task_id'] ?? 0), (array) ($input['attributes'] ?? []), $uid),
            'seo-audit.review' => $this->seoAudit->review($siteIds, array_map('intval', (array) ($input['task_ids'] ?? [])), ($input['reviewed'] ?? true) !== false, $uid),
            'seo-audit.remove' => $this->seoAudit->remove($siteIds, array_map('intval', (array) ($input['task_ids'] ?? [])), isset($input['note']) ? (string) $input['note'] : null, $uid),
            'seo-audit.publish' => $this->seoAudit->publish($siteIds, $input, $this->user($uid)),
            'seo-audit.publish-preview' => $this->seoAudit->publishPreview($siteIds, $input),

            'plan-v2.context' => $this->ok([
                'site_ref' => 'site:'.$siteId,
                'data_language' => $lang,
                'bindings' => app(PlanV2ContextService::class)->bindings($siteId, $lang, (string) ($input['article_scope'] ?? 'outside_projects')),
                'semantic' => ($input['include_semantic'] ?? '1') !== '0' ? app(PlanV2ContextService::class)->semantic($siteId) : null,
                'ledger' => isset($input['ledger_key']) ? app(PlanV2ContextService::class)->ledger((int) $actor->connectionId, (string) $input['ledger_key'], $siteId) : null,
            ]),
            'plan-v2.hydrate' => $this->ok(app(PlanV2HydrationService::class)->hydrate($siteId, $lang, array_values((array) ($input['refs'] ?? [])))),
            // V0.5 WP7: complete affected-resource list for one record (Manager inspection; same aggregation).
            'plan-v2.dependencies' => $this->ok(['records' => app(\Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2DependencyAnalysisService::class)
                ->analyze($siteId, $lang, array_slice(array_values(array_map('strval', (array) ($input['refs'] ?? []))), 0, 5), 5000)]),
            'plan-v2.apply' => app(PlanV2ApplyService::class)->apply($siteId, $lang, $input, $uid),
            'plan-v2.quick-fix-start' => app(QuickFixBatchService::class)->start($siteId, $input, $uid),
            'plan-v2.quick-fix-status' => app(QuickFixBatchService::class)->status($siteIds, (string) ($input['run_ref'] ?? '')),
            'topic-groups.status' => $this->ok(app(TopicGroupReadinessService::class)->status($siteId, isset($input['data_language']) ? (string) $input['data_language'] : null)),
            'topic-groups.prepare' => app(TopicGroupReadinessService::class)->prepare($siteId, isset($input['data_language']) ? (string) $input['data_language'] : null, ($input['refresh'] ?? false) === true),
            'plan-v2.quick-fix-retry' => app(QuickFixBatchService::class)->retry($siteIds, (string) ($input['run_ref'] ?? ''), $uid),
            'plan-v2.quick-fix-cancel' => app(QuickFixBatchService::class)->cancel($siteIds, (string) ($input['run_ref'] ?? '')),
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    private function generation(string $action, array $input, ExternalAgentManagerActor $actor, int $siteId): array
    {
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService::class);
        try {
            return match ($action) {
                'queue' => $this->ok($svc->queue($siteId, isset($input['month']) ? (string) $input['month'] : null, array_map('intval', (array) ($input['task_ids'] ?? [])), (int) ($input['limit'] ?? 200))),
                'item' => $this->ok($svc->item($siteId, (int) ($input['task_id'] ?? 0), filter_var($input['regenerate_existing'] ?? false, FILTER_VALIDATE_BOOLEAN))),
                'step-input' => $this->ok($svc->stepInput($svc->context($actor, $siteId), $siteId, $input)),
                'submit' => $this->ok($svc->submit($svc->context($actor, $siteId), $siteId, $input, $actor->userId)),
                'concept-save' => $this->ok($svc->conceptSave($siteId, $input)),
                'image-input' => $this->ok($svc->imageInput($siteId, $input)),
                'image-submit' => $this->ok($svc->imageSubmit($siteId, $input, $actor->userId)),
                'audit-read' => $this->ok($svc->auditRead($siteId, $input)),
                'audit-apply' => $this->ok($svc->auditApply($siteId, $input, $actor->userId)),
                'article-images' => $this->ok($svc->articleImages('read', $siteId, $input, $actor->userId)),
                'article-image-preview' => $this->ok($svc->articleImages('preview', $siteId, $input, $actor->userId)),
                'article-images-plan' => $this->ok($svc->articleImages('plan', $siteId, $input, $actor->userId)),
                'article-image-submit' => $this->ok($svc->articleImages('submit', $siteId, $input, $actor->userId)),
                'article-image-decide' => $this->ok($svc->articleImages('decide', $siteId, $input, $actor->userId)),
            };
        } catch (\InvalidArgumentException $e) {
            return $this->error(422, 'validation_failed', $e->getMessage());
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e; // infrastructure failure: not a business refusal
        } catch (\RuntimeException $e) {
            $code = (int) $e->getCode();
            $msg = $e->getMessage();
            $errorCode = preg_match('/^([A-Z_]{6,}):/', $msg, $m) === 1 ? strtolower($m[1]) : 'generation_refused';

            return $this->error(in_array($code, [403, 404, 409, 422], true) ? $code : 409, $errorCode, $msg);
        }
    }

    /**
     * V0.6 Keyword Foundation / Master Strategy / Growth scope / Quick Fix link (Manager actions, website-scoped).
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    private function foundation(string $action, array $input, ExternalAgentManagerActor $actor, int $siteId): array
    {
        $f = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class);
        $st = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService::class);
        $scope = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService::class);
        $run = (string) ($input['run_ref'] ?? '');
        $uid = $actor->userId;
        $lang = isset($input['data_language']) ? (string) $input['data_language'] : null;
        try {
            return match ($action) {
                'status' => $this->ok($f->status($siteId)),
                'overview' => $this->ok($f->overview($siteId, (int) ($input['topic_limit'] ?? 300), \Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::languageVariants($lang))),
                'start' => $this->ok($f->start($siteId, $uid, ($input['restart'] ?? false) === true, (string) ($input['scope'] ?? \Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::AUDIT_FULL), isset($input['survey_prompt']) ? (string) $input['survey_prompt'] : null)),
                'merge-pending' => $this->ok($f->mergePending($siteId, $run, $uid)),
                'semantic-groups' => $this->ok($f->semanticGroups($siteId, $run, $lang, isset($input['policy']) ? (string) $input['policy'] : null)),
                'tag-index' => $this->ok(['tags' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->tagIndexForSite($siteId)]),
                'tags-status' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->statusForSite($siteId)),
                'tags-plan' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->planForSite($siteId, ($input['mode'] ?? null) === 'regenerate_review')),
                'tags-scan' => $this->ok($f->scanTags($siteId, $f->assertCurrentRun($siteId, $run))),
                'tags-save' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->saveGeneratedForSite($siteId, array_values(array_filter((array) ($input['lines'] ?? []), 'is_array')), $uid, isset($input['request_ref']) ? (string) $input['request_ref'] : null, ($input['mode'] ?? null) === 'regenerate_review')),
                'tags-review' => $this->ok(['tags' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->reviewForSite($siteId), 'status' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->statusForSite($siteId)]),
                'tags-resolve' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->resolveReview($siteId, (int) ($input['tag_id'] ?? 0), (string) ($input['action'] ?? ''), isset($input['into_tag_id']) && is_numeric($input['into_tag_id']) ? (int) $input['into_tag_id'] : null, $uid) + ['status' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->statusForSite($siteId)]),
                'tags-resolve-batch' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\RangeTagService::class)->resolveReviewBatch($siteId, array_values(array_filter((array) ($input['decisions'] ?? []), 'is_array')), $uid)),
                'batch' => $this->ok($f->batch($siteId, $run, (int) ($input['size'] ?? 100), \Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::languageVariants($lang))),
                'inventory-export' => $this->ok($f->inventoryExport(
                    $siteId,
                    $run,
                    (int) ($input['limit'] ?? \Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::MAX_EXPORT_CHUNK),
                    isset($input['after_id']) && is_numeric($input['after_id']) ? (int) $input['after_id'] : null,
                    \Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::languageVariants($lang),
                )),
                'retrieve' => $this->ok($f->retrieve(
                    $siteId,
                    $run,
                    array_values((array) ($input['keyword_ids'] ?? $input['refs'] ?? [])),
                    isset($input['batch_no']) && is_numeric($input['batch_no']) ? (int) $input['batch_no'] : null,
                )),
                'site-context' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSiteContextService::class)->compose($siteId)),
                'topic-proposals' => $this->ok($f->topicProposals($siteId, $run)),
                'synthesize' => $this->ok($f->synthesize($siteId, $run)),
                'orientation-save' => $this->ok($f->saveOrientationDraft($siteId, $input, $uid)),
                'orientation-confirm' => $this->ok($f->confirmOrientations($siteId, $uid, isset($input['directions']) ? $input : null)),
                'orientation-dismiss-additions' => $this->ok($f->dismissProposedAdditions($siteId, $uid, isset($input['note']) ? (string) $input['note'] : null)),
                'propose' => $this->ok($f->propose($siteId, $run, array_values(array_filter((array) ($input['items'] ?? []), 'is_array')), (array) ($input['meta'] ?? []))),
                'review' => $this->ok($f->review($siteId, $run, $input)),
                'auto-allow-preview' => $this->ok($f->autoAllow($siteId, $f->assertCurrentRun($siteId, $run), false)),
                'auto-allow' => $this->ok($f->autoAllow($siteId, $f->assertCurrentRun($siteId, $run), true, $uid)),
                'decide' => $this->ok($f->decide($siteId, $run, $input, $uid)),
                'keyword-edit' => $this->ok($f->editReviewKeyword($siteId, $f->assertCurrentRun($siteId, $run), (int) ($input['ledger_id'] ?? 0), (string) ($input['phrase'] ?? ''))),
                'review-structure' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationReviewModel::class)->structure($siteId, ($input['mode'] ?? 'preview') === 'official' ? null : $f->assertCurrentRun($siteId, $run), (string) ($input['mode'] ?? 'preview'))),
                'doubt-resolve' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationReviewModel::class)->resolveDoubt($siteId, $f->assertCurrentRun($siteId, $run), array_values((array) ($input['ledger_ids'] ?? [])), (string) ($input['action'] ?? ''), isset($input['skill_node_id']) ? (string) $input['skill_node_id'] : null, array_values((array) ($input['tag_ids'] ?? [])), $uid) + ['coverage' => $f->status($siteId)['coverage'] ?? null]),
                'apply' => $this->ok($f->apply($siteId, $run, $uid)),
                'retry' => $this->ok($f->retry($siteId, $run)),
                'verify' => $this->ok($f->verify($siteId, $run, $uid)),
                'scope' => $this->ok($scope->stats($siteId, $lang)),
                'remediation' => $this->ok($this->remediation($scope, $siteId, $lang, $input)),
                'strategy' => $this->ok((static function () use ($st, $f, $siteId, $input): array {
                    $status = $f->status($siteId);
                    $annotate = static function (?array $rev) use ($status): ?array {
                        if ($rev === null) {
                            return null;
                        }
                        $source = (string) (($rev['provenance']['source'] ?? ''));
                        if ($source === 'strategy_orientation_confirm') {
                            return $rev + ['legacy' => false, 'methodology_current' => true];
                        }
                        $legacySource = in_array($source, ['agent_initialization', 'agent_post_survey_rc2', 'reopen_review'], true);
                        $legacy = $legacySource || (bool) ($rev['legacy'] ?? false);
                        // Do not auto-invalidate an active Strategy solely by version — only by legacy provenance.
                        if (! $legacy) {
                            return $rev + ['legacy' => false, 'methodology_current' => true];
                        }

                        return $rev + [
                            'legacy' => true,
                            'methodology_current' => false,
                            'legacy_reason' => 'pre_twostage_or_rc_draft',
                        ];
                    };
                    $active = $annotate($st->active($siteId));
                    $draft = $annotate($st->draft($siteId));
                    if ($draft !== null) {
                        $draft['has_changes'] = $st->draftHasChanges($siteId, $draft, $active);
                    }

                    return [
                        'active' => $active,
                        'draft' => $draft,
                        'history' => $st->history($siteId),
                        'version' => isset($input['version']) ? $annotate($st->version($siteId, (int) $input['version'])) : null,
                        'legacy_execution' => (bool) ($status['legacy_execution'] ?? false),
                        'current_methodology' => $status['current_methodology'] ?? null,
                    ];
                })()),
                'agent-context' => $this->ok([
                    'strategy' => $st->agentContext($siteId, isset($input['direction_id']) ? (string) $input['direction_id'] : null),
                    'foundation' => ['unlocked' => $f->isUnlocked($siteId)],
                    'scope' => $scope->stats($siteId, $lang),
                    'site_context' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationSiteContextService::class)
                        ->compose($siteId, $actor->siteIds),
                    'primary_domain' => app(\Omnichannel\Addons\Seo\Services\SeoMainDomainService::class)
                        ->scopedEcosystem((int) ($actor->accountOwnerId ?? 0), $actor->siteIds, $siteId),
                    'industry_context' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class)
                        ->payloadForSite($siteId, ($input['compact'] ?? false) === true),
                ]),
                'strategy-save' => $this->ok($st->saveDraftIfChanged($siteId, $input, $uid)),
                'strategy-close-draft' => $this->ok(['closed' => $st->closeEmptyDraft($siteId, (int) ($input['version'] ?? 0), $uid)]),
                'strategy-swap-preview', 'strategy-swap' => $this->strategySwap($action === 'strategy-swap', $input, $actor, $st),
                'strategy-activate' => $this->ok((static function () use ($st, $f, $siteId, $input, $uid): array {
                    $version = (int) ($input['version'] ?? 0);
                    if ($f->strategyAddsTopics($siteId, $version)) {
                        $f->assertStrategyExpansionAllowed($siteId);
                    }

                    return ['active' => $st->activate($siteId, $version, $uid), 'status' => $f->status($siteId)];
                })()),
                'direction' => $this->ok((static function () use ($st, $f, $siteId, $input, $uid): array {
                    if ((string) ($input['op'] ?? '') === 'add') {
                        $f->assertStrategyExpansionAllowed($siteId);
                    }

                    return ['active' => $st->changeDirection($siteId, (string) ($input['op'] ?? ''), (array) ($input['direction'] ?? []), $uid, isset($input['provenance']) && is_array($input['provenance']) ? $input['provenance'] : null)];
                })()),
                'ratio' => $this->ok(['active' => $st->setRatio($siteId, $input['new_article_ratio'] ?? null, $uid)]),
                'link-preview' => $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\Foundation\QuickFixLinkService::class)->preview($siteId, (int) ($input['link_id'] ?? 0), isset($input['run_ref']) && $input['run_ref'] !== '' ? (string) $input['run_ref'] : null)),
                'link-apply' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\QuickFixLinkService::class)->apply($siteId, $input, $uid),
                'link-sync' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\QuickFixLinkService::class)->sync($siteId, $input, $uid),
                'metrics' => $this->ok((static function () use ($siteId, $actor, $input): array {
                    $industry = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class)->siteStatus($siteId);
                    $key = (string) ($industry['industry_context_key'] ?? '');
                    $ownerId = (int) ($actor->accountOwnerId ?? 0);
                    if ($key === '' || $ownerId <= 0) {
                        return [
                            'available' => false,
                            'reason' => 'industry_or_owner_missing',
                            'industry_coverage' => ['available' => false],
                            'node_coverage' => ['available' => false],
                        ];
                    }
                    $metrics = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryAlignmentMetricsService::class)
                        ->forSite($siteId, $key, $ownerId);

                    // Asked for only when the Agent proposes how to widen the Skill Map.
                    if (filter_var($input['demand'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                        $metrics['search_demand'] = app(\Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService::class)
                            ->searchDemand($siteId, (string) \Illuminate\Support\Facades\DB::connection(config('database.default'))->table('sites')->where('id', $siteId)->value('domain'));
                    }

                    return ['available' => true] + $metrics;
                })()),
            };
        } catch (\InvalidArgumentException $e) {
            $msg = $e->getMessage();

            return $this->error(422, preg_match('/^([A-Z_]{6,}):/', $msg, $m) === 1 ? strtolower($m[1]) : 'validation_failed', $msg);
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $code = (int) $e->getCode();

            return $this->error(in_array($code, [403, 404, 409, 422, 423], true) ? $code : 409, preg_match('/^([A-Z_]{6,}):/', $msg, $m) === 1 ? strtolower($m[1]) : 'foundation_refused', $msg);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $siteIds  websites of the connection
     * @return array{status: int, body: array<string, mixed>}
     */
    private function keywordStore(string $action, array $input, array $siteIds, ?int $siteId): array
    {
        $store = app(\Omnichannel\Addons\ContentProjects\Services\Keywords\KeywordStoreService::class);
        $sites = \Illuminate\Support\Facades\DB::connection(config('database.default'))->table('sites')->whereIn('id', $siteIds)->orderBy('id')->pluck('domain', 'id')
            ->mapWithKeys(static fn ($d, $id): array => [(int) $id => (string) $d])->all();

        return match ($action) {
            'overview' => $this->ok($store->overview($sites)),
            'site' => $this->ok($store->site((int) $siteId, $sites[$siteId] ?? '')),
            'search' => $this->ok($store->search($siteId !== null ? [$siteId => $sites[$siteId] ?? ''] : $sites, $input)),
            'show' => ($row = $store->show((int) $siteId, (int) ($input['keyword_id'] ?? 0), $sites)) !== null ? $this->ok($row) : $this->error(404, 'keyword_not_found', 'Từ khóa không có trong kho của website này.'),
        };
    }

    /**
     * {swaps: [{site_a, topic_a, site_b, topic_b}], versions: [{site_id, version}]} for both the check and the save.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    private function strategySwap(bool $save, array $input, ExternalAgentManagerActor $actor, \Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService $st): array
    {
        $swaps = [];
        foreach (is_array($input['swaps'] ?? null) ? $input['swaps'] : [] as $s) {
            $x = is_array($s) ? ['site_a' => (int) ($s['site_a'] ?? 0), 'topic_a' => (string) ($s['topic_a'] ?? ''), 'site_b' => (int) ($s['site_b'] ?? 0), 'topic_b' => (string) ($s['topic_b'] ?? '')] : null;
            if ($x === null || $x['site_a'] <= 0 || $x['site_b'] <= 0 || $x['site_a'] === $x['site_b'] || $x['topic_a'] === '' || $x['topic_b'] === '') {
                return $this->error(422, 'strategy_swap_invalid', 'Mỗi lượt hoán đổi cần hai chủ đề của hai website khác nhau.');
            }
            $swaps[] = $x;
        }
        if ($swaps === [] || count($swaps) > $st::MAX_SWAPS) {
            return $this->error(422, 'strategy_swap_invalid', 'Cần từ 1 đến '.$st::MAX_SWAPS.' lượt hoán đổi.');
        }
        if (array_diff($st::swapSites($swaps), array_map('intval', $actor->siteIds)) !== []) {
            return $this->error(403, 'external_agent_site_scope_denied', 'Requested site is outside this connection scope.');
        }
        $versions = [];
        foreach (is_array($input['versions'] ?? null) ? $input['versions'] : [] as $v) {
            if (is_array($v)) {
                $versions[(int) ($v['site_id'] ?? 0)] = (int) ($v['version'] ?? 0);
            }
        }

        return $this->ok($save ? $st->swapTopics($swaps, $versions, $actor->userId)
            : app(\Omnichannel\Addons\ContentProjects\Services\Foundation\TopicSwapChecks::class)->forPlan($st->planSwaps($swaps, $versions)));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    private function industry(string $action, array $input, ExternalAgentManagerActor $actor, ?int $siteId): array
    {
        $svc = app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class);
        $scopeSites = array_map('intval', $actor->siteIds);
        $ownerId = $actor->accountOwnerId;
        try {
            if (isset(\Omnichannel\Addons\ContentProjects\Services\BusinessFacts\BusinessFactsWorkflow::ACTIONS[$action])) {
                return $this->ok(app(\Omnichannel\Addons\ContentProjects\Services\BusinessFacts\BusinessFactsWorkflow::class)->handle($action, $input, $actor));
            }

            return match ($action) {
                'overview' => $this->ok($svc->overview($scopeSites, $ownerId)),
                'site-summaries' => $this->ok($svc->siteSummaries(
                    isset($input['site_ids']) && is_array($input['site_ids'])
                        ? array_values(array_intersect(array_map('intval', $input['site_ids']), $scopeSites))
                        : $scopeSites
                )),
                'workspace' => $this->ok($svc->getWorkspace((string) ($input['key'] ?? ''), $ownerId, $scopeSites)),
                'group-proposal' => $this->ok(['latest' => $svc->latestGroupProposal($actor->userId)]),
                'site-status' => $this->ok($svc->siteStatus((int) $siteId)),
                'payload' => $this->ok($svc->payloadForSite((int) $siteId, ($input['compact'] ?? false) === true)),
                'prepare-seed' => $this->ok($svc->prepareGenerationSeed(
                    (string) ($input['key'] ?? ''),
                    (string) ($input['name'] ?? ''),
                    isset($input['site_ids']) && is_array($input['site_ids'])
                        ? array_values(array_intersect(array_map('intval', $input['site_ids']), $scopeSites))
                        : $scopeSites,
                    $ownerId,
                )),
                'group-proposal-save' => $this->ok($svc->saveGroupProposal((array) ($input['proposal'] ?? $input), $actor->userId)),
                'group-proposal-confirm' => $this->ok($svc->confirmGroupProposal((int) ($input['proposal_id'] ?? 0), $actor->userId, $scopeSites)),
                'bind-site' => $this->ok((static function () use ($svc, $siteId, $input): array {
                    $svc->bindSite((int) $siteId, (string) ($input['key'] ?? ''));

                    return $svc->siteStatus((int) $siteId);
                })()),
                'confirm-site' => $this->ok($svc->confirmSite((int) $siteId, $actor->userId)),
                'confirm-setup' => $this->ok($svc->confirmIndustrySetup(
                    (string) ($input['key'] ?? ''),
                    $actor->userId,
                    $scopeSites,
                )),
                'persist' => $this->ok($svc->persistGenerated(
                    (string) ($input['type'] ?? 'core'),
                    (string) ($input['key'] ?? ''),
                    (string) ($input['name'] ?? ''),
                    (array) ($input['context'] ?? []),
                    isset($input['expiry_preset']) ? (string) $input['expiry_preset'] : null,
                    $input['expires_at_custom'] ?? null,
                    ($input['activate'] ?? false) === true,
                    $ownerId,
                )),
                'activate' => $this->ok($svc->activateRevision((int) ($input['revision_id'] ?? 0), $ownerId)),
                'compile-prompt' => $this->ok($svc->compilePrompt(
                    (string) ($input['type'] ?? 'core'),
                    (string) ($input['name'] ?? $input['context_name'] ?? ''),
                    isset($input['language']) ? (string) $input['language'] : 'vi',
                    isset($input['market']) ? (string) $input['market'] : null,
                    isset($input['notes']) ? (string) $input['notes'] : null,
                    isset($input['key']) ? (string) $input['key'] : null,
                    $ownerId,
                )),
                'generate' => $this->ok($svc->generate(
                    (string) ($input['type'] ?? 'core'),
                    (string) ($input['name'] ?? $input['context_name'] ?? ''),
                    isset($input['language']) ? (string) $input['language'] : 'vi',
                    isset($input['market']) ? (string) $input['market'] : null,
                    isset($input['notes']) ? (string) $input['notes'] : null,
                    isset($input['key']) ? (string) $input['key'] : null,
                    ($input['persist'] ?? false) === true,
                    ($input['activate'] ?? false) === true,
                    $ownerId,
                )),
                'skill-catalog' => $this->ok((static function () use ($svc, $input, $ownerId, $scopeSites): array {
                    $key = (string) ($input['key'] ?? '');
                    $ws = $svc->getWorkspace($key, $ownerId, $scopeSites);

                    return is_array($ws['skill_catalog'] ?? null) ? $ws['skill_catalog'] : ['available' => false];
                })()),
                'skill-catalog-scaffold' => $this->ok([
                    'catalog' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class)
                        ->scaffoldFromIndustry((string) ($input['key'] ?? ''), (int) $ownerId),
                ]),
                'skill-catalog-compile-prompt' => $this->ok(
                    app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class)
                        ->compileSemanticPrompt(
                            (string) ($input['key'] ?? ''),
                            (int) $ownerId,
                            isset($input['notes']) ? (string) $input['notes'] : null,
                            isset($input['language']) ? (string) $input['language'] : 'vi',
                        )
                ),
                'skill-catalog-save' => $this->ok([
                    'draft' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class)->saveDraft(
                        (string) ($input['key'] ?? ''),
                        (int) $ownerId,
                        (array) ($input['catalog'] ?? $input['nodes_payload'] ?? []),
                        $actor->userId,
                        is_array($input['provenance'] ?? null) ? $input['provenance'] : [],
                    ),
                ]),
                'skill-catalog-activate' => $this->ok([
                    'active' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustrySkillCatalogService::class)->activate(
                        (string) ($input['key'] ?? ''),
                        (int) ($input['catalog_revision'] ?? 0),
                        (int) $ownerId,
                        $actor->userId,
                    ),
                ]),
                'summary' => $this->ok($svc->summary((string) ($input['key'] ?? ''), (int) $ownerId, $scopeSites)),
                'direction-context' => $this->ok($svc->directionContext((string) ($input['key'] ?? ''), (int) $ownerId, $scopeSites)),
                'direction-draft-save' => $this->ok($svc->saveDirectionDrafts((string) ($input['key'] ?? ''), (array) ($input['items'] ?? []), $actor->userId, (int) $ownerId, $scopeSites)),
                'direction-confirm' => $this->ok($svc->confirmDirections((string) ($input['key'] ?? ''), (array) ($input['items'] ?? []), $actor->userId, (int) $ownerId, $scopeSites)),
                'direction-keep' => $this->ok($svc->keepDirections((string) ($input['key'] ?? ''), array_values(array_map('intval', (array) ($input['site_ids'] ?? []))), $actor->userId, (int) $ownerId, $scopeSites)),
                'direction-history' => $this->ok(['versions' => $svc->directionHistory((string) ($input['key'] ?? ''), (int) ($input['site_id'] ?? 0), (int) $ownerId, $scopeSites)]),
                default => $this->error(404, 'unknown_action', 'Unknown industry action.'),
            };
        } catch (\InvalidArgumentException $e) {
            $msg = $e->getMessage();

            return $this->error(422, preg_match('/^([A-Z_]{6,}):/', $msg, $m) === 1 ? strtolower($m[1]) : 'validation_failed', $msg);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $code = (int) $e->getCode();

            return $this->error(in_array($code, [403, 404, 409, 422, 423], true) ? $code : 409, preg_match('/^([A-Z_]{6,}):/', $msg, $m) === 1 ? strtolower($m[1]) : 'industry_refused', $msg);
        }
    }

    /** @return array<string, mixed> remediation scope: excluded articles (with reasons) + anchor backlog */
    private function remediation(\Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService $scope, int $siteId, ?string $lang, array $input): array
    {
        $page = max(1, (int) ($input['page'] ?? 1));
        $per = max(1, min(200, (int) ($input['per_page'] ?? 50)));
        $reasons = $scope->articleReasons($siteId, $lang);
        $ids = array_slice(array_keys($reasons), ($page - 1) * $per, $per);
        $titles = $ids === [] ? [] : \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('articles')->whereIn('id', $ids)->get(['id', 'title', 'status'])->keyBy('id');
        $articles = [];
        foreach ($ids as $id) {
            $a = $titles[$id] ?? null;
            $articles[] = ['ref' => 'article:'.$id, 'title' => $a ? (string) $a->title : null, 'status' => $a ? (string) $a->status : null] + $reasons[$id];
        }

        return ['articles' => ['items' => $articles, 'total' => count($reasons), 'page' => $page, 'per_page' => $per],
            'anchor_links' => $scope->anchorBacklog($siteId, (int) ($input['links_page'] ?? 1), $per)];
    }

    private function user(int $id): User
    {
        return User::query()->findOrFail($id);
    }

    /** @param array<string, mixed> $input */
    private function siteId(array $input): ?int
    {
        $raw = trim((string) ($input['site_id'] ?? ''));
        if (preg_match('/^site:(\d+)$/i', $raw, $m) === 1) {
            $raw = $m[1];
        }

        return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function ok(array $body): array
    {
        return ['status' => 200, 'body' => $body];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}
