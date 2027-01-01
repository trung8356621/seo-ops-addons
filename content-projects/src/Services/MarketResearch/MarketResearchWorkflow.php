<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Native Manager API: /api/v1/external-agent/manager/workflows/market-research/{action}
 *
 * Every response body carries api = market-research.api.v1. Errors: {error: {code, message, details?}}.
 * Scope: the connection's effective websites; a session/snapshot is visible when one of its websites is in scope;
 * approval needs the whole cluster in scope.
 */
final class MarketResearchWorkflow
{
    public const API = 'market-research.api.v1';

    /** action => write? */
    public const ACTIONS = [
        'status' => false,
        'overview' => false,
        'queue' => false,
        'session' => false,
        'agent-input' => false,
        'history' => false,
        'snapshot' => false,
        'compare' => false,
        'export-preview' => false,
        'contract' => false,
        'gsc-queries' => false,
        'notices' => false,
        // Tool readiness (API Connections) and SERP Quick Audit through the Owner's existing SerpApi connection.
        'tools' => false,
        'serp-quick-audit' => true,
        'start' => true,
        'refresh' => true,
        'claim' => true,
        'submit' => true,
        'import' => true,
        // Legacy (deployed Desktop): recorded, no longer required for approval.
        'acknowledge-gaps' => true,
        // Draft finding revisions: an accepted re-audit updates the finding in place; history is read-only.
        'apply-audit' => true,
        'finding-history' => false,
        // Skip / reopen / keep decisions of people, stored with the finding version they were made on.
        'review-decision' => true,
        // Objections of people and the agent's answers, shared by every computer; never a change of the report.
        'opinion' => true,
        // A finding taken out of the report under review comes back as a new version.
        'restore-finding' => true,
        // Summaries rewritten from the current findings after a re-audit changed them.
        'sync-summary' => true,
        // A new draft from the current approved snapshot (the snapshot itself is never edited).
        'revise' => true,
        'approve' => true,
        'request-changes' => true,
        'reject' => true,
        // Owner reopens a rejected session for review in place (no agent run).
        'reopen' => true,
        'cancel' => true,
        'export' => true,
        'notice-dismiss' => true,
    ];

