<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService;

/**
 * Strict Prepare gate for the Owner-wide plan. The backend is the only place that decides readiness.
 *
 * Every website in the plan scope must have, at the moment of the check:
 *  1. Industry Context valid (Step 0 ready: 4 branches + semantic Skill Catalog + Manager confirm).
 *  2. Website Direction confirmed for the website AND for the whole cluster.
 *  3. Master Strategy confirmed, active, not legacy, not from an outdated methodology, not older than the
 *     confirmed Website Direction.
 *  4. Keyword Foundation valid and unlocked (current methodology run).
 *  5. No required dependency unavailable or failed.
 * Market Research (Step 1.5) is reported through PlanningMarketResearchReadiness. Not bound: "not_implemented".
 * Bound: gate mode (MarketResearchFeature) decides — enforce = required/blocking, advisory = evaluated and shown
 * but not blocking, off = "disabled". It is never reported as PASS without an approved snapshot.
 *
 * Fail closed: a status that cannot be read blocks the website.
 */
final class PlanningPrepareGate
{
    public const VERSION = 'planning-prepare-gate.v1';

    public const STEPS = [
        'industry_context' => ['label' => 'Industry Context', 'view' => 'industry'],
        'website_direction' => ['label' => 'Định hướng website (toàn cụm)', 'view' => 'website-strategy'],
        'master_strategy' => ['label' => 'Master Strategy', 'view' => 'master-strategy'],
        'keyword_foundation' => ['label' => 'Keyword Foundation', 'view' => 'foundation'],
        'dependencies' => ['label' => 'Phụ thuộc bắt buộc', 'view' => 'prepare'],
    ];

    public const REASONS = [
        'prepare_status_unavailable' => 'Không đọc được trạng thái Prepare của website.',
        'industry_context_required' => 'Industry Context chưa hoàn tất hoặc chưa được Manager xác nhận.',
        'website_direction_required' => 'Website chưa xác nhận Định hướng website (định hướng + 5 tiêu chí).',
        'cluster_website_direction_required' => 'Định hướng website toàn cụm chưa xác nhận đủ.',
        'strategy_not_confirmed' => 'Master Strategy chưa được xác nhận.',
        'strategy_not_active' => 'Chưa có Master Strategy hiệu lực.',
        'strategy_legacy' => 'Master Strategy là bản legacy, cần tạo lại theo quy trình hiện hành.',
        'strategy_outdated_methodology' => 'Master Strategy/Foundation thuộc phương pháp cũ, cần khởi tạo lại.',
        'strategy_predates_website_direction' => 'Master Strategy được xác nhận trước Định hướng website hiện hành; cần cập nhật.',
        'website_direction_predates_market_research' => 'Định hướng website được xác nhận trước snapshot Market Research hiện hành; cần xem lại và xác nhận lại (Strategy, Keyword Foundation, Planning sẽ cập nhật theo).',
        'strategy_revision_mismatch' => 'Keyword Audit dùng phiên bản Master Strategy khác bản đã xác nhận.',
        'foundation_locked' => 'Keyword Foundation chưa được mở khóa (chưa Apply/Verify đạt).',
        'foundation_legacy_run' => 'Keyword Foundation đang gắn run của phương pháp cũ.',
        'foundation_apply_failed' => 'Keyword Foundation có mục Apply lỗi hoặc lỗi thời.',
        'market_research_required' => 'Market Research chưa hoàn tất.',
        'market_research_unavailable' => 'Không đọc được trạng thái Market Research.',
        'market_research_industry_required' => 'Website chưa gắn Industry Context nên chưa thể nghiên cứu thị trường.',
        'market_research_in_progress' => 'Market Research đang chờ agent nghiên cứu.',
        'market_research_review_pending' => 'Market Research đã có kết quả, chờ Owner duyệt.',
        'market_research_site_not_covered' => 'Snapshot Market Research hiện hành chưa bao gồm website này.',
        'market_research_stale_industry_context' => 'Industry Context đã đổi sau khi duyệt Market Research; cần refresh.',
        'market_research_expired' => 'Snapshot Market Research đã quá hạn; cần refresh.',
    ];

    /** @var (callable(int): array<string, mixed>)|null */
    private $statusProvider = null;

    /** Tests replace the per-site Prepare status source (same shape as SiteFoundationService::status). */
    public function setStatusProvider(?callable $provider): void
    {
        $this->statusProvider = $provider;
    }

