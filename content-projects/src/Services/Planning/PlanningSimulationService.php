<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;

/**
 * Trial plan of one month: what the real plan would take, for which website and which employee, without making it.
 *
 * Read only. No session, plan, item, reservation, task, setting or Google sync is written, and no other session is
 * returned: a draft of another month only shows through the keywords and articles it really holds. The rules are those
 * of the real plan (month, capacity, mix, split, candidates, duplicates), called and never copied. What the real plan
 * has and this one has not is the Agent's direction, so its numbers may differ; `notes` says so.
 */
final class PlanningSimulationService
{
    public const VERSION = 'planning-simulation.v1';

    private const MAX_ARTICLES_PER_WRITER = 600;

    private const SAMPLES = 5;

    private const DUPLICATES = 100;

    /** Prepare the candidates are ranked with. Unreadable: the numbers of that website would be wrong, so there are none. */
    private const RANKING_LAYERS = ['master_strategy', 'keyword_foundation'];

    private const KIND = ['new' => 'bài viết mới', 'rewrite' => 'bài viết lại'];

    /** @var (callable(int, string, ?string, int): list<array<string, mixed>>)|null */
    private $candidates = null;

    public function __construct(
        private readonly PlanningCapacityService $capacity,
        private readonly PlanningPrepareGate $gate,
        private readonly PlanningWorkBreakdownService $breakdown,
        private readonly PlanningAutomationService $automation,
        private readonly PrepareLayerReader $layers,
    ) {}

    /** Tests replace the candidate source, as PlanningAutomationService::setCandidateProvider() does. */
    public function setCandidateProvider(?callable $provider): void
    {
        $this->candidates = $provider;
    }

    /**
     * @param  list<int>  $siteIds  websites the caller may see, in the order they are shown
     * @param  array{month?: ?string, articles_per_writer?: ?int, site_ids?: ?list<int>, site_weights?: ?array<int|string, float>, share_scope?: ?string, basis?: ?array<int|string, ?string>}  $input
     *         share_scope: 'cluster' = the websites asked for keep the share they have among all websites; else they get all free places
     *         basis: basis_ref per website of an earlier trial, to tell whether Prepare changed since
     * @return array<string, mixed>
     */
    public function simulate(int $ownerId, array $siteIds, array $input): array
    {
        $sites = PlanningSiteScope::pick($siteIds, $input['site_ids'] ?? null);
        $today = $this->automation->today();
        $month = PlanningMonthRules::start($input['month'] ?? null, $today);
        $perWriter = $this->articlesPerWriter($input['articles_per_writer'] ?? null);
        $settings = $this->capacity->ownerSettings($ownerId);
        $snap = $this->capacity->snapshot($ownerId, $month, [], $perWriter);
        // Used articles unknown: the real plan refuses too. Nobody is ever counted as completely free by mistake.
        $this->capacity->assertUsageAvailable($snap);
        $total = PlanningMonthRules::capacity($snap);
        $all = array_values(array_unique(array_map('intval', $siteIds)));
        $cluster = ($input['share_scope'] ?? null) === 'cluster' && count($sites) < count($all);
        [$weights, $source] = $this->weights($ownerId, $cluster ? $all : $sites, $input['site_weights'] ?? null, (array) $settings['site_weights']);
        $targets = PlanningMonthRules::split($total, (int) $settings['new_percent'], $weights);
        if ($cluster) {
            $targets = array_map(static fn (array $of): array => array_intersect_key($of, array_flip($sites)), $targets);
        }

        $gate = $this->gate->evaluate($ownerId, $sites);
        $gateSites = array_column($gate['sites'], null, 'site_id');
        $prepare = [];
        foreach ($sites as $id) {
            $prepare[$id] = $this->layers->site($id);
        }

        $selection = new PlanningCandidateSelection();
        $selection->setProvider($this->candidates);
        $domains = $selection->domains($sites);
        [$picked, $errors] = $this->pick($ownerId, $sites, $targets, $prepare, $selection);
        $built = $this->build($picked, $sites, $domains, $selection, (array) $snap['writers'], $month, $today);
        $holds = $this->holds($ownerId, $sites);

        $rows = [];
        foreach ($sites as $i => $id) {
            $rows[] = $this->siteRow($i + 1, $id, $domains[$id] ?? null, $weights, $targets, $picked[$id] ?? [], $errors[$id] ?? [], $built, $holds[$id] ?? [], $prepare[$id], $gateSites[$id] ?? null)
                + ($this->basisChange($input['basis'] ?? null, $id, $prepare[$id]['basis_ref']));
        }
        $duplicates = $this->duplicates($built, $domains);
        $reserved = $this->automation->reservedForSessions($ownerId, $month);
        $sum = static fn (string $k): int => (int) array_sum(array_map(static fn (array $r): int => (int) ($r[$k] ?? 0), $rows));

        return [
            'version' => self::VERSION,
            'simulated' => true,
            'month' => $month,
            'prepare' => [
                'ready' => $gate['ready'], 'message' => $gate['message'], 'site_count' => $gate['site_count'], 'ready_site_count' => $gate['ready_site_count'],
                'blocking' => $gate['blocking'],
            ],
            'capacity' => $this->capacityView($snap, $perWriter, $total, $reserved, $built),
            'mix' => [
                'source' => 'settings', 'new_percent' => (int) $settings['new_percent'], 'rewrite_percent' => 100 - (int) $settings['new_percent'],
                'target' => ['new' => array_sum($targets['new']), 'rewrite' => array_sum($targets['rewrite'])],
                'planned' => ['new' => (int) $built['totals']['new'], 'rewrite' => (int) $built['totals']['rewrite']],
            ],
            'weights' => $source,
            'sites' => $rows,
            'totals' => ['target' => $sum('target'), 'planned' => $sum('planned'), 'held_duplicate' => $sum('held_duplicate'), 'unplaced' => $sum('unplaced'), 'shortage' => $sum('shortage'), 'unreadable_sites' => count(array_filter($rows, static fn (array $r): bool => $r['status'] === 'unreadable'))],
            'duplicates' => array_slice($duplicates, 0, self::DUPLICATES),
            'duplicate_count' => count($duplicates),
            'unplaced' => (int) $built['totals']['unplaced'],
            'notes' => $this->notes($month, $gate, $rows, $snap, $perWriter, $reserved, $source, $holds, count($sites) < count($all), $cluster),
        ];
    }

