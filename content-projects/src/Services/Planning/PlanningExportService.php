<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;

/**
 * Owner review export of one Planning Session (read only).
 *
 * Every section separates:
 *  - snapshot: data stored at generate time (revisions, workflow step data, Agent run, gate provenance);
 *  - read_at_export: current data read now, only to help the reviewer (never presented as Agent input);
 *  - missing: what was not stored, with the reason.
 * No Google / AI Provider call, no write, no secrets, no daily metrics.
 */
final class PlanningExportService
{
    public const VERSION = 'planning-session-export.v1';

    public const FILES = [
        '00-overview.md',
        '01-prepare-status.json',
        '02-industry-context.json',
        '03-market-research.json',
        '04-website-directions.json',
        '05-master-strategy.json',
        '06-keyword-foundation-summary.json',
        '07-gsc-performance.json',
        '08-agent-input.json',
        '09-agent-output.json',
        '10-website-allocation.json',
        '11-child-plans.json',
        '12-capacity.json',
        'manifest.json',
    ];

    private const SECRET_KEY = '/(api[_-]?key|access[_-]?token|refresh[_-]?token|id[_-]?token|bearer|secret|password|passwd|credential|authorization|connection[_-]?key|private[_-]?key|client[_-]?secret|cookie|session[_-]?token)/i';

    private const SECRET_VALUE = '/(sk-[A-Za-z0-9_\-]{16,}|sk-ant-[A-Za-z0-9_\-]{16,}|ya29\.[A-Za-z0-9._\-]{10,}|1\/\/[A-Za-z0-9._\-]{20,}|AIza[0-9A-Za-z_\-]{30,}|gh[pousr]_[A-Za-z0-9]{20,}|xox[abpr]-[A-Za-z0-9\-]{10,}|-----BEGIN [A-Z ]*PRIVATE KEY-----)/';

    private const MAX_TEXT = 400_000;

    /** @var list<array{file: string, section: string, reason: string}> */
    private array $missing = [];

    /** @var array<string, string> file => provenance kinds */
    private array $kinds = [];

    public function __construct(
        private readonly PlanningSessionService $sessions,
        private readonly PlanningPrepareGate $gate,
    ) {}