    /**
     * Fresh readiness. Use before every mutation.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function evaluate(int $ownerId, array $siteIds): array
    {
        $siteIds = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        sort($siteIds);
        $domains = $this->domains($siteIds);
        $market = $this->marketResearch();
        $sites = [];
        foreach ($siteIds as $siteId) {
            $sites[] = $this->site($ownerId, $siteId, $domains[$siteId] ?? null, $market);
        }

        $steps = [];
        foreach (self::STEPS as $key => $def) {
            $blocked = array_values(array_filter($sites, static fn (array $s): bool => ! ($s['checks'][$key]['ok'] ?? false)));
            $steps[] = [
                'key' => $key,
                'label' => $def['label'],
                'required' => true,
                'ready' => $siteIds !== [] && $blocked === [],
                'ready_count' => count($sites) - count($blocked),
                'total' => count($sites),
                'blocked_site_ids' => array_map(static fn (array $s): int => $s['site_id'], $blocked),
                'blocked_domains' => array_map(static fn (array $s): string => (string) ($s['domain'] ?? 'site:'.$s['site_id']), $blocked),
                'cta' => ['view' => 'prepare', 'step' => $def['view']],
            ];
        }
        $marketStep = [
            'key' => 'market_research',
            'label' => 'Market Research (Step 1.5)',
            'required' => $market['required'],
            'ready' => $market['evaluated'] ? ($siteIds !== [] && array_filter($sites, static fn (array $s): bool => ! ($s['checks']['market_research']['ok'] ?? false)) === []) : null,
            'status' => $market['status'],
            'mode' => $market['mode'],
            'contract_version' => PlanningMarketResearchReadiness::CONTRACT_VERSION,
            'note' => match ($market['status']) {
                'required' => null,
                'advisory' => 'Chế độ advisory: Market Research được kiểm tra và hiển thị nhưng chưa chặn kế hoạch. Không tính là PASS khi chưa có snapshot đã duyệt.',
                'disabled' => 'Market Research đang tắt (SEO_MARKET_RESEARCH_GATE=off). Không tính là PASS.',
                default => 'Module chưa triển khai. Không tính là PASS; sẽ trở thành điều kiện bắt buộc khi module được triển khai.',
            },
            'cta' => ['view' => 'prepare', 'step' => 'market-research'],
        ];
        if ($market['evaluated']) {
            $blocked = array_values(array_filter($sites, static fn (array $s): bool => ! ($s['checks']['market_research']['ok'] ?? false)));
            $marketStep['ready_count'] = count($sites) - count($blocked);
            $marketStep['total'] = count($sites);
            $marketStep['blocked_site_ids'] = array_map(static fn (array $s): int => $s['site_id'], $blocked);
        }
        $steps[] = $marketStep;

        $blocking = [];
        foreach ($sites as $s) {
            foreach ($s['checks'] as $key => $check) {
                if (($check['required'] ?? true) && ! ($check['ok'] ?? false)) {
                    foreach ($check['reasons'] as $reason) {
                        $blocking[] = ['site_id' => $s['site_id'], 'domain' => $s['domain'], 'step' => $key, 'reason' => $reason, 'message' => self::REASONS[$reason] ?? $reason];
                    }
                }
            }
        }
        $readySites = count(array_filter($sites, static fn (array $s): bool => $s['ready']));
        $ready = $siteIds !== [] && $readySites === count($sites);
        $next = null;
        foreach ($steps as $step) {
            if (($step['required'] ?? false) && ($step['ready'] ?? false) !== true) {
                $next = ['step' => $step['key'], 'view' => $step['cta']['view'], 'prepare_step' => $step['cta']['step'], 'site_id' => $step['blocked_site_ids'][0] ?? null, 'label' => $step['label']];
                break;
            }
        }

        return [
            'version' => self::VERSION,
            'checked_at' => now()->toIso8601String(),
            'ready' => $ready,
            'status' => $ready ? 'ready' : 'blocked',
            'title' => $ready ? 'Prepare đã hoàn tất' : 'Chưa sẵn sàng lập kế hoạch',
            'message' => $ready
                ? 'Toàn bộ '.count($sites).' website đủ điều kiện Prepare.'
                : ($siteIds === [] ? 'Owner chưa có website trong phạm vi kế hoạch.' : $readySites.'/'.count($sites).' website đã hoàn tất Prepare. Hoàn tất Prepare trước khi tạo hoặc chạy kế hoạch tổng quan.'),
            'site_count' => count($sites),
            'ready_site_count' => $readySites,
            'steps' => $steps,
            'sites' => $sites,
            'blocking' => $blocking,
            'affected_site_ids' => array_values(array_map(static fn (array $s): int => $s['site_id'], array_filter($sites, static fn (array $s): bool => ! $s['ready']))),
            'affected_domains' => array_values(array_map(static fn (array $s): string => (string) ($s['domain'] ?? 'site:'.$s['site_id']), array_filter($sites, static fn (array $s): bool => ! $s['ready']))),
            'next_step' => $next,
            'cta' => $ready ? null : ['key' => 'prepare', 'label' => 'Hoàn tất Prepare', 'view' => 'prepare', 'step' => $next['prepare_step'] ?? 'industry', 'site_id' => $next['site_id'] ?? null],
            'market_research' => $market,
        ];
    }

    /**
     * Short-lived cache for read models that are polled (board). Mutations must call evaluate().
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function cached(int $ownerId, array $siteIds): array
    {
        if ($this->statusProvider !== null) {
            return $this->evaluate($ownerId, $siteIds);
        }
        $ids = array_values(array_unique(array_map('intval', $siteIds)));
        sort($ids);
        try {
            return Cache::remember('planning-prepare-gate:'.$ownerId.':'.md5(implode(',', $ids)), 15, fn (): array => $this->evaluate($ownerId, $ids));
        } catch (\Throwable) {
            return $this->evaluate($ownerId, $ids);
        }
    }

    /**
     * Throws when Prepare is not complete. Returns the fresh readiness otherwise.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function assertReady(int $ownerId, array $siteIds, string $action): array
    {
        $readiness = $this->evaluate($ownerId, $siteIds);
        if (! $readiness['ready']) {
            Log::info('planning.prepare_gate.blocked', ['owner' => $ownerId, 'action' => $action, 'ready_sites' => $readiness['ready_site_count'], 'sites' => $readiness['site_count']]);
            $missing = array_values(array_map(static fn (array $s): string => $s['label'], array_filter($readiness['steps'], static fn (array $s): bool => ($s['required'] ?? false) && ($s['ready'] ?? false) !== true)));
            throw new PlanningPrepareBlockedException(
                'Chưa sẵn sàng lập kế hoạch: '.$readiness['ready_site_count'].'/'.$readiness['site_count'].' website hoàn tất Prepare. Còn thiếu: '.implode(', ', $missing).'.',
                $readiness,
            );
        }

        return $readiness;
    }

    /**
     * Compact provenance kept on the session when the gate passes (versions the plan was generated against).
     *
     * @param  array<string, mixed>  $readiness
     * @return array<string, mixed>
     */
    public function provenance(array $readiness): array
    {
        return [
            'version' => self::VERSION,
            'passed' => (bool) ($readiness['ready'] ?? false),
            'checked_at' => $readiness['checked_at'] ?? now()->toIso8601String(),
            'site_ids' => array_map(static fn (array $s): int => (int) $s['site_id'], (array) ($readiness['sites'] ?? [])),
            'sites' => array_map(static fn (array $s): array => ['site_id' => $s['site_id'], 'domain' => $s['domain'], 'provenance' => $s['provenance']], (array) ($readiness['sites'] ?? [])),
            'market_research' => ['status' => $readiness['market_research']['status'] ?? null, 'required' => $readiness['market_research']['required'] ?? false, 'mode' => $readiness['market_research']['mode'] ?? null],
        ];
    }