    private function articlesPerWriter(mixed $input): ?int
    {
        if ($input === null || $input === '') {
            return null;
        }
        $n = filter_var($input, FILTER_VALIDATE_INT);
        if ($n === false || $n < 1 || $n > self::MAX_ARTICLES_PER_WRITER) {
            throw new \InvalidArgumentException('Số bài mỗi nhân viên phải là số nguyên từ 1 đến '.self::MAX_ARTICLES_PER_WRITER.'.');
        }

        return $n;
    }

    /**
     * Share of each website: what was asked, else Settings, else the last approved plan, else equal shares.
     *
     * @param  list<int>  $sites
     * @param  array<int|string, mixed>  $settings
     * @return array{0: array<int, float>, 1: array<string, mixed>}
     */
    private function weights(int $ownerId, array $sites, mixed $input, array $settings): array
    {
        if ($input !== null && $input !== []) {
            if (! is_array($input)) {
                throw new \InvalidArgumentException('Tỷ trọng website không hợp lệ.');
            }
            foreach ($input as $id => $w) {
                if (! in_array((int) $id, $sites, true)) {
                    throw new \InvalidArgumentException('Tỷ trọng có website ngoài lượt lập thử.');
                }
                if (! is_numeric($w) || (float) $w < 0) {
                    throw new \InvalidArgumentException('Tỷ trọng website không hợp lệ.');
                }
            }
            $sum = array_sum(array_map('floatval', $input));
            if (abs($sum - 100.0) > 0.05) {
                throw new \InvalidArgumentException('Tổng tỷ trọng phải bằng 100%. Hiện tại: '.round($sum, 2).'%.');
            }

            return [self::over($sites, $input), ['source' => 'input', 'label' => 'Tỷ trọng nhập cho lượt lập thử này']];
        }
        $weights = self::over($sites, $settings);
        if (array_sum($weights) > 0) {
            return [$weights, ['source' => 'settings', 'label' => 'Tỷ trọng trong Settings']];
        }
        [$last, $title] = $this->lastApproved($ownerId);
        $weights = self::over($sites, $last);
        if (array_sum($weights) > 0) {
            return [$weights, ['source' => 'last_approved_session', 'label' => 'Tỷ trọng của kế hoạch đã duyệt gần nhất ('.$title.')']];
        }

        return [array_fill_keys($sites, 100 / count($sites)), ['source' => 'equal', 'label' => 'Chia đều vì chưa có tỷ trọng nào được đặt']];
    }

