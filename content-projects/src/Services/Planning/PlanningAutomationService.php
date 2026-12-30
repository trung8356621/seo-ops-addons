<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanCandidateService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;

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

    /** How far ahead a plan may start. */
    private const MONTHS_AHEAD = 6;

    /** With two or more websites no single website may take more than this share. */
    public const MAX_SITE_WEIGHT = 70.0;

    /** @var (callable(int, string, ?string, int): list<array<string, mixed>>)|null */
    private $candidateProvider = null;

    /** @var array<string, list<array<string, mixed>>> */
    private array $poolCache = [];

    /** @var array<string, array<string, mixed>> */
    private array $poolSummary = [];

    /** @var array<string, int>|null intent key => website that writes it (per request) */
    private ?array $intentOwners = null;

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
        $startMonth = $this->startMonth($input['start_month'] ?? null);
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
        $this->updateMeta((int) $created['id'], function (array $meta) use ($steps, $duration, $today, $startMonth, $actorId, $provenance): array {
            $meta['prepare_gate'] = $provenance;
            $meta['workflow'] = [
                'version' => 1,
                'duration_months' => $duration,
                'start_date' => max($today, $startMonth.'-01'),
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

    /** The Owner may plan ahead; a month that is over is never planned again here. */
    private function startMonth(mixed $input): string
    {
        $current = substr($this->today(), 0, 7);
        if ($input === null || $input === '') {
            return $current;
        }
        if (! is_string($input) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $input) !== 1) {
            throw new \InvalidArgumentException('Tháng bắt đầu phải là YYYY-MM.');
        }
        if ($input < $current) {
            throw new \InvalidArgumentException('Tháng '.$this->monthLabel($input).' đã kết thúc, không lập kế hoạch mới cho tháng này.');
        }
        if ($input > (new \DateTimeImmutable($current.'-01'))->modify('+'.self::MONTHS_AHEAD.' months')->format('Y-m')) {
            throw new \InvalidArgumentException('Chỉ lập trước tối đa '.self::MONTHS_AHEAD.' tháng.');
        }

        return $input;
    }

    /**
     * The month a plan is worked on now: the current month, or its first month while the plan still lies ahead. Later
     * months of a longer plan stay a schedule until they come.
     */
    private function planMonth(?object $session): string
    {
        $current = substr($this->today(), 0, 7);

        return $session === null ? $current : max($current, (string) $session->period_start);
    }

    private function assertMonthReached(object $session, string $month): void
    {
        if ($month > $this->planMonth($session)) {
            throw new \InvalidArgumentException('Tháng tương lai chỉ có lịch dự kiến, chưa giao bài.');
        }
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
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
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
                'echo_context_ref_and_run_id' => true,
                'read_every_site_with_planning_context' => true,
                'cite_only_refs_returned_by_the_tool_for_that_site' => self::DECISION_SOURCES,
                'gsc_ref_required_for_growing_or_declining_site' => true,
                'child_plan_site_needs_master_strategy_topic_ref' => true,
                'rewrite_child_plan_site_needs_inventory_ref' => true,
                'content_mix' => 'Two content types: article and product (a product page is the Case Study of this B2B business: a design offered to customers who order their own). For every child plan site propose product_count = how many of count are product pages, from candidates.new|rewrite.by_content_type of that site, its Master Strategy, topics, GSC demand and Market Research; explain it in mix_reason. The mix never changes the new/rewrite share.',
                'insufficient_data_site' => 'decision insufficient, weight 0, list missing, no child plan',
            ],
            'output_template' => [
                'summary' => '',
                'assessment' => ['strengths' => [''], 'weaknesses' => [''], 'growing_site_ids' => [0], 'declining_site_ids' => [0], 'opportunities' => [''], 'risks' => ['']],
                'strategy' => ['cluster' => '', 'short_term' => '', 'medium_term' => '', 'long_term' => '', 'reasoning' => ''],
                'context_ref' => $foundation['context_ref'],
                'run_id' => '',
                'sites' => [['site_id' => 0, 'weight' => 0, 'direction' => '', 'reason' => '', 'decision' => 'decided|insufficient', 'missing' => [''], 'sources' => ['wd:…', 'ms:…', 'ms:…:dir:…', 'kf:…', 'mr:…', 'gsc:…']]],
                'child_plans' => [['group' => 'new', 'title' => '', 'goal' => '', 'topics' => [''], 'sites' => [['site_id' => 0, 'count' => 0, 'product_count' => 0, 'topic_refs' => ['ms:…:dir:…', 'inv:… (rewrite)']]], 'mix_reason' => '', 'reason' => '']],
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
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
        // The result must come from the context versions still in force (cluster plan and child plans share them),
        // and be traceable to this run's planning_context reads.
        $cluster = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds);
        $contextRef = $cluster['context_ref'];
        $echoed = is_string($proposal['context_ref'] ?? null) ? (string) $proposal['context_ref'] : null;
        $runId = (string) ($proposal['run_id'] ?? ($agentRun['run_id'] ?? ''));
        $contract = self::contextContract($proposal, $siteIds, $contextRef, $runId, (array) ($this->sessionMeta($session)['context_reads'] ?? []));
        $allInsufficient = $contract['problems'] === [] && count($contract['insufficient']) === count($siteIds);
        try {
            if ($contract['problems'] !== []) {
                $first = $contract['problems'][0];
                $code = preg_match('/^(AGENT_CONTEXT_[A-Z_]+):/', $first, $m) === 1 ? $m[1] : 'AGENT_CONTEXT_CONTRACT';
                throw new \InvalidArgumentException($code.': '.(str_starts_with($first, $code) ? trim(substr($first, strlen($code) + 1)) : implode('; ', array_slice($contract['problems'], 0, 8))).'. Kết quả không dùng được, chạy lại phân tích.');
            }
            if ($allInsufficient) {
                throw new \DomainException('insufficient');
            }
            $weights = $this->validateAgentWeights($proposal, $siteIds);
            $childPlans = $this->validateChildPlans((array) ($proposal['child_plans'] ?? []), $siteIds, $contract['topic_refs']);
        } catch (\DomainException) {
            // Not enough data on any website: kept as the Agent's note, nothing becomes the plan, the Owner sees why.
            $this->updateMeta((int) $session->id, function (array $meta) use ($run, $show, $contract): array {
                $attempts = (array) ($meta['agent_attempts'] ?? []);
                $attempts[] = ['at' => now()->toIso8601String(), 'revision' => (int) $show['current_revision'], 'valid' => false, 'outcome' => 'insufficient', 'insufficient' => $contract['insufficient'], 'errors' => []] + PlanningExportService::compactRun($run);
                $meta['agent_attempts'] = array_slice($attempts, -10);

                return $meta;
            });

            return $this->board($ownerId, $siteIds, $sessionRef) + ['agent_insufficient' => $contract['insufficient']];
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
                'decision' => isset($contract['insufficient'][(int) $s['site_id']]) ? 'insufficient' : 'decided',
                'missing' => $contract['insufficient'][(int) $s['site_id']] ?? [],
                'sources' => $contract['sources'][(int) $s['site_id']] ?? [],
            ], array_filter((array) $proposal['sites'], static fn ($s): bool => is_array($s) && in_array((int) ($s['site_id'] ?? 0), $siteIds, true)))),
            'child_plans' => $childPlans,
            'workflow_valid' => true,
            'auto_approved' => false,
            'provider' => mb_substr($provider, 0, 64),
            'received_at' => now()->toIso8601String(),
            'based_on_revision' => (int) $show['current_revision'],
            'context_ref' => $contextRef,
            'context_basis_ref' => $cluster['basis_ref'],
            'context_ref_echoed' => $echoed !== null,
            'context_run_id' => $runId,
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

    /** GSC ref of one website: gsc:<site>:<hash of the synced metrics>, so a re-sync makes older citations stale. */
    public static function gscRef(int $siteId, array $row): string
    {
        return 'gsc:'.$siteId.':'.substr(sha1((string) json_encode([$row['metrics'] ?? null, $row['performance'] ?? null, $row['coverage']['status'] ?? null, $row['coverage']['last_date'] ?? null])), 0, 12);
    }

    /** Required source kinds for a website the Agent decides on. */
    public const DECISION_SOURCES = ['website_direction', 'master_strategy', 'master_strategy_topic', 'keyword_foundation', 'market_research'];

    /**
     * Planning Context contract. The result is accepted only when it can be traced to the Prepare outputs in force:
     * the Agent echoes the current context_ref, its run read every website of the session through the
     * planning_context tool on that context_ref, and every website it decides on cites, from those reads of that
     * same website, the active Website Direction, the Master Strategy version and at least one topic ID, the
     * Keyword Foundation and the approved Market Research (GSC when it calls a site growing or declining; inventory
     * for rewrite). Child plans name their Master Strategy topic IDs per website. A website without enough data is
     * marked `insufficient` (weight 0, no child plan): the Agent is never forced to decide.
     *
     * @param  list<int>  $siteIds
     * @param  list<array<string, mixed>>  $reads
     * @return array{insufficient: array<int, list<string>>, sources: array<int, list<string>>, topic_refs: array<string, list<string>>, problems: list<string>}
     */
    public static function contextContract(array $proposal, array $siteIds, string $contextRef, string $runId, array $reads): array
    {
        $problems = [];
        $echoed = is_string($proposal['context_ref'] ?? null) ? (string) $proposal['context_ref'] : '';
        if ($echoed === '') {
            return ['insufficient' => [], 'sources' => [], 'topic_refs' => [], 'problems' => ['AGENT_CONTEXT_MISSING: kết quả không ghi context_ref đã dùng']];
        }
        if ($echoed !== $contextRef) {
            return ['insufficient' => [], 'sources' => [], 'topic_refs' => [], 'problems' => ['AGENT_CONTEXT_STALE: Agent phân tích trên phiên bản dữ liệu cũ ('.$echoed.'), hiện tại là '.$contextRef]];
        }
        if ($runId === '') {
            return ['insufficient' => [], 'sources' => [], 'topic_refs' => [], 'problems' => ['AGENT_CONTEXT_NOT_READ: thiếu run_id của lượt đọc planning_context']];
        }
        $bySite = [];
        $mrApproved = [];
        foreach ($reads as $r) {
            if (! is_array($r) || ($r['run_id'] ?? null) !== $runId || ($r['context_ref'] ?? null) !== $contextRef) {
                continue;
            }
            $sid = (int) ($r['site_id'] ?? 0);
            $bySite[$sid] ??= [];
            foreach ((array) ($r['refs'] ?? []) as $ref) {
                $bySite[$sid][(string) $ref] = true;
            }
        }
        foreach ($siteIds as $sid) {
            if (! isset($bySite[(int) $sid])) {
                $problems[] = 'site '.$sid.': context_not_read';
            }
        }
        $entries = [];
        foreach ((array) ($proposal['sites'] ?? []) as $row) {
            if (is_array($row) && in_array((int) ($row['site_id'] ?? 0), $siteIds, true)) {
                $entries[(int) $row['site_id']] = $row;
            }
        }
        $checkRef = static function (string $ref, int $siteId) use ($bySite): ?string {
            $src = PlanningAgentContextService::citeSource($ref);
            if ($src === null) {
                return 'invalid_ref:'.mb_substr($ref, 0, 60);
            }
            if ($src['site_id'] !== $siteId) {
                return 'foreign_site_ref:'.mb_substr($ref, 0, 60);
            }
            if (! isset($bySite[$siteId][$ref])) {
                return 'ref_not_from_tool:'.mb_substr($ref, 0, 60);
            }

            return null;
        };
        $insufficient = [];
        $sources = [];
        $assessment = (array) ($proposal['assessment'] ?? []);
        $trend = array_map('intval', array_merge((array) ($assessment['growing_site_ids'] ?? []), (array) ($assessment['declining_site_ids'] ?? [])));
        foreach ($siteIds as $sid) {
            $sid = (int) $sid;
            $row = $entries[$sid] ?? null;
            if ($row === null) {
                $problems[] = 'site '.$sid.': missing_site_entry';

                continue;
            }
            if (($row['decision'] ?? null) === 'insufficient') {
                if ((float) ($row['weight'] ?? 0) > 0) {
                    $problems[] = 'site '.$sid.': insufficient_with_weight';
                }
                $insufficient[$sid] = array_values(array_slice(array_map(static fn ($m): string => mb_substr(trim((string) $m), 0, 80), (array) ($row['missing'] ?? [])), 0, 10));

                continue;
            }
            $cited = array_values(array_unique(array_map('strval', array_filter((array) ($row['sources'] ?? []), 'is_scalar'))));
            $kinds = [];
            foreach ($cited as $ref) {
                $why = $checkRef($ref, $sid);
                if ($why !== null) {
                    $problems[] = 'site '.$sid.': '.$why;

                    continue;
                }
                $kinds[PlanningAgentContextService::citeSource($ref)['source']] = true;
            }
            $required = self::DECISION_SOURCES;
            if (in_array($sid, $trend, true)) {
                $required[] = 'gsc';
            }
            $missing = array_values(array_diff($required, array_keys($kinds)));
            if ($missing !== []) {
                $problems[] = 'site '.$sid.': missing_source:'.implode(',', $missing);
            }
            $sources[$sid] = $cited;
        }
        $topicRefs = [];
        foreach (array_values((array) ($proposal['child_plans'] ?? [])) as $i => $plan) {
            if (! is_array($plan)) {
                continue;
            }
            foreach ((array) ($plan['sites'] ?? []) as $s) {
                $sid = (int) ($s['site_id'] ?? 0);
                if (! is_array($s) || (int) ($s['count'] ?? 0) <= 0) {
                    continue;
                }
                if (isset($insufficient[$sid])) {
                    $problems[] = 'child_plan '.$i.' site '.$sid.': site_marked_insufficient';

                    continue;
                }
                $refs = array_values(array_unique(array_map('strval', array_filter((array) ($s['topic_refs'] ?? []), 'is_scalar'))));
                $kinds = [];
                foreach ($refs as $ref) {
                    $why = $checkRef($ref, $sid);
                    if ($why !== null) {
                        $problems[] = 'child_plan '.$i.' site '.$sid.': '.$why;

                        continue;
                    }
                    $kinds[PlanningAgentContextService::citeSource($ref)['source']] = true;
                }
                if (! is_numeric($s['product_count'] ?? null) || (int) $s['product_count'] < 0 || (int) $s['product_count'] > (int) $s['count']) {
                    $problems[] = 'child_plan '.$i.' site '.$sid.': product_count_missing_or_invalid';
                }
                if (! isset($kinds['master_strategy_topic'])) {
                    $problems[] = 'child_plan '.$i.' site '.$sid.': missing_topic_id';
                }
                $realInventory = array_filter($refs, static fn (string $r): bool => str_starts_with($r, 'inv:') && ! str_ends_with($r, ':none') && isset($bySite[$sid][$r]));
                if (($plan['group'] ?? null) === 'rewrite' && $realInventory === []) {
                    $problems[] = 'child_plan '.$i.' site '.$sid.': rewrite_without_inventory';
                }
                $topicRefs[$i.':'.$sid] = $refs;
            }
        }

        return ['insufficient' => $insufficient, 'sources' => $sources, 'topic_refs' => $topicRefs, 'problems' => array_values(array_unique($problems))];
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
        if (is_array($input['products'] ?? null)) {
            $proposal['child_plans'] = self::withContentMix((array) ($proposal['child_plans'] ?? []), $this->siteKindTotals($allocations), $input['products'], (string) ($input['mix_reason'] ?? ''));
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
     * The content mix the Owner approved, written into the child plans: exact product pages per website and kind.
     * Totals and the new/rewrite share are not touched.
     *
     * @param  list<array<string, mixed>>  $childPlans
     * @param  array<string, array<int, int>>  $totals kind => site => items
     * @param  array<string, mixed>  $products kind => site => product pages
     * @return list<array<string, mixed>>
     */
    public static function withContentMix(array $childPlans, array $totals, array $products, string $reason = ''): array
    {
        $childPlans = array_values($childPlans);
        foreach (['new', 'rewrite'] as $kind) {
            foreach ((array) ($products[$kind] ?? []) as $siteId => $wanted) {
                $siteId = (int) $siteId;
                $total = (int) ($totals[$kind][$siteId] ?? 0);
                if (! is_numeric($wanted) || (int) $wanted < 0 || (int) $wanted > $total) {
                    throw new \InvalidArgumentException('Số sản phẩm của website '.$siteId.' phải từ 0 đến '.$total.'.');
                }
                if ($total === 0) {
                    continue;
                }
                $weights = [];
                $first = null;
                foreach ($childPlans as $i => $plan) {
                    if (($plan['group'] ?? '') !== $kind) {
                        continue;
                    }
                    $first ??= $i;
                    foreach ((array) ($plan['sites'] ?? []) as $s) {
                        if ((int) ($s['site_id'] ?? 0) === $siteId) {
                            $weights[$i] = max(0, (int) ($s['count'] ?? 0));
                        }
                    }
                }
                if ($first === null) {
                    $first = count($childPlans);
                    $childPlans[] = ['group' => $kind, 'title' => '', 'goal' => '', 'topics' => [], 'sites' => [], 'reason' => ''];
                }
                if (array_sum($weights) <= 0) {
                    $weights = [$first => 1];
                }
                $counts = PlanningMath::allocate($total, $weights);
                $pages = PlanningMath::allocate((int) $wanted, $counts);
                foreach ($counts as $i => $count) {
                    $found = false;
                    foreach ($childPlans[$i]['sites'] as $n => $s) {
                        if ((int) ($s['site_id'] ?? 0) === $siteId) {
                            $childPlans[$i]['sites'][$n] = ['count' => (int) $count, 'product_count' => (int) ($pages[$i] ?? 0)] + $s;
                            $found = true;
                        }
                    }
                    if (! $found) {
                        $childPlans[$i]['sites'][] = ['site_id' => $siteId, 'count' => (int) $count, 'product_count' => (int) ($pages[$i] ?? 0), 'topic_refs' => []];
                    }
                    if (trim($reason) !== '') {
                        $childPlans[$i]['mix_reason'] = mb_substr(trim($reason), 0, 1000);
                    }
                }
            }
        }

        return $childPlans;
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
                            'site_products' => $spec['products'],
                            'mix_reason' => $spec['mix_reason'],
                            'context_ref' => $show['agent_proposal']['context_ref'] ?? null,
                            'period_start' => $show['period_start'],
                            'period_end' => $show['period_end'],
                        ],
                    ]);
                    $created++;
                }
                $filled = $this->fillPlan($ownerId, $siteIds, $plan, $kind, $spec['sites'], $actorId, $spec['topics'], $spec['products']);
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
    private function fillPlan(int $ownerId, array $siteIds, SeoContentPlan $plan, string $kind, array $siteCounts, int $actorId, array $topics = [], array $products = []): array
    {
        $have = [];
        $haveProducts = [];
        $items = $plan->items()->get(['id', 'site_id', 'object_type', 'object_id', 'proposal']);
        $types = $items->isEmpty() ? [] : app(PlanItemContentType::class)->forItems($items);
        foreach ($items as $item) {
            $have[(int) $item->site_id] = ($have[(int) $item->site_id] ?? 0) + 1;
            $haveProducts[(int) $item->site_id] = ($haveProducts[(int) $item->site_id] ?? 0) + ($types[(int) $item->id]['content_type'] === PlanItemContentType::PRODUCT ? 1 : 0);
        }
        $total = 0;
        $short = 0;
        foreach ($siteCounts as $siteId => $count) {
            $need = max(0, (int) $count - (int) ($have[(int) $siteId] ?? 0));
            if ($need > 0) {
                $rows = $this->candidatesFor((int) $siteId, $kind, $need * 3 + 10);
                if ($kind === 'new') {
                    // A search a single plan (Kế hoạch lẻ) already holds is not planned a second time.
                    $held = app(PlanningStandaloneService::class)->heldIntents($ownerId, (int) $siteId);
                    $rows = $held === [] ? $rows : array_values(array_filter($rows, static fn (array $r): bool => ! isset($held[PlanningCandidatePoolService::intentKey((string) ($r['phrase'] ?? ''))])));
                    $rows = $this->ownedFirst((int) $siteId, $rows, $siteIds);
                }
                $rows = $this->topicFirst($rows, $topics);
                while ($need > 0 && $rows !== []) {
                    // A candidate another website already holds is skipped: the next one of the same type replaces it.
                    $batch = array_slice(PlanningCandidatePoolService::byContentMix($rows, (int) ($products[$siteId] ?? 0) - (int) ($haveProducts[(int) $siteId] ?? 0), $need), 0, $need);
                    $tried = array_fill_keys(array_map(static fn (array $c): string => ($c['object_type'] ?? '').':'.($c['object_id'] ?? 0), $batch), true);
                    $rows = array_values(array_filter($rows, static fn (array $c): bool => ! isset($tried[($c['object_type'] ?? '').':'.($c['object_id'] ?? 0)])));
                    $payload = array_map(static fn (array $c): array => [
                        'site_id' => (int) $siteId,
                        'kind' => $kind,
                        'object_type' => (string) ($c['object_type'] ?? ($kind === 'rewrite' ? 'article' : 'keyword')),
                        'object_id' => (int) ($c['object_id'] ?? 0),
                        'original' => $c,
                        'proposal' => ['title' => (string) ($c['title'] ?? $c['phrase'] ?? ''), 'primary_keyword' => (string) ($c['phrase'] ?? $c['focus_keyword'] ?? $c['title'] ?? '')]
                            + ($kind === 'new' && isset($c['content_type']) ? ['content_type' => (string) $c['content_type'], 'content_type_by' => 'plan'] : []),
                    ], $batch);
                    $added = $this->plans->addItems($ownerId, (string) $plan->plan_ref, $siteIds, $payload, $actorId);
                    $need -= (int) $added['added'];
                    if ($need > 0 && $rows !== [] && ($products[$siteId] ?? 0) > 0) {
                        $placed = $plan->items()->where('site_id', (int) $siteId)->get(['id', 'site_id', 'object_type', 'object_id', 'proposal']);
                        $haveProducts[(int) $siteId] = $placed->isEmpty() ? 0 : count(array_filter(app(PlanItemContentType::class)->forItems($placed), static fn (array $t): bool => $t['content_type'] === PlanItemContentType::PRODUCT));
                    }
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
        $last = [];
        foreach ($rows as $row) {
            if (($row['last'] ?? false) === true) {
                $last[] = $row; // a repeat or a phrase without a topic of its own: the Agent's topics do not lift it

                continue;
            }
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

        return array_merge($hit, $rest, $last);
    }

    /**
     * One search, one website: a phrase another website of the session has a better claim to (its approved Master
     * Strategy covers it, then the higher score) goes last here. An equal claim decides nothing: both websites keep the
     * phrase and the work plan reports the duplicate for the Agent or the Owner.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $siteIds
     * @return list<array<string, mixed>>
     */
    private function ownedFirst(int $siteId, array $rows, array $siteIds): array
    {
        if ($this->intentOwners === null) {
            $best = [];
            foreach (array_values(array_unique(array_map('intval', $siteIds))) as $id) {
                foreach ($this->candidatesFor($id, 'new', 1000) as $row) {
                    if (($row['last'] ?? false) === true || ! isset($row['phrase'], $row['signals'])) {
                        continue;
                    }
                    $claim = [($row['signals']['in_strategy'] ?? false) ? 1 : 0, (float) ($row['score'] ?? 0)];
                    $key = PlanningCandidatePoolService::intentKey((string) $row['phrase']);
                    if (! isset($best[$key]) || $claim > $best[$key][1]) {
                        $best[$key] = [$id, $claim];
                    } elseif ($claim == $best[$key][1] && $best[$key][0] !== $id) {
                        $best[$key][0] = null;
                    }
                }
            }
            $this->intentOwners = array_filter(array_map(static fn (array $b): ?int => $b[0], $best));
        }
        $own = [];
        $other = [];
        foreach ($rows as $row) {
            $key = isset($row['phrase']) ? PlanningCandidatePoolService::intentKey((string) $row['phrase']) : '';
            if (($this->intentOwners[$key] ?? $siteId) === $siteId) {
                $own[] = $row;
            } else {
                $other[] = $row + ['last' => true];
            }
        }

        return array_merge($own, $other);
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
     * @return list<array{title: string, goal: string, topics: list<string>, reason: string, mix_reason: string, sites: array<int, int>, products: array<int, int>}>
     */
    private function planSpecs(string $kind, array $proposed, array $totals): array
    {
        $specs = [];
        foreach ($proposed as $row) {
            if (($row['group'] ?? '') !== $kind) {
                continue;
            }
            $sites = [];
            $share = [];
            foreach ((array) ($row['sites'] ?? []) as $s) {
                $id = (int) ($s['site_id'] ?? 0);
                if (($totals[$id] ?? 0) > 0) {
                    $sites[$id] = max(0, (int) ($s['count'] ?? 0));
                    $share[$id] = $sites[$id] > 0 ? min(1.0, max(0, (int) ($s['product_count'] ?? 0)) / $sites[$id]) : 0.0;
                }
            }
            $specs[] = [
                'title' => trim((string) ($row['title'] ?? '')) ?: ($kind === 'new' ? 'Viết mới' : 'Viết lại'),
                'goal' => mb_substr(trim((string) ($row['goal'] ?? '')), 0, 600),
                'topics' => array_values(array_slice(array_filter(array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 120), (array) ($row['topics'] ?? []))), 0, 12)),
                'reason' => mb_substr(trim((string) ($row['reason'] ?? '')), 0, 1000),
                'mix_reason' => mb_substr(trim((string) ($row['mix_reason'] ?? '')), 0, 1000),
                'sites' => $sites,
                'share' => $share,
            ];
        }
        if ($specs === []) {
            $specs[] = [
                'title' => $kind === 'new' ? 'Viết mới toàn cụm' : 'Viết lại toàn cụm',
                'goal' => $kind === 'new' ? 'Mở rộng chủ đề còn thiếu theo phân bổ đã duyệt.' : 'Cải thiện bài hiện có theo phân bổ đã duyệt.',
                'topics' => [],
                'reason' => 'Agent không chia nhóm chủ đề; một kế hoạch cho toàn cụm.',
                'mix_reason' => '',
                'sites' => [],
                'share' => [],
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
                // The counts follow the capacity; the Agent's share of product pages stays.
                $spec['products'] = [];
                foreach ($spec['sites'] as $id => $count) {
                    $spec['products'][$id] = (int) round($count * ($spec['share'][$id] ?? 0.0));
                }
                unset($spec['share']);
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
     * "Giao bài tháng" of the current month. The session must already be approved by the separate
     * session-approve-plan step: approving and assigning never happen in one call.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function deploy(int $ownerId, array $siteIds, string $sessionRef, int $actorId, string $workPlanHash = ''): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-deploy');
        if ((string) $session->status !== 'approved') {
            throw new \RuntimeException('PLAN_NOT_APPROVED: Duyệt kế hoạch tổng thể trước (bước riêng, chưa giao việc). Giao bài tháng chỉ chạy trên kế hoạch đã duyệt.');
        }
        $result = $this->deployMonth($ownerId, $siteIds, $sessionRef, $this->planMonth($session), $actorId, $workPlanHash);

        return $this->board($ownerId, $siteIds, $sessionRef) + ['deployment' => $result];
    }

    /**
     * Assign one month EXACTLY as the Owner approved its Work Plan, and nothing else.
     *
     * - First call of a month: `work_plan_hash` must equal the hash of the Work Plan the Owner reviewed (GET
     *   session-work-plan → approval.hash). That plan is frozen: items, employee, website, kind, revision and context.
     * - Every call (including schedule-deploy and retries) assigns only frozen items not yet assigned. Held, skipped,
     *   unplaced or new candidates are never added; there is no round-robin fallback.
     * - Any change since approval (revision, Prepare context, Settings mix, item state, employee eligibility or
     *   website scope, capacity, month need) is a conflict: nothing is assigned (one transaction).
     * - Every Idea must already be approved: this action never approves one.
     * - The session row is locked for the whole call: two concurrent deploys run one after the other and the second
     *   finds the items already assigned (no duplicate task).
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function deployMonth(int $ownerId, array $siteIds, string $sessionRef, string $month, int $actorId, string $workPlanHash = ''): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'schedule-deploy');
        if ((string) $session->status !== 'approved') {
            throw new \RuntimeException('PLAN_NOT_APPROVED: Chỉ giao bài từ kế hoạch đã duyệt.');
        }
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
        $this->assertMonthReached($session, $month);

        return DB::connection('omi_seo_ai')->transaction(function () use ($ownerId, $siteIds, $sessionRef, $month, $actorId, $workPlanHash, $session): array {
            $locked = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $session->id)->lockForUpdate()->first();
            if ((string) ($locked->status ?? '') !== 'approved') {
                throw new \RuntimeException('PLAN_NOT_APPROVED: Kế hoạch vừa được đóng hoặc thay thế. Không giao mục nào.');
            }
            $meta = $this->sessionMeta($locked);
            $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
            $month = $this->workPlanMonth($show, $month);
            $this->assertMonthOpen($month);
            $this->assertContextCurrent($ownerId, $siteIds, $show, $locked);
            $frozen = $meta['approved_work_plans'][$month] ?? null;
            if (! is_array($frozen)) {
                if ($workPlanHash === '') {
                    throw new \RuntimeException('WORK_PLAN_NOT_APPROVED: Tháng '.$month.' chưa có bảng phân công được Owner duyệt. Mở bảng phân công nháp, xử lý ngoại lệ rồi xác nhận giao bài.');
                }
                $plan = $this->buildWorkPlan($ownerId, $siteIds, $locked, $show, $month);
                if (($plan['owner_review']['ready_to_assign'] ?? false) !== true) {
                    throw new \RuntimeException('WORK_PLAN_EXCEPTIONS_OPEN: Còn '.(int) $plan['owner_review']['blocking_open'].' ngoại lệ chưa được Owner quyết định. Quyết định ở bảng phân công nháp trước khi giao bài.');
                }
                if (! hash_equals((string) $plan['approval']['hash'], $workPlanHash)) {
                    throw new \RuntimeException('WORK_PLAN_CHANGED: Bảng phân công đã thay đổi sau khi Owner xem (dữ liệu, quyết định hoặc năng lực). Tải lại và xác nhận lại.');
                }
                $frozen = $plan['approval'] + ['approved_by' => $actorId, 'approved_at' => now()->toIso8601String()];
                $this->updateMeta((int) $locked->id, function (array $m) use ($month, $frozen): array {
                    $m['approved_work_plans'][$month] = $frozen;
                    $m['work_plan_approval_log'][] = ['month' => $month, 'hash' => $frozen['hash'], 'items' => count($frozen['items']), 'by' => $frozen['approved_by'], 'at' => $frozen['approved_at']];

                    return $m;
                });
            } elseif ($workPlanHash !== '' && ! hash_equals((string) $frozen['hash'], $workPlanHash)) {
                throw new \RuntimeException('WORK_PLAN_CHANGED: Tháng '.$month.' đã được duyệt theo một bảng phân công khác. Tải lại bảng đã duyệt.');
            }

            [$pending, $done, $conflicts] = $this->frozenWorkPlanCheck($ownerId, $siteIds, $locked, $show, $month, $frozen);
            $unapproved = array_filter($conflicts, static fn (array $c): bool => $c['reason'] === 'not_approved');
            if ($unapproved !== [] && count($unapproved) === count($conflicts)) {
                throw new \RuntimeException('IDEA_NOT_APPROVED: Còn '.count($unapproved).' Idea chưa được duyệt trong bảng phân công tháng '.$month.'. Duyệt trước, hoặc giao riêng phần đã duyệt.');
            }
            if ($conflicts !== []) {
                $lines = array_map(static fn (array $c): string => $c['ref'].' ('.$c['reason'].')', array_slice($conflicts, 0, 8));
                throw new \RuntimeException('WORK_PLAN_CONFLICT: '.count($conflicts).' mục của bảng phân công đã duyệt không còn giao được như đã duyệt: '.implode(', ', $lines).(count($conflicts) > 8 ? ', …' : '').'. Không giao mục nào. Tải lại bảng phân công và duyệt lại.');
            }

            [$created, $projects] = $this->assignPending($ownerId, $siteIds, $month, $pending, $actorId);
            $result = [
                'month' => $month,
                'at' => now()->toIso8601String(),
                'assigned' => count($created),
                'already_assigned' => $done,
                'approved_items' => count((array) $frozen['items']),
                'project_ids' => array_values(array_unique(array_map('intval', $projects))),
                'held' => (int) ($frozen['held'] ?? 0),
                'unfilled' => (int) ($frozen['unplaced'] ?? 0),
                'work_plan_hash' => $frozen['hash'],
                'work_plan' => $frozen['version'] ?? null,
                'creates_draft' => false,
                'publishes_wordpress' => false,
            ];
            $this->updateMeta((int) $locked->id, function (array $m) use ($month, $result): array {
                $previous = $m['deployments'][$month] ?? null;
                if (is_array($previous)) {
                    $result['project_ids'] = array_values(array_unique(array_merge((array) ($previous['project_ids'] ?? []), $result['project_ids'])));
                }
                $result['assigned_total'] = $result['assigned'] + $result['already_assigned'];
                $m['deployments'][$month] = $result;

                return $m;
            });

            return $result + ['assigned_total' => $result['assigned'] + $result['already_assigned']];
        });
    }

    /**
     * Turns plan items into tasks, one execution per plan and employee. Runs inside the caller's transaction.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, array<int, list<string>>>  $pending  plan_ref → staff → item refs
     * @return array{0: list<array<string, mixed>>, 1: list<int>} created items, project ids
     */
    private function assignPending(int $ownerId, array $siteIds, string $month, array $pending, int $actorId): array
    {
        $created = [];
        $projects = [];
        foreach ($pending as $planRef => $byStaff) {
            ksort($byStaff);
            foreach ($byStaff as $staffId => $refs) {
                $preview = $this->execution->preview($ownerId, (string) $planRef, $siteIds, $month, [(int) $staffId], $refs);
                if (count($preview['assigned']) !== count($refs)) {
                    $why = array_values(array_unique(array_map(static fn (array $r): string => PlanningExecutionService::refusalLabel((string) $r['reason']), $preview['rejected'])));
                    throw new \RuntimeException('WORK_PLAN_CONFLICT: Không giao được đủ '.count($refs).' mục cho nhân viên #'.$staffId.' ('.implode(', ', $why).'). Không giao mục nào.');
                }
                $confirm = $this->execution->confirm($ownerId, (string) $planRef, $siteIds, $month, [(int) $staffId], (string) $preview['preview_hash'], $actorId, $refs);
                $created = array_merge($created, (array) ($confirm['created'] ?? []));
                $projects = array_merge($projects, (array) ($confirm['project_ids'] ?? []));
            }
        }

        return [$created, array_values(array_unique(array_map('intval', $projects)))];
    }

    // ---------------------------------------------------------------- part of a month

    /**
     * What handing over a part of the month would do: the planned items of the chosen employees, websites or items,
     * split into ready and not ready, and the hash that `handoff` must be called with. Assigns nothing.
     *
     * The month plan itself never changes: the part is taken from the current staff plan (same source, website,
     * employee, kind and month), and everything else stays there for the next part or for "Giao bài tháng".
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $selection  staff_ids, site_ids, item_keys ("<site_id>:<ref>"); empty lists = no filter
     * @return array<string, mixed>
     */
    public function handoffPreview(int $ownerId, array $siteIds, string $sessionRef, string $month, array $selection): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-handoff-preview');
        [$siteIds, $month] = $this->handoffScope($ownerId, $siteIds, $session, $sessionRef, $month);

        return $this->handoffBatch($ownerId, $siteIds, $session, $sessionRef, $month, $selection)['view'];
    }

    /**
     * Hands over the previewed part of the month (one transaction). The same hash again returns the recorded result
     * and creates nothing, so a retry after a lost answer is safe. Any change since the preview refuses everything.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed>
     */
    public function handoff(int $ownerId, array $siteIds, string $sessionRef, string $month, array $selection, string $batchHash, int $actorId): array
    {
        $session = $this->guardMutation($ownerId, $siteIds, $sessionRef, 'session-handoff');
        [$siteIds, $month, $basisRef] = $this->handoffScope($ownerId, $siteIds, $session, $sessionRef, $month);
        if ($batchHash === '') {
            throw new \InvalidArgumentException('Thiếu mã xác nhận của phần giao. Xem trước rồi xác nhận.');
        }

        return DB::connection('omi_seo_ai')->transaction(function () use ($ownerId, $siteIds, $sessionRef, $month, $selection, $batchHash, $actorId, $session, $basisRef): array {
            $locked = DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $session->id)->lockForUpdate()->first();
            foreach ((array) ($this->sessionMeta($locked)['handoffs'][$month] ?? []) as $batch) {
                if (hash_equals((string) ($batch['hash'] ?? ''), $batchHash)) {
                    return $batch + ['replayed' => true];
                }
            }
            if ((string) ($locked->status ?? '') !== 'approved') {
                throw new \RuntimeException('PLAN_NOT_APPROVED: Kế hoạch vừa được đóng hoặc thay thế. Không giao mục nào.');
            }
            $this->assertMonthOpen($month);
            $batch = $this->handoffBatch($ownerId, $siteIds, $locked, $sessionRef, $month, $selection);
            $view = $batch['view'];
            if ($view['blockers'] !== []) {
                throw new \RuntimeException('HANDOFF_BLOCKED: '.implode(' ', array_column($view['blockers'], 'message')));
            }
            if (! hash_equals((string) $view['hash'], $batchHash)) {
                throw new \RuntimeException('HANDOFF_CHANGED: Phần giao đã thay đổi sau khi xem trước (duyệt Idea, năng lực, từ khóa hoặc bảng phân công). Không giao mục nào. Xem trước lại.');
            }
            if ($view['items'] === []) {
                throw new \InvalidArgumentException('Không có mục nào đủ điều kiện để giao.');
            }
            $pending = [];
            foreach ($view['items'] as $item) {
                $pending[$item['plan_ref']][$item['staff_id']][] = $item['ref'];
            }
            [$created, $projects] = $this->assignPending($ownerId, $siteIds, $month, $pending, $actorId);
            $record = [
                'hash' => $batchHash,
                'month' => $month,
                'revision' => $view['revision'],
                'at' => now()->toIso8601String(),
                'by' => $actorId,
                'assigned' => count($created),
                'items' => array_map(static fn (array $i): array => ['key' => $i['key'], 'plan_ref' => $i['plan_ref'], 'staff_id' => $i['staff_id'], 'kind' => $i['kind']], $view['items']),
                'task_ids' => array_values(array_map(static fn (array $c): int => (int) $c['task_id'], $created)),
                'project_ids' => $projects,
                'by_staff' => $view['by_staff'],
                'by_site' => $view['by_site'],
                'holds' => $batch['holds'],
            ];
            $this->updateMeta((int) $locked->id, function (array $m) use ($month, $record, $batch, $basisRef): array {
                $m['context_basis_ref'] = $basisRef;
                $m['handoffs'][$month][] = $record;
                $m['work_plan_rosters'][$month] = $batch['roster'];

                return $m;
            });

            return $record + ['remaining' => $view['remaining']];
        });
    }

    /**
     * @param  list<int>  $siteIds
     * @return array{0: list<int>, 1: string, 2: string}
     */
    private function handoffScope(int $ownerId, array $siteIds, object $session, string $sessionRef, string $month): array
    {
        if ((string) $session->status !== 'approved') {
            throw new \RuntimeException('PLAN_NOT_APPROVED: Chỉ giao bài từ kế hoạch đã duyệt.');
        }
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $month = $this->workPlanMonth($show, $month);
        $this->assertMonthReached($session, $month);
        $basisRef = $this->assertContextCurrent($ownerId, $siteIds, $show, $session);

        return [$siteIds, $month, $basisRef];
    }

    /**
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $selection
     * @return array{view: array<string, mixed>, holds: array<string, string>, roster: array<string, mixed>}
     */
    private function handoffBatch(int $ownerId, array $siteIds, object $session, string $sessionRef, string $month, array $selection): array
    {
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $plan = $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month);
        $staffIds = array_map('intval', array_values((array) ($selection['staff_ids'] ?? [])));
        $onlySites = array_map('intval', array_values((array) ($selection['site_ids'] ?? [])));
        $keys = array_map('strval', array_values((array) ($selection['item_keys'] ?? [])));
        $names = array_column((array) $plan['writers'], 'name', 'id');
        $known = array_column((array) $plan['items'], null, 'key');
        $unknown = array_diff($keys, array_keys($known));
        if ($unknown !== []) {
            throw new \RuntimeException('HANDOFF_CHANGED: '.count($unknown).' mục đã chọn không còn trong bảng phân công ('.implode(', ', array_slice($unknown, 0, 5)).'). Tải lại bảng phân công.');
        }
        // An undecided cross-website duplicate holds back its own items only; a problem of the whole plan stops everything.
        $undecided = [];
        $blockers = $this->monthIsPast($month) ? [['key' => 'month_past', 'message' => self::monthPastMessage($month)]] : [];
        foreach ((array) $plan['exceptions'] as $e) {
            if (($e['severity'] ?? null) === 'blocking' && ($e['items'] ?? []) !== []) {
                if (($e['decision'] ?? null) === null) {
                    $undecided[(string) $e['key']] = true;
                }
            } elseif (($e['severity'] ?? null) === 'blocking' || ($e['blocking'] ?? false) === true) {
                $blockers[] = ['key' => (string) $e['key'], 'message' => (string) $e['message']];
            }
        }
        $ready = [];
        $notReady = [];
        $roster = [];
        $total = 0;
        $holds = [];
        $exceptionsHandedOver = [];
        foreach ((array) $plan['items'] as $r) {
            $staff = (int) ($r['staff_id'] ?? $r['writer_id'] ?? 0);
            if (($r['status'] ?? null) === 'planned' && $staff > 0) {
                $total++;
                $roster[(string) $r['key']] = $staff;
            }
            if (($staffIds !== [] && ! in_array($staff, $staffIds, true)) || ($onlySites !== [] && ! in_array((int) $r['site_id'], $onlySites, true))
                || ($keys !== [] && ! in_array((string) $r['key'], $keys, true))) {
                continue;
            }
            $row = ['key' => (string) $r['key'], 'ref' => (string) $r['ref'], 'plan_ref' => (string) $r['plan_ref'], 'site_id' => (int) $r['site_id'], 'domain' => $r['domain'] ?? null,
                'kind' => (string) $r['kind'], 'title' => (string) $r['title'], 'keyword' => (string) $r['keyword'], 'staff_id' => $staff ?: null, 'staff_name' => $names[$staff] ?? null];
            $reason = match (true) {
                ($r['status'] ?? null) !== 'planned' => (string) $r['status'],
                $staff <= 0 => 'unplaced',
                array_intersect((array) $r['exception_keys'], array_map('strval', array_keys($undecided))) !== [] => 'decision_open',
                default => $r['refusal'] ?? null,
            };
            if ($reason !== null) {
                $notReady[] = $row + ['reason' => $reason, 'message' => match ($reason) {
                    'held' => 'Đang tạm giữ vì trùng chủ đề với website khác',
                    'unplaced' => 'Chưa có nhân viên còn năng lực',
                    'decision_open' => 'Trùng chủ đề giữa các website, chờ quyết định',
                    default => PlanningExecutionService::refusalLabel($reason),
                }];
                continue;
            }
            $ready[] = $row;
            foreach ((array) $r['exception_keys'] as $key) {
                $exceptionsHandedOver[(string) $key] = (string) $r['key'];
            }
        }
        foreach ((array) $plan['items'] as $r) {
            foreach ((array) $r['exception_keys'] as $key) {
                if (($r['status'] ?? null) === 'held' && isset($exceptionsHandedOver[(string) $key])) {
                    $holds[(string) $r['key']] = $exceptionsHandedOver[(string) $key];
                }
            }
        }
        usort($ready, static fn (array $a, array $b): int => [$a['staff_id'], $a['site_id'], $a['ref']] <=> [$b['staff_id'], $b['site_id'], $b['ref']]);
        $sum = static function (string $by, string $label) use ($ready): array {
            $out = [];
            foreach ($ready as $i) {
                $out[$i[$by]] ??= [$by => $i[$by], $label => $i[$label], 'new' => 0, 'rewrite' => 0];
                $out[$i[$by]][$i['kind']]++;
            }

            return array_values($out);
        };
        // How often one of these items was handed over before: items returned to the plan are a new part, not a replay.
        // Parts of other employees do not change it, so two Managers can hand over different parts at the same time.
        $batches = (array) ($this->sessionMeta($session)['handoffs'][$month] ?? []);
        $readyKeys = array_column($ready, 'key');
        $core = [
            'month' => $month,
            'revision' => (int) $show['current_revision'],
            'context_ref' => $plan['approval']['context_ref'] ?? null,
            'new_percent' => $plan['approval']['new_percent'] ?? null,
            'round' => count(array_filter($batches, static fn ($b): bool => array_intersect(array_column((array) ($b['items'] ?? []), 'key'), $readyKeys) !== [])),
            'items' => array_map(static fn (array $i): array => [$i['plan_ref'], $i['key'], $i['kind'], $i['staff_id']], $ready),
        ];

        return [
            'view' => [
                'session_ref' => $sessionRef,
                'month' => $month,
                'revision' => $core['revision'],
                'part' => count($batches) + 1,
                'items' => $ready,
                'not_ready' => $notReady,
                'by_staff' => $sum('staff_id', 'staff_name'),
                'by_site' => $sum('site_id', 'domain'),
                'blockers' => $blockers,
                'planned_total' => $total,
                'remaining' => $total - count($ready),
                'hash' => hash('sha256', (string) json_encode($core)),
                'creates_draft' => false,
                'publishes_wordpress' => false,
            ],
            'holds' => $holds,
            'roster' => ['revision' => $core['revision'], 'staff' => $roster],
        ];
    }

    /**
     * Frozen Work Plan of a month against the current data. Returns the items still to assign
     * (plan_ref → staff → refs), how many are already assigned as approved, and every conflict.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $show
     * @param  array<string, mixed>  $frozen
     * @return array{0: array<string, array<int, list<string>>>, 1: int, 2: list<array{ref: string, reason: string}>}
     */
    private function frozenWorkPlanCheck(int $ownerId, array $siteIds, object $session, array $show, string $month, array $frozen): array
    {
        $conflicts = [];
        if ((int) ($frozen['revision'] ?? -1) !== (int) $show['current_revision']) {
            $conflicts[] = ['ref' => 'revision', 'reason' => 'revision_changed'];
        }
        $settingsNew = (int) $this->capacity->ownerSettings($ownerId)['new_percent'];
        if ((int) ($frozen['new_percent'] ?? -1) !== $settingsNew) {
            $conflicts[] = ['ref' => 'settings', 'reason' => 'mix_settings_changed'];
        }
        $plans = [];
        foreach ($this->childPlans((int) $session->id, (int) $show['current_revision']) as $plan) {
            $plans[(string) $plan->plan_ref] = $plan;
        }
        [, $need] = $this->monthNeed($session, $show, $month);
        $snap = $this->capacity->snapshot($ownerId, $month);
        $this->capacity->assertUsageAvailable($snap);
        $room = [];
        foreach ((array) $snap['writers'] as $w) {
            $room[(int) $w['id']] = ['total' => (int) ($w['remaining'] ?? 0), 'new' => (int) ($w['remaining_new'] ?? 0), 'rewrite' => (int) ($w['remaining_rewrite'] ?? 0)];
        }
        $eligible = $this->capacity->writerIdsForOwner($ownerId);
        $itemsByPlan = [];
        $refusals = [];
        $pending = [];
        $done = 0;
        $load = [];
        $siteNeed = [];
        foreach ((array) $frozen['items'] as $row) {
            $ref = (string) $row['ref'];
            $planRef = (string) $row['plan_ref'];
            $staffId = (int) $row['staff_id'];
            $siteId = (int) $row['site_id'];
            $kind = (string) $row['kind'];
            $plan = $plans[$planRef] ?? null;
            if ($plan === null) {
                $conflicts[] = ['ref' => $ref, 'reason' => 'plan_not_in_approved_revision'];
                continue;
            }
            if (! isset($itemsByPlan[$planRef])) {
                $itemsByPlan[$planRef] = $plan->items()->get()->keyBy(static fn (SeoContentPlanItem $i): string => $i->ref());
                $refusals += $this->execution->refusals($itemsByPlan[$planRef]->whereNull('task_id'));
            }
            $item = $itemsByPlan[$planRef][$ref] ?? null;
            if (! $item instanceof SeoContentPlanItem || (int) $item->site_id !== $siteId || (string) $item->kind !== $kind) {
                $conflicts[] = ['ref' => $ref, 'reason' => 'item_changed'];
                continue;
            }
            if ($item->task_id) {
                // Handed over once is handed over: another employee, a cancelled or a deleted task is a decision made in
                // the Content Project. It is reported (deploymentProgress), never made again and never stops the rest.
                $task = SeoProjectTask::query()->find($item->task_id);
                if ($task instanceof SeoProjectTask && (int) $task->site_id !== $siteId) {
                    $conflicts[] = ['ref' => $ref, 'reason' => 'assigned_differently'];
                } else {
                    $done++;
                }
                continue;
            }
            if (! in_array($item->state, [SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA], true)) {
                $conflicts[] = ['ref' => $ref, 'reason' => 'item_state_'.$item->state];
                continue;
            }
            if (! in_array($siteId, $siteIds, true)) {
                $conflicts[] = ['ref' => $ref, 'reason' => 'site_out_of_scope'];
                continue;
            }
            $refusal = $refusals[(int) $item->id] ?? $this->capacity->staffRefusal($ownerId, $staffId, $siteId, $eligible);
            if ($refusal !== null) {
                $conflicts[] = ['ref' => $ref, 'reason' => $refusal];
                continue;
            }
            $load[$staffId]['total'] = ($load[$staffId]['total'] ?? 0) + 1;
            $load[$staffId][$kind] = ($load[$staffId][$kind] ?? 0) + 1;
            $siteNeed[$siteId][$kind] = ($siteNeed[$siteId][$kind] ?? 0) + 1;
            $pending[$planRef][$staffId][] = $ref;
        }
        foreach ($load as $staffId => $l) {
            foreach (['total', 'new', 'rewrite'] as $k) {
                if (($l[$k] ?? 0) > ($room[$staffId][$k] ?? 0)) {
                    $conflicts[] = ['ref' => 'staff:'.$staffId, 'reason' => 'capacity_'.$k.'_exceeded'];
                }
            }
        }
        // Never beyond what the month still needs per website and kind (keeps the Settings mix; no REWRITE for NEW).
        foreach ($siteNeed as $siteId => $byKind) {
            foreach ($byKind as $kind => $n) {
                if ($n > (int) ($need[$siteId][$kind] ?? 0)) {
                    $conflicts[] = ['ref' => 'site:'.$siteId.':'.$kind, 'reason' => 'beyond_month_need'];
                }
            }
        }

        return [$pending, $done, $conflicts];
    }

    /**
     * Websites of this session (its current revision), all of them still within the actor's scope. Context, reads,
     * assessments and assignments of a session never use another website set.
     *
     * @param  list<int>  $siteIds
     * @return list<int>
     */
    private function sessionSites(int $ownerId, array $siteIds, object $session): array
    {
        // The websites the session was started for; older sessions fall back to the current revision allocations.
        $fixed = array_values(array_unique(array_filter(array_map('intval', (array) ($this->sessionMeta($session)['data_sources']['site_ids'] ?? [])))));
        if ($fixed !== []) {
            sort($fixed);
            $outside = array_diff($fixed, array_map('intval', $siteIds));
            if ($outside !== []) {
                throw new \InvalidArgumentException('Phiên kế hoạch có website ngoài quyền hiện tại ('.implode(', ', $outside).').');
            }

            return $fixed;
        }
        $revision = DB::connection('omi_seo_ai')->table('seo_planning_session_revisions')->where('session_id', $session->id)
            ->where('revision', (int) $session->current_revision)->first();
        $own = [];
        foreach ((array) (json_decode((string) ($revision->allocations ?? '[]'), true) ?: []) as $row) {
            if (is_array($row) && (int) ($row['site_id'] ?? 0) > 0) {
                $own[(int) $row['site_id']] = true;
            }
        }
        $own = array_keys($own);
        sort($own);
        if ($own === []) {
            return array_values(array_map('intval', $siteIds));
        }
        $outside = array_diff($own, array_map('intval', $siteIds));
        if ($outside !== []) {
            throw new \InvalidArgumentException('Phiên kế hoạch có website ngoài quyền hiện tại ('.implode(', ', $outside).').');
        }

        return $own;
    }

    /**
     * The research, direction, strategy and keywords the plan rests on must still be the analysed ones. Published
     * articles do not count here: writing the plan's own rewrites and daily publishing change their number, and every
     * item is checked on its own when it is handed over. Returns the basis ref to keep with the plan.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $show
     */
    private function assertContextCurrent(int $ownerId, array $siteIds, array $show, object $session): string
    {
        $analysed = $show['agent_proposal']['context_ref'] ?? null;
        $cluster = app(PlanningAgentContextService::class)->cluster($ownerId, $siteIds);
        $current = $cluster['context_ref'];
        // Plans analysed before the basis was kept: confirmed once below, then remembered at the first hand-over.
        $basis = $show['agent_proposal']['context_basis_ref'] ?? $this->sessionMeta($session)['context_basis_ref'] ?? null;
        $same = $analysed !== null && ($current === $analysed || ($basis !== null
            ? $basis === $cluster['basis_ref']
            : PlanningAgentContextService::refWithInventory($cluster['sites'], $this->ownInventoryChange($session, $show)) === $analysed));
        if (! $same) {
            throw new \RuntimeException('AGENT_CONTEXT_STALE: Dữ liệu Prepare (Industry Context, Market Research, Website Direction, Master Strategy hoặc Keyword Foundation) đã đổi hoặc chưa được phân tích ('.($analysed ?? 'chưa có').' → '.$current.'). Phân tích lại trước khi giao bài.');
        }

        return $cluster['basis_ref'];
    }

    /**
     * Published articles per website this plan itself moved since the analysis: a rewrite waiting for review is not
     * published now (+1 restores it), a new article already published was not there before (-1).
     *
     * @param  array<string, mixed>  $show
     * @return array<int, int>
     */
    private function ownInventoryChange(object $session, array $show): array
    {
        $planIds = array_map(static fn (SeoContentPlan $p): int => (int) $p->id, $this->childPlans((int) $session->id, (int) $show['current_revision']));
        $out = [];
        $rows = DB::connection('omi_seo_ai')->table('seo_content_plan_items as i')->join('seo_project_tasks as t', 't.id', '=', 'i.task_id')
            ->join('articles as a', 'a.id', '=', 't.article_id')->whereIn('i.plan_id', $planIds)->get(['i.site_id', 'i.kind', 'a.status']);
        foreach ($rows as $row) {
            $published = in_array((string) $row->status, SeoArticle::PUBLISHED_STATUSES, true);
            if ($published === ((string) $row->kind === 'new')) {
                $out[(int) $row->site_id] = ($out[(int) $row->site_id] ?? 0) + ($published ? -1 : 1);
            }
        }

        return $out;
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

        $frozen = $this->sessionMeta($session)['approved_work_plans'][$month] ?? null;

        return $this->buildWorkPlan($ownerId, $siteIds, $session, $show, $month) + [
            'approved' => is_array($frozen) ? ['hash' => $frozen['hash'], 'items' => count((array) $frozen['items']), 'approved_at' => $frozen['approved_at'] ?? null, 'approved_by' => $frozen['approved_by'] ?? null] : null,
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
        // The session's own websites (current revision), never a wider actor scope.
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
        if (! in_array($siteId, $siteIds, true)) {
            throw new \InvalidArgumentException('Website không thuộc phiên kế hoạch.');
        }
        $topic = $topic !== null ? mb_substr(trim($topic), 0, 120) : null;
        $topic = $topic === '' ? null : $topic;
        $service = app(PlanningAgentContextService::class);
        $payload = $service->site($siteId, $topic, $this->siteDomains([$siteId])[$siteId] ?? null);
        $contextRef = $service->cluster($ownerId, $siteIds)['context_ref'];
        // GSC of this website from the session snapshot (current revision): gsc:<site>:r<revision>, citable only when
        // the website has synced data.
        $show = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        $gsc = null;
        foreach ((array) ($show['gsc_snapshot']['sites'] ?? []) as $row) {
            if (is_array($row) && (int) ($row['site_id'] ?? 0) === $siteId) {
                $gsc = $row;
            }
        }
        $gscUsable = is_array($gsc) && ! ($gsc['blank'] ?? false) && in_array($gsc['coverage']['status'] ?? null, ['ready', 'partial', 'short'], true);
        $payload['gsc'] = is_array($gsc) ? ['metrics' => $gsc['metrics'] ?? null, 'performance' => $gsc['performance'] ?? null, 'coverage' => $gsc['coverage'] ?? null, 'blank' => $gsc['blank'] ?? false] : null;
        $payload['cite']['gsc'] = $gscUsable ? self::gscRef($siteId, $gsc) : null;
        if ($payload['cite']['gsc'] !== null) {
            $payload['cite']['all'][] = $payload['cite']['gsc'];
        }
        $readId = 'rd_'.Str::lower(Str::random(12));
        $this->updateMeta((int) $session->id, function (array $meta) use ($readId, $runId, $siteId, $topic, $contextRef, $payload): array {
            $reads = (array) ($meta['context_reads'] ?? []);
            $reads[] = ['read_id' => $readId, 'run_id' => $runId, 'site_id' => $siteId, 'topic' => $topic, 'context_ref' => $contextRef,
                'refs' => $payload['cite']['all'], 'prepare_complete' => $payload['prepare_complete'],
                'market_research_approved' => $payload['market_research_approved'] ?? false, 'at' => now()->toIso8601String()];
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
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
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
        $topicInventory = [];
        foreach ($reads as $r) {
            foreach ((array) ($r['refs'] ?? []) as $ref) {
                $readRefs[(string) $ref] = true;
                // Inventory refs count only for the topic they were read for.
                if (str_starts_with((string) $ref, 'inv:') && is_string($r['topic'] ?? null)) {
                    $topicInventory[PlanningCandidatePoolService::fold((string) $r['topic'])][(string) $ref] = true;
                }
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
            $why = $this->assessmentProblem($a, $open[$key] ?? null, $readSites, $completeSites, $readRefs, $topicInventory);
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
    private function assessmentProblem(mixed $a, ?array $exception, array $readSites, array $completeSites, array $readRefs, array $topicInventory = []): ?string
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
        $topicRefs = $topicInventory[PlanningCandidatePoolService::fold((string) ($exception['topic'] ?? ''))] ?? [];
        $inventorySites = [];
        foreach ($basis as $b) {
            $ref = (string) ($b['ref'] ?? '');
            if (! isset($readRefs[$ref])) {
                return 'basis_not_from_tool:'.mb_substr($ref, 0, 60);
            }
            if (str_starts_with($ref, 'inv:')) {
                if (! isset($topicRefs[$ref])) {
                    return 'inventory_not_for_topic:'.mb_substr($ref, 0, 60);
                }
                $inventorySites[(int) explode(':', $ref)[1]] = true;
            }
            $src = PlanningAgentContextService::citeSource($ref);
            if ($src === null || ! in_array($src['site_id'], $sites, true)) {
                return 'basis_outside_duplicate:'.mb_substr($ref, 0, 60);
            }
            $sources[$src['source'] === 'master_strategy_topic' ? 'master_strategy' : $src['source']] = true;
            if (str_starts_with($decision, 'keep_site:') && $src['site_id'] === (int) substr($decision, 10)) {
                $keptSiteBacked = true;
            }
        }
        $missing = array_values(array_diff(PlanningWorkBreakdownService::ASSESSMENT_SOURCES, array_keys($sources)));
        if ($missing !== []) {
            return 'basis_missing_source:'.implode(',', $missing);
        }
        // Every website of the duplicate is compared on its own inventory for this topic.
        foreach ($sites as $siteId) {
            if (! isset($inventorySites[$siteId])) {
                return 'inventory_missing:site_'.$siteId;
            }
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

    /**
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $show
     * @return array<string, mixed>
     */
    private function buildWorkPlan(int $ownerId, array $siteIds, object $session, array $show, string $month): array
    {
        $siteIds = $this->sessionSites($ownerId, $siteIds, $session);
        $service = app(PlanningWorkBreakdownService::class);
        [$plans, $need] = $this->monthNeed($session, $show, $month);
        $domains = $this->siteDomains($siteIds);
        $rows = [];
        $keywordIds = [];
        $refusals = [];
        $openTasks = [];
        foreach ($plans as $plan) {
            $items = [];
            $planItems = $plan->items()->orderBy('id')->get();
            $refused = $this->execution->refusals($planItems->filter(static fn (SeoContentPlanItem $i): bool => ! $i->task_id && in_array($i->state, [SeoContentPlanItem::STATE_CANDIDATE, SeoContentPlanItem::STATE_IDEA], true)));
            foreach ($planItems as $item) {
                $key = (int) $item->site_id.':'.$item->ref();
                $refusal = $refused[(int) $item->id] ?? null;
                if (in_array($refusal, ['keyword_open_task', 'article_open_task'], true)) {
                    // Another live task already does this work: the item stays in the plan but is not planned again.
                    $openTasks[] = $key;
                    continue;
                }
                $refusals[$key] = $refusal;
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
        // Parts of this month already handed over: the rest keeps its employee, and a topic handed over for one website
        // stays on hold on the others (until that item returns to the plan).
        $roster = (array) ($this->sessionMeta($session)['work_plan_rosters'][$month] ?? []);
        $openKeys = array_flip(array_map(static fn (array $s): string => $s['site_id'].':'.$s['ref'], $selected));
        $heldBy = [];
        foreach ((array) ($this->sessionMeta($session)['handoffs'][$month] ?? []) as $batch) {
            foreach ((array) ($batch['holds'] ?? []) as $held => $by) {
                if (! isset($openKeys[(string) $by])) {
                    $heldBy[(string) $held] = (string) $by;
                }
            }
        }
        $built = $service->build($selected, (array) $snap['writers'], [
            'pinned' => (int) ($roster['revision'] ?? -1) === (int) $show['current_revision'] ? (array) ($roster['staff'] ?? []) : [],
            'held_by' => $heldBy,
            'month' => $month,
            'today' => $this->today(),
            'decisions' => $decisions,
            'assessments' => $assessments,
        ]);
        foreach ($built['items'] as $i => $r) {
            $built['items'][$i]['refusal'] = $refusals[(string) $r['key']] ?? null;
        }
        if ($openTasks !== []) {
            $built['exceptions'][] = [
                'key' => 'open_task:items', 'type' => 'open_task_duplicate', 'severity' => 'warning', 'decision_required' => false, 'decision' => null, 'items' => $openTasks,
                'message' => count($openTasks).' mục không đưa vào bảng phân công vì từ khóa đã có bài viết mới, hoặc bài viết đang được làm ở mục khác.',
                'recommendation' => 'Kiểm tra mục đó trong Content Project hoặc kho lưu trữ; bỏ mục trùng khỏi kế hoạch nếu không cần.',
            ];
            $built['owner_review']['warnings']++;
        }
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

        // What the Owner approves when confirming "Giao bài tháng": exactly these items, employees, websites and kinds
        // for this revision, context and Settings mix. Deploy freezes it and assigns nothing else.
        $approved = [];
        foreach ((array) $built['items'] as $r) {
            $staff = $r['staff_id'] ?? $r['writer_id'] ?? null;
            if (($r['status'] ?? null) === 'planned' && $staff !== null) {
                $approved[] = ['plan_ref' => (string) $r['plan_ref'], 'ref' => (string) $r['ref'], 'site_id' => (int) $r['site_id'], 'kind' => (string) $r['kind'], 'staff_id' => (int) $staff];
            }
        }
        usort($approved, static fn (array $a, array $b): int => [$a['plan_ref'], $a['ref']] <=> [$b['plan_ref'], $b['ref']]);
        $core = [
            'month' => $month,
            'revision' => (int) $show['current_revision'],
            'context_ref' => $sessionRef,
            'new_percent' => (int) $mix['session_new_percent'],
            'items' => $approved,
        ];
        $built['approval'] = $core + [
            'hash' => hash('sha256', (string) json_encode($core)),
            'version' => $built['version'] ?? null,
            'held' => (int) ($built['totals']['held'] ?? 0),
            'unplaced' => (int) ($built['totals']['unplaced'] ?? 0),
        ];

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
        $counted = PlanningCountedPlanService::idsFor($this->sessionMeta($session), $month);
        foreach ($this->assignedCounts(array_values(array_unique(array_merge($planIds, $counted))), $month) as $siteId => $byKind) {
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
        $open = $plan->items()->orderBy('id')->get()->filter(static fn (SeoContentPlanItem $i): bool => ! $i->task_id && $i->state === SeoContentPlanItem::STATE_IDEA);
        $refusals = $this->execution->refusals($open);
        foreach ($open as $item) {
            if (! isset($refusals[(int) $item->id])) {
                $refs[] = $item->ref();
            }
        }
        if ($refs === [] && $refusals !== []) {
            throw new \InvalidArgumentException('Không có mục nào chuyển được: '.implode('; ', array_map(PlanningExecutionService::refusalLabel(...), array_values(array_unique($refusals)))).'.');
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

    /**
     * Articles approved Owner-wide sessions still need this month and have not been assigned yet.
     *
     * @param  list<int>  $exceptIds  Sessions left out of the count.
     */
    public function reservedForSessions(int $ownerId, string $month, array $exceptIds = []): int
    {
        $reserved = 0;
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('status', 'approved')->whereNotIn('id', $exceptIds)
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
            $planIds = array_values(array_unique(array_merge($planIds, PlanningCountedPlanService::idsFor($session->meta, $month))));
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
        $month = $this->planMonth($session);
        $current = substr($this->today(), 0, 7);
        $settings = $this->capacity->ownerSettings($ownerId);
        $base = [
            'today' => $this->today(),
            'timezone' => $this->timezone(),
            'durations' => self::DURATIONS,
            'defaults' => ['duration_months' => 1, 'new_percent' => (int) $settings['new_percent']],
            'site_count' => count($siteIds),
            'capacity' => $this->boardCapacity($ownerId, $month),
            // Readiness comes from the backend gate only; the Desktop renders it as is.
            'prepare' => $this->gate()->cached($ownerId, $siteIds),
            'trial_sessions' => $this->trialSessions($ownerId),
            'open_sessions' => $this->openSessions($ownerId),
            'months_ahead' => self::MONTHS_AHEAD,
        ];
        // Standalone plans are always handed over in the current month.
        $base['standalone'] = $this->standalone($ownerId, $siteIds, $session, $month === $current ? $base['capacity'] : $this->boardCapacity($ownerId, $current));
        if ($session !== null && in_array($this->phase($session), ['analyzing', 'review'], true)) {
            // Approving this plan replaces the overlapping ones: what they still hold is available to it.
            $base['capacity']['reserved_for_sessions'] = $this->reservedForSessions($ownerId, $month, $this->sessions->replacedBy($session));
        }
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
            'handoffs' => array_map(static fn (array $parts): array => array_map(static fn (array $p): array => array_diff_key($p, ['items' => 1, 'holds' => 1, 'hash' => 1]), $parts), (array) ($meta['handoffs'] ?? [])),
            'progress' => in_array($phase, ['deploying', 'completed'], true) ? $this->deploymentProgress($ownerId, $siteIds, (int) $session->id, $show, $childPlans) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function boardCapacity(int $ownerId, string $month): array
    {
        $capacity = $this->capacity->snapshot($ownerId, $month);

        return [
            'month' => $month,
            'writers' => count(array_filter((array) $capacity['writers'], static fn (array $w): bool => ($w['counted'] ?? false) === true && (int) ($w['capacity'] ?? 0) > 0)),
            'total' => $capacity['team_capacity'],
            'used' => $capacity['team_used'],
            'remaining' => $capacity['team_remaining'],
            'usage_available' => $capacity['usage_available'],
            'usage_error' => $capacity['usage_error'],
            'reserved_for_sessions' => $this->reservedForSessions($ownerId, $month),
        ];
    }

    /**
     * Kế hoạch lẻ next to the overview plan: own list, compared for duplicates and staff capacity.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $capacity
     * @return array<string, mixed>
     */
    private function standalone(int $ownerId, array $siteIds, ?object $session, array $capacity): array
    {
        try {
            $free = ($capacity['usage_available'] ?? false) === true ? max(0, (int) $capacity['remaining'] - (int) $capacity['reserved_for_sessions']) : null;

            return app(PlanningStandaloneService::class)->compare($ownerId, $siteIds, $session === null ? [] : $this->childPlans((int) $session->id, (int) $session->current_revision), $free);
        } catch (\Throwable $e) {
            Log::warning('planning.standalone.compare_failed', ['error' => $e->getMessage()]);

            return ['available' => false];
        }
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
                ->get();
            foreach ($rows as $p) {
                $projects[(int) $p->user_id][] = ['id' => (int) $p->id, 'name' => (string) $p->name, 'project_type' => SeoProject::normalizeProjectType($p->project_type ?? null), 'status' => (string) $p->status, 'tasks' => (int) $p->total_tasks, 'archived' => $p->archived_at !== null];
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
        // The approved plan that covers this month, which need not be the newest one: a plan can be made ahead.
        $active = null;
        foreach ($this->activeSessions($ownerId) as $s) {
            if ((string) $s->status === 'approved' && (string) $s->period_start <= $month && (string) $s->period_end >= $month) {
                $active = $s;
                break;
            }
        }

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
            'session_ref' => $active === null ? null : (string) $active->session_ref,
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
            'products' => isset($meta['site_products']) ? array_sum((array) $meta['site_products']) : null,
            'mix_reason' => $meta['mix_reason'] ?? null,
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
        $planIds = array_values(array_unique(array_merge($planIds, PlanningCountedPlanService::idsFor(DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('id', $sessionId)->value('meta')))));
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
            'dropped' => $this->droppedTasks($records->where('status', 'assigned')),
        ];
    }

    /**
     * Handed-over items whose task was cancelled or deleted in its Content Project afterwards.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $records  execution records
     * @return list<array{task_id: int, site_id: int, kind: string, title: string, state: string}>
     */
    private function droppedTasks(\Illuminate\Support\Collection $records): array
    {
        $out = [];
        foreach ($records->filter(static fn (object $r): bool => (int) $r->task_id > 0)->chunk(500) as $chunk) {
            $tasks = SeoProjectTask::withTrashed()->whereIn('id', $chunk->pluck('task_id')->all())->get(['id', 'title', 'keyword', 'source_content', 'status', 'deleted_at'])->keyBy('id');
            foreach ($chunk as $record) {
                $task = $tasks[(int) $record->task_id] ?? null;
                $state = $task === null || $task->trashed() ? 'deleted' : ((string) $task->status === SeoProjectTask::STATUS_CANCELLED ? 'cancelled' : null);
                if ($state !== null) {
                    $out[] = ['task_id' => (int) $record->task_id, 'site_id' => (int) $record->site_id, 'kind' => (string) $record->kind,
                        'title' => (string) ($task?->title ?: $task?->keyword ?: $task?->source_content ?: '#'.$record->task_id), 'state' => $state];
                }
            }
        }

        return $out;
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
    private function validateChildPlans(array $rows, array $siteIds, array $topicRefs = []): array
    {
        $out = [];
        foreach (array_slice($rows, 0, 20, true) as $i => $row) {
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
                $sites[] = ['site_id' => $id, 'count' => max(0, (int) ($s['count'] ?? 0)), 'product_count' => max(0, (int) ($s['product_count'] ?? 0)), 'topic_refs' => $topicRefs[$i.':'.$id] ?? []];
            }
            $out[] = [
                'group' => $group,
                'title' => mb_substr(trim((string) ($row['title'] ?? '')), 0, 200),
                'goal' => mb_substr(trim((string) ($row['goal'] ?? '')), 0, 600),
                'topics' => array_values(array_slice(array_map(static fn ($t): string => mb_substr(trim((string) $t), 0, 120), (array) ($row['topics'] ?? [])), 0, 12)),
                'sites' => $sites,
                'mix_reason' => mb_substr(trim((string) ($row['mix_reason'] ?? '')), 0, 1000),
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
        return $this->activeSessions($ownerId)[0] ?? null;
    }

    /** @return list<array<string, mixed>> plans that can still be worked on, newest first: this month's and those made ahead */
    private function openSessions(int $ownerId): array
    {
        return array_map(fn (object $s): array => [
            'session_ref' => (string) $s->session_ref, 'title' => (string) $s->title, 'phase' => $this->phase($s),
            'period_start' => (string) $s->period_start, 'period_end' => (string) $s->period_end,
        ], $this->activeSessions($ownerId));
    }

    /** @return list<object> */
    private function activeSessions(int $ownerId): array
    {
        $out = [];
        foreach (DB::connection('omi_seo_ai')->table('seo_planning_sessions')->where('owner_user_id', $ownerId)
            ->whereIn('status', ['draft', 'approved'])->orderByDesc('id')->limit(20)->get() as $session) {
            if (! in_array($this->phase($session), ['analyzing', 'review', 'deploying'], true)) {
                continue;
            }
            // A trial session created without the Prepare gate never blocks a valid new session.
            if ((string) $session->status !== 'approved' && ($this->eligibility($session)['eligible'] ?? false) !== true) {
                continue;
            }

            $out[] = $session;
        }

        return $out;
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

    private function monthIsPast(string $month): bool
    {
        return $month < substr($this->today(), 0, 7);
    }

    private static function monthPastMessage(string $month): string
    {
        return 'Tháng '.$month.' đã kết thúc, không giao thêm từ kế hoạch này. Đưa các mục chưa giao vào kế hoạch tháng mới.';
    }

    /** Call it once the session row is locked: the month can end while a hand-over waits for the row. */
    private function assertMonthOpen(string $month): void
    {
        if ($this->monthIsPast($month)) {
            throw new \RuntimeException('PLAN_MONTH_PAST: '.self::monthPastMessage($month));
        }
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