    /**
     * @param  list<int>  $siteIds  Owner's authorized websites (actor scope)
     * @return array{filename: string, files: list<array{name: string, content: string, bytes: int, sha256: string}>, manifest: array<string, mixed>}
     */
    public function export(int $ownerId, array $siteIds, string $sessionRef): array
    {
        $this->missing = [];
        $this->kinds = [];
        $db = DB::connection('omi_seo_ai');
        $session = $db->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('session_ref', $sessionRef)->first();
        if ($session === null) {
            throw new \InvalidArgumentException('Không tìm thấy phiên kế hoạch.');
        }
        $meta = $this->decode($session->meta) ?? [];
        $workflow = is_array($meta['workflow'] ?? null) ? $meta['workflow'] : null;
        $steps = (array) ($workflow['steps'] ?? []);
        $revisions = $db->table('seo_planning_session_revisions')->where('session_id', $session->id)->orderBy('revision')->get();
        $current = $revisions->firstWhere('revision', (int) $session->current_revision);
        $currentProposal = $this->decode($current->agent_proposal ?? null);
        $agentRevision = $this->agentRevision($revisions);
        $agentProposal = $agentRevision !== null ? $this->decode($agentRevision->agent_proposal) : null;
        $basedOn = $agentProposal !== null ? (int) ($agentProposal['based_on_revision'] ?? ((int) $agentRevision->revision - 1)) : null;
        $inputRevision = $basedOn !== null ? $revisions->firstWhere('revision', $basedOn) : $revisions->first();

        // Scope: sites of the session ∩ sites the Owner is authorized for now.
        $sessionSites = [];
        foreach ((array) ($this->decode($current->allocations ?? null) ?? []) as $row) {
            $sessionSites[] = (int) ($row['site_id'] ?? 0);
        }
        foreach ((array) ($meta['data_sources']['site_ids'] ?? []) as $id) {
            $sessionSites[] = (int) $id;
        }
        $allowed = array_map('intval', $siteIds);
        $scope = array_values(array_unique(array_filter($sessionSites ?: $allowed, static fn (int $id): bool => $id > 0 && in_array($id, $allowed, true))));
        sort($scope);

        $automation = app(PlanningAutomationService::class);
        $eligibility = $automation->eligibility($session);
        $exportedAt = now()->toIso8601String();
        $readiness = $this->safe(fn (): array => $this->gate->evaluate($ownerId, $scope), 'prepare_readiness');

        $files = [];
        $files['01-prepare-status.json'] = $this->prepareStatus($meta, $steps, $readiness, $eligibility);
        $files['02-industry-context.json'] = $this->industry($ownerId, $scope, $steps, $meta);
        $files['03-market-research.json'] = $this->market($readiness, $steps);
        $files['04-website-directions.json'] = $this->directions($ownerId, $scope, $meta);
        $files['05-master-strategy.json'] = $this->strategies($scope, $meta);
        $files['06-keyword-foundation-summary.json'] = $this->foundation($scope, $steps);
        $files['07-gsc-performance.json'] = $this->gsc($inputRevision ?? $current, $meta, $steps);
        $files['08-agent-input.json'] = $this->agentInput($agentProposal, $inputRevision, $steps);
        $files['09-agent-output.json'] = $this->agentOutput($agentProposal, $agentRevision, $currentProposal, $meta);
        $files['10-website-allocation.json'] = $this->allocation($revisions, $agentRevision, $current, $meta);
        $files['11-child-plans.json'] = $this->childPlans((int) $session->id, (int) $session->current_revision);
        $files['12-capacity.json'] = $this->capacity($current, $meta, $steps);

        $header = [
            'session_ref' => (string) $session->session_ref,
            'session_id' => (int) $session->id,
            'title' => (string) $session->title,
            'status' => (string) $session->status,
            'phase' => $workflow !== null ? $automation->phase($session) : 'legacy',
            'period' => [$session->period_start, $session->period_end],
            'created_at' => $session->created_at,
            'approved_at' => $session->approved_at,
            'current_revision' => (int) $session->current_revision,
            'site_ids' => $scope,
            'eligibility' => $eligibility,
            'exported_at' => $exportedAt,
        ];

        $out = [];
        foreach ($files as $name => $payload) {
            $out[$name] = $this->json(['file' => $name, 'session' => ['session_ref' => $header['session_ref'], 'session_id' => $header['session_id']], 'exported_at' => $exportedAt] + $payload);
        }
        $out['00-overview.md'] = self::scrubText($this->overview($header, $readiness, $steps, $meta, $agentProposal, $currentProposal, $revisions, $files));
        $this->kinds['00-overview.md'] = 'summary';
        ksort($out);

        $list = [];
        foreach ($out as $name => $content) {
            $list[] = ['name' => $name, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content), 'provenance' => $this->kinds[$name] ?? 'mixed'];
        }
        $manifest = [
            'export_version' => self::VERSION,
            'gate_version' => PlanningPrepareGate::VERSION,
            'generated_at' => $exportedAt,
            'session' => $header,
            'encoding' => 'UTF-8',
            'files' => $list,
            'missing' => $this->missing,
            'provenance_legend' => [
                'snapshot' => 'Dữ liệu lưu tại thời điểm generate/phân tích (revision, dữ liệu bước workflow, Agent run, Prepare gate).',
                'read_at_export' => 'Dữ liệu hiện tại đọc thêm khi export. KHÔNG phải input Agent đã dùng.',
                'missing' => 'Không được lưu; lý do ghi trong missing[].',
            ],
            'guarantees' => [
                'read_only' => true,
                'external_calls' => ['google' => false, 'ai_provider' => false],
                'secrets_redacted' => true,
                'daily_metrics_exported' => false,
                'note' => 'Export không ghi dữ liệu nghiệp vụ. API key, token, credentials, connection key và secrets bị loại bỏ.',
            ],
        ];
        $out['manifest.json'] = $this->json($manifest);