    public function __construct(
        private readonly MarketResearchService $research,
        private readonly MarketResearchReadiness $readiness,
        private readonly MarketResearchClusterResolver $clusters,
        private readonly MarketResearchExportService $exports,
        private readonly MarketResearchGscIntelligence $gsc,
        private readonly MarketResearchNoticeService $notices,
        private readonly MarketResearchToolAccess $tools,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handle(string $action, string $method, array $input, ExternalAgentManagerActor $actor): array
    {
        if (! array_key_exists($action, self::ACTIONS)) {
            return $this->error(404, 'unknown_action', 'Unknown market-research action.');
        }
        if (self::ACTIONS[$action] !== ($method !== 'GET')) {
            return $this->error(405, 'method_not_allowed', self::ACTIONS[$action] ? 'Use POST.' : 'Use GET.');
        }
        $scope = array_values(array_map('intval', $actor->siteIds));
        $siteId = isset($input['site_id']) && is_numeric($input['site_id']) ? (int) $input['site_id'] : null;
        if ($siteId !== null && ! in_array($siteId, $scope, true)) {
            return $this->error(403, 'external_agent_site_scope_denied', 'Requested site is outside this connection scope.');
        }
        $ownerId = $this->ownerId($actor, $siteId, $scope);
        $ref = (string) ($input['session_ref'] ?? '');
        $key = isset($input['industry_context_key']) ? (string) $input['industry_context_key'] : null;
        $uid = $actor->userId;

        try {
            $body = match ($action) {
                'contract' => [
                    'input_contract' => MarketResearchContract::INPUT,
                    'output_contract' => MarketResearchContract::OUTPUT,
                    'snapshot_contract' => MarketResearchContract::SNAPSHOT_V2,
                    'snapshot_contracts' => MarketResearchContract::SNAPSHOTS,
                    'approval_mode' => 'single_version',
                    'require_draft_hash' => MarketResearchFeature::requireDraftHash(),
                    'analytical_claim_types' => MarketResearchContract::ANALYTICAL_CLAIM_TYPES,
                    'output_schema' => MarketResearchContract::outputSchema(),
                    'sections' => MarketResearchContract::SECTIONS,
                    'claim_types' => MarketResearchContract::CLAIM_TYPES,
                    'capabilities' => MarketResearchContract::CAPABILITIES,
                    'probe_contract' => MarketResearchContract::PROBE,
                    'probe_schema' => MarketResearchContract::probeSchema(),
                    'objectives' => MarketResearchContract::OBJECTIVES,
                    'import_contract' => MarketResearchContract::DATASET,
                    'dataset_vendors' => MarketResearchContract::DATASET_VENDORS,
                    'dataset_types' => MarketResearchContract::DATASET_TYPES,
                    'rules' => MarketResearchContract::rules(),
                    'consumer_rules' => MarketResearchContract::consumerRules(),
                    'limits' => MarketResearchContract::LIMITS,
                    'gate_mode' => MarketResearchFeature::gateMode(),
                ],
                'tools' => $this->tools->tools($ownerId),
                // The session must be visible to this connection; the search itself never touches the session.
                'serp-quick-audit' => (function () use ($ref, $ownerId, $scope, $input, $uid): array {
                    $sessionRef = (string) ($this->research->show($ref, $ownerId, $scope)['session']['session_ref'] ?? $ref);

                    return ['session_ref' => $sessionRef] + $this->tools->quickAudit($ownerId, ['session_ref' => $sessionRef] + $input, $uid);
                })(),
                'gsc-queries' => $this->gscQueries($input, $ownerId, $scope, $siteId),
                'notices' => ['notices' => $this->notices->forOwner($ownerId, $scope, ($input['status'] ?? 'open') === 'all')],
                'notice-dismiss' => $this->notices->dismiss((int) ($input['notice_id'] ?? 0), $ownerId, $scope, $uid),
                'acknowledge-gaps' => $this->research->acknowledgeGaps($ref, $ownerId, $scope, $uid, ($input['gap_ids'] ?? null) === 'all' || ($input['all'] ?? false) === true ? 'all' : array_values(array_map('strval', (array) ($input['gap_ids'] ?? []))), isset($input['gaps_hash']) ? (string) $input['gaps_hash'] : null, isset($input['note']) ? (string) $input['note'] : null),
                'status' => $this->status($ownerId, $siteId !== null ? [$siteId] : $scope),
                'overview' => $this->overview($ownerId, $scope),
                'queue' => ['sessions' => $this->research->queue($ownerId, $scope)],
                'session' => $this->research->show($ref, $ownerId, $scope),
                'agent-input' => $this->research->agentInput($ref, $ownerId, $scope),
                'history' => $this->research->history($ownerId, $scope, $siteId, $key),
                'snapshot' => $this->snapshot($input, $ownerId, $scope, $siteId),
                'compare' => $this->research->compare(isset($input['base_ref']) ? (string) $input['base_ref'] : null, (string) ($input['target_ref'] ?? $ref), $ownerId, $scope),
                'export-preview' => $this->exportPreview($input, $ownerId, $scope),
                'start', 'refresh' => $this->research->start($ownerId, $uid, $scope, $siteId, $key, [
                    'language' => isset($input['language']) ? (string) $input['language'] : null,
                    'market' => isset($input['market']) ? (string) $input['market'] : null,
                    'capabilities' => array_values(array_map('strval', (array) ($input['capabilities'] ?? []))),
                    'notes' => isset($input['notes']) ? (string) $input['notes'] : null,
                ], $action === 'refresh'),
                'claim' => $this->research->claim($ref, $ownerId, $scope, isset($input['agent']) ? (string) $input['agent'] : null, $input['capability_probe'] ?? null),
                'submit' => $this->research->submit($ref, $ownerId, $scope, ['lease_token' => $input['lease_token'] ?? null] + (array) ($input['output'] ?? []), $uid),
                'import' => $this->research->import($ref, $ownerId, $scope, $input, $uid),
                'approve' => $this->research->approve($ref, $ownerId, $scope, $uid, array_values(array_map('strval', (array) ($input['acknowledge_gaps'] ?? []))), isset($input['note']) ? (string) $input['note'] : null, isset($input['draft_hash']) ? (string) $input['draft_hash'] : null),
                'apply-audit' => $this->research->applyAudit($ref, $ownerId, $scope, $uid, $input),
                'review-decision' => $this->research->reviewDecision($ref, $ownerId, $scope, $uid, $input),
                'opinion' => $this->research->opinion($ref, $ownerId, $scope, $uid, $input),
                'restore-finding' => $this->research->restoreFinding($ref, $ownerId, $scope, $uid, $input),
                'sync-summary' => $this->research->syncSummary($ref, $ownerId, $scope, $uid, $input),
                'finding-history' => $this->research->findingHistory($ref, $ownerId, $scope, (int) ($input['finding_id'] ?? 0)),
                'revise' => $this->research->openRevision((string) ($input['snapshot_ref'] ?? ''), $ownerId, $scope, $uid, isset($input['note']) ? (string) $input['note'] : null),
                'request-changes' => $this->research->requestChanges($ref, $ownerId, $scope, $uid, (string) ($input['note'] ?? '')),
                'reject' => $this->research->reject($ref, $ownerId, $scope, $uid, isset($input['note']) ? (string) $input['note'] : null),
                'reopen' => $this->research->reopen($ref, $ownerId, $scope, $uid, isset($input['note']) ? (string) $input['note'] : null),
                'cancel' => $this->research->cancel($ref, $ownerId, $scope, $uid, isset($input['note']) ? (string) $input['note'] : null),
                'export' => ['requeued_export_ids' => $this->exports->retryOwner($ownerId)],
            };
        } catch (MarketResearchException $e) {
            return ['status' => $e->httpStatus(), 'body' => ['api' => self::API, 'error' => array_filter(['code' => $e->errorCode(), 'message' => $e->getMessage(), 'details' => $e->details() ?: null])]];
        } catch (\Throwable $e) {
            Log::error('market_research.workflow.failed', ['action' => $action, 'error' => \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceRedactor::redact($e->getMessage())]);

            return $this->error(500, 'market_research_failed', 'Market Research lỗi cục bộ.');
        }

        return ['status' => in_array($action, ['start', 'refresh'], true) && ($body['reused'] ?? false) === false ? 201 : 200, 'body' => ['api' => self::API] + $body];
    }

    /**
     * Targeted GSC query retrieval for an open session's websites (bounded; internal evidence).
     *
     * @param  array<string, mixed>  $input
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    private function gscQueries(array $input, int $ownerId, array $scope, ?int $siteId): array
    {
        $session = $this->research->show((string) ($input['session_ref'] ?? ''), $ownerId, $scope)['session'];
        if (! in_array($session['status'], MarketResearchContract::OPEN_STATUSES, true)) {
            throw new MarketResearchException('market_research_not_accepting', 'Chỉ tra cứu GSC cho phiên đang mở.', 409);
        }
        if ($siteId === null || ! in_array($siteId, $session['cluster']['site_ids'], true)) {
            throw new MarketResearchException('site_required', 'site_id phải thuộc cụm của phiên.', 422);
        }
        $terms = $input['terms'] ?? [];
        $terms = is_string($terms) ? explode(',', $terms) : (array) $terms;

        return $this->gsc->queries($siteId, $terms, (int) ($input['days'] ?? 90), (int) ($input['limit'] ?? 200), (string) ($input['sort'] ?? 'impressions'));
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    private function status(int $ownerId, array $siteIds): array
    {
        $rows = [];
        foreach ($siteIds as $sid) {
            try {
                $rows[] = ['site_id' => $sid] + $this->readiness->site($ownerId, $sid);
            } catch (\Throwable) {
                $rows[] = ['site_id' => $sid, 'ready' => false, 'state' => 'unavailable', 'reasons' => ['market_research_unavailable'], 'version' => null, 'confirmed_at' => null];
            }
        }

        return [
            'gate_mode' => MarketResearchFeature::gateMode(),
            'contract_version' => \Omnichannel\Addons\ContentProjects\Services\Planning\PlanningMarketResearchReadiness::CONTRACT_VERSION,
            'ready' => $rows !== [] && array_filter($rows, static fn (array $r): bool => ! $r['ready']) === [],
            'sites' => $rows,
            'reason_labels' => MarketResearchReadiness::REASONS,
        ];
    }

    /**
     * Clusters in scope with their current snapshot, open session and readiness.
     *
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    private function overview(int $ownerId, array $scope): array
    {
        $groups = [];
        $unbound = [];
        foreach ($scope as $sid) {
            $site = $this->clusters->site($sid);
            if ($site === null || ($ownerId > 0 && $site['owner_id'] !== $ownerId)) {
                continue;
            }
            if ($site['industry_context_key'] === null) {
                $unbound[] = ['site_id' => $sid, 'domain' => $site['domain']];

                continue;
            }
            $groups[$site['owner_id'].'|'.$site['industry_context_key']][] = $site;
        }
        $clusters = [];
        foreach ($groups as $sites) {
            $owner = $sites[0]['owner_id'];
            $key = (string) $sites[0]['industry_context_key'];
            $current = $this->research->currentSnapshotRow($owner, $key);
            $open = $this->research->openSessionRow($owner, $key);
            // Only a report with something new waits for approval; a revision nobody changed yet is being edited.
            $change = $open !== null && $open->status === MarketResearchContract::STATUS_REVIEW ? $this->research->draftChange($open) : null;
            $clusters[] = [
                'industry_context_key' => $key,
                'name' => $sites[0]['industry_name'] ?? $key,
                'sites' => array_map(fn (array $s): array => ['site_id' => $s['site_id'], 'domain' => $s['domain'], 'industry_ready' => $s['step0_ready'], 'readiness' => $this->safeReadiness($owner, $s['site_id'])], $sites),
                'current_snapshot' => $current !== null ? $this->research->presentSnapshot($current, false) : null,
                'open_session' => $open !== null ? ['session_ref' => $open->ref, 'status' => $open->status, 'trigger' => $open->trigger, 'has_changes' => $change['has_changes'] ?? null, 'changed_findings' => $change['changed_findings'] ?? null] : null,
                // Lets a client tell "no research yet" from "the last research was rejected / cancelled".
                'latest_session' => $open === null ? $this->research->latestClosedSession($owner, $key) : null,
                'next_action' => $open !== null
                    ? ($change === null ? 'wait_agent' : ($change['has_changes'] ? 'review' : 'edit'))
                    : ($current === null ? 'start' : 'refresh_optional'),
            ];
        }

        return ['gate_mode' => MarketResearchFeature::gateMode(), 'clusters' => $clusters, 'unbound_sites' => $unbound];
    }

    /** @return array<string, mixed> */
    private function safeReadiness(int $ownerId, int $siteId): array
    {
        try {
            return $this->readiness->site($ownerId, $siteId);
        } catch (\Throwable) {
            return ['ready' => false, 'state' => 'unavailable', 'reasons' => ['market_research_unavailable']];
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    private function snapshot(array $input, int $ownerId, array $scope, ?int $siteId): array
    {
        $compact = ($input['format'] ?? 'full') === 'compact';
        if (isset($input['snapshot_ref']) && (string) $input['snapshot_ref'] !== '') {
            return ['snapshot' => $this->research->snapshot((string) $input['snapshot_ref'], $ownerId, $scope, $compact)];
        }
        if ($siteId === null) {
            throw new MarketResearchException('site_required', 'snapshot_ref hoặc site_id là bắt buộc.', 422);
        }
        $site = $this->clusters->site($siteId);
        $current = $site !== null && $site['industry_context_key'] !== null ? $this->research->currentSnapshotRow($site['owner_id'], $site['industry_context_key']) : null;
        if ($current === null) {
            throw new MarketResearchException('market_research_snapshot_not_found', 'Cụm website chưa có snapshot Market Research đã duyệt.', 404);
        }

        return ['snapshot' => $this->research->snapshot((string) $current->ref, $ownerId, $scope, $compact)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<int>  $scope
     * @return array<string, mixed>
     */
    private function exportPreview(array $input, int $ownerId, array $scope): array
    {
        $db = DB::connection(MarketResearchService::C);
        $snapshot = null;
        $session = null;
        if (! empty($input['snapshot_ref'])) {
            $this->research->snapshot((string) $input['snapshot_ref'], $ownerId, $scope); // scope check
            $snapshot = $db->table('seo_market_research_snapshots')->where('ref', (string) $input['snapshot_ref'])->first();
        } else {
            $this->research->show((string) ($input['session_ref'] ?? ''), $ownerId, $scope); // scope check
            $session = $db->table('seo_market_research_sessions')->where('ref', (string) $input['session_ref'])->first();
        }
        $rendered = $this->exports->render($session, $snapshot);

        return ['kind' => $rendered['kind'], 'drive_folder' => implode('/', $rendered['folder']), 'files' => $rendered['files']];
    }

    /** @param list<int> $scope */
    private function ownerId(ExternalAgentManagerActor $actor, ?int $siteId, array $scope): int
    {
        if ($actor->accountOwnerId !== null && $actor->accountOwnerId > 0) {
            return $actor->accountOwnerId;
        }
        foreach ($siteId !== null ? [$siteId] : $scope as $sid) {
            $site = $this->clusters->site($sid);
            if ($site !== null && $site['owner_id'] > 0) {
                return $site['owner_id'];
            }
        }

        return 0;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private function error(int $status, string $code, string $message): array
    {
        return ['status' => $status, 'body' => ['api' => self::API, 'error' => ['code' => $code, 'message' => $message]]];
    }
}