    /** @return array<string, mixed> */
    private function site(int $ownerId, int $siteId, ?string $domain, array $market): array
    {
        try {
            $status = $this->statusProvider !== null
                ? ($this->statusProvider)($siteId)
                : app(SiteFoundationService::class)->status($siteId, false); // readiness only: no ledger coverage scan
        } catch (\Throwable $e) {
            Log::warning('planning.prepare_gate.status_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);
            $status = null;
        }
        $checks = $this->checks(is_array($status) ? $status : null);
        $warnings = [];
        $outdated = [];
        if ($market['evaluated']) {
            $checks['market_research'] = $this->marketCheck($ownerId, $siteId, $market['required']);
            $industryRow = is_array($status['industry_init'] ?? null) ? $status['industry_init'] : [];
            if (self::directionPredatesResearch($industryRow['direction_confirmed_at'] ?? null, $checks['market_research']['approved_at'] ?? null)) {
                // Research approved after the Direction was confirmed: everything built on that Direction is outdated.
                // History stays; the chain re-opens from Website Direction (Strategy/Foundation follow via their own rules).
                $outdated = ['website_direction', 'master_strategy', 'keyword_foundation', 'planning'];
                if ($market['required']) {
                    $checks['website_direction']['ok'] = false;
                    $checks['website_direction']['reasons'][] = 'website_direction_predates_market_research';
                } else {
                    $warnings[] = ['step' => 'website_direction', 'reason' => 'website_direction_predates_market_research', 'message' => self::REASONS['website_direction_predates_market_research']];
                }
            }
        }
        $ready = true;
        foreach ($checks as $check) {
            if (($check['required'] ?? true) && ! $check['ok']) {
                $ready = false;
            }
        }
        $industry = is_array($status['industry_init'] ?? null) ? $status['industry_init'] : [];
        $init = is_array($status['strategy_init'] ?? null) ? $status['strategy_init'] : [];

        return [
            'site_id' => $siteId,
            'domain' => $domain,
            'ready' => $ready,
            'missing' => array_keys(array_filter($checks, static fn (array $c): bool => ($c['required'] ?? true) && ! $c['ok'])),
            'checks' => $checks,
            'provenance' => [
                'industry_context_key' => $industry['industry_context_key'] ?? null,
                'industry_core_revision_id' => $industry['core_revision_id'] ?? null,
                'industry_confirmed_at' => $industry['confirmed_at'] ?? null,
                'website_direction_confirmed_at' => $industry['direction_confirmed_at'] ?? null,
                'cluster_direction' => isset($industry['cluster_direction_total_sites']) ? ($industry['cluster_direction_confirmed_count'] ?? 0).'/'.$industry['cluster_direction_total_sites'] : null,
                'strategy_active_version' => $status['strategy']['active_version'] ?? null,
                'strategy_confirmed_version' => $init['confirmed_version'] ?? null,
                'strategy_confirmed_at' => $init['confirmed_at'] ?? null,
                'audit_strategy_version' => $init['audit_strategy_version'] ?? null,
                'foundation_run_ref' => $status['run_ref'] ?? null,
                'foundation_unlocked_at' => $status['unlocked_at'] ?? null,
                'foundation_verified_at' => $status['verified_at'] ?? null,
                'methodology_version' => $status['methodology_version'] ?? null,
                'current_methodology' => $status['current_methodology'] ?? null,
                'foundation_gate' => $status['gate'] ?? null,
                'market_research_snapshot' => $checks['market_research']['version'] ?? null,
                'market_research_state' => $checks['market_research']['state'] ?? null,
                'market_research_approved_at' => $checks['market_research']['approved_at'] ?? null,
                'outdated_by_market_research' => $outdated,
            ],
            'warnings' => $warnings,
        ];
    }

    /**
     * The rules. Input has the SiteFoundationService::status() shape.
     *
     * @param  array<string, mixed>|null  $status
     * @return array<string, array{ok: bool, required: bool, reasons: list<string>}>
     */
    public function checks(?array $status): array
    {
        if ($status === null || ($status['state'] ?? null) === 'unavailable') {
            $fail = ['ok' => false, 'required' => true, 'reasons' => ['prepare_status_unavailable']];

            return array_fill_keys(array_keys(self::STEPS), $fail);
        }
        $reasons = array_values(array_map('strval', (array) ($status['reasons'] ?? [])));
        $industry = is_array($status['industry_init'] ?? null) ? $status['industry_init'] : [];
        $init = is_array($status['strategy_init'] ?? null) ? $status['strategy_init'] : [];
        $strategy = is_array($status['strategy'] ?? null) ? $status['strategy'] : [];
        $industryUnavailable = ($industry['state'] ?? null) === 'unavailable' || $industry === [];

        $industryOk = ! $industryUnavailable && ($industry['step0_ready'] ?? false) === true;

        $dirReasons = [];
        if (($industry['website_direction_confirmed'] ?? false) !== true) {
            $dirReasons[] = 'website_direction_required';
        }
        if (($industry['cluster_direction_ready'] ?? false) !== true) {
            $dirReasons[] = 'cluster_website_direction_required';
        }

        $stratReasons = [];
        $confirmedVersion = isset($init['confirmed_version']) ? (int) $init['confirmed_version'] : 0;
        if (($init['state'] ?? '') !== 'confirmed' || $confirmedVersion <= 0) {
            $stratReasons[] = 'strategy_not_confirmed';
        }
        if (($strategy['active_version'] ?? null) === null) {
            $stratReasons[] = 'strategy_not_active';
        }
        if (($strategy['active_legacy'] ?? false) === true) {
            $stratReasons[] = 'strategy_legacy';
        }
        if (($status['requires_reinit'] ?? false) === true || in_array('methodology_outdated', $reasons, true)) {
            $stratReasons[] = 'strategy_outdated_methodology';
        }
        if (in_array('strategy_revision_mismatch', $reasons, true)) {
            $stratReasons[] = 'strategy_revision_mismatch';
        }
        if ($stratReasons === [] && ! $this->strategyAfterDirection($init['confirmed_at'] ?? null, $industry['direction_confirmed_at'] ?? null)) {
            // Confirmed before the current Website Direction (or no confirmed direction at all): built on outdated input.
            $stratReasons[] = 'strategy_predates_website_direction';
        }

        $foundReasons = [];
        $gate = ($status['gate'] ?? true) !== false;
        $unlocked = ($status['unlocked'] ?? false) === true && ($gate ? ($status['unlocked_at'] ?? null) !== null : ($status['verified_at'] ?? null) !== null);
        if (! $unlocked) {
            $foundReasons[] = 'foundation_locked';
        }
        if (($status['legacy_execution'] ?? false) === true) {
            $foundReasons[] = 'foundation_legacy_run';
        }

        $depReasons = [];
        if ($industryUnavailable) {
            $depReasons[] = 'prepare_status_unavailable';
        }
        if (in_array('apply_failed_or_stale', $reasons, true)) {
            $depReasons[] = 'foundation_apply_failed';
        }
        if (in_array('industry_status_unavailable', (array) ($industry['reasons'] ?? []), true)) {
            $depReasons[] = 'prepare_status_unavailable';
        }

        return [
            'industry_context' => ['ok' => $industryOk, 'required' => true, 'reasons' => $industryOk ? [] : ['industry_context_required']],
            'website_direction' => ['ok' => $dirReasons === [], 'required' => true, 'reasons' => $dirReasons],
            'master_strategy' => ['ok' => $stratReasons === [], 'required' => true, 'reasons' => array_values(array_unique($stratReasons))],
            'keyword_foundation' => ['ok' => $foundReasons === [], 'required' => true, 'reasons' => $foundReasons],
            'dependencies' => ['ok' => $depReasons === [], 'required' => true, 'reasons' => array_values(array_unique($depReasons))],
        ];
    }

    /** True when an approved Market Research snapshot is newer than the confirmed Website Direction. */
    public static function directionPredatesResearch(mixed $directionAt, mixed $researchApprovedAt): bool
    {
        if ($directionAt === null || $directionAt === '' || $researchApprovedAt === null || $researchApprovedAt === '') {
            return false;
        }
        try {
            return Carbon::parse((string) $directionAt)->lessThan(Carbon::parse((string) $researchApprovedAt));
        } catch (\Throwable) {
            return false;
        }
    }

    private function strategyAfterDirection(mixed $strategyAt, mixed $directionAt): bool
    {
        if ($directionAt === null || $directionAt === '' || $strategyAt === null || $strategyAt === '') {
            return false;
        }
        try {
            return Carbon::parse((string) $strategyAt)->greaterThanOrEqualTo(Carbon::parse((string) $directionAt));
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{required: bool, evaluated: bool, status: string, mode: ?string, contract_version: string} */
    private function marketResearch(): array
    {
        $bound = app()->bound(PlanningMarketResearchReadiness::class);
        $mode = $bound ? \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchFeature::gateMode() : null;

        return [
            'required' => $mode === 'enforce',
            'evaluated' => in_array($mode, ['enforce', 'advisory'], true),
            'status' => match ($mode) {
                'enforce' => 'required',
                'advisory' => 'advisory',
                'off' => 'disabled',
                default => 'not_implemented',
            },
            'mode' => $mode,
            'contract_version' => PlanningMarketResearchReadiness::CONTRACT_VERSION,
        ];
    }

    /** @return array{ok: bool, required: bool, reasons: list<string>, state: ?string, version: ?string, approved_at: ?string} */
    private function marketCheck(int $ownerId, int $siteId, bool $required = true): array
    {
        try {
            $row = app(PlanningMarketResearchReadiness::class)->site($ownerId, $siteId);
        } catch (\Throwable) {
            return ['ok' => false, 'required' => $required, 'reasons' => ['market_research_unavailable'], 'state' => 'unavailable', 'version' => null, 'approved_at' => null];
        }
        $ok = ($row['ready'] ?? false) === true;

        return ['ok' => $ok, 'required' => $required, 'reasons' => $ok ? [] : (array_values((array) ($row['reasons'] ?? [])) ?: ['market_research_required']), 'state' => $row['state'] ?? null, 'version' => $row['version'] ?? null, 'approved_at' => $row['confirmed_at'] ?? null];
    }

    /**
     * @param  list<int>  $siteIds
     * @return array<int, string>
     */
    private function domains(array $siteIds): array
    {
        if ($siteIds === []) {
            return [];
        }
        try {
            return Site::query()->whereIn('id', $siteIds)->pluck('domain', 'id')->map(static fn ($d): string => (string) $d)->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