        $result = [];
        foreach (self::FILES as $name) {
            $content = $out[$name] ?? $this->json(['file' => $name, 'missing' => true]);
            $result[] = ['name' => $name, 'content' => $content, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content)];
        }

        return [
            'filename' => 'planning-session-'.preg_replace('/[^a-z0-9_\-]/i', '', (string) $session->session_ref).'-'.now()->format('Ymd-His').'.zip',
            'files' => $result,
            'manifest' => $manifest,
        ];
    }

    // ---------------------------------------------------------------- sections

    /** @return array<string, mixed> */
    private function prepareStatus(array $meta, array $steps, ?array $readiness, array $eligibility): array
    {
        $gate = is_array($meta['prepare_gate'] ?? null) ? $meta['prepare_gate'] : null;
        if ($gate === null) {
            $this->miss('01-prepare-status.json', 'snapshot.prepare_gate', 'Phiên được tạo trước khi có Strict Prepare Gate: không có bản ghi readiness đầy đủ tại thời điểm tạo. Chỉ có dữ liệu bước "prepare" cũ.');
        }
        $this->kinds['01-prepare-status.json'] = 'snapshot+read_at_export';

        return [
            'snapshot' => [
                'prepare_gate' => $gate,
                'workflow_prepare_step' => $steps['prepare'] ?? null,
                'note' => 'workflow_prepare_step là kết quả bước Prepare lúc chạy phiên (trạng thái cũ "attention" = chỉ cảnh báo).',
            ],
            'session_eligibility' => $eligibility,
            'read_at_export' => $readiness,
        ];
    }

    /** @return array<string, mixed> */
    private function industry(int $ownerId, array $scope, array $steps, array $meta): array
    {
        $current = [];
        foreach ($scope as $siteId) {
            $current[] = $this->safe(function () use ($siteId): array {
                $s = app(IndustryContextNativeService::class)->siteStatus($siteId);

                return ['site_id' => $siteId] + array_intersect_key($s, array_flip(['state', 'ready', 'knowledge_complete', 'site_confirmed', 'catalog_ready', 'step0_ready', 'industry_context_key', 'core_revision_id', 'core_name', 'confirmed_at', 'completeness', 'reasons']));
            }, 'industry_site_'.$siteId) ?? ['site_id' => $siteId, 'unavailable' => true];
        }
        $snapshot = $steps['context'] ?? null;
        if ($snapshot === null) {
            $this->miss('02-industry-context.json', 'snapshot.context_step', 'Phiên không có bước workflow "context".');
        }
        $this->miss('02-industry-context.json', 'snapshot.industry_payload', 'Nội dung Industry Context gửi Agent không được lưu riêng; chỉ có cờ có/không theo website tại bước context.');
        $this->kinds['02-industry-context.json'] = 'snapshot+read_at_export';

        return [
            'snapshot' => [
                'context_step' => $snapshot,
                'versions_at_gate' => $this->provenanceField($meta, ['industry_context_key', 'industry_core_revision_id', 'industry_confirmed_at']),
            ],
            'read_at_export' => ['sites' => $current],
        ];
    }

    /** @return array<string, mixed> */
    private function market(?array $readiness, array $steps): array
    {
        $status = $readiness['market_research']['status'] ?? 'not_implemented';
        // What the session stored when the plan was built (refs + hashes of approved immutable snapshots).
        $stored = $steps['context']['data']['market_research_snapshots'] ?? null;
        $refs = is_array($stored) ? array_filter($stored, static fn ($r): bool => is_array($r) && ($r['snapshot_ref'] ?? null) !== null) : [];
        if ($refs === []) {
            $this->miss('03-market-research.json', 'market_research', $status === 'not_implemented'
                ? 'Market Research (Step 1.5) chưa triển khai. Không có dữ liệu và không tính là PASS.'
                : 'Phiên kế hoạch không gắn snapshot Market Research đã duyệt. Không tính là PASS.');
            $this->kinds['03-market-research.json'] = 'missing';
        }

        return [
            'status' => $status,
            'required' => (bool) ($readiness['market_research']['required'] ?? false),
            'mode' => $readiness['market_research']['mode'] ?? null,
            'contract_version' => PlanningMarketResearchReadiness::CONTRACT_VERSION,
            'snapshot' => ['context_step_market_research' => $steps['context']['data']['market_research'] ?? null, 'snapshots' => $stored],
            'data' => $refs !== [] ? ['snapshot_refs' => $refs, 'note' => 'Nội dung snapshot bất biến; đọc qua market-research/snapshot hoặc kho Google Drive.'] : null,
            'note' => match ($status) {
                'required' => 'Market Research là điều kiện Prepare bắt buộc.',
                'advisory' => 'Market Research ở chế độ advisory: được kiểm tra, chưa chặn kế hoạch.',
                'disabled' => 'Market Research đang tắt.',
                default => 'Module Market Research chưa có. Khi triển khai sẽ trở thành điều kiện Prepare bắt buộc.',
            },
        ];
    }

    /** @return array<string, mixed> */
    private function directions(int $ownerId, array $scope, array $meta): array
    {
        $summaries = [];
        $keys = [];
        foreach ($scope as $siteId) {
            $key = $this->safe(fn (): ?string => app(IndustryContextNativeService::class)->siteStatus($siteId)['industry_context_key'] ?? null, 'direction_key_'.$siteId);
            if (is_string($key) && $key !== '') {
                $keys[$key] = true;
            }
        }
        foreach (array_keys($keys) as $key) {
            $summary = $this->safe(fn (): array => app(IndustryContextNativeService::class)->summary($key, $ownerId, $scope), 'direction_summary_'.$key);
            if (is_array($summary)) {
                $summaries[] = [
                    'industry_key' => $key,
                    'cluster_direction' => $summary['cluster_direction'] ?? null,
                    'sites' => array_map(static fn (array $s): array => array_intersect_key($s, array_flip(['site_id', 'domain', 'is_primary_domain', 'direction_status', 'criteria_status', 'direction_confirmed', 'criteria_confirmed', 'direction', 'direction_confirmed_at', 'criteria'])), (array) ($summary['sites'] ?? [])),
                ];
            }
        }
        $gate = $this->provenanceField($meta, ['website_direction_confirmed_at', 'cluster_direction']);
        if ($gate === null) {
            $this->miss('04-website-directions.json', 'snapshot', 'Phiên không lưu trạng thái Website Direction tại thời điểm generate (tạo trước Strict Prepare Gate).');
        }
        $this->kinds['04-website-directions.json'] = $gate === null ? 'read_at_export' : 'snapshot+read_at_export';

        return ['snapshot' => ['at_gate' => $gate], 'read_at_export' => ['industries' => $summaries]];
    }

    /** @return array<string, mixed> */
    private function strategies(array $scope, array $meta): array
    {
        $rows = [];
        foreach ($scope as $siteId) {
            $rows[] = $this->safe(function () use ($siteId): array {
                $svc = app(MasterStrategyService::class);
                $active = $svc->active($siteId);
                $draft = $svc->draft($siteId);
                $status = app(SiteFoundationService::class)->status($siteId, false);

                return [
                    'site_id' => $siteId,
                    'active' => $active,
                    'draft' => $draft === null ? null : array_intersect_key($draft, array_flip(['version', 'status', 'change_note', 'created_at'])),
                    'history' => $svc->history($siteId, 20),
                    'flags' => ['strategy' => $status['strategy'] ?? null, 'strategy_init_state' => $status['strategy_init']['state'] ?? null, 'confirmed_version' => $status['strategy_init']['confirmed_version'] ?? null, 'confirmed_at' => $status['strategy_init']['confirmed_at'] ?? null, 'requires_reinit' => $status['requires_reinit'] ?? null],
                    'gate_check' => $this->gate->checks($status)['master_strategy'] ?? null,
                ];
            }, 'strategy_'.$siteId) ?? ['site_id' => $siteId, 'unavailable' => true];
        }
        $gate = $this->provenanceField($meta, ['strategy_active_version', 'strategy_confirmed_version', 'strategy_confirmed_at', 'audit_strategy_version']);
        if ($gate === null) {
            $this->miss('05-master-strategy.json', 'snapshot', 'Phiên không lưu phiên bản Master Strategy tại thời điểm generate (tạo trước Strict Prepare Gate).');
        }
        $this->kinds['05-master-strategy.json'] = $gate === null ? 'read_at_export' : 'snapshot+read_at_export';

        return ['snapshot' => ['at_gate' => $gate], 'read_at_export' => ['sites' => $rows]];
    }

    /** @return array<string, mixed> */
    private function foundation(array $scope, array $steps): array
    {
        $rows = [];
        foreach ($scope as $siteId) {
            $rows[] = $this->safe(function () use ($siteId): array {
                $s = app(SiteFoundationService::class)->status($siteId);
                $cov = is_array($s['coverage'] ?? null) ? $s['coverage'] : null;

                return [
                    'site_id' => $siteId,
                    'unlocked' => $s['unlocked'] ?? null,
                    'gate' => $s['gate'] ?? null,
                    'unlocked_at' => $s['unlocked_at'] ?? null,
                    'verified_at' => $s['verified_at'] ?? null,
                    'lifecycle' => $s['lifecycle'] ?? null,
                    'run_ref' => $s['run_ref'] ?? null,
                    'methodology_version' => $s['methodology_version'] ?? null,
                    'legacy_execution' => $s['legacy_execution'] ?? null,
                    'coverage' => $cov === null ? null : array_intersect_key($cov, array_flip(['inventory_total', 'evaluated', 'pending', 'by_state'])),
                    'reasons' => $s['reasons'] ?? [],
                    'gate_check' => $this->gate->checks($s)['keyword_foundation'] ?? null,
                ];
            }, 'foundation_'.$siteId) ?? ['site_id' => $siteId, 'unavailable' => true];
        }
        $this->kinds['06-keyword-foundation-summary.json'] = 'snapshot+read_at_export';

        return [
            'snapshot' => ['prepare_step_sites' => $steps['prepare']['data']['sites'] ?? null, 'locked_site_ids' => $steps['prepare']['data']['locked_site_ids'] ?? null],
            'read_at_export' => ['sites' => $rows, 'note' => 'Chỉ tổng hợp; không xuất danh sách keyword.'],
        ];
    }

    /** @return array<string, mixed> */
    private function gsc(?object $revision, array $meta, array $steps): array
    {
        $snap = $this->decode($revision->gsc_snapshot ?? null);
        if ($snap === null || ($snap['sites'] ?? []) === []) {
            $this->miss('07-gsc-performance.json', 'snapshot.gsc', 'Revision không có snapshot GSC.');
        }
        $sites = [];
        foreach ((array) ($snap['sites'] ?? []) as $site) {
            if (! is_array($site)) {
                continue;
            }
            // Aggregates only: drop any per-day series.
            unset($site['daily'], $site['days'], $site['rows']);
            $sites[] = $site;
        }
        $this->kinds['07-gsc-performance.json'] = 'snapshot';

        return [
            'snapshot' => [
                'revision' => $revision !== null ? (int) $revision->revision : null,
                'captured_at' => $snap['captured_at'] ?? null,
                'window' => $snap['window'] ?? null,
                'data_quality' => $snap['data_quality'] ?? null,
                'monthly' => $snap['monthly'] ?? [],
                'sites' => $sites,
                'data_sources' => $meta['data_sources'] ?? null,
                'gsc_sync_step' => $steps['gsc_sync'] ?? null,
                'data_quality_step' => $steps['data_quality'] ?? null,
            ],
            'note' => 'Snapshot lưu tại bước snapshot của phiên (không đọc lại GSC). Không gồm daily metrics.',
        ];
    }

    /** @return array<string, mixed> */
    private function agentInput(?array $agentProposal, ?object $inputRevision, array $steps): array
    {
        $run = is_array($agentProposal['agent_run'] ?? null) ? $agentProposal['agent_run'] : null;
        if ($run === null || ($run['prompt'] ?? null) === null) {
            $this->miss('08-agent-input.json', 'prompt', 'Prompt thực tế gửi Agent không được lưu (Desktop bản trước chỉ gửi kết quả về backend).');
        }
        if ($run === null || ($run['context'] ?? null) === null) {
            $this->miss('08-agent-input.json', 'context', 'Context thực tế gửi Agent không được lưu. Không tái tạo từ dữ liệu hiện tại.');
        }
        $this->kinds['08-agent-input.json'] = $run !== null ? 'snapshot' : 'snapshot(partial)+missing';

        return [
            'snapshot' => [
                'agent_run' => $run === null ? null : array_intersect_key($run, array_flip(['provider', 'model', 'started_at', 'finished_at', 'conversation_id', 'prompt', 'context', 'context_truncated', 'prompt_truncated', 'desktop_version'])),
                'stored_inputs_of_revision' => $inputRevision === null ? null : [
                    'revision' => (int) $inputRevision->revision,
                    'allocations_before_agent' => $this->decode($inputRevision->allocations),
                    'capacity_snapshot' => 'Xem 12-capacity.json (snapshot của phiên).',
                    'gsc_snapshot' => 'Xem 07-gsc-performance.json (snapshot của phiên).',
                ],
                'workflow_steps_before_agent' => array_intersect_key($steps, array_flip(['prepare', 'gsc_sync', 'data_quality', 'snapshot', 'previous', 'context'])),
            ],
            'note' => 'stored_inputs_of_revision là dữ liệu đã lưu mà context Agent được dựng từ đó; không phải bản context đầy đủ đã gửi.',
        ];
    }

    /** @return array<string, mixed> */
    private function agentOutput(?array $agentProposal, ?object $agentRevision, ?array $currentProposal, array $meta): array
    {
        $run = is_array($agentProposal['agent_run'] ?? null) ? $agentProposal['agent_run'] : null;
        if ($agentProposal === null) {
            $this->miss('09-agent-output.json', 'parsed', 'Phiên chưa có kết quả Agent hợp lệ.');
        }
        if ($run === null || ($run['raw_response'] ?? null) === null) {
            $this->miss('09-agent-output.json', 'raw_response', 'Raw Agent response không được lưu (Desktop bản trước chỉ gửi JSON đã parse).');
        }
        if (! isset($meta['agent_attempts'])) {
            $this->miss('09-agent-output.json', 'validation_errors', 'Lần gửi bị từ chối trước bản này không được ghi lại; chỉ có kết quả hợp lệ cuối cùng.');
        }
        $parsed = $agentProposal;
        if (is_array($parsed)) {
            unset($parsed['agent_run']);
        }
        $this->kinds['09-agent-output.json'] = 'snapshot';

        return [
            'snapshot' => [
                'revision' => $agentRevision !== null ? (int) $agentRevision->revision : null,
                'provider' => $agentProposal['provider'] ?? null,
                'model' => $run['model'] ?? null,
                'received_at' => $agentProposal['received_at'] ?? null,
                'raw_response' => $run['raw_response'] ?? null,
                'raw_response_truncated' => $run['raw_response_truncated'] ?? null,
                'parsed_output_validated' => $parsed,
                'agent_parsed_before_validation' => $run['parsed'] ?? null,
                'attempts' => $meta['agent_attempts'] ?? null,
            ],
            'current_revision_proposal_differs' => $currentProposal !== null && $agentProposal !== null && ($currentProposal['owner_adjusted'] ?? false) === true,
        ];
    }

    /** @return array<string, mixed> */
    private function allocation(iterable $revisions, ?object $agentRevision, ?object $current, array $meta): array
    {
        $history = [];
        foreach ($revisions as $rev) {
            $alloc = (array) ($this->decode($rev->allocations) ?? []);
            $proposal = $this->decode($rev->agent_proposal);
            $history[] = [
                'revision' => (int) $rev->revision,
                'status' => (string) $rev->status,
                'change_reason' => $rev->change_reason,
                'created_by' => $rev->created_by !== null ? (int) $rev->created_by : null,
                'created_at' => $rev->created_at,
                'source' => $agentRevision !== null && (int) $rev->revision === (int) $agentRevision->revision ? 'agent' : (($proposal['owner_adjusted'] ?? false) === true ? 'owner_adjustment' : ((int) $rev->revision === 1 ? 'created' : 'revision')),
                'totals' => $this->totals($alloc),
                'by_site' => $this->bySite($alloc),
                'allocations' => $alloc,
            ];
        }
        $agentWeights = [];
        foreach ((array) ($this->decode($agentRevision->agent_proposal ?? null)['sites'] ?? []) as $s) {
            $agentWeights[(int) ($s['site_id'] ?? 0)] = $s['weight'] ?? null;
        }
        $currentAlloc = (array) ($this->decode($current->allocations ?? null) ?? []);
        $currentSites = $this->bySite($currentAlloc);
        $adjust = [];
        foreach ($currentSites as $row) {
            $agentWeight = $agentWeights[$row['site_id']] ?? null;
            if ($agentWeight !== null && abs((float) $agentWeight - (float) $row['weight']) > 0.001) {
                $adjust[] = ['site_id' => $row['site_id'], 'agent_weight' => $agentWeight, 'current_weight' => $row['weight']];
            }
        }
        $totals = $this->totals($currentAlloc);
        $this->kinds['10-website-allocation.json'] = 'snapshot';

        return [
            'snapshot' => [
                'current_revision' => $current !== null ? (int) $current->revision : null,
                'mix' => [
                    'new_percent_setting' => $meta['new_percent'] ?? null,
                    'rewrite_percent_setting' => $meta['rewrite_percent'] ?? null,
                    'new' => $totals['new'],
                    'rewrite' => $totals['rewrite'],
                    'new_ratio_actual' => $totals['total'] > 0 ? round($totals['new'] / $totals['total'] * 100, 2) : null,
                ],
                'current' => ['totals' => $totals, 'by_site' => $currentSites],
                'agent_weights' => $agentWeights,
                'adjustments_after_agent' => $adjust,
                'revisions' => $history,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function childPlans(int $sessionId, int $currentRevision): array
    {
        $plans = [];
        foreach (SeoContentPlan::query()->where('planning_session_id', $sessionId)->orderBy('id')->get() as $plan) {
            $m = is_array($plan->meta) ? $plan->meta : [];
            $items = [];
            foreach ($plan->items()->orderBy('id')->get() as $item) {
                /** @var SeoContentPlanItem $item */
                $items[] = [
                    'site_id' => (int) $item->site_id,
                    'kind' => (string) $item->kind,
                    'object' => $item->ref(),
                    'title' => (string) ($item->proposal['title'] ?? ''),
                    'primary_keyword' => (string) ($item->proposal['primary_keyword'] ?? ''),
                    'state' => (string) $item->state,
                    'approved' => $item->approved_at !== null,
                    'task_id' => $item->task_id,
                ];
            }
            $plans[] = [
                'plan_ref' => $plan->plan_ref,
                'title' => $plan->title,
                'group' => $plan->plan_group,
                'revision' => (int) $plan->planning_revision,
                'is_current_revision' => (int) $plan->planning_revision === $currentRevision && ! isset($m['superseded_by_revision']),
                'status' => $plan->status,
                'goal' => $m['goal'] ?? null,
                'topics' => $m['topics'] ?? [],
                'reason' => $m['reason'] ?? null,
                'site_counts' => $m['site_counts'] ?? [],
                'candidate_shortage' => $m['candidate_shortage'] ?? null,
                'superseded_by_revision' => $m['superseded_by_revision'] ?? null,
                'item_count' => count($items),
                'items' => $items,
            ];
        }
        $this->kinds['11-child-plans.json'] = 'snapshot';

        return ['snapshot' => ['plans' => $plans], 'note' => 'Kế hoạch con là dữ liệu đã lưu của phiên; export không thay đổi.'];
    }

    /** @return array<string, mixed> */
    private function capacity(?object $current, array $meta, array $steps): array
    {
        $this->kinds['12-capacity.json'] = 'snapshot';

        return [
            'snapshot' => [
                'capacity_basis' => $meta['capacity_basis'] ?? null,
                'capacity_total' => $meta['capacity_total'] ?? null,
                'capacity_snapshot_by_month' => $this->decode($current->capacity_snapshot ?? null),
                'schedule' => $meta['schedule'] ?? null,
                'schedule_step' => $steps['schedule'] ?? null,
                'deployments' => $meta['deployments'] ?? null,
            ],
            'note' => 'Capacity snapshot lấy lúc tạo phiên; không đọc lại năng lực hiện tại.',
        ];
    }

    // ---------------------------------------------------------------- overview

    private function overview(array $h, ?array $readiness, array $steps, array $meta, ?array $agent, ?array $currentProposal, iterable $revisions, array $files): string
    {
        $alloc = $files['10-website-allocation.json']['snapshot'] ?? [];
        $mix = $alloc['mix'] ?? [];
        $lines = [];
        $lines[] = '# Báo cáo phiên kế hoạch tổng quan';
        $lines[] = '';
        $lines[] = '- Session: `'.$h['session_ref'].'` (id '.$h['session_id'].')';
        $lines[] = '- Tiêu đề: '.$h['title'];
        $lines[] = '- Kỳ: '.($h['period'][0] ?? '?').' → '.($h['period'][1] ?? '?');
        $lines[] = '- Tạo lúc: '.($h['created_at'] ?? '—').' · Trạng thái: '.$h['status'].' · Phase: '.$h['phase'].' · Revision hiện tại: '.$h['current_revision'];
        $lines[] = '- Xuất lúc: '.$h['exported_at'];
        $lines[] = '- Provider/Model: '.($agent['provider'] ?? '—').' / '.($agent['agent_run']['model'] ?? 'không lưu');
        $lines[] = '';
        $lines[] = '## Điều kiện triển khai';
        $lines[] = '';
        $lines[] = '- Phiên: **'.($h['eligibility']['label'] ?? '—').'**'.(($h['eligibility']['eligible'] ?? false) ? '' : ' — '.implode(', ', (array) ($h['eligibility']['reasons'] ?? [])));
        if ($readiness !== null) {
            $lines[] = '- Prepare hiện tại (đọc khi export): '.$readiness['ready_site_count'].'/'.$readiness['site_count'].' website hoàn tất · '.($readiness['ready'] ? 'SẴN SÀNG' : 'CHƯA SẴN SÀNG');
            foreach ((array) $readiness['steps'] as $step) {
                $state = ($step['ready'] ?? null) === true ? 'PASS' : (($step['required'] ?? false) ? 'BLOCKED' : strtoupper((string) ($step['status'] ?? 'N/A')));
                $lines[] = '  - '.$step['label'].': '.$state.(isset($step['ready_count']) ? ' ('.$step['ready_count'].'/'.$step['total'].')' : '').(($step['blocked_domains'] ?? []) !== [] ? ' — thiếu: '.implode(', ', $step['blocked_domains']) : '');
            }
        }
        $lines[] = '- Bước Prepare lúc chạy phiên: '.($steps['prepare']['status'] ?? '—').' — '.($steps['prepare']['message'] ?? '—');
        $lines[] = '';
        $lines[] = '## Kết quả Agent';
        $lines[] = '';
        $lines[] = $agent !== null ? (string) ($agent['summary'] ?? '') : '_Chưa có kết quả Agent hợp lệ._';
        $lines[] = '';
        $lines[] = '## Phân bổ';
        $lines[] = '';
        $lines[] = '- NEW/REWRITE cài đặt: '.($mix['new_percent_setting'] ?? '—').'% / '.($mix['rewrite_percent_setting'] ?? '—').'% · Thực tế: '.($mix['new'] ?? 0).' NEW / '.($mix['rewrite'] ?? 0).' REWRITE';
        $lines[] = '';
        $lines[] = '| Website | Tỷ trọng | Tổng | NEW | REWRITE |';
        $lines[] = '|---|---:|---:|---:|---:|';
        foreach ((array) ($alloc['current']['by_site'] ?? []) as $row) {
            $lines[] = '| site:'.$row['site_id'].' | '.$row['weight'].'% | '.$row['target'].' | '.$row['new'].' | '.$row['rewrite'].' |';
        }
        if (($alloc['adjustments_after_agent'] ?? []) !== []) {
            $lines[] = '';
            $lines[] = 'Điều chỉnh sau Agent: '.count($alloc['adjustments_after_agent']).' website (xem 10-website-allocation.json).';
        }
        $lines[] = '';
        $lines[] = '## Kế hoạch con';
        $lines[] = '';
        foreach ((array) ($files['11-child-plans.json']['snapshot']['plans'] ?? []) as $plan) {
            $lines[] = '- '.$plan['plan_ref'].' · '.$plan['group'].' · '.$plan['title'].' · '.$plan['item_count'].' mục'.($plan['is_current_revision'] ? '' : ' (revision cũ)');
        }
        $lines[] = '';
        $lines[] = '## Dữ liệu thiếu';
        $lines[] = '';
        foreach ($this->missing as $m) {
            $lines[] = '- `'.$m['file'].'` · '.$m['section'].': '.$m['reason'];
        }
        $lines[] = '';
        $lines[] = '## Ghi chú';
        $lines[] = '';
        $lines[] = '- "snapshot" = lưu tại thời điểm generate; "read_at_export" = đọc hiện tại khi export, không phải input Agent đã dùng.';
        $lines[] = '- Export chỉ đọc: không gọi Google, không gọi AI Provider, không ghi dữ liệu. Secrets đã được loại bỏ. Không có daily metrics.';

        return implode("\n", $lines)."\n";
    }

    // ---------------------------------------------------------------- agent run capture (used when the Agent result arrives)

    /**
     * Normalises what the Desktop reports about one Agent run. Secrets are redacted, large text is capped.
     *
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $parsed
     * @return array<string, mixed>
     */
    public static function sanitizeAgentRun(array $run, array $parsed, string $provider): array
    {
        $cap = static function (mixed $value, int $max) : array {
            if ($value === null) {
                return [null, false];
            }
            $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return strlen($text) > $max ? [mb_strcut($text, 0, $max), true] : [$text, false];
        };
        [$prompt, $promptCut] = $cap($run['prompt'] ?? null, self::MAX_TEXT);
        [$raw, $rawCut] = $cap($run['raw_response'] ?? null, self::MAX_TEXT);
        $context = $run['context'] ?? null;
        $contextCut = false;
        if ($context !== null) {
            $encoded = (string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen($encoded) > self::MAX_TEXT) {
                $context = mb_strcut($encoded, 0, self::MAX_TEXT);
                $contextCut = true;
            }
        }
        $out = [
            'provider' => mb_substr($provider !== '' ? $provider : (string) ($run['provider'] ?? ''), 0, 64),
            'model' => isset($run['model']) ? mb_substr((string) $run['model'], 0, 120) : null,
            'conversation_id' => isset($run['conversation_id']) ? mb_substr((string) $run['conversation_id'], 0, 120) : null,
            'started_at' => isset($run['started_at']) ? mb_substr((string) $run['started_at'], 0, 40) : null,
            'finished_at' => isset($run['finished_at']) ? mb_substr((string) $run['finished_at'], 0, 40) : null,
            'desktop_version' => isset($run['desktop_version']) ? mb_substr((string) $run['desktop_version'], 0, 40) : null,
            'prompt' => $prompt,
            'prompt_truncated' => $promptCut,
            'context' => $context,
            'context_truncated' => $contextCut,
            'raw_response' => $raw,
            'raw_response_truncated' => $rawCut,
            'parsed' => $parsed,
            'captured' => $run !== [],
        ];

        return self::scrub($out);
    }

    /** @param array<string, mixed> $run @return array<string, mixed> */
    public static function compactRun(array $run): array
    {
        return [
            'provider' => $run['provider'] ?? null,
            'model' => $run['model'] ?? null,
            'raw_response' => isset($run['raw_response']) && is_string($run['raw_response']) ? mb_strcut($run['raw_response'], 0, 50_000) : null,
            'parsed' => $run['parsed'] ?? null,
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** Recursively removes secret-looking keys and token-looking values. */
    public static function scrub(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SECRET_KEY, $k) === 1) {
                    $out[$k] = '[REDACTED]';

                    continue;
                }
                $out[$k] = self::scrub($v);
            }

            return $out;
        }
        if (is_object($value)) {
            return self::scrub(json_decode((string) json_encode($value), true));
        }

        return is_string($value) ? self::scrubText($value) : $value;
    }

    public static function scrubText(string $text): string
    {
        return (string) preg_replace(self::SECRET_VALUE, '[REDACTED]', $text);
    }

    private function json(array $payload): string
    {
        return (string) json_encode(self::scrub($payload), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function decode(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if ($raw === null || $raw === '') {
            return null;
        }
        $v = json_decode((string) $raw, true);

        return is_array($v) ? $v : null;
    }

    private function agentRevision(iterable $revisions): ?object
    {
        $found = null;
        foreach ($revisions as $rev) {
            $p = $this->decode($rev->agent_proposal);
            if (($p['workflow_valid'] ?? false) === true && ($p['owner_adjusted'] ?? false) !== true) {
                $found = $rev;
            }
        }

        return $found;
    }

    private function provenanceField(array $meta, array $keys): ?array
    {
        $sites = $meta['prepare_gate']['sites'] ?? null;
        if (! is_array($sites)) {
            return null;
        }

        return array_map(static fn (array $s): array => ['site_id' => $s['site_id'] ?? null] + array_intersect_key((array) ($s['provenance'] ?? []), array_flip($keys)), $sites);
    }

    /** @return array{total: int, new: int, rewrite: int} */
    private function totals(array $alloc): array
    {
        $new = 0;
        $rewrite = 0;
        foreach ($alloc as $row) {
            $new += (int) ($row['new'] ?? 0);
            $rewrite += (int) ($row['rewrite'] ?? 0);
        }

        return ['total' => $new + $rewrite, 'new' => $new, 'rewrite' => $rewrite];
    }

    /** @return list<array<string, mixed>> */
    private function bySite(array $alloc): array
    {
        $out = [];
        foreach ($alloc as $row) {
            $id = (int) ($row['site_id'] ?? 0);
            $out[$id] ??= ['site_id' => $id, 'weight' => (float) ($row['weight'] ?? 0), 'target' => 0, 'new' => 0, 'rewrite' => 0, 'months' => []];
            $out[$id]['target'] += (int) ($row['target'] ?? 0);
            $out[$id]['new'] += (int) ($row['new'] ?? 0);
            $out[$id]['rewrite'] += (int) ($row['rewrite'] ?? 0);
            $out[$id]['months'][] = $row['month'] ?? null;
        }
        ksort($out);

        return array_values($out);
    }

    private function miss(string $file, string $section, string $reason): void
    {
        $this->missing[] = ['file' => $file, 'section' => $section, 'reason' => $reason];
    }

    private function safe(callable $fn, string $label): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning('planning.export.section_failed', ['section' => $label, 'error' => $e->getMessage()]);
            $this->missing[] = ['file' => '-', 'section' => $label, 'reason' => 'Không đọc được khi export: '.mb_substr($e->getMessage(), 0, 200)];

            return null;
        }
    }
}
