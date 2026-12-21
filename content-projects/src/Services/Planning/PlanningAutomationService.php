<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;

/**
 * Owner-level planning automation on top of the existing Planning V2 tables.
 *
 * - The session workflow (10 steps) lives in seo_planning_sessions.meta.workflow. No new table.
 * - Each step runs in its own short request (session-advance). The Agent step runs in the Desktop runtime and
 *   posts its result back (session-agent-result); the backend never waits for the Agent inside a request.
 * - Child plans are seo_content_plans with planning_session_id + planning_revision. Standalone plans have
 *   source planning_v2 and no session. Anything else is legacy and is never re-assigned to a session.
 * - Approval never happens without the Owner action session-deploy. Deployment only assigns the current month.
 */
final class PlanningAutomationService
{
    public const STEPS = [
        'prepare' => 'Kiểm tra điều kiện Prepare',
        'gsc_sync' => 'Đồng bộ phần GSC cần cập nhật',
        'data_quality' => 'Xác nhận độ phủ và chất lượng dữ liệu',
        'snapshot' => 'Lưu snapshot dữ liệu của phiên',
        'previous' => 'Đọc phiên trước và kết quả thực hiện',
        'context' => 'Tổng hợp Industry Context, định hướng website và Market Research',
        'analysis' => 'Phân tích hiện trạng toàn bộ website',
        'strategy' => 'Đề xuất chiến lược và phân bổ sản lượng',
        'child_plans' => 'Sinh kế hoạch con NEW và REWRITE',
        'schedule' => 'Chuẩn bị lịch triển khai dự kiến',
    ];

    /** Steps produced by one Agent run in the Desktop runtime. */
    public const AGENT_STEPS = ['analysis', 'strategy'];

    public const DURATIONS = [1, 3, 6, 12];

    /** With two or more websites no single website may take more than this share. */
    public const MAX_SITE_WEIGHT = 70.0;

    /** @var (callable(int, string, ?string, int): list<array<string, mixed>>)|null */
    private $candidateProvider = null;

    /** @var array<string, list<array<string, mixed>>> */
    private array $poolCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $poolSummary = [];

    public function __construct(
        private readonly PlanningSessionService $sessions,
        private readonly PlanningCapacityService $capacity,
        private readonly PlanningGscService $gsc,
        private readonly PlanningContentService $plans,
        private readonly PlanningExecutionService $execution,
        private readonly PlanningArchiveService $archive,
    ) {}

    /** Tests replace the candidate source (keywords for NEW, articles for REWRITE). */
    public function setCandidateProvider(?callable $provider): void
    {
        $this->candidateProvider = $provider;
    }

    // ---------------------------------------------------------------- create

