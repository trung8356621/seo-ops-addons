<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;

final class PlanningWorkflow
{
    public function __construct(
        private readonly PlanningOverviewService $overview,
        private readonly PlanningGscService $gsc,
        private readonly PlanningCapacityService $capacity,
        private readonly PlanningSessionService $sessions,
        private readonly PlanningAgentService $agent,
        private readonly PlanningContentService $plans,
        private readonly PlanningIdeaBridge $ideas,
        private readonly PlanningExecutionService $execution,
        private readonly PlanningArchiveService $archive,
        private readonly PlanningLinkKeywordService $links,
        private readonly PlanningHistoryService $history,
        private readonly PlanningCatalogService $catalog,
    ) {}

    /** @return array<string, bool> action => isWrite */
    public static function routes(): array
    {
        return [
            'bootstrap' => false,
            'overview' => false,
            'gsc-status' => false,
            'gsc-mapping-preview' => false,
            'gsc-mapping-confirm' => true,
            'gsc-sync' => true,
            'gsc-sync-all' => true,
            'gsc-retry' => true,
            'gsc-retry-failed' => true,
            'gsc-run-status' => false,
            'gsc-blank' => true,
            'settings' => false,
            'settings-save' => true,
            'sessions' => false,
            'session-show' => false,
            'session-create' => true,
            'session-revise' => true,
            'session-approve' => true,
            'session-cancel' => true,
            'agent-context' => false,
            'agent-validate' => true,
            'agent-manual' => false,
            'agent-persist' => true,
            'agent-validate-ideas' => true,
            'catalog' => false,
            'keyword-search' => false,
            'article-search' => false,
            'plans' => false,
            'plan-show' => false,
            'plan-create' => true,
            'plan-add-items' => true,
            'plan-approve-item' => true,
            'plan-save-proposal' => true,
            'plan-candidates' => false,
            'plan-approve-bulk' => true,
            'plan-remove-item' => true,
            'ideas' => false,
            'ideas-add' => true,
            'ideas-intake' => true,
            'ideas-generate' => true,
            'ideas-history' => false,
            'ideas-consume' => true,
            'ideas-propose' => true,
            'execution-preview' => true,
            'execution-confirm' => true,
            'execution-cancel' => true,
            'archive-progress' => false,
            'link-attach' => true,
            'link-validate' => false,
            'rank-preview' => false,
            'rank-dispatch' => true,
            'history' => false,
            'history-compare' => false,
            'compatibility' => false,
            'session-start' => true,
            'session-board' => false,
            'session-advance' => true,
            'session-retry' => true,
            'session-agent-context' => false,
            'session-agent-result' => true,
            'session-adjust' => true,
            'session-reanalyze' => true,
            'session-deploy' => true,
            'session-approve-plan' => true,
            'session-work-plan' => false,
            'session-work-plan-decide' => true,
            // Desktop Agent tool planning_context (Native Agent Core): one recorded read per call.
            'session-context-read' => true,
            'session-work-plan-assess' => true,
            // Part of a month (per employee, website or item); both take lists, so both are POST.
            'session-handoff-preview' => true,
            'session-handoff' => true,
            'schedule' => false,
            'schedule-deploy' => true,
            'standalone-deploy' => true,
            'history-sessions' => false,
            'prepare-readiness' => false,
            // AG-02: read only. POST because they take lists; none of them writes a session, a plan, a hold or a task.
            'plan-simulate' => true,
            'prepare-audit' => true,
            'prepare-impact' => true,
            'idea-context' => true,
            'idea-basis' => false,
            'session-export' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handle(string $action, string $method, array $input, ExternalAgentManagerActor $actor): array
    {
        $routes = self::routes();
        if (! array_key_exists($action, $routes)) {
            return $this->error(404, 'unknown_action', 'Thao tác Planning không được hỗ trợ.');
        }
        $write = $method !== 'GET';
        if ($routes[$action] !== $write) {
            return $this->error(405, 'method_not_allowed', 'Yêu cầu Planning không đúng phương thức.');
        }
        if (! PlanningFeature::enabled()) {
            return $this->error(423, 'planning_disabled', 'Planning V2 đang tắt. Bật SEO_PLANNING_V2_ENABLED=true.');
        }

        $ownerId = (int) ($actor->accountOwnerId ?? 0);
        if ($ownerId <= 0) {
            return $this->error(403, 'owner_required', 'Planning theo Owner. Không xác định được Owner.');
        }
        $siteIds = array_values(array_map('intval', $actor->siteIds));
        $filter = $this->siteId($input);
        if ($filter !== null && ! in_array($filter, $siteIds, true)) {
            return $this->error(403, 'external_agent_site_scope_denied', 'Website ngoài phạm vi.');
        }
        foreach (['site_ids', 'site_id'] as $key) {
            if ($key === 'site_ids' && isset($input['site_ids']) && is_array($input['site_ids'])) {
                foreach ($input['site_ids'] as $nested) {
                    if (! in_array((int) $nested, $siteIds, true)) {
                        return $this->error(403, 'external_agent_site_scope_denied', 'Payload chứa website ngoài phạm vi.');
                    }
                }
            }
        }

        $month = (string) ($input['month'] ?? now()->format('Y-m'));
        $uid = $actor->userId;
        if (in_array($action, ['gsc-sync', 'gsc-retry', 'gsc-blank', 'ideas-add', 'ideas-intake', 'idea-basis', 'keyword-search', 'article-search'], true) && $filter === null) {
            return $this->error(422, 'site_required', 'Cần chọn website.');
        }

        try {
            // Planning mutations never bypass the Prepare gate, whatever endpoint is used.
            $this->guardLegacyRoutes($action, $ownerId, $siteIds, $input);
            $body = match ($action) {
                'bootstrap' => $this->overview->bootstrap($ownerId, $siteIds, $filter) + ['legacy' => PlanningLegacyModules::describe()],
                'overview' => $this->overview->overview($ownerId, $siteIds, $filter, $month),
                'gsc-status' => $this->gsc->statusForSites($ownerId, $siteIds, $filter),
                'gsc-mapping-preview' => $this->gsc->mappingPreview($ownerId, $siteIds, ($input['refresh'] ?? '1') !== '0'),
                'gsc-mapping-confirm' => $this->gsc->confirmMappings($ownerId, $siteIds, array_values((array) ($input['mappings'] ?? []))),
                'gsc-sync' => app(PlanningGscRunService::class)->start($ownerId, [(int) $filter], $uid),
                'gsc-sync-all' => app(PlanningGscRunService::class)->start($ownerId, $siteIds, $uid),
                'gsc-retry' => app(PlanningGscRunService::class)->start($ownerId, [(int) $filter], $uid, true),
                'gsc-retry-failed' => app(PlanningGscRunService::class)->start($ownerId, $siteIds, $uid, true),
                'gsc-run-status' => app(PlanningGscRunService::class)->status($ownerId, $siteIds, isset($input['run_ref']) ? (string) $input['run_ref'] : null),
                'gsc-blank' => $this->gsc->markBlank($ownerId, (int) $filter, (string) ($input['reason'] ?? ''), $uid),
                'settings' => $this->capacity->ownerSettings($ownerId) + ['capacity' => $this->capacity->snapshot($ownerId, $month)],
                'settings-save' => $this->capacity->saveOwnerSettings($ownerId, $input, $uid),
                'sessions' => ['sessions' => $this->sessions->list($ownerId, $siteIds, $filter)],
                'session-show' => $this->sessions->show($ownerId, (string) ($input['session_ref'] ?? ''), $siteIds),
                'session-create' => $this->createGatedSession($ownerId, $siteIds, $input, $uid),
                'session-revise' => $this->sessions->revise($ownerId, (string) ($input['session_ref'] ?? ''), $siteIds, $input, $uid),
                'session-approve' => $this->sessions->approve($ownerId, (string) ($input['session_ref'] ?? ''), $siteIds, $uid, (string) ($input['reason'] ?? '')),
                'session-cancel' => $this->sessions->cancel($ownerId, (string) ($input['session_ref'] ?? '')),
                'agent-context' => $this->agent->context($ownerId, $siteIds, isset($input['session_ref']) ? (string) $input['session_ref'] : null) + ['prompt' => $this->agent->prompt()],
                'agent-validate' => $this->agent->validate((array) ($input['proposal'] ?? []), $siteIds),
                'agent-manual' => $this->agent->manualProposal($ownerId, $siteIds),
                'agent-persist' => $this->agent->persistProposal($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), (array) ($input['proposal'] ?? []), $uid),
                'agent-validate-ideas' => $this->agent->validateIdeas($input),
                'catalog' => $this->catalog->catalog($ownerId, $siteIds, $month),
                'keyword-search' => ['items' => $this->catalog->searchKeywords($siteIds, (int) ($filter ?? 0), (string) ($input['q'] ?? ''))],
                'article-search' => ['items' => $this->catalog->searchArticles($siteIds, (int) ($filter ?? 0), (string) ($input['q'] ?? ''))],
                'plans' => ['plans' => $this->plans->list($ownerId, $siteIds, $filter, isset($input['session_id']) ? (int) $input['session_id'] : null, isset($input['scope']) ? (string) $input['scope'] : null)],
                'plan-show' => $this->plans->detail($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds),
                'plan-create' => $this->plans->create($ownerId, $siteIds, $input, $uid),
                'plan-add-items' => $this->plans->addItems($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, array_values((array) ($input['items'] ?? [])), $uid),
                'plan-approve-item' => $this->plans->approveItem($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, (string) ($input['item_ref'] ?? ''), $uid),
                'plan-save-proposal' => $this->plans->saveProposal($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, (string) ($input['item_ref'] ?? ''), (array) ($input['proposal'] ?? [])),
                'plan-candidates' => $this->plans->candidates($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, (string) ($input['q'] ?? '')),
                'plan-approve-bulk' => $this->plans->approveBulk($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, array_values((array) ($input['item_refs'] ?? [])), $uid, $filter),
                'plan-remove-item' => $this->plans->removeItem($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, (string) ($input['item_ref'] ?? '')),
                'ideas' => $this->ideas->warehouse($siteIds, $filter),
                'ideas-add' => $this->ideas->addManual((int) $filter, array_values((array) ($input['ideas'] ?? [])), $uid),
                'ideas-intake' => $this->ideas->keywordIntake((int) $filter, array_values((array) ($input['keywords'] ?? [])), $uid),
                'ideas-generate' => $this->generateIdeas($ownerId, $siteIds, $input, $uid),
                'ideas-history' => ['runs' => $this->ideas->generationHistory($ownerId, $filter)],
                'ideas-consume' => $this->ideas->markConsumed((string) ($input['run_ref'] ?? ''), $ownerId),
                'ideas-propose' => $this->proposeIdeas($ownerId, $siteIds, $input, $uid),
                'execution-preview' => $this->execution->preview($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, $month, array_map('intval', (array) ($input['writer_ids'] ?? [])), isset($input['item_refs']) ? array_values((array) $input['item_refs']) : null),
                'execution-confirm' => $this->execution->confirm($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds, $month, array_map('intval', (array) ($input['writer_ids'] ?? [])), (string) ($input['preview_hash'] ?? ''), $uid, isset($input['item_refs']) ? array_values((array) $input['item_refs']) : null),
                'execution-cancel' => $this->execution->cancelUnstartedProject($ownerId, (int) ($input['project_id'] ?? 0), $siteIds),
                'archive-progress' => $this->archive->progress($ownerId, isset($input['session_id']) ? (int) $input['session_id'] : null),
                'link-attach' => $this->attachLink($ownerId, $siteIds, $input),
                'link-validate' => $this->links->validateTaskLinks($ownerId, $siteIds, (int) ($input['task_id'] ?? 0)),
                'rank-preview' => $this->links->rankPreview((int) ($input['group_id'] ?? 0), false, $uid),
                'rank-dispatch' => $this->rankDispatch($input, $uid),
                'history' => ['sessions' => $this->sessions->list($ownerId, $siteIds, $filter), 'progress' => $this->archive->progress($ownerId)],
                'history-compare' => $this->history->compare($ownerId, (string) ($input['left_ref'] ?? ''), (string) ($input['right_ref'] ?? ''), $siteIds),
                'compatibility' => $this->history->compatibilityChecklist(),
                'session-start' => $this->automation()->start($ownerId, $siteIds, $input, $uid),
                'session-board' => $this->automation()->board($ownerId, $siteIds, isset($input['session_ref']) && $input['session_ref'] !== '' ? (string) $input['session_ref'] : null),
                'session-advance' => $this->automation()->advance($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $uid),
                'session-retry' => $this->automation()->retryStep($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $uid),
                'session-agent-context' => $this->automation()->agentContext($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), isset($input['site_id']) && is_numeric($input['site_id']) ? (int) $input['site_id'] : null, isset($input['topic']) && is_string($input['topic']) ? $input['topic'] : null),
                'session-agent-result' => $this->automation()->storeAgentResult($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), (array) ($input['proposal'] ?? []), $uid, (string) ($input['provider'] ?? ''), is_array($input['agent_run'] ?? null) ? $input['agent_run'] : []),
                'session-adjust' => $this->automation()->adjust($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $input, $uid),
                'session-reanalyze' => $this->automation()->reanalyze($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), ($input['confirm'] ?? false) === true, $uid),
                'session-deploy' => $this->automation()->deploy($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $uid, (string) ($input['work_plan_hash'] ?? '')),
                'session-approve-plan' => $this->automation()->approvePlan($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $uid, (string) ($input['reason'] ?? '')),
                'session-work-plan' => $this->automation()->workPlan($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), isset($input['month']) ? (string) $input['month'] : null),
                'session-context-read' => $this->automation()->readContext($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), isset($input['site_id']) && is_numeric($input['site_id']) ? (int) $input['site_id'] : 0, isset($input['topic']) && is_string($input['topic']) ? $input['topic'] : null, (string) ($input['run_id'] ?? '')),
                'session-work-plan-assess' => $this->automation()->assessDuplicates($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), isset($input['month']) ? (string) $input['month'] : null, (string) ($input['context_ref'] ?? ''), (string) ($input['run_id'] ?? ''), array_values(array_filter((array) ($input['assessments'] ?? []), 'is_array')), $uid),
                'session-work-plan-decide' => $this->automation()->decideWorkPlan($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), isset($input['month']) ? (string) $input['month'] : null, (array) ($input['decisions'] ?? []), $uid),
                'session-handoff-preview' => $this->automation()->handoffPreview($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $month, $this->handoffSelection($input)),
                'session-handoff' => $this->automation()->handoff($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $month, $this->handoffSelection($input), (string) ($input['batch_hash'] ?? ''), $uid),
                'schedule' => $this->automation()->schedule($ownerId, $siteIds, $month),
                'schedule-deploy' => $this->automation()->deployMonth($ownerId, $siteIds, (string) ($input['session_ref'] ?? ''), $month, $uid, (string) ($input['work_plan_hash'] ?? '')),
                'standalone-deploy' => $this->automation()->deployStandalone($ownerId, $siteIds, (string) ($input['plan_ref'] ?? ''), $uid),
                'history-sessions' => ['sessions' => $this->automation()->historyRows($ownerId, $siteIds), 'progress' => $this->archive->progress($ownerId)],
                'prepare-readiness' => app(PlanningPrepareGate::class)->evaluate($ownerId, $siteIds),
                'plan-simulate' => app(PlanningSimulationService::class)->simulate($ownerId, $siteIds, $input),
                'prepare-audit' => app(PrepareAuditService::class)->audit($ownerId, $siteIds, $input),
                'prepare-impact' => app(PrepareImpactService::class)->analyze($ownerId, $siteIds, $input),
                'idea-context' => app(PrepareIdeaContextService::class)->forItems($ownerId, $siteIds, $input),
                'idea-basis' => app(PrepareIdeaContextService::class)->forSite($siteIds, (int) $filter),
                'session-export' => app(PlanningExportService::class)->export($ownerId, $siteIds, (string) ($input['session_ref'] ?? '')),
            };
        } catch (PlanningPrepareBlockedException $e) {
            return ['status' => 423, 'body' => ['error' => ['code' => $e->errorCode(), 'message' => $e->getMessage()], 'prepare' => $e->readiness()]];
        } catch (\InvalidArgumentException $e) {
            if (str_starts_with($e->getMessage(), 'WORK_PLAN_EXCEPTIONS_OPEN: ')) {
                return $this->error(409, 'work_plan_exceptions_open', substr($e->getMessage(), strlen('WORK_PLAN_EXCEPTIONS_OPEN: ')));
            }

            return $this->error(422, 'validation_failed', $e->getMessage());
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $code = str_starts_with($msg, 'STALE_PREVIEW') ? 409 : 409;

            return $this->error($code, str_starts_with($msg, 'STALE_PREVIEW') ? 'stale_preview' : 'planning_refused', $msg);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('planning.action.failed', [
                'action' => $action,
                'error' => $e->getMessage(),
            ]);

            return $this->error(500, 'planning_failed', 'Planning lỗi cục bộ: '.$e->getMessage());
        }

        return ['status' => 200, 'body' => $body];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{staff_ids: list<mixed>, site_ids: list<mixed>, item_keys: list<mixed>}
     */
    private function handoffSelection(array $input): array
    {
        $selection = [];
        foreach (['staff_ids', 'site_ids', 'item_keys'] as $key) {
            $selection[$key] = array_values(array_filter((array) ($input[$key] ?? []), 'is_scalar'));
        }
        if (array_filter($selection) === []) {
            throw new \InvalidArgumentException('Chọn nhân viên, website hoặc mục cần giao.');
        }

        return $selection;
    }

    /** Planning writes that grow, approve or execute an existing content plan, standalone or from a session. */
    private const PLAN_WRITES = ['plan-add-items', 'plan-approve-item', 'plan-approve-bulk', 'plan-save-proposal', 'execution-preview', 'execution-confirm', 'standalone-deploy'];

    /**
     * Prepare gate of every endpoint that creates, grows, approves or executes a plan outside the automation service.
     * Session plans and standalone plans (viết mới, viết lại) follow the same rule: the whole scope must have finished
     * Prepare. Reads, the Idea warehouse, removing an item and cancelling stay open.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $input
     */
    private function guardLegacyRoutes(string $action, int $ownerId, array $siteIds, array $input): void
    {
        $gate = app(PlanningPrepareGate::class);
        $sessionRef = (string) ($input['session_ref'] ?? '');
        if (in_array($action, ['session-create', 'session-revise', 'session-approve', 'agent-persist'], true)) {
            if ($action !== 'session-create') {
                $this->assertSessionEligible($ownerId, $sessionRef);
            }
            $gate->assertReady($ownerId, $siteIds, $action);

            return;
        }
        if ($action === 'plan-create') {
            if (($input['standalone'] ?? false) === true) {
                return; // PlanningContentService::createStandalone asserts the gate itself
            }
            $sessionId = (int) ($input['session_id'] ?? 0);
            if ($sessionId > 0) {
                // Same precedence as PlanningContentService::create(): the id wins over the ref.
                $sessionRef = (string) \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('id', $sessionId)->value('session_ref');
            }
            $this->assertSessionEligible($ownerId, $sessionRef);
            $gate->assertReady($ownerId, $siteIds, $action);

            return;
        }
        if (in_array($action, self::PLAN_WRITES, true) || $this->writesIdeasToPlan($action, $input)) {
            $plan = \Omnichannel\Addons\ContentProjects\Models\SeoContentPlan::query()->where('plan_ref', (string) ($input['plan_ref'] ?? ''))->first();
            if ($plan === null) {
                return; // requirePlan() refuses it later
            }
            if (! $plan->planning_session_id) {
                $gate->assertReady($ownerId, $siteIds, $action);

                return;
            }
            $session = \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $plan->planning_session_id)->where('owner_user_id', $ownerId)->first();
            if ($session === null) {
                return; // requirePlan() refuses it later with the usual scope error
            }
            $this->assertSessionEligible($ownerId, (string) $session->session_ref);
            $gate->assertReady($ownerId, $siteIds, $action);
            if (in_array($action, ['execution-preview', 'execution-confirm'], true)) {
                // Child plans of an Owner-wide session are assigned only through the approved Work Plan (Giao bài tháng).
                throw new \RuntimeException('WORK_PLAN_ONLY: Kế hoạch con của phiên tổng chỉ giao qua bảng phân công đã được Owner duyệt (Giao bài tháng). Không giao trực tiếp.');
            }
        }
    }

    /**
     * Ideas become plan items only when a plan is named; without one, both endpoints return proposals.
     *
     * @param  array<string, mixed>  $input
     */
    private function writesIdeasToPlan(string $action, array $input): bool
    {
        if ((string) ($input['plan_ref'] ?? '') === '') {
            return false;
        }

        return $action === 'ideas-propose' || ($action === 'ideas-generate' && ($input['write'] ?? true) === true);
    }

    /**
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function createGatedSession(int $ownerId, array $siteIds, array $input, int $uid): array
    {
        $gate = app(PlanningPrepareGate::class);
        $readiness = $gate->assertReady($ownerId, $siteIds, 'session-create');
        $created = $this->sessions->create($ownerId, $siteIds, $input, $uid);
        $db = \Illuminate\Support\Facades\DB::connection('omi_seo_ai');
        $meta = json_decode((string) ($db->table('seo_planning_sessions')->where('id', $created['id'])->value('meta') ?? '{}'), true);
        $meta = is_array($meta) ? $meta : [];
        $meta['prepare_gate'] = $gate->provenance($readiness);
        $db->table('seo_planning_sessions')->where('id', $created['id'])->update(['meta' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);

        return $created;
    }

    /** Child plans written through content-plans.* follow the same session rule as plan-* (Ideas, edits, exclusions). */
    public function assertPlanSessionEligible(\Omnichannel\Addons\ContentProjects\Models\SeoContentPlan $plan, int $ownerId): void
    {
        if ($plan->planning_session_id) {
            $this->assertSessionEligible($ownerId, (string) \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $plan->planning_session_id)->value('session_ref'));
        }
    }

    private function assertSessionEligible(int $ownerId, string $sessionRef): void
    {
        $session = \Illuminate\Support\Facades\DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('session_ref', $sessionRef)->first();
        if ($session === null) {
            return; // the action itself reports "không tìm thấy"
        }
        $eligibility = $this->automation()->eligibility($session);
        if (! $eligibility['eligible']) {
            throw new PlanningPrepareBlockedException(
                'Phiên kế hoạch chưa đủ điều kiện triển khai (tạo khi chưa qua Prepare gate). Chỉ xem và xuất báo cáo.',
                ['session_eligibility' => $eligibility],
                'planning_session_ineligible',
            );
        }
    }

    private function automation(): PlanningAutomationService
    {
        return app(PlanningAutomationService::class);
    }

    /** @param array<string, mixed> $input */
    private function generateIdeas(int $ownerId, array $siteIds, array $input, int $uid): array
    {
        $target = (int) ($input['target_site_id'] ?? $input['site_id'] ?? 0);
        if (! in_array($target, $siteIds, true)) {
            throw new \InvalidArgumentException('Website đích ngoài phạm vi.');
        }
        $planRef = (string) ($input['plan_ref'] ?? '');
        $planId = null;
        if ($planRef !== '') {
            $planId = (int) $this->plans->requirePlan($ownerId, $planRef, $siteIds)->id;
        }
        $generated = $this->ideas->generatePlanProposals($ownerId, $target, array_values((array) ($input['ideas'] ?? [])), $planId, $uid);
        if (! $this->writesIdeasToPlan('ideas-generate', $input)) {
            return $generated + ['written' => false];
        }
        $written = $this->plans->addItems($ownerId, $planRef, $siteIds, $generated['proposals'], $uid);

        return $generated + $written + ['written' => true];
    }

    /** @param array<string, mixed> $input */
    private function proposeIdeas(int $ownerId, array $siteIds, array $input, int $uid): array
    {
        $target = (int) ($input['target_site_id'] ?? 0);
        if (! in_array($target, $siteIds, true)) {
            throw new \InvalidArgumentException('Website đích ngoài phạm vi.');
        }
        $proposals = $this->ideas->proposalsFromIdeas(array_values((array) ($input['ideas'] ?? [])), $target);
        $planRef = (string) ($input['plan_ref'] ?? '');
        if ($planRef === '') {
            return ['proposals' => $proposals, 'written' => false];
        }

        return $this->plans->addItems($ownerId, $planRef, $siteIds, $proposals, $uid) + ['proposals' => $proposals];
    }

    /** @param array<string, mixed> $input */
    private function attachLink(int $ownerId, array $siteIds, array $input): array
    {
        $plan = $this->plans->requirePlan($ownerId, (string) ($input['plan_ref'] ?? ''), $siteIds);
        $item = $plan->items()->get()->first(static fn (SeoContentPlanItem $i): bool => $i->ref() === (string) ($input['item_ref'] ?? '') || (string) $i->id === (string) ($input['item_ref'] ?? ''));
        if (! $item instanceof SeoContentPlanItem) {
            throw new \InvalidArgumentException('Không tìm thấy Plan Item.');
        }
        if (! in_array((int) $item->site_id, $siteIds, true)) {
            throw new \InvalidArgumentException('Item ngoài phạm vi.');
        }

        return $this->links->attachRequiredLink($item, $input);
    }

    /** @param array<string, mixed> $input */
    private function rankDispatch(array $input, int $uid): array
    {
        if (($input['confirm'] ?? false) !== true) {
            throw new \InvalidArgumentException('Cần xác nhận trước tác vụ Rank Check/Comparison có phí.');
        }
        if (($input['mode'] ?? 'rank') === 'comparison') {
            return $this->links->comparisonPreview((int) ($input['group_id'] ?? 0), true, $uid);
        }

        return $this->links->rankPreview((int) ($input['group_id'] ?? 0), true, $uid, (string) ($input['provider'] ?? ''));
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
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => ['code' => $code, 'message' => $message]]];
    }
}