    /** @param list<int> $sites @param array<int|string, mixed> $weights @return array<int, float> the shares of these websites, 100 together */
    private static function over(array $sites, array $weights): array
    {
        $out = [];
        foreach ($sites as $id) {
            $out[$id] = max(0.0, (float) ($weights[$id] ?? 0));
        }
        $sum = array_sum($out);

        return $sum > 0 && abs($sum - 100.0) > 0.05 ? array_map(static fn (float $w): float => $w * 100 / $sum, $out) : $out;
    }

    /** @return array{0: array<int, float>, 1: ?string} shares of the newest approved plan, and its months */
    private function lastApproved(int $ownerId): array
    {
        $db = DB::connection('omi_seo_ai');
        $session = $db->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->where('status', 'approved')->orderByDesc('approved_at')->orderByDesc('id')->first();
        if ($session === null) {
            return [[], null];
        }
        $rows = json_decode((string) $db->table('seo_planning_session_revisions')->where('session_id', $session->id)->where('revision', $session->current_revision)->value('allocations'), true);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ((string) ($row['month'] ?? '') === (string) $session->period_start) {
                $out[(int) ($row['site_id'] ?? 0)] = (float) ($row['weight'] ?? 0);
            }
        }

        return [$out, PlanningMonthRules::label((string) $session->period_start)];
    }

    /**
     * What each website would take. A website that cannot be read gets an error and no number at all.
     *
     * @param  list<int>  $sites
     * @param  array{new: array<int, int>, rewrite: array<int, int>}  $targets
     * @param  array<int, array<string, mixed>>  $prepare
     * @return array{0: array<int, array<string, array<string, mixed>>>, 1: array<int, list<array{source: string, message: string}>>}
     */
    private function pick(int $ownerId, array $sites, array $targets, array $prepare, PlanningCandidateSelection $selection): array
    {
        $errors = [];
        foreach ($sites as $id) {
            foreach (array_intersect(self::RANKING_LAYERS, $prepare[$id]['read_errors']) as $layer) {
                $errors[$id][] = ['source' => $layer, 'message' => 'Chưa đọc được '.PrepareAuditService::LAYERS[$layer]['label'].' nên chưa xếp hạng được bài.'];
            }
        }
        foreach (['new', 'rewrite'] as $kind) {
            // New: every website is read, a search belongs to the one with the better claim.
            $read = array_sum($targets[$kind]) <= 0 ? [] : ($kind === 'new' ? $sites : array_keys(array_filter($targets[$kind])));
            foreach ($selection->unreadable(array_values(array_filter($read, static fn (int $id): bool => ! isset($errors[$id]))), $kind) as $id => $e) {
                $errors[$id][] = ['source' => $kind === 'new' ? 'keywords' : 'articles', 'message' => $e->getMessage()];
            }
        }
        $readable = array_values(array_filter($sites, static fn (int $id): bool => ! isset($errors[$id])));
        $picked = [];
        foreach (['new', 'rewrite'] as $kind) {
            foreach ($readable as $id) {
                $need = (int) ($targets[$kind][$id] ?? 0);
                if ($need <= 0 || isset($errors[$id])) {
                    continue;
                }
                try {
                    $rows = $selection->ordered($ownerId, $id, $kind, $need * 3 + 10, $readable);
                    $all = count($selection->rows($id, $kind, $need * 3 + 10));
                    $single = $all - count($rows);
                    if ($kind === 'new') {
                        // The check PlanningContentService::addItems() makes before it keeps a keyword.
                        $live = app(ContentProjectKeywordGuard::class)->liveTasks($id);
                        $rows = array_values(array_filter($rows, static fn (array $r): bool => ! isset($live[ContentProjectKeywordGuard::key((string) ($r['phrase'] ?? ''))])));
                    }
                } catch (\Throwable $e) {
                    Log::warning('planning.simulation.site_failed', ['site_id' => $id, 'kind' => $kind, 'error' => $e->getMessage()]);
                    $errors[$id][] = ['source' => $kind === 'new' ? 'keywords' : 'articles', 'message' => 'Chưa đọc được dữ liệu để chọn '.self::KIND[$kind].'.'];
                    unset($picked[$id]);

                    continue;
                }
                $picked[$id][$kind] = [
                    'target' => $need,
                    'available' => count($rows),
                    'held_by_single_plans' => $single,
                    'with_open_task' => $all - $single - count($rows),
                    // No Agent, so no share of product pages: articles first, as the real plan does without that share.
                    'rows' => array_slice(PlanningCandidatePoolService::byContentMix($rows, 0, $need), 0, $need),
                    'pool' => $selection->summary($id, $kind),
                ];
            }
        }

        return [$picked, $errors];
    }

    /**
     * Employees, duplicates and what does not fit, by the work plan of the real session.
     *
     * @param  array<int, array<string, array<string, mixed>>>  $picked
     * @return array<string, mixed>
     */
    private function build(array $picked, array $sites, array $domains, PlanningCandidateSelection $selection, array $writers, string $month, string $today): array
    {
        $items = [];
        $need = [];
        $keywordIds = [];
        foreach ($picked as $id => $kinds) {
            foreach ($kinds as $kind => $p) {
                $need[$id][$kind] = count($p['rows']);
                foreach ($p['rows'] as $r) {
                    $type = (string) ($r['object_type'] ?? ($kind === 'rewrite' ? 'article' : 'keyword'));
                    $items[] = [
                        'site_id' => $id, 'kind' => $kind, 'object_type' => $type, 'object_id' => (int) ($r['object_id'] ?? 0), 'state' => 'candidate', 'task_id' => null, 'original' => $r,
                        'proposal' => ['title' => (string) ($r['title'] ?? $r['phrase'] ?? ''), 'primary_keyword' => (string) ($r['phrase'] ?? $r['focus_keyword'] ?? $r['title'] ?? '')],
                    ];
                    if ($type === 'keyword') {
                        $keywordIds[$id][] = (int) ($r['object_id'] ?? 0);
                    }
                }
            }
        }
        $topics = [];
        foreach ($keywordIds as $id => $ids) {
            $topics[$id] = $this->breakdown->topicsForKeywords($id, $ids);
        }
        $existing = $selection->existingContentSites($sites, array_merge([], ...array_values($keywordIds)));
        foreach ($items as $i => $item) {
            if ($item['object_type'] === 'keyword') {
                $items[$i]['topic'] = $topics[$item['site_id']][$item['object_id']] ?? null;
                $items[$i]['existing_sites'] = $existing[$item['object_id']] ?? [];
            }
        }

        return $this->breakdown->build(
            $this->breakdown->selectMonthItems([['plan_ref' => 'simulation', 'items' => $items]], $need, $domains),
            $writers,
            ['month' => $month, 'today' => $today],
        );
    }

    /**
     * Keywords and articles other plans keep now and nobody was given yet. They are not in the candidates of this trial.
     *
     * @param  list<int>  $sites
     * @return array<int, list<array{kind: string, count: int, plan: string, month: ?string}>>|null null: could not be read
     */
    private function holds(int $ownerId, array $sites): ?array
    {
        try {
            $rows = DB::connection('omi_seo_ai')->table('seo_content_plan_items as i')->join('seo_content_plans as p', 'p.id', '=', 'i.plan_id')
                ->leftJoin('seo_planning_sessions as s', 's.id', '=', 'p.planning_session_id')
                ->whereIn('i.site_id', $sites)->whereNotNull('i.reservation_key')->whereNull('i.task_id')
                ->groupBy('i.site_id', 'i.kind', 'p.id', 'p.title', 'p.owner_user_id', 's.title', 's.period_start')
                ->orderBy('i.site_id')->orderBy('p.id')->orderBy('i.kind')
                ->selectRaw('i.site_id, i.kind, p.id, p.title as plan_title, p.owner_user_id, s.title as session_title, s.period_start, COUNT(*) AS n')->get();
        } catch (\Throwable $e) {
            Log::warning('planning.simulation.holds_failed', ['error' => $e->getMessage()]);

            return null;
        }
        $out = [];
        foreach ($rows as $r) {
            $mine = in_array((int) $r->owner_user_id, [0, $ownerId], true);
            $out[(int) $r->site_id][] = [
                'kind' => (string) $r->kind === 'rewrite' ? 'rewrite' : 'new',
                'count' => (int) $r->n,
                'plan' => $mine ? (string) ($r->session_title ?: $r->plan_title ?: 'Kế hoạch #'.$r->id) : 'Kế hoạch của tài khoản khác',
                'month' => $r->period_start !== null ? (string) $r->period_start : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function siteRow(int $order, int $id, ?string $domain, array $weights, array $targets, array $picked, array $errors, array $built, array $holds, array $prepare, ?array $gate): array
    {
        $target = (int) ($targets['new'][$id] ?? 0) + (int) ($targets['rewrite'][$id] ?? 0);
        $weight = round((float) $weights[$id], 2);
        $readErrors = $errors;
        foreach (array_diff($prepare['read_errors'], self::RANKING_LAYERS) as $layer) {
            $readErrors[] = ['source' => $layer, 'message' => 'Chưa đọc được '.PrepareAuditService::LAYERS[$layer]['label'].'.'];
        }
        $row = [
            'order' => $order, 'site_id' => $id, 'domain' => $domain, 'status' => 'ok', 'weight' => $weight, 'target' => $target,
            'planned' => 0, 'available' => null, 'shortage' => 0, 'held_duplicate' => 0, 'unplaced' => 0, 'by_kind' => [], 'reasons' => [], 'excluded' => [],
            'held_by_plans' => $holds, 'read_errors' => $readErrors,
            'prepare' => [
                'ready' => (bool) ($gate['ready'] ?? false),
                'reasons' => $this->gateReasons($gate),
                'warnings' => array_values(array_unique(array_column((array) ($gate['warnings'] ?? []), 'message'))),
            ],
            'versions' => array_map(static fn (array $l): ?string => $l['ref'], $prepare['layers']),
            'basis_ref' => $prepare['basis_ref'],
            'samples' => [],
        ];
        if ($errors !== []) {
            // Not "short": nobody knows how many there are.
            return array_replace($row, [
                'status' => 'unreadable', 'planned' => null, 'shortage' => null, 'held_duplicate' => null, 'unplaced' => null,
                'reasons' => [['code' => 'unreadable', 'message' => 'Chưa đọc được dữ liệu nên chưa tính được số bài. Đây không phải là thiếu bài: '.implode(' ', array_column($errors, 'message'))]],
            ]);
        }
        if ($target === 0) {
            return array_replace($row, ['status' => 'no_share', 'reasons' => [$weight > 0
                ? ['code' => 'no_capacity', 'message' => 'Nhân viên không còn đủ chỗ trong tháng để chia bài cho website này.']
                : ['code' => 'no_share', 'message' => 'Website có tỷ trọng 0% nên không được chia bài.']]]);
        }
        $done = array_column($built['sites'], null, 'site_id')[$id] ?? [];
        $row['planned'] = (int) ($done['new'] ?? 0) + (int) ($done['rewrite'] ?? 0);
        $row['held_duplicate'] = (int) ($done['held'] ?? 0);
        $row['unplaced'] = (int) ($done['unplaced'] ?? 0);
        $row['available'] = 0;
        $even = 100 / count($weights);
        if ($weight + 0.01 < $even) {
            $row['reasons'][] = ['code' => 'low_share', 'message' => 'Được chia '.$target.' bài vì tỷ trọng chỉ '.$weight.'% (chia đều là '.round($even, 2).'%). Đây không phải lỗi.'];
        }
        foreach ($picked as $kind => $p) {
            $short = $p['target'] - count($p['rows']);
            $row['available'] += $p['available'];
            $row['shortage'] += $short;
            $row['by_kind'][$kind] = ['target' => $p['target'], 'planned' => (int) ($done[$kind] ?? 0), 'available' => $p['available'], 'shortage' => $short, 'scanned' => $p['pool']['scanned'] ?? null, 'truncated' => (bool) ($p['pool']['truncated'] ?? false)];
            foreach ((array) ($p['pool']['excluded'] ?? []) as $code => $n) {
                $row['excluded'][$code] = ($row['excluded'][$code] ?? 0) + (int) $n;
            }
            if ($p['with_open_task'] > 0) {
                $row['excluded']['open_task'] = ($row['excluded']['open_task'] ?? 0) + $p['with_open_task'];
            }
            if ($p['held_by_single_plans'] > 0) {
                $row['excluded']['held_by_single_plan'] = ($row['excluded']['held_by_single_plan'] ?? 0) + $p['held_by_single_plans'];
            }
            foreach (array_slice($p['rows'], 0, self::SAMPLES) as $r) {
                $row['samples'][] = ['kind' => $kind, 'ref' => ($r['object_type'] ?? ($kind === 'rewrite' ? 'article' : 'keyword')).':'.($r['object_id'] ?? 0), 'text' => (string) ($r['phrase'] ?? $r['title'] ?? ''), 'score' => $r['score'] ?? null];
            }
            if ($short > 0) {
                $row['reasons'] = array_merge($row['reasons'], $this->shortageReasons($kind, $p, $short, $holds));
            }
        }
        ksort($row['excluded']);
        $row['status'] = $row['shortage'] > 0 ? 'short' : 'ok';
        if ($row['held_duplicate'] > 0) {
            $row['reasons'][] = ['code' => 'duplicate', 'message' => $row['held_duplicate'].' bài tạm giữ vì trùng chủ đề với website khác.'];
        }
        if ($row['unplaced'] > 0) {
            $row['reasons'][] = ['code' => 'unplaced', 'message' => $row['unplaced'].' bài chưa có nhân viên nhận vì đã hết chỗ cho loại bài này.'];
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  list<array{kind: string, count: int, plan: string, month: ?string}>  $holds
     * @return list<array{code: string, message: string}>
     */
    private function shortageReasons(string $kind, array $p, int $short, array $holds): array
    {
        $what = $kind === 'new' ? 'từ khóa' : 'bài cũ';
        $pool = $p['pool'];
        $out = [[
            'code' => 'too_few_candidates',
            'message' => 'Thiếu '.$short.' '.self::KIND[$kind].': cần '.$p['target'].', chỉ có '.$p['available'].' '.$what.' dùng được'
                .($pool !== null ? ' (đã xét '.$pool['scanned'].', loại '.array_sum((array) $pool['excluded']).')' : '').'.',
        ]];
        $held = array_values(array_filter($holds, static fn (array $h): bool => $h['kind'] === $kind));
        if ($held !== []) {
            $out[] = [
                'code' => 'held_by_other_plan',
                'message' => array_sum(array_column($held, 'count')).' '.$what.' của website đang được giữ trong kế hoạch khác: '.implode('; ', array_map(static fn (array $h): string => $h['plan'].' ('.$h['count'].')', array_slice($held, 0, 5))).'.',
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private function gateReasons(?array $gate): array
    {
        $out = [];
        foreach ((array) ($gate['checks'] ?? []) as $check) {
            if (($check['required'] ?? true) && ! ($check['ok'] ?? false)) {
                foreach ((array) ($check['reasons'] ?? []) as $reason) {
                    $out[] = PlanningPrepareGate::REASONS[$reason] ?? (string) $reason;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array{basis_changed?: ?bool} only when the caller sent the basis of an earlier trial */
    private function basisChange(mixed $basis, int $siteId, ?string $now): array
    {
        if (! is_array($basis) || ! array_key_exists($siteId, $basis)) {
            return [];
        }
        $before = is_string($basis[$siteId]) && $basis[$siteId] !== '' ? $basis[$siteId] : null;

        // One side unread: unknown, never "changed".
        return ['basis_changed' => $before === null || $now === null ? null : $before !== $now];
    }

    /** @return array<string, mixed> */
    private function capacityView(array $snap, ?int $perWriter, int $total, int $reserved, array $built): array
    {
        $planned = array_column($built['writers'], null, 'id');
        $counted = array_filter($snap['writers'], static fn (array $w): bool => ($w['counted'] ?? false) === true);
        $levels = array_values(array_unique(array_column($counted, 'capacity')));

        return [
            // Without a number for this trial people may have levels of their own: no single number is made up then.
            'articles_per_writer' => $perWriter ?? (count($levels) === 1 ? $levels[0] : null),
            'source' => $perWriter !== null ? 'input' : 'settings',
            'team_capacity' => $snap['team_capacity'],
            'used' => $snap['team_used'],
            'total' => $total,
            'reserved_by_approved_plan' => $reserved,
            'writers' => array_map(static fn (array $w): array => [
                'id' => $w['id'], 'name' => $w['name'], 'counted' => (bool) $w['counted'], 'capacity' => $w['capacity'], 'used' => $w['used'], 'remaining' => $w['remaining'],
                'planned' => (int) ($planned[$w['id']]['assigned'] ?? 0), 'planned_new' => (int) ($planned[$w['id']]['new'] ?? 0), 'planned_rewrite' => (int) ($planned[$w['id']]['rewrite'] ?? 0),
            ], $snap['writers']),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function duplicates(array $built, array $domains): array
    {
        $items = array_column($built['items'], null, 'key');
        $out = [];
        foreach ($built['exceptions'] as $e) {
            if (! str_starts_with((string) $e['type'], 'cross_site_')) {
                continue;
            }
            $out[] = [
                'type' => $e['type'], 'severity' => $e['severity'], 'message' => $e['message'], 'recommendation' => $e['recommendation'] ?? null,
                'items' => array_values(array_map(static fn (string $k): array => [
                    'site_id' => $items[$k]['site_id'], 'domain' => $domains[$items[$k]['site_id']] ?? null, 'kind' => $items[$k]['kind'], 'ref' => $items[$k]['ref'],
                    'text' => $items[$k]['keyword'], 'held' => $items[$k]['status'] === 'held',
                ], array_filter((array) $e['items'], static fn ($k): bool => isset($items[$k])))),
            ];
        }

        return $out;
    }

    /** @return list<string> */
    private function notes(string $month, array $gate, array $rows, array $snap, ?int $perWriter, int $reserved, array $weights, ?array $holds, bool $partial, bool $cluster): array
    {
        $label = PlanningMonthRules::label($month);
        $out = [
            'Đây là bản lập thử: chưa tạo kế hoạch, chưa giữ từ khóa, chưa giao bài cho ai.',
            'Bản thử không có định hướng của Agent (hướng từng website, chủ đề ưu tiên, số trang sản phẩm) nên số bài có thể khác kế hoạch thật.',
            'Cách chia bài: '.$weights['label'].'.',
        ];
        if (! $gate['ready']) {
            $out[] = 'Prepare chưa hoàn tất ('.$gate['ready_site_count'].'/'.$gate['site_count'].' website). Vẫn tính thử được, nhưng kế hoạch thật chỉ lập được khi đã hoàn tất.';
        }
        $unread = array_filter($rows, static fn (array $r): bool => $r['status'] === 'unreadable');
        if ($unread !== []) {
            $out[] = 'Chưa đọc được dữ liệu của '.implode(', ', array_map(static fn (array $r): string => (string) ($r['domain'] ?? '#'.$r['site_id']), $unread)).'. Các website này không có số bài và chưa được so trùng với website khác.';
        }
        if ($perWriter !== null) {
            $out[] = 'Mỗi nhân viên '.$perWriter.' bài trong tháng, đã trừ số bài đã giao. Chỉ dùng cho lượt thử, Settings không đổi.';
        }
        $zero = array_column(array_filter($snap['writers'], static fn (array $w): bool => ($w['override'] ?? null) === 0), 'name');
        if ($zero !== []) {
            $out[] = 'Không tính '.implode(', ', $zero).' vì mức riêng đang đặt là 0 bài.';
        }
        if ($reserved > 0) {
            $out[] = 'Tháng '.$label.' đã có kế hoạch được duyệt, còn '.$reserved.' bài chưa giao. Bản thử tính như một kế hoạch mới thay cho kế hoạch đó, nên chưa trừ số bài này.';
        }
        if ($holds === null) {
            $out[] = 'Chưa đọc được từ khóa và bài mà kế hoạch khác đang giữ.';
        } else {
            $other = [];
            foreach ($holds as $list) {
                foreach ($list as $h) {
                    $other[$h['plan']] = ($other[$h['plan']] ?? 0) + $h['count'];
                }
            }
            if ($other !== []) {
                $out[] = 'Từ khóa và bài đang nằm trong kế hoạch khác không được chọn lại: '.implode('; ', array_map(static fn (string $p, int $n): string => $p.' ('.$n.')', array_keys($other), $other)).'.';
            }
        }
        if ($partial) {
            $out[] = 'Chỉ tính '.count($rows).' website đã chọn: '.($cluster ? 'số bài là phần chia của các website này trong cả cụm.' : 'toàn bộ chỗ còn lại của nhân viên được chia cho các website này.');
        }

        return $out;
    }
}