    /**
     * Create the Owner-wide session and initialise the workflow. One active session at a time:
     * an analysing or pending-review session is returned instead of creating a second one.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function start(int $ownerId, array $siteIds, array $input, int $actorId): array
    {
        if ($siteIds === []) {
            throw new \InvalidArgumentException('Owner chưa có website để lập kế hoạch.');
        }
        // Strict Prepare gate: no session is created (or reused for analysis) while Prepare is incomplete.
        $readiness = $this->gate()->assertReady($ownerId, $siteIds, 'session-start');
        $active = $this->activeSession($ownerId);
        if ($active !== null && in_array($this->phase($active), ['analyzing', 'review'], true)) {
            return $this->board($ownerId, $siteIds, (string) $active->session_ref) + ['reused' => true];
        }
        $duration = (int) ($input['duration_months'] ?? 1);
        if (! in_array($duration, self::DURATIONS, true)) {
            throw new \InvalidArgumentException('Thời hạn kế hoạch chỉ nhận 1, 3, 6 hoặc 12 tháng.');
        }
        $settings = $this->capacity->ownerSettings($ownerId);
        // The NEW/REWRITE mix always comes from Owner Settings; a different value is refused, never silently used.
        $new = (int) $settings['new_percent'];
        if (isset($input['new_percent']) && (int) $input['new_percent'] !== $new) {
            throw new \InvalidArgumentException('Tỷ lệ viết mới / tối ưu lấy từ Settings ('.$new.'/'.(100 - $new).'). Đổi ở Settings trước khi lập kế hoạch.');
        }
        $rewrite = 100 - $new;
        $today = $this->today();
        $startMonth = substr($today, 0, 7);
        $endMonth = (new \DateTimeImmutable($startMonth.'-01'))->modify('+'.($duration - 1).' months')->format('Y-m');

        $created = $this->sessions->create($ownerId, $siteIds, [
            'title' => 'Kế hoạch tổng quan '.$this->monthLabel($startMonth).($duration > 1 ? ' – '.$this->monthLabel($endMonth) : ''),
            'period_start' => $startMonth,
            'period_end' => $endMonth,
            'new_percent' => $new,
            'rewrite_percent' => $rewrite,
            'capacity_basis' => 'remaining',
        ], $actorId);

        $steps = [];
        foreach (self::STEPS as $key => $label) {
            $steps[$key] = ['status' => 'pending', 'message' => null, 'updated_at' => null];
        }
        $provenance = $this->gate()->provenance($readiness);
        $this->updateMeta((int) $created['id'], function (array $meta) use ($steps, $duration, $today, $actorId, $provenance): array {
            $meta['prepare_gate'] = $provenance;
            $meta['workflow'] = [
                'version' => 1,
                'duration_months' => $duration,
                'start_date' => $today,
                'timezone' => $this->timezone(),
                'steps' => $steps,
                'started_at' => now()->toIso8601String(),
                'updated_at' => now()->toIso8601String(),
                'started_by' => $actorId,
                'complete' => false,
            ];

            return $meta;
        });

        return $this->board($ownerId, $siteIds, (string) $created['session_ref']) + ['reused' => false];
    }

    // ---------------------------------------------------------------- workflow

    /**
     * Run backend steps until one needs to wait (GSC run, Agent) or the workflow is complete.
     * Steps that already finished are never repeated. Safe to call repeatedly (polling).
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function advance(int $ownerId, array $siteIds, string $sessionRef, int $actorId): array
    {
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        if (($this->eligibility($session)['eligible'] ?? false) !== true) {
            // Trial sessions created without the Prepare gate stay exactly as they are: no step runs.
            return $this->board($ownerId, $siteIds, $sessionRef) + ['blocked' => 'session_ineligible'];
        }
        $readiness = $this->gate()->evaluate($ownerId, $siteIds);
        if (! $readiness['ready']) {
            // Prepare regressed after the session started: nothing runs, nothing is written.
            return $this->board($ownerId, $siteIds, $sessionRef) + ['blocked' => 'prepare_required', 'prepare' => $readiness];
        }
        $lock = Cache::lock('planning-automation:'.$session->id, 120);
        if (! $lock->get()) {
            return $this->board($ownerId, $siteIds, $sessionRef) + ['busy' => true];
        }
        try {
            foreach (array_keys(self::STEPS) as $key) {
                $session = $this->requireWorkflowSession($ownerId, $sessionRef);
                $state = $this->workflow($session)['steps'][$key]['status'] ?? 'pending';
                if (in_array($state, ['done', 'attention'], true)) {
                    continue;
                }
                if (in_array($key, self::AGENT_STEPS, true)) {
                    // The Desktop runtime runs the Agent; the backend only records that it is waiting.
                    if ($state !== 'waiting') {
                        $this->setStep($session, $key, 'waiting', 'Chờ Agent phân tích. Desktop cần mở trong lúc Agent chạy.');
                    }
                    break;
                }
                try {
                    [$status, $message, $data] = $this->runStep($key, $ownerId, $siteIds, $session, $actorId);
                } catch (\Throwable $e) {
                    Log::warning('planning.automation.step_failed', ['step' => $key, 'session' => $sessionRef, 'error' => $e->getMessage()]);
                    $this->setStep($session, $key, 'failed', 'Bước lỗi: '.mb_substr($e->getMessage(), 0, 300));
                    break;
                }
                $this->setStep($session, $key, $status, $message, $data);
                if (! in_array($status, ['done', 'attention'], true)) {
                    break;
                }
            }
            $this->refreshComplete($ownerId, $sessionRef);
        } finally {
            $lock->release();
        }

        return $this->board($ownerId, $siteIds, $sessionRef);
    }

    /**
     * Reset one failed step so the next advance retries it. Earlier results are kept.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function retryStep(int $ownerId, array $siteIds, string $sessionRef, int $actorId): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-retry');
        foreach ($this->workflow($session)['steps'] as $key => $step) {
            if (($step['status'] ?? '') === 'failed') {
                $this->setStep($session, $key, 'pending', 'Đang thử lại từ bước lỗi.');
            }
        }

        return $this->advance($ownerId, $siteIds, $sessionRef, $actorId);
    }

    /**
     * @return array{0: string, 1: ?string, 2: array<string, mixed>}
     */
    private function runStep(string $key, int $ownerId, array $siteIds, object $session, int $actorId): array
    {
        return match ($key) {
            'prepare' => $this->stepPrepare($ownerId, $siteIds),
            'gsc_sync' => $this->stepGscSync($ownerId, $siteIds, $session, $actorId),
            'data_quality' => $this->stepDataQuality($ownerId, $siteIds),
            'snapshot' => $this->stepSnapshot($ownerId, $siteIds, $session),
            'previous' => $this->stepPrevious($ownerId, $session),
            'context' => $this->stepContext($siteIds),
            'child_plans' => $this->stepChildPlans($ownerId, $siteIds, $session, $actorId),
            'schedule' => $this->stepSchedule($ownerId, $session),
            default => ['failed', 'Bước không xác định.', []],
        };
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepPrepare(int $ownerId, array $siteIds): array
    {
        // Blocking, never a warning: 'blocked' is not done/attention, so the workflow stops here.
        $readiness = $this->gate()->evaluate($ownerId, $siteIds);
        $data = [
            'gate_version' => $readiness['version'],
            'checked_at' => $readiness['checked_at'],
            'ready_sites' => $readiness['ready_site_count'],
            'total_sites' => $readiness['site_count'],
            'affected_site_ids' => $readiness['affected_site_ids'],
            'market_research' => $readiness['market_research']['status'] ?? null,
        ];
        if (! $readiness['ready']) {
            return ['blocked', $readiness['message'], $data + ['cta' => 'prepare']];
        }

        return ['done', 'Prepare hoàn tất cho '.$readiness['site_count'].'/'.$readiness['site_count'].' website.', $data];
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepGscSync(int $ownerId, array $siteIds, object $session, int $actorId): array
    {
        $runs = app(PlanningGscRunService::class);
        $runRef = (string) ($this->workflow($session)['gsc_run_ref'] ?? '');
        if ($runRef !== '') {
            $run = $runs->status($ownerId, $siteIds, $runRef);
            if (($run['active'] ?? false) === true) {
                $progress = (array) ($run['progress'] ?? []);

                return ['running', 'Đang đồng bộ GSC: '.($progress['months_done'] ?? 0).'/'.($progress['months_total'] ?? 0).' khoảng tháng.', ['run_ref' => $runRef, 'current_site_id' => $progress['current_site_id'] ?? null]];
            }
            if (($run['status'] ?? '') === 'ok') {
                return ['done', 'Đã đồng bộ phần GSC còn thiếu.', ['run_ref' => $runRef]];
            }

            return ['attention', 'Đồng bộ GSC chưa đủ ('.((string) ($run['status_label'] ?? $run['status'] ?? 'lỗi')).'). Dữ liệu đã lấy vẫn được dùng; có thể thử lại ở tab Tổng quan.', ['run_ref' => $runRef]];
        }
        $status = $this->gsc->statusForSites($ownerId, $siteIds);
        $connection = (array) ($status['connection'] ?? []);
        if (($connection['needs_connect'] ?? false) === true || ($connection['needs_mapping'] ?? false) === true) {
            return ['attention', 'Google Search Console chưa kết nối hoặc chưa đủ property. Phân tích dùng dữ liệu hiện có; cấu hình ở tab Tổng quan.', ['cta' => 'gsc']];
        }
        $needs = [];
        foreach ((array) ($status['all_sites'] ?? $status['sites'] ?? []) as $site) {
            if (! ($site['blank'] ?? false) && ($site['months_needing_sync'] ?? []) !== []) {
                $needs[(int) $site['site_id']] = $site['months_needing_sync'];
            }
        }
        if ($needs === []) {
            return ['done', 'Dữ liệu GSC 12 tháng đã đủ, không cần đồng bộ thêm.', []];
        }
        try {
            $started = $runs->start($ownerId, array_keys($needs), $actorId, true);
        } catch (\InvalidArgumentException $e) {
            return ['done', 'Không còn tháng thiếu để đồng bộ.', []];
        }
        $this->updateMeta((int) $session->id, function (array $meta) use ($started): array {
            $meta['workflow']['gsc_run_ref'] = (string) ($started['run_ref'] ?? '');

            return $meta;
        });

        return ['running', 'Đã tạo lần đồng bộ nền cho '.count($needs).' website còn thiếu tháng.', ['run_ref' => $started['run_ref'] ?? null, 'sites' => array_keys($needs)]];
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepDataQuality(int $ownerId, array $siteIds): array
    {
        $status = $this->gsc->statusForSites($ownerId, $siteIds);
        $eligible = 0;
        $ready = 0;
        foreach ((array) ($status['all_sites'] ?? $status['sites'] ?? []) as $site) {
            if ($site['blank'] ?? false) {
                continue;
            }
            $eligible++;
            if (($site['coverage']['missing_days'] ?? 1) === 0) {
                $ready++;
            }
        }
        $dq = (array) ($status['data_quality'] ?? []);
        $limits = [];
        if (($dq['query_rows_verified_complete'] ?? true) === false) {
            $limits[] = 'Có '.((int) ($dq['row_capped_month_count'] ?? 0)).' tháng dữ liệu truy vấn nghi thiếu do giới hạn nguồn GSC.';
        }
        if (($dq['metric_source'] ?? 'collected_query_rows') !== 'website_performance') {
            $limits[] = 'Clicks/Impressions đang tạm tính từ dòng truy vấn, chưa phải Website Performance.';
        }
        $data = ['ready_sites' => $ready, 'eligible_sites' => $eligible, 'metric_source' => $dq['metric_source'] ?? null, 'limits' => $limits];
        if ($ready < $eligible) {
            return ['attention', $ready.'/'.$eligible.' website đủ dữ liệu 12 tháng. Agent sẽ ghi rõ giới hạn dữ liệu.', $data];
        }

        return ['done', $ready.'/'.$eligible.' website đủ dữ liệu 12 tháng.'.($limits !== [] ? ' '.implode(' ', $limits) : ''), $data];
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepSnapshot(int $ownerId, array $siteIds, object $session): array
    {
        $status = $this->gsc->statusForSites($ownerId, $siteIds);
        $snapshot = $this->gsc->immutableSnapshot($ownerId, $siteIds);
        $snapshot['data_quality'] = $status['data_quality'] ?? null;
        $snapshot['monthly'] = $status['monthly'] ?? [];
        $performance = [];
        foreach ((array) ($status['all_sites'] ?? []) as $site) {
            if (isset($site['performance'])) {
                $performance[(int) $site['site_id']] = $site['performance'];
            }
        }
        foreach ($snapshot['sites'] as $i => $site) {
            $snapshot['sites'][$i]['performance'] = $performance[(int) $site['site_id']] ?? null;
        }
        DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')
            ->where('session_id', $session->id)
            ->where('revision', $session->current_revision)
            ->update(['gsc_snapshot' => json_encode($snapshot), 'updated_at' => now()]);
        $sources = [
            'gsc_window' => $snapshot['window'] ?? null,
            'metric_source' => $status['data_quality']['metric_source'] ?? null,
            'data_quality' => $status['data_quality'] ?? null,
            'captured_at' => $snapshot['captured_at'] ?? now()->toIso8601String(),
            'site_ids' => array_values(array_map('intval', $siteIds)),
        ];
        $this->updateMeta((int) $session->id, function (array $meta) use ($sources): array {
            $meta['data_sources'] = $sources;

            return $meta;
        });

        return ['done', 'Đã lưu snapshot GSC của '.count($snapshot['sites']).' website.', ['captured_at' => $sources['captured_at']]];
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepPrevious(int $ownerId, object $session): array
    {
        $prev = DB::connection('omi_seo_ai')->table('seo_planning_sessions')
            ->where('owner_user_id', $ownerId)
            ->where('id', '<', $session->id)
            ->whereIn('status', ['approved', 'superseded'])
            ->orderByDesc('id')
            ->first();
        if ($prev === null) {
            return ['done', 'Chưa có phiên trước. Đây là phiên đầu tiên.', ['previous' => null]];
        }
        $progress = $this->archive->progress($ownerId, (int) $prev->id);
        $data = [
            'previous' => [
                'session_ref' => $prev->session_ref,
                'title' => $prev->title,
                'period_start' => $prev->period_start,
                'period_end' => $prev->period_end,
                'status' => $prev->status,
                'assigned' => $progress['assigned_or_done'] ?? null,
                'completed' => $progress['completed'] ?? null,
            ],
        ];
        return ['done', 'Đã đọc phiên trước: '.$prev->title.' · hoàn thành '.((int) ($progress['completed'] ?? 0)).'/'.((int) ($progress['assigned_or_done'] ?? 0)).' bài.', $data];
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepContext(array $siteIds): array
    {
        $industry = \Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class;
        $available = 0;
        $sites = [];
        foreach ($siteIds as $siteId) {
            $has = false;
            if (class_exists($industry)) {
                try {
                    $payload = app($industry)->payloadForSite((int) $siteId);
                    $has = is_array($payload) && $payload !== [];
                } catch (\Throwable) {
                    $has = false;
                }
            }
            $available += $has ? 1 : 0;
            $sites[] = ['site_id' => (int) $siteId, 'industry_context' => $has];
        }
        $market = $this->gate()->evaluate(0, [])['market_research'] ?? [];
        $data = ['sites' => $sites, 'market_research' => $market['status'] ?? 'not_implemented'];
        $marketNote = match ($market['status'] ?? 'not_implemented') {
            'required' => 'Market Research bắt buộc.',
            'advisory' => 'Market Research (Step 1.5) ở chế độ advisory: được kiểm tra, chưa chặn.',
            'disabled' => 'Market Research (Step 1.5) đang tắt, không tính PASS.',
            default => 'Market Research (Step 1.5) chưa triển khai, không tính PASS.',
        };
        if (($market['status'] ?? null) === 'required' || ($market['status'] ?? null) === 'advisory') {
            $data['market_research_snapshots'] = $this->marketSnapshots($siteIds);
        }
        if ($available < count($siteIds)) {
            // Readiness itself is decided by the Prepare gate (step "prepare"); this only reports payload availability.
            return ['attention', 'Nội dung Industry Context đọc được ở '.$available.'/'.count($siteIds).' website. '.$marketNote, $data];
        }

        return ['done', 'Đã tổng hợp Industry Context cho '.$available.' website. '.$marketNote, $data];
    }

    // ---------------------------------------------------------------- agent

    /**
     * Compact context for the Desktop Agent task. Read only.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function agentContext(int $ownerId, array $siteIds, string $sessionRef, ?int $siteId = null, ?string $topic = null): array
    {
        // The Agent never runs on an incomplete Prepare: the Desktop reads this context right before running it.
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-agent-context');
        if ($siteId !== null) {
            // Retrieval for one website / topic: details stay out of the cluster prompt.
            if (! in_array($siteId, array_map('intval', $siteIds), true)) {
                throw new \InvalidArgumentException('Website không thuộc phiên kế hoạch.');
            }
            $topic = $topic !== null ? mb_substr(trim($topic), 0, 120) : null;

            return app(PlanningAgentContextService::class)->site($siteId, $topic !== '' ? $topic : null, $this->siteDomains([$siteId])[$siteId] ?? null)
                + ['session_ref' => $sessionRef];
        }
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $foundation = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds);
        $workflow = $this->workflow($session);
        $totals = $this->kindTotals($show['allocations']);

        return [
            'session_ref' => $sessionRef,
            'context_ref' => $foundation['context_ref'],
            'foundation' => $foundation,
            'period' => ['start' => $show['period_start'], 'end' => $show['period_end'], 'start_date' => $workflow['start_date'] ?? null, 'duration_months' => $workflow['duration_months'] ?? null],
            'capacity' => ['total' => $totals['total'], 'new' => $totals['new'], 'rewrite' => $totals['rewrite'], 'per_month' => array_map(static fn ($s): array => ['month' => $s['month'] ?? null, 'remaining' => $s['team_remaining'] ?? null, 'capacity' => $s['team_capacity'] ?? null], array_values($show['capacity_snapshot']))],
            'mix' => ['new_percent' => $this->sessionMeta($session)['new_percent'] ?? null, 'rewrite_percent' => $this->sessionMeta($session)['rewrite_percent'] ?? null],
            'sites' => array_map(static fn (array $s): array => [
                'site_id' => $s['site_id'],
                'blank' => $s['blank'] ?? false,
                'metrics' => $s['metrics'] ?? null,
                'performance' => $s['performance'] ?? null,
                'coverage' => ['status' => $s['coverage']['status'] ?? null, 'missing_days' => $s['coverage']['missing_days'] ?? null],
            ], (array) ($show['gsc_snapshot']['sites'] ?? [])),
            'data_quality' => $show['gsc_snapshot']['data_quality'] ?? null,
            'monthly' => $show['gsc_snapshot']['monthly'] ?? [],
            'steps' => array_map(static fn (array $s): array => ['status' => $s['status'] ?? null, 'message' => $s['message'] ?? null], $workflow['steps']),
            'previous' => $workflow['steps']['previous']['data']['previous'] ?? null,
            'rules' => [
                'weights_sum_100' => true,
                'max_site_weight_when_multi_site' => self::MAX_SITE_WEIGHT,
                'weight_is_not_traffic_share' => true,
                'missing_metrics_are_unknown' => true,
                'no_plan_for_zero_kind' => true,
                'no_auto_approve' => true,
                'no_auto_assign' => true,
                'mix_from_settings' => true,
                'market_research_keep_classification' => true,
                'child_plan_topics_from_master_strategy' => true,
            ],
            'output_template' => [
                'summary' => '',
                'assessment' => ['strengths' => [''], 'weaknesses' => [''], 'growing_site_ids' => [0], 'declining_site_ids' => [0], 'opportunities' => [''], 'risks' => ['']],
                'strategy' => ['cluster' => '', 'short_term' => '', 'medium_term' => '', 'long_term' => '', 'reasoning' => ''],
                'sites' => [['site_id' => 0, 'weight' => 0, 'direction' => '', 'reason' => '']],
                'child_plans' => [['group' => 'new', 'title' => '', 'goal' => '', 'topics' => [''], 'sites' => [['site_id' => 0, 'count' => 0]], 'reason' => '']],
            ],
        ];
    }

    /**
     * Validate and store the Agent result as a new session revision (history preserved).
     * A valid result is never requested again for the same revision.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function storeAgentResult(int $ownerId, array $siteIds, string $sessionRef, array $proposal, int $actorId, string $provider = '', array $agentRun = []): array
    {
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        if (($show['agent_proposal']['workflow_valid'] ?? false) === true) {
            // A valid result for this revision already exists: replaying the Agent changes nothing.
            return $this->board($ownerId, $siteIds, $sessionRef) + ['already_valid' => true];
        }
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-agent-result');
        if ($this->phase($session) !== 'analyzing') {
            throw new \InvalidArgumentException('Phiên không còn ở bước phân tích.');
        }
        $run = PlanningExportService::sanitizeAgentRun($agentRun, $proposal, $provider);
        // The result must come from the context versions still in force (cluster plan and child plans share them).
        $contextRef = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds)['context_ref'];
        $echoed = is_string($proposal['context_ref'] ?? null) ? (string) $proposal['context_ref'] : null;
        if ($echoed !== null && $echoed !== $contextRef) {
            throw new \InvalidArgumentException('AGENT_CONTEXT_STALE: Agent phân tích trên phiên bản dữ liệu cũ ('.$echoed.'), hiện tại là '.$contextRef.'. Chạy lại phân tích.');
        }
        try {
            $weights = $this->validateAgentWeights($proposal, $siteIds);
            $childPlans = $this->validateChildPlans((array) ($proposal['child_plans'] ?? []), $siteIds);
        } catch (\InvalidArgumentException $e) {
            // Keep the rejected attempt (errors + what the Agent returned) for review; it never becomes the plan.
            $this->updateMeta((int) $session->id, function (array $meta) use ($run, $e, $show): array {
                $attempts = (array) ($meta['agent_attempts'] ?? []);
                $attempts[] = ['at' => now()->toIso8601String(), 'revision' => (int) $show['current_revision'], 'valid' => false, 'errors' => [$e->getMessage()]] + PlanningExportService::compactRun($run);
                $meta['agent_attempts'] = array_slice($attempts, -10);

                return $meta;
            });
            throw $e;
        }
        $allocations = $this->allocationsFromWeights($session, $show, $weights, $proposal);
        $clean = [
            'summary' => mb_substr(trim((string) ($proposal['summary'] ?? '')), 0, 3000),
            'assessment' => $this->cleanAssessment((array) ($proposal['assessment'] ?? []), $siteIds),
            'strategy' => $this->cleanStrategy((array) ($proposal['strategy'] ?? [])),
            'sites' => array_values(array_map(fn (array $s): array => [
                'site_id' => (int) $s['site_id'],
                'weight' => (float) $weights[(int) $s['site_id']],
                'direction' => mb_substr(trim((string) ($s['direction'] ?? '')), 0, 600),
                'reason' => mb_substr(trim((string) ($s['reason'] ?? '')), 0, 1000),
            ], array_filter((array) $proposal['sites'], static fn ($s): bool => is_array($s)))),
            'child_plans' => $childPlans,
            'workflow_valid' => true,
            'auto_approved' => false,
            'provider' => mb_substr($provider, 0, 64),
            'received_at' => now()->toIso8601String(),
            'based_on_revision' => (int) $show['current_revision'],
            'context_ref' => $contextRef,
            'context_ref_echoed' => $echoed !== null,
            'agent_run' => $run,
        ];
        $this->sessions->revise($ownerId, $sessionRef, $siteIds, [
            'allocations' => $allocations,
            'agent_proposal' => $clean,
            'reason' => 'Agent phân tích và đề xuất phân bổ',
        ], $actorId);
        $this->updateMeta((int) $session->id, function (array $meta) use ($run, $show): array {
            $attempts = (array) ($meta['agent_attempts'] ?? []);
            $attempts[] = ['at' => now()->toIso8601String(), 'revision' => (int) $show['current_revision'], 'valid' => true, 'errors' => []] + PlanningExportService::compactRun($run);
            $meta['agent_attempts'] = array_slice($attempts, -10);

            return $meta;
        });
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        foreach (self::AGENT_STEPS as $key) {
            $this->setStep($session, $key, 'done', $key === 'analysis' ? 'Agent đã đánh giá hiện trạng.' : 'Agent đã đề xuất chiến lược và phân bổ.');
            $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        }

        return $this->advance($ownerId, $siteIds, $sessionRef, $actorId);
    }

    /**
     * Owner adjusts site weights or the NEW share before approval. Creates a new revision and regenerates child plans.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function adjust(int $ownerId, array $siteIds, string $sessionRef, array $input, int $actorId): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-adjust');
        if ($this->phase($session) !== 'review') {
            throw new \InvalidArgumentException('Chỉ điều chỉnh khi kế hoạch đang chờ duyệt.');
        }
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $raw = [];
        foreach ((array) ($input['weights'] ?? []) as $siteId => $weight) {
            $raw[(int) $siteId] = max(0.0, (float) $weight);
        }
        foreach ($siteIds as $siteId) {
            $raw[(int) $siteId] ??= 0.0;
        }
        $raw = array_intersect_key($raw, array_flip(array_map('intval', $siteIds)));
        if (abs(array_sum($raw) - 100.0) > 0.05) {
            throw new \InvalidArgumentException('Tổng tỷ trọng phải bằng 100%. Hiện tại: '.round(array_sum($raw), 2).'%.');
        }
        $proposal = (array) ($show['agent_proposal'] ?? []);
        if (isset($input['new_percent'])) {
            $new = (int) $input['new_percent'];
            $configured = (int) $this->capacity->ownerSettings($ownerId)['new_percent'];
            if ($new !== $configured) {
                throw new \InvalidArgumentException('Tỷ lệ viết mới / tối ưu lấy từ Settings ('.$configured.'/'.(100 - $configured).'). Đổi ở Settings trước khi điều chỉnh.');
            }
            $this->updateMeta((int) $session->id, function (array $meta) use ($new): array {
                $meta['new_percent'] = $new;
                $meta['rewrite_percent'] = 100 - $new;

                return $meta;
            });
            $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        }
        $allocations = $this->allocationsFromWeights($session, $show, $raw, $proposal);
        foreach ($proposal['sites'] ?? [] as $i => $row) {
            $proposal['sites'][$i]['weight'] = (float) ($raw[(int) $row['site_id']] ?? 0);
        }
        $proposal['owner_adjusted'] = true;
        $this->sessions->revise($ownerId, $sessionRef, $siteIds, [
            'allocations' => $allocations,
            'agent_proposal' => $proposal,
            'reason' => mb_substr((string) ($input['reason'] ?? 'Owner điều chỉnh phân bổ'), 0, 500),
        ], $actorId);
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        foreach (['child_plans', 'schedule'] as $key) {
            $this->setStep($session, $key, 'pending', 'Tạo lại theo phân bổ đã điều chỉnh.');
            $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        }
        $this->setComplete((int) $session->id, false);

        return $this->advance($ownerId, $siteIds, $sessionRef, $actorId);
    }

    /**
     * Ask the Agent again. Needs explicit confirmation. Previous revisions stay in history.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function reanalyze(int $ownerId, array $siteIds, string $sessionRef, bool $confirmed, int $actorId): array
    {
        if (! $confirmed) {
            throw new \InvalidArgumentException('Cần xác nhận trước khi yêu cầu Agent phân tích lại.');
        }
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-reanalyze');
        if ($this->phase($session) !== 'review') {
            throw new \InvalidArgumentException('Chỉ phân tích lại khi kế hoạch đang chờ duyệt.');
        }
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $previous = (array) ($show['agent_proposal'] ?? []);
        $this->sessions->revise($ownerId, $sessionRef, $siteIds, [
            'allocations' => $show['allocations'],
            'agent_proposal' => ['workflow_valid' => false, 'reanalysis_requested_at' => now()->toIso8601String(), 'previous_revision' => (int) $show['current_revision'], 'previous_summary' => $previous['summary'] ?? null],
            'reason' => 'Owner yêu cầu Agent phân tích lại',
        ], $actorId);
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        foreach (['analysis', 'strategy', 'child_plans', 'schedule'] as $key) {
            $this->setStep($session, $key, 'pending', 'Chờ phân tích lại.');
            $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        }
        $this->setComplete((int) $session->id, false);

        return $this->advance($ownerId, $siteIds, $sessionRef, $actorId);
    }

    // ---------------------------------------------------------------- child plans + schedule

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepChildPlans(int $ownerId, array $siteIds, object $session, int $actorId): array
    {
        // Re-check right before writing plans: Prepare may have changed since advance() started.
        $readiness = $this->gate()->evaluate($ownerId, $siteIds);
        if (! $readiness['ready'] || ($this->eligibility($session)['eligible'] ?? false) !== true) {
            return ['blocked', $readiness['ready'] ? 'Phiên chưa đủ điều kiện triển khai; không sinh kế hoạch con.' : $readiness['message'], ['cta' => 'prepare']];
        }
        $show = $this->sessions->show($ownerId, (string) $session->session_ref, $siteIds);
        $revision = (int) $show['current_revision'];
        $this->supersedeOldChildPlans((int) $session->id, $revision);
        $proposal = (array) ($show['agent_proposal'] ?? []);
        $perSite = $this->siteKindTotals($show['allocations']);
        $created = 0;
        $items = 0;
        $shortage = 0;
        $summary = [];
        foreach (['new', 'rewrite'] as $kind) {
            $totals = $perSite[$kind] ?? [];
            if (array_sum($totals) <= 0) {
                continue; // Never create an empty plan for a kind with 0%.
            }
            $specs = $this->planSpecs($kind, (array) ($proposal['child_plans'] ?? []), $totals);
            foreach ($specs as $index => $spec) {
                $key = $session->id.':'.$revision.':'.$kind.':'.$index;
                $plan = SeoContentPlan::query()->where('planning_session_id', $session->id)
                    ->where('planning_revision', $revision)
                    ->get()
                    ->first(static fn (SeoContentPlan $p): bool => (($p->meta['workflow_key'] ?? null) === $key));
                if (! $plan instanceof SeoContentPlan) {
                    $plan = SeoContentPlan::query()->create([
                        'plan_ref' => 'cp_'.Str::lower(Str::ulid()->toBase32()),
                        'site_id' => (int) array_key_first($spec['sites']),
                        'language' => null,
                        'status' => SeoContentPlan::STATUS_CANDIDATES,
                        'source' => 'planning_v2',
                        'requested_count' => array_sum($spec['sites']),
                        'rewrite_percent' => $kind === 'rewrite' ? 100 : 0,
                        'article_scope' => SeoContentPlan::SCOPE_OUTSIDE,
                        'title' => mb_substr($spec['title'], 0, 300),
                        'created_by' => $actorId,
                        'owner_user_id' => $ownerId,
                        'planning_session_id' => (int) $session->id,
                        'planning_revision' => $revision,
                        'plan_group' => $kind,
                        'meta' => [
                            'planning_v2' => true,
                            'child_plan' => true,
                            'workflow_key' => $key,
                            'site_ids' => array_keys($spec['sites']),
                            'site_counts' => $spec['sites'],
                            'goal' => $spec['goal'],
                            'topics' => $spec['topics'],
                            'reason' => $spec['reason'],
                            'context_ref' => $show['agent_proposal']['context_ref'] ?? null,
                            'period_start' => $show['period_start'],
                            'period_end' => $show['period_end'],
                        ],
                    ]);
                    $created++;
                }
                $filled = $this->fillPlan($ownerId, $siteIds, $plan, $kind, $spec['sites'], $actorId, $spec['topics']);
                $items += $filled['items'];
                $shortage += $filled['shortage'];
                $summary[] = ['plan_ref' => $plan->plan_ref, 'kind' => $kind, 'target' => array_sum($spec['sites']), 'items' => $filled['items'], 'shortage' => $filled['shortage']];
            }
        }
        if ($summary === []) {
            return ['attention', 'Không có sản lượng để tạo kế hoạch con (capacity khả dụng bằng 0).', ['plans' => []]];
        }
        $message = 'Đã có '.count($summary).' kế hoạch con với '.$items.' mục từ dữ liệu thật.';
        if ($shortage > 0) {
            return ['attention', $message.' Thiếu '.$shortage.' mục vì chưa đủ keyword/bài phù hợp; bổ sung ở Prepare hoặc Kho Idea.', ['plans' => $summary, 'created' => $created, 'shortage' => $shortage, 'cta' => 'prepare']];
        }

        return ['done', $message, ['plans' => $summary, 'created' => $created]];
    }

    /**
     * @param  array<int, int>  $siteCounts
     * @return array{items: int, shortage: int}
     */
    private function fillPlan(int $ownerId, array $siteIds, SeoContentPlan $plan, string $kind, array $siteCounts, int $actorId, array $topics = []): array
    {
        $have = [];
        foreach ($plan->items()->get(['site_id']) as $item) {
            $have[(int) $item->site_id] = ($have[(int) $item->site_id] ?? 0) + 1;
        }
        $total = 0;
        $short = 0;
        foreach ($siteCounts as $siteId => $count) {
            $need = max(0, (int) $count - (int) ($have[(int) $siteId] ?? 0));
            if ($need > 0) {
                $rows = $this->topicFirst($this->candidatesFor((int) $siteId, $kind, $need * 3 + 10), $topics);
                $offset = 0;
                while ($need > 0 && $offset < count($rows)) {
                    $batch = array_slice($rows, $offset, $need);
                    $offset += count($batch);
                    $payload = array_map(static fn (array $c): array => [
                        'site_id' => (int) $siteId,
                        'kind' => $kind,
                        'object_type' => (string) ($c['object_type'] ?? ($kind === 'rewrite' ? 'article' : 'keyword')),
                        'object_id' => (int) ($c['object_id'] ?? 0),
                        'original' => $c,
                        'proposal' => ['title' => (string) ($c['title'] ?? $c['phrase'] ?? ''), 'primary_keyword' => (string) ($c['phrase'] ?? $c['focus_keyword'] ?? $c['title'] ?? '')],
                    ], $batch);
                    $added = $this->plans->addItems($ownerId, (string) $plan->plan_ref, $siteIds, $payload, $actorId);
                    $need -= (int) $added['added'];
                }
                $short += max(0, $need);
            }
            $total += (int) $count - max(0, $need);
        }
        $plan->refresh();
        $meta = is_array($plan->meta) ? $plan->meta : [];
        $meta['candidate_shortage'] = $short;
        $pools = [];
        foreach (array_keys($siteCounts) as $siteId) {
            if (isset($this->poolSummary[(int) $siteId.':'.$kind])) {
                $pools[(string) $siteId] = $this->poolSummary[(int) $siteId.':'.$kind];
            }
        }
        if ($pools !== []) {
            $meta['candidate_pool'] = $pools;
        }
        $plan->forceFill(['meta' => $meta])->save();

        return ['items' => (int) $plan->items()->count(), 'shortage' => $short];
    }

    /**
     * Candidates whose phrase / title carries one of the Agent's topics for this child plan come first; rank kept.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $topics
     * @return list<array<string, mixed>>
     */
    private function topicFirst(array $rows, array $topics): array
    {
        $folded = array_values(array_filter(array_map(static fn ($t): string => PlanningCandidatePoolService::fold((string) $t), $topics), static fn (string $t): bool => count(explode(' ', $t)) >= 2));
        if ($folded === [] || $rows === []) {
            return $rows;
        }
        $hit = [];
        $rest = [];
        foreach ($rows as $row) {
            $text = ' '.PlanningCandidatePoolService::fold((string) ($row['phrase'] ?? '').' '.(string) ($row['title'] ?? '').' '.(string) ($row['topic'] ?? '')).' ';
            $match = false;
            foreach ($folded as $t) {
                if (str_contains($text, ' '.$t.' ')) {
                    $match = true;
                    break;
                }
            }
            if ($match) {
                $hit[] = $row;
            } else {
                $rest[] = $row;
            }
        }

        return array_merge($hit, $rest);
    }

    /**
     * The ranked, filtered candidate pool of one website (full range, see PlanningCandidatePoolService), cached for
     * the request: several child plans read the same pool, reservations then skip what is already taken.
     *
     * @return list<array<string, mixed>>
     */
    private function candidatesFor(int $siteId, string $kind, int $limit): array
    {
        if ($this->candidateProvider !== null) {
            return array_values(($this->candidateProvider)($siteId, $kind, null, $limit));
        }
        try {
            $key = $siteId.':'.$kind;
            if (! isset($this->poolCache[$key])) {
                $pool = app(PlanningCandidatePoolService::class)->pool($siteId, $kind, $this->siteDomains([$siteId])[$siteId] ?? null);
                $this->poolCache[$key] = $pool['items'];
                unset($pool['items'], $pool['excluded_samples']);
                $this->poolSummary[$key] = $pool;
            }

            return $this->poolCache[$key];
        } catch (\Throwable $e) {
            Log::warning('planning.automation.candidates_failed', ['site_id' => $siteId, 'kind' => $kind, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Turn Agent child plans into per-site counts that add up exactly to the allocation for this kind.
     *
     * @param  list<array<string, mixed>>  $proposed
     * @param  array<int, int>  $totals site => articles of this kind over the period
     * @return list<array{title: string, goal: string, topics: list<string>, reason: string, sites: array<int, int>}>
     */
    private function planSpecs(string $kind, array $proposed, array $totals): array
    {
        $specs = [];
        foreach ($proposed as $row) {
            if (($row['group'] ?? '') !== $kind) {
                continue;
            }
            $sites = [];
            foreach ((array) ($row['sites'] ?? []) as $s) {
                $id = (int) ($s['site_id'] ?? 0);
                if (($totals[$id] ?? 0) > 0) {
                    $sites[$id] = max(0, (int) ($s['count'] ?? 0));
                }
            }
            $specs[] = [
                'title' => trim((string) ($row['title'] ?? '')) ?: ($kind === 'new' ? 'Viết mới' : 'Viết lại'),
                'goal' => mb_substr(trim((string) ($row['goal'] ?? '')), 0, 600),
                'topics' => array_values(array_slice(array_filter(array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 120), (array) ($row['topics'] ?? []))), 0, 12)),
                'reason' => mb_substr(trim((string) ($row['reason'] ?? '')), 0, 1000),
                'sites' => $sites,
            ];
        }
        if ($specs === []) {
            $specs[] = [
                'title' => $kind === 'new' ? 'Viết mới toàn cụm' : 'Viết lại toàn cụm',
                'goal' => $kind === 'new' ? 'Mở rộng chủ đề còn thiếu theo phân bổ đã duyệt.' : 'Cải thiện bài hiện có theo phân bổ đã duyệt.',
                'topics' => [],
                'reason' => 'Agent không chia nhóm chủ đề; một kế hoạch cho toàn cụm.',
                'sites' => [],
            ];
        }
        // Each site's articles of this kind are split across the plans that mention it, in proportion to the Agent counts.
        foreach ($totals as $siteId => $total) {
            if ($total <= 0) {
                continue;
            }
            $weights = [];
            foreach ($specs as $i => $spec) {
                if (array_key_exists($siteId, $spec['sites'])) {
                    $weights[$i] = max(0, $spec['sites'][$siteId]);
                }
            }
            if ($weights === [] || array_sum($weights) <= 0) {
                $weights = [array_key_first($specs) => 1];
            }
            foreach (PlanningMath::allocate($total, $weights) as $i => $count) {
                $specs[$i]['sites'][$siteId] = (int) $count;
            }
        }
        $out = [];
        foreach ($specs as $spec) {
            $spec['sites'] = array_filter($spec['sites'], static fn (int $c): bool => $c > 0);
            if ($spec['sites'] !== []) {
                ksort($spec['sites']);
                $out[] = $spec;
            }
        }

        return $out;
    }

    private function supersedeOldChildPlans(int $sessionId, int $revision): void
    {
        foreach (SeoContentPlan::query()->where('planning_session_id', $sessionId)->where('planning_revision', '!=', $revision)->get() as $plan) {
            $meta = is_array($plan->meta) ? $plan->meta : [];
            if (($meta['child_plan'] ?? false) !== true || isset($meta['superseded_by_revision'])) {
                continue;
            }
            // Candidates of an older revision are released; anything already assigned stays.
            $plan->items()->whereNull('task_id')->delete();
            $meta['superseded_by_revision'] = $revision;
            $plan->forceFill(['meta' => $meta, 'status' => $plan->items()->exists() ? $plan->status : SeoContentPlan::STATUS_CANCELLED])->save();
        }
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function stepSchedule(int $ownerId, object $session): array
    {
        $show = $this->sessions->show($ownerId, (string) $session->session_ref, []);
        $months = [];
        foreach ($show['allocations'] as $row) {
            $m = (string) $row['month'];
            $months[$m] ??= ['month' => $m, 'target' => 0, 'new' => 0, 'rewrite' => 0];
            $months[$m]['target'] += (int) $row['target'];
            $months[$m]['new'] += (int) $row['new'];
            $months[$m]['rewrite'] += (int) $row['rewrite'];
        }
        ksort($months);
        $current = substr($this->today(), 0, 7);
        $schedule = [];
        foreach ($months as $m => $row) {
            $snap = $this->capacity->snapshot($ownerId, $m);
            $plan = $this->distribute($snap, (int) $row['target']);
            $schedule[] = $row + [
                'status' => $m === $current ? 'current' : ($m < $current ? 'past' : 'future'),
                'capacity_remaining' => $snap['team_remaining'],
                'writers' => $plan['writers'],
                'unplaced' => $plan['unplaced'],
            ];
        }
        $this->updateMeta((int) $session->id, function (array $meta) use ($schedule): array {
            $meta['schedule'] = $schedule;

            return $meta;
        });
        $unplaced = array_sum(array_column($schedule, 'unplaced'));

        return [$unplaced > 0 ? 'attention' : 'done', 'Lịch dự kiến '.count($schedule).' tháng.'.($unplaced > 0 ? ' '.$unplaced.' bài vượt năng lực còn lại.' : ''), ['months' => count($schedule)]];
    }

    /**
     * Round-robin over writers with remaining capacity, packs of at most 30 per Content Project. Preview only.
     *
     * @param  array<string, mixed>  $snap
     * @return array{writers: list<array<string, mixed>>, unplaced: int}
     */
    public function distribute(array $snap, int $count): array
    {
        $remaining = [];
        $names = [];
        foreach ((array) ($snap['writers'] ?? []) as $w) {
            if (($w['counted'] ?? false) === true && (int) ($w['remaining'] ?? 0) > 0) {
                $remaining[(int) $w['id']] = (int) $w['remaining'];
                $names[(int) $w['id']] = (string) ($w['name'] ?? '');
            }
        }
        $planned = array_fill_keys(array_keys($remaining), 0);
        $left = $count;
        while ($left > 0 && $remaining !== []) {
            $progress = false;
            foreach (array_keys($remaining) as $id) {
                if ($left <= 0) {
                    break;
                }
                if ($remaining[$id] > 0) {
                    $remaining[$id]--;
                    $planned[$id]++;
                    $left--;
                    $progress = true;
                }
            }
            if (! $progress) {
                break;
            }
        }
        $writers = [];
        foreach ($planned as $id => $n) {
            if ($n > 0) {
                $writers[] = ['id' => $id, 'name' => $names[$id], 'planned' => $n, 'projects' => (int) ceil($n / PlanningCapacityService::ARTICLES_PER_PROJECT)];
            }
        }

        return ['writers' => $writers, 'unplaced' => $left];
    }

    // ---------------------------------------------------------------- approve + deploy

    /**
     * "Duyệt kế hoạch và triển khai": approve the session (Owner action) and assign the current month only.
     * Calling twice never creates projects again.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function deploy(int $ownerId, array $siteIds, string $sessionRef, int $actorId): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-deploy');
        $phase = $this->phase($session);
        if ($phase === 'analyzing') {
            throw new \InvalidArgumentException('Kế hoạch chưa phân tích xong.');
        }
        if (! in_array($phase, ['review', 'deploying'], true)) {
            throw new \InvalidArgumentException('Phiên không ở trạng thái có thể triển khai.');
        }
        // Exceptions first: never leave an approved session whose month cannot be assigned.
        $this->assertWorkPlanReady($ownerId, $siteIds, $session, substr($this->today(), 0, 7));
        if ((string) $session->status !== 'approved') {
            $this->sessions->approve($ownerId, $sessionRef, $siteIds, $actorId, 'Owner duyệt kế hoạch và triển khai');
        }
        $result = $this->deployMonth($ownerId, $siteIds, $sessionRef, substr($this->today(), 0, 7), $actorId, false);

        return $this->board($ownerId, $siteIds, $sessionRef) + ['deployment' => $result];
    }

    /**
     * Assign the month's allocation from child plans to Content Projects (existing preview/confirm path).
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function deployMonth(int $ownerId, array $siteIds, string $sessionRef, string $month, int $actorId, bool $topUp): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'schedule-deploy');
        if ((string) $session->status !== 'approved') {
            throw new \InvalidArgumentException('Chỉ giao bài từ kế hoạch đã duyệt.');
        }
        $current = substr($this->today(), 0, 7);
        if ($month > $current) {
            throw new \InvalidArgumentException('Tháng tương lai chỉ có lịch dự kiến, chưa giao bài.');
        }
        $meta = $this->sessionMeta($session);
        if (! $topUp && isset($meta['deployments'][$month])) {
            return $meta['deployments'][$month] + ['replayed' => true];
        }
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        [$plans, $need] = $this->monthNeed($session, $show, $month);
        $snap = $this->capacity->snapshot($ownerId, $month);
        $this->capacity->assertUsageAvailable($snap);
        $writers = $this->writersByRemaining($snap);
        $created = [];
        $rejected = [];
        $projects = [];
        // The Owner-reviewed draft decides who writes what; held items are never assigned.
        $workPlan = $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month);
        if (($workPlan['owner_review']['ready_to_assign'] ?? false) !== true) {
            throw new \InvalidArgumentException('WORK_PLAN_EXCEPTIONS_OPEN: Còn '.(int) $workPlan['owner_review']['blocking_open'].' ngoại lệ chưa được Owner quyết định (trùng chủ đề giữa website hoặc thiếu nhân sự). Quyết định ở bảng phân công nháp trước khi giao bài.');
        }
        $draftWriter = [];
        $held = 0;
        foreach ((array) $workPlan['items'] as $row) {
            if ($row['status'] === 'planned' && $row['writer_id'] !== null) {
                $draftWriter[(string) $row['plan_ref']][(string) $row['ref']] = (int) $row['writer_id'];
            } elseif ($row['status'] === 'held') {
                $held++;
            }
        }
        foreach ($plans as $plan) {
            $byWriter = [];
            foreach ($draftWriter[(string) $plan->plan_ref] ?? [] as $ref => $writerId) {
                $byWriter[$writerId][] = $ref;
            }
            ksort($byWriter);
            foreach ($byWriter as $writerId => $refs) {
                $toApprove = $plan->items()->get()->filter(static fn (SeoContentPlanItem $i): bool => in_array($i->ref(), $refs, true) && empty($i->approved_at))->map(static fn (SeoContentPlanItem $i): string => $i->ref())->values()->all();
                if ($toApprove !== []) {
                    $this->plans->approveBulk($ownerId, (string) $plan->plan_ref, $siteIds, $toApprove, $actorId);
                }
                $preview = $this->execution->preview($ownerId, (string) $plan->plan_ref, $siteIds, $month, [(int) $writerId], $refs);
                $rejected = array_merge($rejected, $preview['rejected']);
                if ($preview['assigned'] === []) {
                    continue;
                }
                $confirm = $this->execution->confirm($ownerId, (string) $plan->plan_ref, $siteIds, $month, [(int) $writerId], (string) $preview['preview_hash'], $actorId, $refs);
                $created = array_merge($created, (array) ($confirm['created'] ?? []));
                $projects = array_merge($projects, (array) ($confirm['project_ids'] ?? []));
                foreach ($plan->items()->whereNotNull('task_id')->get() as $item) {
                    if (in_array($item->ref(), $refs, true)) {
                        $need[(int) $item->site_id][(string) $item->kind] = max(0, (int) ($need[(int) $item->site_id][(string) $item->kind] ?? 0) - 1);
                    }
                }
            }
        }
        // Legacy path for plans without a draft row (e.g. items added after the draft was read): round-robin as before.
        foreach ($plans as $plan) {
            if (isset($draftWriter[(string) $plan->plan_ref])) {
                continue;
            }
            $refs = [];
            foreach ($plan->items()->orderBy('id')->get() as $item) {
                if ($item->task_id || ! in_array($item->state, [SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA], true)) {
                    continue;
                }
                if (($need[(int) $item->site_id][(string) $item->kind] ?? 0) <= 0) {
                    continue;
                }
                $need[(int) $item->site_id][(string) $item->kind]--;
                $refs[] = $item->ref();
            }
            if ($refs === [] || $writers === []) {
                continue;
            }
            $toApprove = $plan->items()->get()->filter(static fn (SeoContentPlanItem $i): bool => in_array($i->ref(), $refs, true) && empty($i->approved_at))->map(static fn (SeoContentPlanItem $i): string => $i->ref())->values()->all();
            if ($toApprove !== []) {
                $this->plans->approveBulk($ownerId, (string) $plan->plan_ref, $siteIds, $toApprove, $actorId);
            }
            $preview = $this->execution->preview($ownerId, (string) $plan->plan_ref, $siteIds, $month, $writers, $refs);
            $rejected = array_merge($rejected, $preview['rejected']);
            if ($preview['assigned'] === []) {
                continue;
            }
            $confirm = $this->execution->confirm($ownerId, (string) $plan->plan_ref, $siteIds, $month, $writers, (string) $preview['preview_hash'], $actorId, $refs);
            $created = array_merge($created, (array) ($confirm['created'] ?? []));
            $projects = array_merge($projects, (array) ($confirm['project_ids'] ?? []));
            $snap = $this->capacity->snapshot($ownerId, $month);
            $writers = $this->writersByRemaining($snap);
        }
        $unfilled = 0;
        foreach ($need as $byKind) {
            $unfilled += array_sum(array_map('intval', $byKind));
        }
        $result = [
            'month' => $month,
            'at' => now()->toIso8601String(),
            'assigned' => count($created),
            'project_ids' => array_values(array_unique(array_map('intval', $projects))),
            'rejected' => count($rejected),
            'unfilled' => $unfilled,
            'held' => $held,
            'work_plan' => $workPlan['version'] ?? null,
            'creates_draft' => false,
            'publishes_wordpress' => false,
        ];
        $this->updateMeta((int) $session->id, function (array $meta) use ($month, $result): array {
            $previous = $meta['deployments'][$month] ?? null;
            if (is_array($previous)) {
                $result['assigned'] += (int) ($previous['assigned'] ?? 0);
                $result['project_ids'] = array_values(array_unique(array_merge((array) ($previous['project_ids'] ?? []), $result['project_ids'])));
            }
            $meta['deployments'][$month] = $result;

            return $meta;
        });

        return $result;
    }

    // ---------------------------------------------------------------- draft work breakdown (no assignment)

    /**
     * Draft staff plan for one month: clusters, priority, writer, reviewer, deadlines and cross-site exceptions.
     * Read only: creates no Content Project, task or reservation.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function workPlan(int $ownerId, array $siteIds, string $sessionRef, ?string $month = null): array
    {
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        $phase = $this->phase($session);
        if (! in_array($phase, ['review', 'deploying', 'completed'], true)) {
            throw new \InvalidArgumentException('Kế hoạch chưa phân tích xong; chưa có bảng phân công nháp.');
        }
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $month = $this->workPlanMonth($show, $month);

        return $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month) + [
            'session_ref' => $sessionRef,
            'session_status' => (string) $session->status,
            'phase' => $phase,
            'eligibility' => $this->eligibility($session),
        ];
    }

    /**
     * Owner decisions on cross-site duplicates for one month: recommended (keep one website, hold the others),
     * keep_all or hold_all. Stored with the session; nothing is assigned.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $decisions
     * @return array<string, mixed>
     */
    public function decideWorkPlan(int $ownerId, array $siteIds, string $sessionRef, ?string $month, array $decisions, int $actorId): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-work-plan-decide');
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $month = $this->workPlanMonth($show, $month);
        $current = $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month);
        $known = [];
        foreach ((array) $current['exceptions'] as $e) {
            if (($e['decision_required'] ?? false) === true || ($e['decidable'] ?? false) === true) {
                $known[(string) $e['key']] = true;
            }
        }
        $clean = [];
        foreach ($decisions as $key => $value) {
            $key = (string) $key;
            if (! isset($known[$key])) {
                throw new \InvalidArgumentException('Ngoại lệ '.$key.' không còn trong bảng phân công nháp. Tải lại trước khi quyết định.');
            }
            if ($value !== null && ! PlanningWorkBreakdownService::validDecision($value)) {
                throw new \InvalidArgumentException('Quyết định không hợp lệ: '.(string) $value);
            }
            $clean[$key] = $value;
        }
        if ($clean === []) {
            throw new \InvalidArgumentException('Chưa có quyết định nào.');
        }
        $this->updateMeta((int) $session->id, function (array $meta) use ($month, $clean, $actorId): array {
            $saved = (array) ($meta['work_plan_decisions'][$month] ?? []);
            foreach ($clean as $key => $value) {
                if ($value === null) {
                    unset($saved[$key]);
                } else {
                    $saved[$key] = $value;
                }
            }
            $meta['work_plan_decisions'][$month] = $saved;
            $meta['work_plan_decision_log'][] = ['month' => $month, 'decisions' => $clean, 'by' => $actorId, 'at' => now()->toIso8601String()];

            return $meta;
        });

        return $this->workPlan($ownerId, $siteIds, $sessionRef, $month);
    }

    /**
     * Desktop Agent tool `planning_context`: context of one website (and topic) for the Agent, through Native Agent
     * Core. Same guards as the Agent context (owner, session eligibility, Prepare gate, website in the session).
     * Every read is recorded with the refs it returned: a duplicate assessment may cite only those refs, so the
     * backend can tell that the Agent really called the tool and used what it got.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function readContext(int $ownerId, array $siteIds, string $sessionRef, int $siteId, ?string $topic, string $runId): array
    {
        if (preg_match('/^[A-Za-z0-9_.:-]{4,80}$/', $runId) !== 1) {
            throw new \InvalidArgumentException('Thiếu mã lượt chạy Agent hợp lệ.');
        }
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-context-read');
        if (! in_array($siteId, array_map('intval', $siteIds), true)) {
            throw new \InvalidArgumentException('Website không thuộc phiên kế hoạch.');
        }
        $topic = $topic !== null ? mb_substr(trim($topic), 0, 120) : null;
        $topic = $topic === '' ? null : $topic;
        $service = app(PlanningAgentContextService::class);
        $payload = $service->site($siteId, $topic, $this->siteDomains([$siteId])[$siteId] ?? null);
        $contextRef = $service->cluster($ownerId, $siteIds)['context_ref'];
        $readId = 'rd_'.Str::lower(Str::random(12));
        $this->updateMeta((int) $session->id, function (array $meta) use ($readId, $runId, $siteId, $topic, $contextRef, $payload): array {
            $reads = (array) ($meta['context_reads'] ?? []);
            $reads[] = ['read_id' => $readId, 'run_id' => $runId, 'site_id' => $siteId, 'topic' => $topic, 'context_ref' => $contextRef,
                'refs' => $payload['cite']['all'], 'prepare_complete' => $payload['prepare_complete'], 'at' => now()->toIso8601String()];
            $meta['context_reads'] = array_slice($reads, -400);

            return $meta;
        });

        return $payload + ['session_ref' => $sessionRef, 'context_ref' => $contextRef, 'read_id' => $readId, 'run_id' => $runId];
    }

    /**
     * Agent assessment of the cross-site duplicates that have no evidence. Accepted per duplicate only when:
     * the Agent worked on the current Prepare versions (context_ref), Prepare is complete for every website of the
     * duplicate, the Agent read the context of every one of those websites in this run (recorded tool calls), and
     * its basis cites only refs those reads returned, covering Website Direction, Master Strategy, Keyword Foundation
     * and the inventory. `insufficient` is kept as the Agent's note; the Owner decides. Nothing is assigned.
     *
     * @param  list<int>  $siteIds
     * @param  list<array<string, mixed>>  $assessments
     * @return array<string, mixed>
     */
    public function assessDuplicates(int $ownerId, array $siteIds, string $sessionRef, ?string $month, string $contextRef, string $runId, array $assessments, int $actorId): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-work-plan-assess');
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $month = $this->workPlanMonth($show, $month);
        $current = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds)['context_ref'];
        if ($contextRef !== $current) {
            throw new \InvalidArgumentException('AGENT_CONTEXT_STALE: Agent đánh giá trên phiên bản dữ liệu cũ ('.$contextRef.'), hiện tại là '.$current.'. Chạy lại đánh giá.');
        }
        $reads = array_values(array_filter((array) ($this->sessionMeta($session)['context_reads'] ?? []), static fn ($r): bool => is_array($r) && ($r['run_id'] ?? null) === $runId && ($r['context_ref'] ?? null) === $current));
        $readRefs = [];
        $readSites = [];
        $completeSites = [];
        foreach ($reads as $r) {
            foreach ((array) ($r['refs'] ?? []) as $ref) {
                $readRefs[(string) $ref] = true;
            }
            $readSites[(int) $r['site_id']] = true;
            if (($r['prepare_complete'] ?? false) === true) {
                $completeSites[(int) $r['site_id']] = true;
            }
        }
        $plan = $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month);
        $open = [];
        foreach ((array) $plan['exceptions'] as $e) {
            if (($e['type'] ?? null) === 'cross_site_duplicate' && ($e['basis'] ?? null) !== 'evidence') {
                $open[(string) $e['key']] = $e;
            }
        }
        $accepted = [];
        $rejected = [];
        foreach ($assessments as $a) {
            $key = is_array($a) ? (string) ($a['key'] ?? '') : '';
            $why = $this->assessmentProblem($a, $open[$key] ?? null, $readSites, $completeSites, $readRefs);
            if ($why !== null) {
                $rejected[] = ['key' => $key, 'reason' => $why];

                continue;
            }
            $accepted[$key] = [
                'decision' => (string) $a['decision'],
                'reason' => mb_substr(trim((string) ($a['reason'] ?? '')), 0, 600),
                'basis' => array_map(static fn (array $b): array => ['ref' => (string) $b['ref'], 'note' => mb_substr(trim((string) ($b['note'] ?? '')), 0, 300)], array_values((array) ($a['basis'] ?? []))),
                'run_id' => $runId,
                'assessed_at' => now()->toIso8601String(),
            ];
        }
        $this->updateMeta((int) $session->id, function (array $meta) use ($month, $current, $runId, $accepted, $rejected, $actorId): array {
            $saved = (array) ($meta['work_plan_assessments'][$month] ?? []);
            $items = ($saved['context_ref'] ?? null) === $current ? (array) ($saved['items'] ?? []) : [];
            $meta['work_plan_assessments'][$month] = ['context_ref' => $current, 'run_id' => $runId, 'items' => array_merge($items, $accepted)];
            $meta['work_plan_assessment_log'][] = ['month' => $month, 'run_id' => $runId, 'context_ref' => $current, 'accepted' => array_keys($accepted), 'rejected' => $rejected, 'by' => $actorId, 'at' => now()->toIso8601String()];

            return $meta;
        });

        return $this->workPlan($ownerId, $siteIds, $sessionRef, $month) + ['assessment' => [
            'run_id' => $runId,
            'context_ref' => $current,
            'reads' => count($reads),
            'sites_read' => array_keys($readSites),
            'open_duplicates' => count($open),
            'accepted' => count(array_filter($accepted, static fn (array $x): bool => $x['decision'] !== 'insufficient')),
            'insufficient' => count(array_filter($accepted, static fn (array $x): bool => $x['decision'] === 'insufficient')),
            'rejected' => $rejected,
        ]];
    }

    /**
     * Why one Agent assessment cannot be used, or null.
     *
     * @param  array<string, mixed>|null  $exception
     * @param  array<int, true>  $readSites
     * @param  array<int, true>  $completeSites
     * @param  array<string, true>  $readRefs
     */
    private function assessmentProblem(mixed $a, ?array $exception, array $readSites, array $completeSites, array $readRefs): ?string
    {
        if (! is_array($a) || $exception === null) {
            return 'not_open_duplicate';
        }
        $decision = (string) ($a['decision'] ?? '');
        $sites = array_map('intval', (array) $exception['sites']);
        if (! in_array($decision, ['keep_all', 'insufficient'], true) && ! (str_starts_with($decision, 'keep_site:') && in_array((int) substr($decision, 10), $sites, true))) {
            return 'invalid_decision';
        }
        if (trim((string) ($a['reason'] ?? '')) === '') {
            return 'missing_reason';
        }
        foreach ($sites as $siteId) {
            if (! isset($readSites[$siteId])) {
                return 'context_not_read:site_'.$siteId;
            }
        }
        if ($decision === 'insufficient') {
            return null; // The Agent's note; the Owner decides.
        }
        foreach ($sites as $siteId) {
            if (! isset($completeSites[$siteId])) {
                return 'prepare_incomplete:site_'.$siteId;
            }
        }
        $basis = array_values(array_filter((array) ($a['basis'] ?? []), 'is_array'));
        if ($basis === []) {
            return 'missing_basis';
        }
        $sources = [];
        $keptSiteBacked = ! str_starts_with($decision, 'keep_site:');
        foreach ($basis as $b) {
            $ref = (string) ($b['ref'] ?? '');
            if (! isset($readRefs[$ref])) {
                return 'basis_not_from_tool:'.mb_substr($ref, 0, 60);
            }
            $src = PlanningAgentContextService::citeSource($ref);
            if ($src === null || ! in_array($src['site_id'], $sites, true)) {
                return 'basis_outside_duplicate:'.mb_substr($ref, 0, 60);
            }
            $sources[$src['source']] = true;
            if (str_starts_with($decision, 'keep_site:') && $src['site_id'] === (int) substr($decision, 10)) {
                $keptSiteBacked = true;
            }
        }
        $missing = array_values(array_diff(PlanningWorkBreakdownService::ASSESSMENT_SOURCES, array_keys($sources)));
        if ($missing !== []) {
            return 'basis_missing_source:'.implode(',', $missing);
        }

        return $keptSiteBacked ? null : 'kept_site_without_basis';
    }

    /**
     * Owner approves the overall plan only. No Content Project, no staff assignment: month assignment stays the
     * separate "Giao bài tháng" action (schedule-deploy), which follows the reviewed draft.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function approvePlan(int $ownerId, array $siteIds, string $sessionRef, int $actorId, string $reason = ''): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-approve-plan');
        $phase = $this->phase($session);
        if ($phase === 'analyzing') {
            throw new \InvalidArgumentException('Kế hoạch chưa phân tích xong.');
        }
        if ((string) $session->status !== 'approved') {
            if ($phase !== 'review') {
                throw new \InvalidArgumentException('Phiên không ở trạng thái chờ duyệt.');
            }
            $this->assertMixMatchesSettings($ownerId, $session);
            $this->sessions->approve($ownerId, $sessionRef, $siteIds, $actorId, $reason !== '' ? $reason : 'Owner duyệt kế hoạch tổng thể (chưa giao việc)');
        }

        return $this->board($ownerId, $siteIds, $sessionRef) + ['approved_only' => true, 'assigned' => 0];
    }

    private function assertMixMatchesSettings(int $ownerId, object $session): void
    {
        $settings = $this->capacity->ownerSettings($ownerId);
        $sessionNew = (int) ($this->sessionMeta($session)['new_percent'] ?? $settings['new_percent']);
        if ($sessionNew !== (int) $settings['new_percent']) {
            throw new \InvalidArgumentException('Kế hoạch lập theo tỷ lệ '.$sessionNew.'/'.(100 - $sessionNew).' khác Settings ('.(int) $settings['new_percent'].'/'.(int) $settings['rewrite_percent'].'). Lập lại kế hoạch theo Settings.');
        }
    }

    /** @param list<int> $siteIds */
    private function assertWorkPlanReady(int $ownerId, array $siteIds, object $session, string $month): void
    {
        $show = $this->sessions->show($ownerId, (string) $session->session_ref, $siteIds);
        $plan = $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month);
        if (($plan['owner_review']['ready_to_assign'] ?? false) !== true) {
            throw new \InvalidArgumentException('WORK_PLAN_EXCEPTIONS_OPEN: Còn '.(int) $plan['owner_review']['blocking_open'].' ngoại lệ chưa được Owner quyết định. Duyệt kế hoạch (không giao việc) rồi quyết định ngoại lệ trước khi giao bài.');
        }
        $analysed = $show['agent_proposal']['context_ref'] ?? null;
        if ($analysed !== null) {
            $current = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds)['context_ref'];
            if ($current !== $analysed) {
                throw new \InvalidArgumentException('WORK_PLAN_EXCEPTIONS_OPEN: Dữ liệu Prepare (Industry Context, Market Research, Website Direction, Master Strategy hoặc Keyword Foundation) đã đổi phiên bản sau khi phân tích ('.$analysed.' → '.$current.'). Phân tích lại trước khi giao bài.');
            }
        }
    }

    /**
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $show
     * @return array<string, mixed>
     */
    private function buildWorkPlan(int $ownerId, array $siteIds, object $session, array $show, string $month): array
    {
        $service = app(PlanningWorkBreakdownService::class);
        [$plans, $need] = $this->monthNeed($session, $show, $month);
        $domains = $this->siteDomains($siteIds);
        $rows = [];
        $keywordIds = [];
        foreach ($plans as $plan) {
            $items = [];
            foreach ($plan->items()->orderBy('id')->get() as $item) {
                $items[] = [
                    'site_id' => (int) $item->site_id,
                    'kind' => (string) $item->kind,
                    'object_type' => (string) $item->object_type,
                    'object_id' => (int) $item->object_id,
                    'state' => (string) $item->state,
                    'task_id' => $item->task_id,
                    'original' => (array) ($item->original ?? []),
                    'proposal' => (array) ($item->proposal ?? []),
                    'urgency' => $item->urgency,
                ];
                if ($item->object_type === 'keyword') {
                    $keywordIds[(int) $item->site_id][] = (int) $item->object_id;
                }
            }
            $rows[] = ['plan_ref' => (string) $plan->plan_ref, 'items' => $items];
        }
        $topics = [];
        foreach ($keywordIds as $siteId => $ids) {
            $topics[$siteId] = $service->topicsForKeywords((int) $siteId, $ids);
        }
        $existing = $this->existingContentSites($siteIds, array_merge([], ...array_values($keywordIds)));
        foreach ($rows as $p => $plan) {
            foreach ($plan['items'] as $i => $item) {
                if ($item['object_type'] === 'keyword') {
                    $rows[$p]['items'][$i]['topic'] = $topics[$item['site_id']][$item['object_id']] ?? null;
                    $rows[$p]['items'][$i]['existing_sites'] = $existing[$item['object_id']] ?? [];
                }
            }
        }
        $selected = $service->selectMonthItems($rows, $need, $domains);
        $snap = $this->capacity->snapshot($ownerId, $month);
        $decisions = (array) ($this->sessionMeta($session)['work_plan_decisions'][$month] ?? []);

        // Verified Agent duplicate assessments count only for the Prepare versions they were made on.
        $stored = (array) ($this->sessionMeta($session)['work_plan_assessments'][$month] ?? []);
        $assessments = [];
        $assessmentStale = false;
        if ($stored !== []) {
            $currentRef = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds)['context_ref'];
            if (($stored['context_ref'] ?? null) === $currentRef) {
                $assessments = (array) ($stored['items'] ?? []);
            } else {
                $assessmentStale = true;
            }
        }
        $built = $service->build($selected, (array) $snap['writers'], [
            'month' => $month,
            'today' => $this->today(),
            'decisions' => $decisions,
            'assessments' => $assessments,
        ]);
        if ($assessmentStale) {
            $built['exceptions'][] = [
                'key' => 'assessment:stale', 'type' => 'agent_assessment_stale', 'severity' => 'warning', 'decision_required' => false, 'decision' => null, 'items' => [],
                'message' => 'Dữ liệu Prepare đã đổi phiên bản sau lần Agent đánh giá chủ đề trùng: kết quả cũ không được dùng. Chạy lại đánh giá.',
                'recommendation' => 'Chạy lại "Agent đánh giá chủ đề trùng".',
            ];
            $built['owner_review']['warnings']++;
        }
        $mix = $this->monthMix($ownerId, $session, $show, $month, $need, $built);
        // Cluster plan and child plans must come from the same Agent context (same Prepare versions).
        $sessionRef = $show['agent_proposal']['context_ref'] ?? null;
        $childRefs = [];
        foreach ($plans as $plan) {
            $childRefs[(string) $plan->plan_ref] = is_array($plan->meta) ? ($plan->meta['context_ref'] ?? null) : null;
        }
        $mismatch = $sessionRef === null ? [] : array_keys(array_filter($childRefs, static fn ($r): bool => $r !== $sessionRef));
        if ($mismatch !== []) {
            $mix['exceptions'][] = [
                'key' => 'context:child_plan_mismatch', 'type' => 'context_mismatch', 'blocking' => true, 'decision_required' => false,
                'message' => count($mismatch).' kế hoạch con không cùng phiên bản ngữ cảnh với kế hoạch tổng ('.$sessionRef.'). Tạo lại kế hoạch con.',
                'items' => $mismatch,
            ];
        }
        foreach ($mix['exceptions'] as $exception) {
            $built['exceptions'][] = $exception;
            if ($exception['blocking']) {
                $built['owner_review']['blocking_open']++;
                $built['owner_review']['ready_to_assign'] = false;
            } else {
                $built['owner_review']['warnings']++;
            }
        }
        unset($mix['exceptions']);

        return $built + [
            'capacity' => [
                'usage_available' => $snap['usage_available'],
                'usage_error' => $snap['usage_error'],
                'team_remaining' => $snap['team_remaining'],
                'team_capacity' => $snap['team_capacity'] ?? null,
                'staff' => $snap['staff'] ?? null,
            ],
            'mix' => $mix,
            'context' => ['context_ref' => $sessionRef, 'child_plans' => $childRefs, 'consistent' => $mismatch === []],
            'need' => $need,
        ];
    }

    /**
     * Websites of this Owner that already have the focus article of a keyword (site-scoped main article meta).
     * Evidence for the responsible website of a duplicated topic.
     *
     * @param  list<int>  $siteIds
     * @param  list<int>  $keywordIds
     * @return array<int, list<int>>
     */
    private function existingContentSites(array $siteIds, array $keywordIds): array
    {
        $keywordIds = array_values(array_unique(array_filter(array_map('intval', $keywordIds))));
        if ($keywordIds === [] || $siteIds === []) {
            return [];
        }
        $keys = [];
        foreach ($siteIds as $siteId) {
            $keys[\Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey::siteMainArticleId((int) $siteId)] = (int) $siteId;
        }
        $out = [];
        try {
            foreach (array_chunk($keywordIds, 1000) as $chunk) {
                foreach (DB::connection('omi_seo_ai')->table('keyword_meta')->whereIn('keyword_id', $chunk)->whereIn('meta_key', array_keys($keys))
                    ->whereNotNull('meta_value')->where('meta_value', '!=', '')->where('meta_value', '!=', '0')
                    ->get(['keyword_id', 'meta_key']) as $row) {
                    $out[(int) $row->keyword_id][] = $keys[(string) $row->meta_key];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('planning.work_plan.existing_content_failed', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * NEW / REWRITE mix of one month against Owner Settings. A NEW shortage is reported, never filled with REWRITE:
     * REWRITE is capped at its own target. A session whose mix no longer matches Settings blocks assignment.
     *
     * @param  array<string, mixed>  $show
     * @param  array<int, array<string, int>>  $need
     * @param  array<string, mixed>  $built
     * @return array<string, mixed>
     */
    private function monthMix(int $ownerId, object $session, array $show, string $month, array $need, array $built): array
    {
        $settings = $this->capacity->ownerSettings($ownerId);
        $meta = $this->sessionMeta($session);
        $sessionNew = (int) ($meta['new_percent'] ?? $settings['new_percent']);
        $target = ['new' => 0, 'rewrite' => 0];
        foreach ((array) $show['allocations'] as $row) {
            if ((string) $row['month'] === $month) {
                $target['new'] += (int) $row['new'];
                $target['rewrite'] += (int) $row['rewrite'];
            }
        }
        $remaining = ['new' => 0, 'rewrite' => 0];
        foreach ($need as $byKind) {
            $remaining['new'] += (int) ($byKind['new'] ?? 0);
            $remaining['rewrite'] += (int) ($byKind['rewrite'] ?? 0);
        }
        $assigned = ['new' => $target['new'] - $remaining['new'], 'rewrite' => $target['rewrite'] - $remaining['rewrite']];
        $planned = ['new' => (int) ($built['totals']['new'] ?? 0), 'rewrite' => (int) ($built['totals']['rewrite'] ?? 0)];
        $reach = ['new' => $assigned['new'] + $planned['new'], 'rewrite' => $assigned['rewrite'] + $planned['rewrite']];
        $total = $reach['new'] + $reach['rewrite'];
        $exceptions = [];
        if ($sessionNew !== (int) $settings['new_percent']) {
            $exceptions[] = [
                'key' => 'mix:settings_changed', 'type' => 'mix_settings_changed', 'blocking' => true, 'decision_required' => false,
                'message' => 'Kế hoạch lập theo tỷ lệ '.$sessionNew.'/'.(100 - $sessionNew).' nhưng Settings hiện là '.(int) $settings['new_percent'].'/'.(int) $settings['rewrite_percent'].'. Lập lại kế hoạch theo Settings trước khi giao bài.',
            ];
        }
        $newShort = max(0, $target['new'] - $reach['new']);
        if ($newShort > 0) {
            $exceptions[] = [
                'key' => 'mix:new_shortage', 'type' => 'new_candidate_shortage', 'blocking' => false, 'decision_required' => false,
                'count' => $newShort,
                'message' => 'Thiếu '.$newShort.' bài viết mới so với mục tiêu '.$target['new'].' (tỷ lệ '.$sessionNew.'/'.(100 - $sessionNew).'). Không bù bằng bài tối ưu: cần bổ sung từ khóa trong Keyword Foundation.',
            ];
        }
        $rewriteShort = max(0, $target['rewrite'] - $reach['rewrite']);
        if ($rewriteShort > 0) {
            $exceptions[] = [
                'key' => 'mix:rewrite_shortage', 'type' => 'rewrite_candidate_shortage', 'blocking' => false, 'decision_required' => false,
                'count' => $rewriteShort,
                'message' => 'Thiếu '.$rewriteShort.' bài tối ưu so với mục tiêu '.$target['rewrite'].'.',
            ];
        }

        return [
            'settings' => ['new_percent' => (int) $settings['new_percent'], 'rewrite_percent' => (int) $settings['rewrite_percent']],
            'session_new_percent' => $sessionNew,
            'target' => $target,
            'assigned' => $assigned,
            'planned' => $planned,
            'reach' => $reach,
            'shortage' => ['new' => $newShort, 'rewrite' => $rewriteShort],
            'actual_new_percent' => $total > 0 ? round($reach['new'] * 100 / $total, 1) : null,
            'matches_settings' => $sessionNew === (int) $settings['new_percent'],
            'exceptions' => $exceptions,
        ];
    }

    /**
     * Child plans of the current revision and what the month still needs per website and kind.
     *
     * @param  array<string, mixed>  $show
     * @return array{0: list<SeoContentPlan>, 1: array<int, array<string, int>>}
     */
    private function monthNeed(object $session, array $show, string $month): array
    {
        $need = [];
        foreach ($show['allocations'] as $row) {
            if ((string) $row['month'] === $month) {
                $need[(int) $row['site_id']]['new'] = (int) $row['new'];
                $need[(int) $row['site_id']]['rewrite'] = (int) $row['rewrite'];
            }
        }
        $plans = $this->childPlans((int) $session->id, (int) $show['current_revision']);
        $planIds = array_map(static fn (SeoContentPlan $p): int => (int) $p->id, $plans);
        foreach ($this->assignedCounts($planIds, $month) as $siteId => $byKind) {
            foreach ($byKind as $kind => $n) {
                $need[$siteId][$kind] = max(0, (int) ($need[$siteId][$kind] ?? 0) - $n);
            }
        }

        return [$plans, $need];
    }

    /** @param array<string, mixed> $show */
    private function workPlanMonth(array $show, ?string $month): string
    {
        $months = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['month'], (array) $show['allocations'])));
        sort($months);
        if ($month !== null && $month !== '') {
            if (! preg_match('/^\d{4}-\d{2}$/', $month) || ! in_array($month, $months, true)) {
                throw new \InvalidArgumentException('Tháng '.$month.' không thuộc kỳ kế hoạch.');
            }

            return $month;
        }
        $current = substr($this->today(), 0, 7);

        return in_array($current, $months, true) ? $current : ($months[0] ?? $current);
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<int, string>
     */
    private function siteDomains(array $siteIds): array
    {
        try {
            return \App\Models\Site::query()->whereIn('id', $siteIds)->pluck('domain', 'id')->map(static fn ($d): string => (string) $d)->all();
        } catch (\Throwable $e) {
            Log::warning('planning.work_breakdown.domains_failed', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Standalone plan → Content Projects for the current month. Uses Owner capacity left after
     * what approved Owner-wide sessions still need this month; never touches an approved session.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function deployStandalone(int $ownerId, array $siteIds, string $planRef, int $actorId): array
    {
        $plan = $this->plans->requirePlan($ownerId, $planRef, $siteIds);
        if ($plan->planning_session_id || ($plan->source ?? '') !== 'planning_v2') {
            throw new \InvalidArgumentException('Chỉ kế hoạch lẻ mới chuyển trực tiếp ở đây.');
        }
        $month = substr($this->today(), 0, 7);
        $snap = $this->capacity->snapshot($ownerId, $month);
        $this->capacity->assertUsageAvailable($snap);
        $reserved = $this->reservedForSessions($ownerId, $month);
        $free = max(0, (int) $snap['team_remaining'] - $reserved);
        $refs = [];
        foreach ($plan->items()->orderBy('id')->get() as $item) {
            if (! $item->task_id && $item->state === SeoContentPlanItem::STATE_IDEA) {
                $refs[] = $item->ref();
            }
        }
        if ($refs === []) {
            throw new \InvalidArgumentException('Chưa có mục đã duyệt để chuyển sang Content Project.');
        }
        if ($free <= 0) {
            throw new \InvalidArgumentException('Năng lực tháng này đã dành cho kế hoạch tổng quan ('.$reserved.' bài chưa giao). Kế hoạch lẻ không dùng phần đã phân bổ.');
        }
        $refs = array_slice($refs, 0, $free);
        $writers = $this->writersByRemaining($snap);
        $preview = $this->execution->preview($ownerId, $planRef, $siteIds, $month, $writers, $refs);
        if ($preview['assigned'] === []) {
            throw new \InvalidArgumentException('Không còn nhân sự có năng lực trong tháng.');
        }
        $confirm = $this->execution->confirm($ownerId, $planRef, $siteIds, $month, $writers, (string) $preview['preview_hash'], $actorId, $refs);

        return [
            'plan' => $this->plans->present($plan->fresh()),
            'assigned' => count((array) ($confirm['created'] ?? [])),
            'project_ids' => (array) ($confirm['project_ids'] ?? []),
            'reserved_for_sessions' => $reserved,
            'skipped_for_capacity' => max(0, count($refs) - count((array) ($confirm['created'] ?? []))),
        ];
    }

    /** Articles approved Owner-wide sessions still need this month and have not been assigned yet. */
    public function reservedForSessions(int $ownerId, string $month): int
    {
        $reserved = 0;
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('status', 'approved')
            ->where('period_start', '<=', $month)->where('period_end', '>=', $month)->get() as $session) {
            $revision = DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')
                ->where('session_id', $session->id)->where('revision', $session->current_revision)->first();
            $target = 0;
            foreach ((array) json_decode((string) ($revision->allocations ?? '[]'), true) as $row) {
                if ((string) ($row['month'] ?? '') === $month) {
                    $target += (int) ($row['target'] ?? 0);
                }
            }
            $planIds = DB::connection('omi_seo_ai')->table('seo_content_plans')->where('planning_session_id', $session->id)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $assigned = 0;
            foreach ($this->assignedCounts($planIds, $month) as $byKind) {
                $assigned += array_sum($byKind);
            }
            $reserved += max(0, $target - $assigned);
        }

        return $reserved;
    }

    // ---------------------------------------------------------------- read models

    /**
     * Everything the Kế hoạch tổng quan tab needs for one session (or the active one).
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function board(int $ownerId, array $siteIds, ?string $sessionRef = null): array
    {
        $session = $sessionRef ? $this->findSession($ownerId, $sessionRef) : $this->activeSession($ownerId);
        $month = substr($this->today(), 0, 7);
        $capacity = $this->capacity->snapshot($ownerId, $month);
        $settings = $this->capacity->ownerSettings($ownerId);
        $base = [
            'today' => $this->today(),
            'timezone' => $this->timezone(),
            'durations' => self::DURATIONS,
            'defaults' => ['duration_months' => 1, 'new_percent' => (int) $settings['new_percent']],
            'site_count' => count($siteIds),
            'capacity' => [
                'month' => $month,
                'writers' => count(array_filter((array) $capacity['writers'], static fn (array $w): bool => ($w['counted'] ?? false) === true && (int) ($w['capacity'] ?? 0) > 0)),
                'total' => $capacity['team_capacity'],
                'used' => $capacity['team_used'],
                'remaining' => $capacity['team_remaining'],
                'usage_available' => $capacity['usage_available'],
                'usage_error' => $capacity['usage_error'],
                'reserved_for_sessions' => $this->reservedForSessions($ownerId, $month),
            ],
            // Readiness comes from the backend gate only; the Desktop renders it as is.
            'prepare' => $this->gate()->cached($ownerId, $siteIds),
            'trial_sessions' => $this->trialSessions($ownerId),
        ];
        if ($session === null) {
            return $base + ['phase' => 'none', 'session' => null];
        }
        $show = $this->sessions->show($ownerId, (string) $session->session_ref, $siteIds);
        $workflow = $this->workflow($session);
        $phase = $this->phase($session);
        $proposal = (array) ($show['agent_proposal'] ?? []);
        $totals = $this->kindTotals($show['allocations']);
        $siteTotals = $this->siteKindTotals($show['allocations']);
        $snapshotSites = [];
        foreach ((array) ($show['gsc_snapshot']['sites'] ?? []) as $s) {
            $snapshotSites[(int) $s['site_id']] = $s;
        }
        $reasons = [];
        foreach ((array) ($proposal['sites'] ?? []) as $s) {
            $reasons[(int) $s['site_id']] = $s;
        }
        $allocationRows = [];
        foreach ($siteIds as $siteId) {
            $weight = null;
            foreach ($show['allocations'] as $row) {
                if ((int) $row['site_id'] === (int) $siteId) {
                    $weight = (float) $row['weight'];
                    break;
                }
            }
            $snap = $snapshotSites[(int) $siteId] ?? null;
            $perf = $snap['performance'] ?? null;
            $metrics = ($perf['complete'] ?? false) ? $perf : ($snap['metrics'] ?? null);
            $allocationRows[] = [
                'site_id' => (int) $siteId,
                'clicks' => ($metrics['available'] ?? ($perf['complete'] ?? false)) ? ($metrics['clicks'] ?? null) : null,
                'impressions' => ($metrics['available'] ?? ($perf['complete'] ?? false)) ? ($metrics['impressions'] ?? null) : null,
                'metric_source' => ($perf['complete'] ?? false) ? 'website_performance' : 'collected_query_rows',
                'blank' => (bool) ($snap['blank'] ?? false),
                'weight' => $weight,
                'total' => (int) (($siteTotals['new'][$siteId] ?? 0) + ($siteTotals['rewrite'][$siteId] ?? 0)),
                'new' => (int) ($siteTotals['new'][$siteId] ?? 0),
                'rewrite' => (int) ($siteTotals['rewrite'][$siteId] ?? 0),
                'direction' => $reasons[(int) $siteId]['direction'] ?? null,
                'reason' => $reasons[(int) $siteId]['reason'] ?? null,
            ];
        }
        $steps = [];
        foreach (self::STEPS as $key => $label) {
            $s = $workflow['steps'][$key] ?? [];
            $steps[] = [
                'key' => $key,
                'label' => $label,
                'status' => $s['status'] ?? 'pending',
                'message' => $s['message'] ?? null,
                'updated_at' => $s['updated_at'] ?? null,
                'cta' => $s['data']['cta'] ?? null,
                'agent' => in_array($key, self::AGENT_STEPS, true),
            ];
        }
        $childPlans = ['new' => [], 'rewrite' => []];
        foreach ($this->childPlans((int) $session->id, (int) $show['current_revision']) as $plan) {
            $childPlans[$plan->plan_group === 'rewrite' ? 'rewrite' : 'new'][] = $this->presentChildPlan($plan);
        }
        $meta = $this->sessionMeta($session);
        $dataQuality = $show['gsc_snapshot']['data_quality'] ?? null;
        $readySites = $workflow['steps']['data_quality']['data'] ?? null;

        return $base + [
            'phase' => $phase,
            'session' => [
                'session_ref' => $show['session_ref'],
                'title' => $show['title'],
                'status' => $show['status'],
                'period_start' => $show['period_start'],
                'period_end' => $show['period_end'],
                'start_date' => $workflow['start_date'] ?? null,
                'duration_months' => $workflow['duration_months'] ?? null,
                'revision' => $show['current_revision'],
                'approved_at' => $show['approved_at'],
                'new_percent' => $meta['new_percent'] ?? null,
                'rewrite_percent' => $meta['rewrite_percent'] ?? null,
                'history' => $show['history'],
                'eligibility' => $this->eligibility($session),
            ],
            'workflow' => [
                'steps' => $steps,
                'complete' => (bool) ($workflow['complete'] ?? false),
                'needs_agent' => $phase === 'analyzing' && $this->needsAgent($workflow),
                'failed' => collect($steps)->contains(static fn (array $s): bool => $s['status'] === 'failed'),
                'blocked' => collect($steps)->contains(static fn (array $s): bool => $s['status'] === 'blocked'),
                'updated_at' => $workflow['updated_at'] ?? null,
                'agent_requirement' => 'Agent chạy trong Desktop. Desktop cần mở cho đến khi bước Agent hoàn tất; các bước còn lại chạy trên máy chủ.',
            ],
            'summary' => [
                'period' => [$show['period_start'], $show['period_end']],
                'scope_sites' => count($siteIds),
                'target' => $totals['total'],
                'new' => $totals['new'],
                'rewrite' => $totals['rewrite'],
                'capacity_available' => $this->periodCapacity($show['capacity_snapshot']),
                'data_readiness' => $readySites,
                'data_quality' => $dataQuality,
                'data_sources' => $meta['data_sources'] ?? null,
            ],
            'assessment' => $proposal['assessment'] ?? null,
            'strategy' => $proposal['strategy'] ?? null,
            'agent_summary' => $proposal['summary'] ?? null,
            'agent_valid' => ($proposal['workflow_valid'] ?? false) === true,
            'allocation_rows' => $allocationRows,
            'child_plans' => $childPlans,
            'schedule' => $meta['schedule'] ?? [],
            'deployments' => $meta['deployments'] ?? [],
            'progress' => in_array($phase, ['deploying', 'completed'], true) ? $this->deploymentProgress($ownerId, $siteIds, (int) $session->id, $show, $childPlans) : null,
        ];
    }

    /**
     * Short lifecycle summary for the Tổng quan tab: one primary CTA.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function lifecycle(int $ownerId, array $siteIds): array
    {
        $board = $this->board($ownerId, $siteIds);
        $phase = $board['phase'];
        $prepare = (array) ($board['prepare'] ?? []);
        $cta = match ($phase) {
            'analyzing' => ['key' => 'progress', 'label' => 'Xem tiến độ phân tích'],
            'review' => ['key' => 'review', 'label' => 'Xem kế hoạch chờ duyệt'],
            'deploying' => ['key' => 'deploying', 'label' => 'Xem tiến độ triển khai'],
            default => ($prepare['ready'] ?? false) === true
                ? ['key' => 'create', 'label' => 'Tạo kế hoạch tổng quan']
                : ['key' => 'prepare', 'label' => 'Hoàn tất Prepare', 'step' => $prepare['cta']['step'] ?? null, 'site_id' => $prepare['cta']['site_id'] ?? null],
        };
        $progress = $board['progress'] ?? null;

        return [
            'phase' => $phase,
            'cta' => $cta,
            'session' => $board['session'],
            'capacity' => $board['capacity'],
            'target' => $board['summary']['target'] ?? null,
            'assigned' => $progress['assigned'] ?? null,
            'completed' => $progress['completed'] ?? null,
            'progress_percent' => $progress['percent'] ?? null,
            'steps_done' => isset($board['workflow']) ? count(array_filter($board['workflow']['steps'], static fn (array $s): bool => in_array($s['status'], ['done', 'attention'], true))) : null,
            'steps_total' => count(self::STEPS),
            'prepare' => [
                'ready' => (bool) ($prepare['ready'] ?? false),
                'title' => $prepare['title'] ?? null,
                'message' => $prepare['message'] ?? null,
                'ready_site_count' => $prepare['ready_site_count'] ?? null,
                'site_count' => $prepare['site_count'] ?? null,
                'affected_domains' => $prepare['affected_domains'] ?? [],
                'next_step' => $prepare['next_step'] ?? null,
            ],
        ];
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function schedule(int $ownerId, array $siteIds, string $month): array
    {
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            throw new \InvalidArgumentException('Tháng phải là YYYY-MM.');
        }
        $current = substr($this->today(), 0, 7);
        $snap = $this->capacity->snapshot($ownerId, $month);
        $reserved = $this->reservedForSessions($ownerId, $month);
        $planned = $this->distribute($snap, $reserved);
        $plannedBy = [];
        foreach ($planned['writers'] as $w) {
            $plannedBy[(int) $w['id']] = (int) $w['planned'];
        }
        $projects = [];
        if (Schema::connection('omi_seo_ai')->hasTable('seo_projects')) {
            $query = DB::connection('omi_seo_ai')->table('seo_projects')->where('month', $month.'-01');
            if (Schema::connection('omi_seo_ai')->hasColumn('seo_projects', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $rows = $query
                ->whereIn('user_id', array_map(static fn (array $w): int => (int) $w['id'], (array) $snap['writers']) ?: [0])
                ->get(['id', 'name', 'user_id', 'status', 'total_tasks', 'archived_at']);
            foreach ($rows as $p) {
                $projects[(int) $p->user_id][] = ['id' => (int) $p->id, 'name' => (string) $p->name, 'status' => (string) $p->status, 'tasks' => (int) $p->total_tasks, 'archived' => $p->archived_at !== null];
            }
        }
        $writers = [];
        foreach ((array) $snap['writers'] as $w) {
            $id = (int) $w['id'];
            $writers[] = [
                'id' => $id,
                'name' => $w['name'],
                'capacity' => (int) $w['capacity'],
                'assigned' => $w['used'],
                'planned' => $plannedBy[$id] ?? 0,
                'remaining' => $w['remaining'] === null ? null : max(0, (int) $w['remaining'] - ($plannedBy[$id] ?? 0)),
                'projects' => $projects[$id] ?? [],
                'status' => ! ($w['counted'] ?? false) ? 'excluded' : (((int) ($w['remaining'] ?? 0)) <= 0 ? 'full' : 'available'),
            ];
        }
        $active = $this->activeSession($ownerId);

        return [
            'month' => $month,
            'current_month' => $current,
            'is_future' => $month > $current,
            'is_current' => $month === $current,
            'capacity' => $snap['team_capacity'],
            'assigned' => $snap['team_used'],
            'remaining' => $snap['team_remaining'],
            'planned' => $reserved,
            'unplaced' => $planned['unplaced'],
            'writers_available' => count(array_filter($writers, static fn (array $w): bool => $w['status'] === 'available')),
            'writers' => $writers,
            'usage_available' => $snap['usage_available'],
            'usage_error' => $snap['usage_error'],
            'pack_limit' => PlanningCapacityService::ARTICLES_PER_PROJECT,
            'session_ref' => $active && (string) $active->status === 'approved' ? (string) $active->session_ref : null,
        ];
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    public function historyRows(int $ownerId, array $siteIds): array
    {
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->orderByDesc('id')->limit(100)->get() as $session) {
            $show = $this->sessions->show($ownerId, (string) $session->session_ref, $siteIds);
            $totals = $this->kindTotals($show['allocations']);
            $sites = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['site_id'], $show['allocations'])));
            $progress = $this->archive->progress($ownerId, (int) $session->id);
            $workflow = $this->sessionMeta($session)['workflow'] ?? null;
            $out[] = [
                'session_ref' => $session->session_ref,
                'title' => $session->title,
                'created_at' => $session->created_at,
                'period_start' => $session->period_start,
                'period_end' => $session->period_end,
                'site_count' => count($sites),
                'target' => $totals['total'],
                'new' => $totals['new'],
                'rewrite' => $totals['rewrite'],
                'assigned' => $progress['assigned_or_done'] ?? null,
                'completed' => $progress['completed'] ?? null,
                'progress_percent' => $totals['total'] > 0 && isset($progress['completed']) ? round(((int) $progress['completed'] / $totals['total']) * 100, 1) : null,
                'status' => $session->status,
                'phase' => is_array($workflow) ? $this->phase($session) : 'legacy',
                'eligibility' => $this->eligibility($session),
                'revision' => (int) $session->current_revision,
                'has_snapshot' => ($show['gsc_snapshot']['sites'] ?? []) !== [],
                'gsc_window' => $show['gsc_snapshot']['window'] ?? null,
            ];
        }

        return $out;
    }

    // ---------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function presentChildPlan(SeoContentPlan $plan): array
    {
        $meta = is_array($plan->meta) ? $plan->meta : [];
        $items = $plan->items()->get();
        $assigned = $items->filter(static fn (SeoContentPlanItem $i): bool => (bool) $i->task_id)->count();
        $completed = DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->where('plan_id', $plan->id)->where('status', 'completed')->count();
        $target = (int) array_sum(array_map('intval', (array) ($meta['site_counts'] ?? [])));

        return [
            'plan_ref' => $plan->plan_ref,
            'title' => $plan->title,
            'group' => $plan->plan_group,
            'goal' => $meta['goal'] ?? null,
            'topics' => $meta['topics'] ?? [],
            'reason' => $meta['reason'] ?? null,
            'site_counts' => $meta['site_counts'] ?? [],
            'site_ids' => $meta['site_ids'] ?? [],
            'target' => $target,
            'items' => $items->count(),
            'assigned' => $assigned,
            'completed' => $completed,
            'shortage' => (int) ($meta['candidate_shortage'] ?? 0),
            'period' => [$meta['period_start'] ?? null, $meta['period_end'] ?? null],
            'status' => $plan->status,
        ];
    }

    /** @return array<string, mixed> */
    private function deploymentProgress(int $ownerId, array $siteIds, int $sessionId, array $show, array $childPlans): array
    {
        $planIds = DB::connection('omi_seo_ai')->table('seo_content_plans')->where('planning_session_id', $sessionId)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $records = $planIds === [] ? collect() : DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->whereIn('plan_id', $planIds)->get();
        $assigned = $records->whereIn('status', ['assigned', 'completed', 'archived_incomplete'])->count();
        $completed = $records->where('status', 'completed')->count();
        $totals = $this->kindTotals($show['allocations']);
        $siteTotals = $this->siteKindTotals($show['allocations']);
        $projects = [];
        $projectIds = $records->pluck('project_id')->filter()->unique()->values()->all();
        if ($projectIds !== [] && Schema::connection('omi_seo_ai')->hasTable('seo_projects')) {
            $names = [];
            $rows = DB::connection('omi_seo_ai')->table('seo_projects')->whereIn('id', $projectIds)->get(['id', 'name', 'user_id', 'status', 'total_tasks', 'archived_at', 'month']);
            $userIds = $rows->pluck('user_id')->filter()->unique()->values()->all();
            if ($userIds !== []) {
                foreach (\App\Models\User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email']) as $u) {
                    $names[(int) $u->id] = trim((string) $u->name) !== '' ? (string) $u->name : (string) $u->email;
                }
            }
            foreach ($rows as $p) {
                $projects[] = [
                    'id' => (int) $p->id,
                    'name' => (string) $p->name,
                    'writer' => $names[(int) $p->user_id] ?? null,
                    'status' => (string) $p->status,
                    'tasks' => (int) $p->total_tasks,
                    'archived' => $p->archived_at !== null,
                    'month' => substr((string) $p->month, 0, 7),
                ];
            }
        }
        $published = null;
        try {
            $articleIds = $records->pluck('article_id')->filter()->unique()->values()->all();
            if (Schema::connection('omi_seo_ai')->hasTable('articles') && Schema::connection('omi_seo_ai')->hasColumn('articles', 'status')) {
                $published = $articleIds === [] ? 0 : DB::connection('omi_seo_ai')->table('articles')->whereIn('id', $articleIds)->where('status', 'publish')->count();
            }
        } catch (\Throwable) {
            $published = null;
        }
        $snapshot = [];
        foreach ((array) ($show['gsc_snapshot']['sites'] ?? []) as $s) {
            $snapshot[(int) $s['site_id']] = $s['metrics'] ?? null;
        }
        $bySite = [];
        foreach ($siteIds as $siteId) {
            $siteRecords = $records->where('site_id', $siteId);
            $bySite[] = [
                'site_id' => (int) $siteId,
                'target' => (int) (($siteTotals['new'][$siteId] ?? 0) + ($siteTotals['rewrite'][$siteId] ?? 0)),
                'assigned' => $siteRecords->whereIn('status', ['assigned', 'completed', 'archived_incomplete'])->count(),
                'completed' => $siteRecords->where('status', 'completed')->count(),
                'baseline' => $snapshot[(int) $siteId] ?? null,
            ];
        }

        return [
            'target' => $totals['total'],
            'assigned' => $assigned,
            'completed' => $completed,
            'remaining' => max(0, $totals['total'] - $assigned),
            'percent' => $totals['total'] > 0 ? round(($completed / $totals['total']) * 100, 1) : 0.0,
            'production' => ['assigned' => $assigned, 'completed' => $completed, 'basis' => 'Bài thuộc Content Project đã archive hoàn thành / tổng mục tiêu'],
            'publishing' => ['published' => $published, 'available' => $published !== null],
            'seo_effect' => ['available' => false, 'note' => 'Hiệu quả SEO so sánh ở tab Lịch sử khi có snapshot sau; không suy ra quan hệ nhân quả.'],
            'projects' => $projects,
            'by_site' => $bySite,
            'by_plan' => array_merge($childPlans['new'], $childPlans['rewrite']),
        ];
    }

    /** @return list<SeoContentPlan> */
    private function childPlans(int $sessionId, int $revision): array
    {
        return SeoContentPlan::query()->where('planning_session_id', $sessionId)->where('planning_revision', $revision)->orderBy('id')->get()
            ->filter(static fn (SeoContentPlan $p): bool => (($p->meta['child_plan'] ?? false) === true) && ! isset($p->meta['superseded_by_revision']))
            ->values()->all();
    }

    /**
     * @param  list<int>  $planIds
     * @return array<int, array<string, int>> site => kind => count
     */
    private function assignedCounts(array $planIds, string $month): array
    {
        if ($planIds === []) {
            return [];
        }
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_execution_records')->whereIn('plan_id', $planIds)->where('month', $month)
            ->whereIn('status', ['assigned', 'completed', 'archived_incomplete'])
            ->selectRaw('site_id, kind, COUNT(*) AS n')->groupBy('site_id', 'kind')->get() as $row) {
            $out[(int) $row->site_id][(string) $row->kind] = (int) $row->n;
        }

        return $out;
    }

    /** @return list<int> */
    private function writersByRemaining(array $snap): array
    {
        $rows = array_values(array_filter((array) $snap['writers'], static fn (array $w): bool => ($w['counted'] ?? false) === true && (int) ($w['remaining'] ?? 0) > 0));
        usort($rows, static fn (array $a, array $b): int => [(int) $b['remaining'], (int) $a['id']] <=> [(int) $a['remaining'], (int) $b['id']]);

        return array_map(static fn (array $w): int => (int) $w['id'], $rows);
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<int, float>
     */
    private function validateAgentWeights(array $proposal, array $siteIds): array
    {
        $sites = $proposal['sites'] ?? null;
        if (! is_array($sites) || $sites === []) {
            throw new \InvalidArgumentException('Kết quả Agent thiếu phân bổ website.');
        }
        $weights = [];
        foreach ($sites as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = (int) ($row['site_id'] ?? 0);
            if (! in_array($id, $siteIds, true)) {
                throw new \InvalidArgumentException('Kết quả Agent chứa website ngoài phạm vi.');
            }
            $weights[$id] = max(0.0, (float) ($row['weight'] ?? 0));
        }
        foreach ($siteIds as $id) {
            $weights[(int) $id] ??= 0.0;
        }
        $sum = array_sum($weights);
        if (abs($sum - 100.0) > 0.5) {
            throw new \InvalidArgumentException('Tổng tỷ trọng Agent đề xuất phải bằng 100% (nhận '.round($sum, 2).'%).');
        }
        if (count($siteIds) >= 2 && max($weights) > self::MAX_SITE_WEIGHT) {
            throw new \InvalidArgumentException('Một website không được chiếm quá '.(int) self::MAX_SITE_WEIGHT.'% sản lượng; tỷ trọng bài viết không phải tỷ trọng traffic.');
        }
        // Normalise rounding drift to exactly 100.
        $scaled = [];
        foreach ($weights as $id => $w) {
            $scaled[$id] = round($w * 100 / max(0.0001, $sum), 2);
        }
        $drift = round(100 - array_sum($scaled), 2);
        if ($drift != 0.0) {
            $top = array_search(max($scaled), $scaled, true);
            $scaled[$top] = round($scaled[$top] + $drift, 2);
        }

        return $scaled;
    }

    /**
     * @param  list<mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private function validateChildPlans(array $rows, array $siteIds): array
    {
        $out = [];
        foreach (array_slice($rows, 0, 20) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $group = (string) ($row['group'] ?? '');
            if (! in_array($group, ['new', 'rewrite'], true)) {
                throw new \InvalidArgumentException('Kế hoạch con phải thuộc nhóm new hoặc rewrite.');
            }
            $sites = [];
            foreach ((array) ($row['sites'] ?? []) as $s) {
                $id = (int) ($s['site_id'] ?? 0);
                if (! in_array($id, $siteIds, true)) {
                    throw new \InvalidArgumentException('Kế hoạch con chứa website ngoài phạm vi.');
                }
                $sites[] = ['site_id' => $id, 'count' => max(0, (int) ($s['count'] ?? 0))];
            }
            $out[] = [
                'group' => $group,
                'title' => mb_substr(trim((string) ($row['title'] ?? '')), 0, 200),
                'goal' => mb_substr(trim((string) ($row['goal'] ?? '')), 0, 600),
                'topics' => array_values(array_slice(array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 120), (array) ($row['topics'] ?? [])), 0, 12)),
                'sites' => $sites,
                'reason' => mb_substr(trim((string) ($row['reason'] ?? '')), 0, 1000),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function cleanAssessment(array $a, array $siteIds): array
    {
        $list = static fn ($v): array => array_values(array_slice(array_filter(array_map(static fn ($x): string => mb_substr(trim((string) $x), 0, 400), (array) $v)), 0, 10));
        $ids = static fn ($v): array => array_values(array_intersect(array_map('intval', (array) $v), $siteIds));

        return [
            'strengths' => $list($a['strengths'] ?? []),
            'weaknesses' => $list($a['weaknesses'] ?? []),
            'growing_site_ids' => $ids($a['growing_site_ids'] ?? []),
            'declining_site_ids' => $ids($a['declining_site_ids'] ?? []),
            'opportunities' => $list($a['opportunities'] ?? []),
            'risks' => $list($a['risks'] ?? []),
        ];
    }

    /** @return array<string, string> */
    private function cleanStrategy(array $s): array
    {
        $out = [];
        foreach (['cluster', 'short_term', 'medium_term', 'long_term', 'reasoning'] as $k) {
            $out[$k] = mb_substr(trim((string) ($s[$k] ?? '')), 0, 2000);
        }

        return $out;
    }

    /**
     * @param  array<int, float>  $weights
     * @return list<array<string, mixed>>
     */
    private function allocationsFromWeights(object $session, array $show, array $weights, array $proposal): array
    {
        $meta = $this->sessionMeta($session);
        $new = (int) ($meta['new_percent'] ?? 80);
        $rewrite = 100 - $new;
        $months = PlanningMath::monthsBetween((string) $show['period_start'], (string) $show['period_end']);
        $horizon = count($months) <= 1 ? 'short' : (count($months) <= 3 ? 'medium' : 'long');
        $directions = [];
        foreach ((array) ($proposal['sites'] ?? []) as $row) {
            if (is_array($row)) {
                $directions[(int) ($row['site_id'] ?? 0)] = mb_substr(trim((string) ($row['direction'] ?? '')), 0, 300);
            }
        }
        $rows = [];
        foreach ($months as $month) {
            $capacity = $this->monthCapacity((array) ($show['capacity_snapshot'][$month] ?? []));
            // Month first: the month keeps the exact Settings mix; then each kind is split over websites by weight.
            $split = PlanningMath::allocate($capacity, ['new' => $new, 'rewrite' => $rewrite]);
            $newBySite = PlanningMath::allocate((int) $split['new'], $weights);
            $rewriteBySite = PlanningMath::allocate((int) $split['rewrite'], $weights);
            foreach (array_keys($weights) as $siteId) {
                $siteNew = (int) ($newBySite[$siteId] ?? 0);
                $siteRewrite = (int) ($rewriteBySite[$siteId] ?? 0);
                $rows[] = [
                    'site_id' => (int) $siteId,
                    'month' => $month,
                    'weight' => (float) ($weights[$siteId] ?? 0),
                    'target' => $siteNew + $siteRewrite,
                    'new' => $siteNew,
                    'rewrite' => $siteRewrite,
                    'horizon' => $horizon,
                    'direction' => $directions[(int) $siteId] ?? null,
                ];
            }
        }

        return $rows;
    }

    /** Capacity used to plan a month: what is still free, not the full team capacity (no double counting). */
    private function monthCapacity(array $snap): int
    {
        if (($snap['usage_available'] ?? false) === true && $snap['team_remaining'] !== null) {
            return max(0, (int) $snap['team_remaining']);
        }

        return 0;
    }

    private function periodCapacity(array $snapshots): int
    {
        $sum = 0;
        foreach ($snapshots as $snap) {
            $sum += $this->monthCapacity((array) $snap);
        }

        return $sum;
    }

    /** @return array{total: int, new: int, rewrite: int} */
    private function kindTotals(array $allocations): array
    {
        $new = 0;
        $rewrite = 0;
        foreach ($allocations as $row) {
            $new += (int) ($row['new'] ?? 0);
            $rewrite += (int) ($row['rewrite'] ?? 0);
        }

        return ['total' => $new + $rewrite, 'new' => $new, 'rewrite' => $rewrite];
    }

    /** @return array{new: array<int, int>, rewrite: array<int, int>} */
    private function siteKindTotals(array $allocations): array
    {
        $out = ['new' => [], 'rewrite' => []];
        foreach ($allocations as $row) {
            $id = (int) $row['site_id'];
            $out['new'][$id] = ($out['new'][$id] ?? 0) + (int) ($row['new'] ?? 0);
            $out['rewrite'][$id] = ($out['rewrite'][$id] ?? 0) + (int) ($row['rewrite'] ?? 0);
        }

        return $out;
    }

    private function needsAgent(array $workflow): bool
    {
        foreach (self::STEPS as $key => $label) {
            $status = $workflow['steps'][$key]['status'] ?? 'pending';
            if (in_array($status, ['done', 'attention'], true)) {
                continue;
            }

            return in_array($key, self::AGENT_STEPS, true) && ! in_array($status, ['failed', 'blocked'], true);
        }

        return false;
    }

    public function phase(object $session): string
    {
        $status = (string) $session->status;
        if ($status === 'cancelled' || $status === 'superseded') {
            return $status;
        }
        $workflow = $this->sessionMeta($session)['workflow'] ?? null;
        if (! is_array($workflow)) {
            // Sessions created before the automated workflow stay readable in Lịch sử but are never the active session.
            return 'legacy';
        }
        if ($status === 'approved') {
            return ((string) $session->period_end) < substr($this->today(), 0, 7) ? 'completed' : 'deploying';
        }

        return ($workflow['complete'] ?? false) === true ? 'review' : 'analyzing';
    }

    /** Latest workflow session that is analysing, waiting for review or deploying. Legacy drafts are never picked. */
    private function activeSession(int $ownerId): ?object
    {
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)
            ->whereIn('status', ['draft', 'approved'])->orderByDesc('id')->limit(20)->get() as $session) {
            if (! in_array($this->phase($session), ['analyzing', 'review', 'deploying'], true)) {
                continue;
            }
            // A trial session created without the Prepare gate never blocks a valid new session.
            if ((string) $session->status !== 'approved' && ($this->eligibility($session)['eligible'] ?? false) !== true) {
                continue;
            }

            return $session;
        }

        return null;
    }

    private function gate(): PlanningPrepareGate
    {
        return app(PlanningPrepareGate::class);
    }

    /**
     * Whether a session may still be analysed, approved or deployed. Sessions created before the strict Prepare
     * gate (no passed gate record) are kept for review and export only.
     *
     * @return array{eligible: bool, reasons: list<string>, label: string, gate: ?array<string, mixed>}
     */
    public function eligibility(object $session): array
    {
        $meta = $this->sessionMeta($session);
        $gate = is_array($meta['prepare_gate'] ?? null) ? $meta['prepare_gate'] : null;
        $reasons = [];
        if ($gate === null) {
            $reasons[] = 'created_without_prepare_gate';
        } elseif (($gate['passed'] ?? false) !== true) {
            $reasons[] = 'prepare_gate_not_passed';
        }
        $eligible = $reasons === [];

        return [
            'eligible' => $eligible,
            'reasons' => $reasons,
            'label' => $eligible ? 'Đủ điều kiện Prepare khi tạo phiên' : 'Chưa đủ điều kiện triển khai',
            'note' => $eligible ? null : 'Phiên được tạo khi Prepare chưa hoàn tất. Chỉ xem và xuất báo cáo; không phân tích tiếp, không duyệt, không tạo Content Project.',
            'gate' => $gate,
        ];
    }

    /**
     * Session eligibility + fresh Prepare readiness before every important mutation.
     *
     * @param  list<int>  $siteIds
     */
    private function guardMutation(int $ownerId, array $siteIds, string $sessionRef, string $action): object
    {
        $session = $this->requireWorkflowSession($ownerId, $sessionRef);
        $eligibility = $this->eligibility($session);
        if (! $eligibility['eligible']) {
            throw new PlanningPrepareBlockedException(
                'Phiên kế hoạch chưa đủ điều kiện triển khai (tạo khi Prepare chưa hoàn tất). Chỉ xem và xuất báo cáo; tạo phiên mới sau khi hoàn tất Prepare.',
                ['session_eligibility' => $eligibility],
                'planning_session_ineligible',
            );
        }
        $this->gate()->assertReady($ownerId, $siteIds, $action);

        return $this->requireWorkflowSession($ownerId, $sessionRef);
    }

    /** @return list<array<string, mixed>> Trial sessions kept for review/export, newest first. */
    private function trialSessions(int $ownerId): array
    {
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)
            ->where('status', 'draft')->orderByDesc('id')->limit(20)->get() as $session) {
            if (! is_array($this->sessionMeta($session)['workflow'] ?? null) || $this->eligibility($session)['eligible']) {
                continue;
            }
            $out[] = ['session_ref' => (string) $session->session_ref, 'title' => (string) $session->title, 'created_at' => $session->created_at, 'phase' => $this->phase($session), 'label' => 'Phiên thử nghiệm · chưa đủ điều kiện triển khai'];
        }

        return $out;
    }

    private function findSession(int $ownerId, string $ref): ?object
    {
        return DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('session_ref', $ref)->first();
    }

    private function requireWorkflowSession(int $ownerId, string $ref): object
    {
        $session = $this->findSession($ownerId, $ref);
        if ($session === null) {
            throw new \InvalidArgumentException('Không tìm thấy phiên kế hoạch.');
        }
        if (! is_array($this->sessionMeta($session)['workflow'] ?? null)) {
            throw new \InvalidArgumentException('Phiên cũ không có quy trình tự động. Xem ở tab Lịch sử.');
        }

        return $session;
    }

    /** @return array<string, mixed> */
    private function sessionMeta(object $session): array
    {
        $meta = json_decode((string) ($session->meta ?? '{}'), true);

        return is_array($meta) ? $meta : [];
    }

    /** @return array<string, mixed> */
    private function workflow(object $session): array
    {
        $wf = $this->sessionMeta($session)['workflow'] ?? [];

        return is_array($wf) ? $wf + ['steps' => []] : ['steps' => []];
    }

    private function setStep(object $session, string $key, string $status, ?string $message, array $data = []): void
    {
        $this->updateMeta((int) $session->id, function (array $meta) use ($key, $status, $message, $data): array {
            $meta['workflow']['steps'][$key] = [
                'status' => $status,
                'message' => $message,
                'updated_at' => now()->toIso8601String(),
                'data' => $data !== [] ? $data : ($meta['workflow']['steps'][$key]['data'] ?? []),
            ];
            $meta['workflow']['updated_at'] = now()->toIso8601String();

            return $meta;
        });
    }

    private function setComplete(int $sessionId, bool $complete): void
    {
        $this->updateMeta($sessionId, function (array $meta) use ($complete): array {
            $meta['workflow']['complete'] = $complete;

            return $meta;
        });
    }

    private function refreshComplete(int $ownerId, string $ref): void
    {
        $session = $this->requireWorkflowSession($ownerId, $ref);
        $workflow = $this->workflow($session);
        $complete = true;
        foreach (array_keys(self::STEPS) as $key) {
            if (! in_array($workflow['steps'][$key]['status'] ?? 'pending', ['done', 'attention'], true)) {
                $complete = false;
                break;
            }
        }
        if ($complete !== (bool) ($workflow['complete'] ?? false)) {
            $this->setComplete((int) $session->id, $complete);
        }
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $fn */
    private function updateMeta(int $sessionId, callable $fn): void
    {
        DB::connection('omi_seo_ai')->transaction(function () use ($sessionId, $fn): void {
            $row = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $sessionId)->lockForUpdate()->first();
            $meta = json_decode((string) ($row->meta ?? '{}'), true);
            $meta = $fn(is_array($meta) ? $meta : []);
            DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $sessionId)->update([
                'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        });
    }

    public function timezone(): string
    {
        $helper = \Omnichannel\Addons\Content\Support\SystemDateTime::class;
        try {
            if (class_exists($helper)) {
                $tz = (string) $helper::timezone();
                if ($tz !== '') {
                    return $tz;
                }
            }
        } catch (\Throwable) {
        }

        return (string) config('app.timezone', 'UTC');
    }

    public function today(): string
    {
        return now()->setTimezone($this->timezone())->toDateString();
    }

    private function monthLabel(string $month): string
    {
        [$y, $m] = explode('-', $month);

        return $m.'/'.$y;
    }

    /**
     * Approved Market Research snapshot refs per website (what this plan was built on). Never throws.
     *
     * @param  list<int>  $siteIds
     * @return array<int, array<string, mixed>>
     */
    private function marketSnapshots(array $siteIds): array
    {
        $out = [];
        $reader = \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class;
        if (! class_exists($reader)) {
            return $out;
        }
        foreach ($siteIds as $siteId) {
            $compact = app($reader)->compactForSite((int) $siteId);
            $out[(int) $siteId] = ($compact['available'] ?? false) === true
                ? ['snapshot_ref' => $compact['snapshot_ref'], 'version' => $compact['version'], 'approved_at' => $compact['approved_at'], 'content_hash' => $compact['content_hash'], 'ready' => $compact['readiness']['ready'] ?? null]
                : ['snapshot_ref' => null, 'reason' => $compact['reason'] ?? null];
        }

        return $out;
    }
}
