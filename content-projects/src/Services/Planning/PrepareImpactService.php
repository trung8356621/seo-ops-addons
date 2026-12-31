<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectKeywordGuard;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\WebsiteDirectionVersions;
use Omnichannel\Addons\ContentProjects\Services\Keywords\StrategyDifference;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract;
use Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchService;

/**
 * What a change of Prepare touches in Planning: sessions, child plans, items and work already given out. Read only,
 * nothing is corrected here.
 *
 * Every row says how sure it is, and the three are never added up into one number:
 *  - certain:  joined by an id or a version the plan recorded;
 *  - possible: joined by topic or by words only;
 *  - unknown:  the plan does not record what it was built on. Never the same as "not touched".
 */
final class PrepareImpactService
{
    public const CERTAIN = 'certain';

    public const POSSIBLE = 'possible';

    public const UNKNOWN = 'unknown';

    private const KINDS = ['draft', 'topic', 'keyword', 'version'];

    /** One result of these is shared by every website of the industry. */
    private const CLUSTER_LAYERS = ['industry_context', 'market_research'];

    private const LIMIT = 200;

    private const C = 'omi_seo_ai';

    private const RANK = [self::CERTAIN => 0, self::POSSIBLE => 1, self::UNKNOWN => 2];

    /** @var array<string, string> website / layer => message */
    private array $readErrors = [];

    public function __construct(
        private readonly PrepareLayerReader $layers,
        private readonly MasterStrategyService $strategies,
        private readonly PlanningAutomationService $automation,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @param  array{site_id?: int, layer?: string, change?: array{kind?: string, topic_ids?: list<string>, keyword_ids?: list<int>, version?: int|string}}  $input
     * @return array<string, mixed>
     */
    public function analyze(int $ownerId, array $siteIds, array $input): array
    {
        $this->readErrors = [];
        $siteId = PlanningSiteScope::pick($siteIds, [(int) ($input['site_id'] ?? 0)])[0];
        $layer = (string) ($input['layer'] ?? '');
        if (! isset(PrepareAuditService::LAYERS[$layer])) {
            throw new \InvalidArgumentException('Chưa chọn phần của Prepare cần xem.');
        }
        $change = $this->change($ownerId, $siteId, $layer, is_array($input['change'] ?? null) ? $input['change'] : []);
        $sites = in_array($layer, self::CLUSTER_LAYERS, true) ? $this->clusterSites($siteId, $siteIds) : [$siteId];

        $rows = ['sessions' => [], 'plans' => [], 'items' => [], 'tasks' => []];
        $blocks = [];
        if ($change['has_change'] !== false && $layer !== 'business_facts') {
            [$rows, $blocks] = $this->collect($ownerId, $sites, $layer, $change);
        }
        $certainties = array_column(array_merge(...array_values($rows)), 'certainty');
        $counts = [];
        foreach ($rows as $name => $list) {
            usort($list, static fn (array $a, array $b): int => self::RANK[$a['certainty']] <=> self::RANK[$b['certainty']]);
            $counts[$name] = array_count_values(array_column($list, 'certainty')) + [self::CERTAIN => 0, self::POSSIBLE => 0, self::UNKNOWN => 0];
            $rows[$name] = array_slice($list, 0, self::LIMIT);
        }
        $impact = match (true) {
            $change['has_change'] === false || $layer === 'business_facts' => 'none',
            array_diff($certainties, [self::UNKNOWN]) !== [] => 'affected',
            $certainties !== [] || $this->readErrors !== [] => 'unknown',
            default => 'none',
        };
        $blockCertain = array_filter($blocks, static fn (array $b): bool => $b['certainty'] === self::CERTAIN) !== [];

        return [
            'site_id' => $siteId,
            'layer' => $layer,
            'change' => ['kind' => $change['kind'], 'has_change' => $change['has_change'], 'summary' => $change['summary'], 'current' => $change['now'], 'topics' => array_values($change['topics'] ?? []), 'keywords' => array_slice(array_map(static fn (int $id, ?string $p): array => ['id' => $id, 'phrase' => $p], array_keys($change['keywords'] ?? []), $change['keywords'] ?? []), 0, self::LIMIT)],
            'site_ids' => $sites,
            'impact' => $impact,
            'message' => $this->message($impact, $change, $layer, $counts),
            'counts' => $counts,
        ] + $rows + [
            'blocks_handoff' => [
                'will_block' => $blocks !== [],
                'certainty' => $blocks === [] ? null : ($blockCertain ? self::CERTAIN : $blocks[0]['certainty']),
                'message' => $blocks === [] ? null : ($blockCertain
                    ? 'Khi thay đổi này có hiệu lực, phần chưa giao của kế hoạch sẽ không giao được nữa cho tới khi phân tích lại.'
                    : 'Thay đổi này có thể làm phần chưa giao của kế hoạch không giao được nữa cho tới khi phân tích lại.'),
                'sessions' => $blocks,
            ],
            'suggestions' => $this->suggestions($layer, $change, $rows),
            'read_errors' => array_values($this->readErrors),
            'notes' => ['Chỉ xét kế hoạch còn hiệu lực từ tháng '.PlanningMonthRules::label(substr($this->automation->today(), 0, 7)).' và kế hoạch lẻ đang mở. Đây là phân tích, chưa thay đổi gì.'],
        ];
    }

    // ---------------------------------------------------------------- the change

    /**
     * @param  array<string, mixed>  $input
     * @return array{kind: string, has_change: ?bool, drift: bool, now: ?string, summary: string, topics: ?array<string, array{id: string, name: ?string, change: string}>, keywords: ?array<int, ?string>, sure: ?array<int, bool>}
     *         has_change null: could not be compared. drift: nothing new, only plans built on another version than the one in effect.
     *         topics / keywords null: the whole part changes.
     */
    private function change(int $ownerId, int $siteId, string $layer, array $input): array
    {
        $kind = (string) ($input['kind'] ?? 'version');
        if (! in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException('Loại thay đổi không hợp lệ.');
        }
        if ($kind === 'topic' && $layer !== 'master_strategy') {
            throw new \InvalidArgumentException('Thay đổi theo chủ đề chỉ xem được ở Chiến lược chủ đề.');
        }
        if ($kind === 'keyword' && $layer !== 'keyword_foundation') {
            throw new \InvalidArgumentException('Thay đổi theo từ khóa chỉ xem được ở Kho từ khóa.');
        }
        $label = PrepareAuditService::LAYERS[$layer]['label'];
        $current = $this->layers->layer($siteId, $layer);
        if ($current['status'] === PrepareLayerReader::UNREADABLE) {
            $this->unread($siteId, $layer, 'Chưa đọc được '.$label.' đang dùng.');
        }
        $out = ['kind' => $kind, 'has_change' => true, 'drift' => false, 'now' => $current['version'] !== null ? (string) $current['version'] : null, 'approved_at' => $current['approved_at'], 'summary' => 'Thay đổi '.$label.'.', 'topics' => null, 'keywords' => null, 'sure' => null];
        if ($layer === 'business_facts') {
            return ['has_change' => null, 'summary' => 'Dữ kiện doanh nghiệp không nằm trong căn cứ của kế hoạch nên không ảnh hưởng tới phiên, kế hoạch hay việc giao bài. Bài đã viết có thể còn nêu giá trị cũ.'] + $out;
        }
        try {
            return match ($kind) {
                'topic' => $this->topicChange($current, (array) ($input['topic_ids'] ?? []), $out),
                'keyword' => $this->keywordChange((array) ($input['keyword_ids'] ?? []), $out),
                'draft' => $this->draftChange($ownerId, $siteId, $layer, $label, $current, $out),
                default => $this->versionChange($siteId, $layer, $label, $current, $input['version'] ?? null, $out),
            };
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('planning.prepare_impact.change_failed', ['site_id' => $siteId, 'layer' => $layer, 'kind' => $kind, 'error' => $e->getMessage()]);
            $this->unread($siteId, $layer, 'Chưa so được thay đổi của '.$label.' với bản đang dùng.');

            return ['has_change' => null, 'summary' => 'Chưa so được thay đổi với bản đang dùng.'] + $out;
        }
    }

    /** @return array<string, mixed> */
    private function topicChange(array $current, array $ids, array $out): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn ($id): string => is_scalar($id) ? trim((string) $id) : '', $ids))));
        if ($ids === []) {
            throw new \InvalidArgumentException('Chưa chọn chủ đề.');
        }
        $names = self::names((array) ($current['data']['body']['directions'] ?? []));
        if ($current['status'] === PrepareLayerReader::OK && array_diff($ids, array_map('strval', array_keys($names))) !== []) {
            throw new \InvalidArgumentException('Chủ đề không có trong chiến lược đang dùng của website.');
        }
        $topics = [];
        foreach ($ids as $id) {
            $topics[$id] = ['id' => $id, 'name' => $names[$id] ?? null, 'change' => 'changed'];
        }

        return ['topics' => $topics, 'summary' => 'Thay đổi chủ đề: '.implode(', ', array_map(static fn (array $t): string => $t['name'] ?? $t['id'], $topics)).'.'] + $out;
    }

    /** @return array<string, mixed> */
    private function keywordChange(array $ids, array $out): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            throw new \InvalidArgumentException('Chưa chọn từ khóa.');
        }

        return ['keywords' => $this->phrases($ids), 'summary' => 'Bỏ hoặc chuyển chủ đề '.count($ids).' từ khóa.'] + $out;
    }

    /** @return array<string, mixed> */
    private function versionChange(int $siteId, string $layer, string $label, array $current, mixed $version, array $out): array
    {
        if ($version === null || $version === '' || (string) $version === $out['now']) {
            return ['drift' => true, 'has_change' => $current['status'] === PrepareLayerReader::UNREADABLE ? null : true, 'summary' => 'So các kế hoạch với '.$label.' đang dùng.'] + $out;
        }
        if ($layer !== 'master_strategy') {
            return ['summary' => 'Đổi '.$label.' sang bản khác.'] + $out;
        }
        $other = $this->strategies->version($siteId, (int) $version);
        if ($other === null) {
            throw new \InvalidArgumentException('Website không có chiến lược bản '.(is_scalar($version) ? $version : '').'.');
        }

        return ['topics' => self::difference((array) ($current['data']['body']['directions'] ?? []), (array) ($other['body']['directions'] ?? [])), 'summary' => 'Đổi '.$label.' sang bản '.(int) $version.'.'] + $out;
    }

    /** @return array<string, mixed> */
    private function draftChange(int $ownerId, int $siteId, string $layer, string $label, array $current, array $out): array
    {
        $none = ['has_change' => false, 'summary' => 'Không có bản nháp '.$label.' nào đang chờ, hoặc bản nháp giống hệt bản đang dùng.'] + $out;
        if ($layer === 'master_strategy') {
            $draft = $this->strategies->draft($siteId);
            $active = $this->strategies->active($siteId);
            if ($draft === null || ! $this->strategies->draftHasChanges($siteId, $draft, $active)) {
                return $none;
            }
            $topics = self::difference((array) ($active['body']['directions'] ?? []), (array) ($draft['body']['directions'] ?? []));
            $added = count((new StrategyDifference((array) ($active['body']['directions'] ?? []), (array) ($draft['body']['directions'] ?? [])))->topics['added']);
            $parts = array_filter([$topics === [] ? null : 'đổi hoặc bỏ '.count($topics).' chủ đề', $added === 0 ? null : 'thêm '.$added.' chủ đề']);

            return ['topics' => $topics, 'summary' => 'Bản nháp chiến lược (bản '.$draft['version'].') '.($parts === [] ? 'không đổi nội dung chủ đề nào, chỉ đổi phần khác' : implode(', ', $parts)).'.'] + $out;
        }
        if ($layer === 'website_direction') {
            $row = DB::connection(self::C)->table('seo_site_foundations')->where('site_id', $siteId)->first();
            $text = trim((string) ($row->group_direction_draft ?? ''));
            $criteria = json_decode((string) ($row->group_direction_criteria_draft ?? ''), true);
            if ($text === '' || app(WebsiteDirectionVersions::class)->isInEffect($siteId, $text, is_array($criteria) ? $criteria : null, null)) {
                return $none;
            }

            return ['summary' => 'Bản nháp định hướng website khác bản đang dùng.'] + $out;
        }
        if ($layer === 'keyword_foundation') {
            $db = DB::connection(self::C);
            $run = $db->table('seo_site_foundations')->where('site_id', $siteId)->value('run_ref');
            $rows = $run === null ? collect() : $db->table('seo_foundation_ledger')->where('site_id', $siteId)->where('run_ref', $run)
                // Evaluated and kept as it is: nothing changes when it is applied.
                ->where(static fn ($q) => $q->whereIn('state', ['proposed', 'approved'])->orWhere(static fn ($w) => $w->where('state', 'evaluated')->where('decision', 'quarantine')))->orderBy('keyword_id')->limit(20000)->get(['keyword_id', 'decision', 'state']);
            if ($rows->isEmpty()) {
                return $none;
            }
            $sure = [];
            foreach ($rows as $r) {
                // Taking a keyword out touches its article for sure; another decision may leave the plan as it is.
                $sure[(int) $r->keyword_id] = $r->decision === 'quarantine' && $r->state === 'approved';
            }

            return ['keywords' => $this->phrases(array_keys($sure)), 'sure' => $sure, 'summary' => count($sure).' từ khóa có quyết định chưa áp dụng.'] + $out;
        }
        if ($layer === 'market_research') {
            $service = app(MarketResearchService::class);
            $key = (string) ($this->industryKey($siteId) ?? '');
            $open = $key === '' ? null : $service->openSessionRow($ownerId, $key);
            if ($open === null) {
                return $none;
            }
            if ((string) $open->status !== MarketResearchContract::STATUS_REVIEW) {
                return ['has_change' => null, 'summary' => 'Nghiên cứu thị trường đang chạy, chưa có kết quả để so.'] + $out;
            }

            return $service->draftChange($open)['has_changes'] ? ['summary' => 'Nghiên cứu thị trường mới đang chờ duyệt.'] + $out : $none;
        }

        return ['has_change' => null, 'summary' => 'Chưa so được bản nháp '.$label.' với bản đang dùng.'] + $out;
    }

    /**
     * Topics an existing plan can rest on that go away or change. A new topic touches no existing plan.
     *
     * @return array<string, array{id: string, name: ?string, change: string}>
     */
    private static function difference(array $before, array $after): array
    {
        $names = self::names($before);
        $diff = (new StrategyDifference($before, $after))->topics;
        $out = [];
        foreach (['removed', 'changed'] as $how) {
            foreach ($diff[$how] as $id) {
                $out[$id] = ['id' => $id, 'name' => $names[$id] ?? null, 'change' => $how];
            }
        }

        return $out;
    }

    /** @return array<string, ?string> */
    private static function names(array $directions): array
    {
        $out = [];
        foreach ($directions as $d) {
            if (is_array($d) && is_scalar($d['id'] ?? null)) {
                $out[(string) $d['id']] = isset($d['name']) ? (string) $d['name'] : null;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- what it touches

    /**
     * @param  list<int>  $sites
     * @param  array<string, mixed>  $change
     * @return array{0: array{sessions: list<array<string, mixed>>, plans: list<array<string, mixed>>, items: list<array<string, mixed>>, tasks: list<array<string, mixed>>}, 1: list<array<string, mixed>>}
     */
    private function collect(int $ownerId, array $sites, string $layer, array $change): array
    {
        $rows = ['sessions' => [], 'plans' => [], 'items' => [], 'tasks' => []];
        $blocks = [];
        $matched = [];
        $byItem = $change['keywords'] !== null;
        $month = substr($this->automation->today(), 0, 7);
        $db = DB::connection(self::C);
        $sessions = $db->table('seo_planning_sessions')->where('owner_user_id', $ownerId)->whereIn('status', ['draft', 'approved'])->where('period_end', '>=', $month)->orderByDesc('id')->get();
        foreach ($sessions as $session) {
            $meta = self::decode($session->meta);
            $revision = $db->table('seo_planning_session_revisions')->where('session_id', $session->id)->where('revision', $session->current_revision)->first();
            $proposal = self::decode($revision->agent_proposal ?? null);
            $own = self::sessionSites($meta, self::decode($revision->allocations ?? null));
            $here = $own === null ? $sites : array_values(array_intersect($sites, $own));
            if ($here === []) {
                continue; // recorded, and not one of these websites
            }
            $built = $own === null ? null : $this->builtOn($layer, $here, $meta, $proposal);
            $topics = $change['topics'];
            [$certainty, $why] = $this->sessionCertainty($layer, $change, $built);
            if ($change['drift'] && $certainty === null) {
                continue; // built on what is in effect now
            }
            if ($change['drift'] && $layer === 'master_strategy' && $built !== null) {
                $then = $this->strategies->version($here[0], (int) $built['version']);
                $now = $this->strategies->active($here[0]);
                $topics = $then === null || $now === null ? null : self::difference((array) ($then['body']['directions'] ?? []), (array) ($now['body']['directions'] ?? []));
            }
            $plans = SeoContentPlan::query()->where('planning_session_id', $session->id)->where('planning_revision', $session->current_revision)->orderBy('id')->get()
                ->filter(static fn (SeoContentPlan $p): bool => ! isset($p->meta['superseded_by_revision']) && $p->status !== SeoContentPlan::STATUS_CANCELLED);
            $best = null;
            foreach ($plans as $plan) {
                $best = $this->best($best, $this->plan($plan, $here, $layer, $change, $topics, $certainty, $proposal, (string) $session->session_ref, $rows, $matched));
            }
            if ($byItem) {
                // A keyword touches a plan only through its items.
                if ($best === null) {
                    continue;
                }
                [$certainty, $why] = [$best, $best === self::CERTAIN ? 'Kế hoạch có mục dùng từ khóa này.' : 'Kế hoạch có mục trùng chữ với từ khóa này.'];
            }
            $waiting = SeoContentPlanItem::query()->whereIn('plan_id', $plans->pluck('id'))->whereNull('task_id')->whereNotIn('state', [SeoContentPlanItem::STATE_EXCLUDED, SeoContentPlanItem::STATE_QUARANTINED]);
            $row = [
                'session_ref' => (string) $session->session_ref, 'title' => (string) $session->title, 'status' => (string) $session->status, 'phase' => $this->automation->phase($session),
                'period_start' => (string) $session->period_start, 'period_end' => (string) $session->period_end, 'site_ids' => $here,
                'built_on' => $built['version'] ?? null, 'waiting' => $waiting->count(), 'certainty' => $certainty, 'why' => $why,
            ];
            $rows['sessions'][] = $row;
            if ((string) $session->status === 'approved' && $row['waiting'] > 0) {
                // The hand-over compares the versions of every website of the plan (assertContextCurrent): one is enough.
                $blocks[] = ['session_ref' => $row['session_ref'], 'title' => $row['title'], 'waiting' => $row['waiting'], 'certainty' => $byItem ? self::POSSIBLE : $certainty,
                    'why' => match (true) {
                        $byItem => 'Bị chặn nếu Kho từ khóa được áp dụng và xác minh lại. Còn '.$row['waiting'].' bài chưa giao.',
                        $change['drift'] => 'Kế hoạch dựa trên bản cũ nên đang không giao tiếp được. Còn '.$row['waiting'].' bài chưa giao.',
                        $certainty === self::CERTAIN => 'Còn '.$row['waiting'].' bài chưa giao, tính cả các website khác trong cùng kế hoạch.',
                        default => 'Chưa rõ kế hoạch dựa trên bản nào. Còn '.$row['waiting'].' bài chưa giao.',
                    }];
            }
        }
        // Single plans: they record no version of Prepare at all.
        $single = SeoContentPlan::query()->whereNull('planning_session_id')->whereIn('status', SeoContentPlan::ACTIVE_STATUSES)
            ->where(static fn ($q) => $q->whereNull('owner_user_id')->orWhereIn('owner_user_id', [0, $ownerId]))
            ->whereHas('items', static fn ($q) => $q->whereIn('site_id', $sites))->orderByDesc('id')->get();
        foreach ($single as $plan) {
            $this->plan($plan, $sites, $layer, $change, $change['drift'] ? null : $change['topics'], self::UNKNOWN, [], null, $rows, $matched);
        }
        $this->tasks($matched, $sites, $change, $rows);

        return [$rows, $blocks];
    }

    /**
     * Adds the rows of one child or single plan, returns how surely it is touched (null: not touched).
     *
     * @param  list<int>  $sites
     * @param  array<string, array{id: string, name: ?string, change: string}>|null  $topics
     * @param  array<string, list<array<string, mixed>>>  $rows
     * @param  array<int, array<string, mixed>>  $matched  task id => item row
     */
    private function plan(SeoContentPlan $plan, array $sites, string $layer, array $change, ?array $topics, ?string $sessionCertainty, array $proposal, ?string $sessionRef, array &$rows, array &$matched): ?string
    {
        $meta = is_array($plan->meta) ? $plan->meta : [];
        $items = $plan->items()->whereIn('site_id', $sites)->whereNotIn('state', [SeoContentPlanItem::STATE_EXCLUDED, SeoContentPlanItem::STATE_QUARANTINED])->orderBy('id')->get();
        $counted = array_map('intval', array_keys(array_filter((array) ($meta['site_counts'] ?? []))));
        if ($items->isEmpty() && array_intersect($sites, $counted) === []) {
            return null;
        }
        $best = null;
        $hits = 0;
        foreach ($items as $item) {
            [$certainty, $why] = $this->item($item, $layer, $change, $topics, $sessionCertainty);
            if ($certainty === null) {
                continue;
            }
            $hits++;
            $best = $this->best($best, $certainty);
            $original = (array) ($item->original ?? []);
            $row = [
                'item_id' => (int) $item->id, 'plan_ref' => (string) $plan->plan_ref, 'session_ref' => $sessionRef, 'ref' => $item->ref(), 'site_id' => (int) $item->site_id, 'kind' => (string) $item->kind,
                'text' => (string) (((array) ($item->proposal ?? []))['title'] ?? $original['phrase'] ?? $original['title'] ?? ''), 'state' => (string) $item->state, 'task_id' => $item->task_id, 'certainty' => $certainty, 'why' => $why,
            ];
            $rows['items'][] = $row;
            if ($item->task_id) {
                $matched[(int) $item->task_id] = $row;
            }
        }
        $label = PrepareAuditService::LAYERS[$layer]['label'];
        if ($change['keywords'] !== null) {
            [$certainty, $why] = [$best, $hits.' mục dùng từ khóa này.'];
        } elseif ($topics !== null) {
            $named = $this->named($topics, array_map('strval', (array) ($meta['topics'] ?? [])));
            [$certainty, $why] = match (true) {
                $topics === [] => [null, ''],
                $best === self::POSSIBLE => [self::POSSIBLE, $hits.' mục thuộc hoặc gần với chủ đề thay đổi.'],
                $named !== null => [self::POSSIBLE, 'Kế hoạch con nhắm tới chủ đề "'.$named.'".'],
                default => [$best, 'Có mục không ghi thuộc chủ đề nào.'],
            };
        } elseif ($sessionRef === null) {
            [$certainty, $why] = [self::UNKNOWN, 'Kế hoạch lẻ không ghi dựa trên bản '.$label.' nào.'];
        } elseif ($sessionCertainty !== self::CERTAIN) {
            [$certainty, $why] = [self::UNKNOWN, 'Kế hoạch tổng không ghi rõ dựa trên bản '.$label.' nào.'];
        } elseif (in_array($layer, self::CLUSTER_LAYERS, true)) {
            // Research reaches a child plan only through what the Agent cited.
            $cited = $layer === 'market_research' && $this->cites($proposal, $sites, 'market_research') !== [];
            [$certainty, $why] = $cited ? [self::CERTAIN, 'Agent đã dẫn nguồn '.$label.' khi lập kế hoạch cho website.'] : [self::POSSIBLE, 'Kế hoạch con có website này nhưng không dẫn nguồn '.$label.'.'];
        } else {
            [$certainty, $why] = [self::CERTAIN, 'Kế hoạch con có bài của website này.'];
        }
        if ($certainty === null) {
            return null;
        }
        $rows['plans'][] = [
            'plan_ref' => (string) $plan->plan_ref, 'title' => (string) $plan->title, 'kind' => (string) ($plan->plan_group ?? ''), 'session_ref' => $sessionRef, 'standalone' => $sessionRef === null,
            'matched_items' => $hits, 'certainty' => $certainty, 'why' => $why,
        ];

        return $certainty;
    }

    /** @return array{0: ?string, 1: string} null: not touched */
    private function item(SeoContentPlanItem $item, string $layer, array $change, ?array $topics, ?string $planCertainty): array
    {
        $original = (array) ($item->original ?? []);
        // Kho Idea gives a made-up id to an idea without a keyword: such an id proves nothing.
        $idea = ($original['source'] ?? null) === 'idea_warehouse';
        $phrase = (string) ($original['phrase'] ?? $original['seed_text'] ?? $original['focus_keyword'] ?? ((array) ($item->proposal ?? []))['primary_keyword'] ?? '');
        if ($change['keywords'] !== null) {
            $id = (int) $item->object_id;
            if ($item->object_type === 'keyword' && array_key_exists($id, $change['keywords'])) {
                if ($idea) {
                    return [self::POSSIBLE, 'Trùng mã từ khóa, nhưng mục được tạo từ Kho Idea nên mã có thể không phải của từ khóa thật.'];
                }

                return ($change['sure'][$id] ?? true) ? [self::CERTAIN, 'Mục dùng đúng từ khóa này.'] : [self::POSSIBLE, 'Từ khóa của mục có quyết định chưa áp dụng.'];
            }
            $key = $phrase === '' ? '' : ContentProjectKeywordGuard::key($phrase);
            foreach ($key === '' || ($item->object_type === 'keyword' && ! $idea) ? [] : $change['keywords'] as $wanted) {
                if ($wanted !== null && ContentProjectKeywordGuard::key($wanted) === $key) {
                    return [self::POSSIBLE, 'Trùng chữ với từ khóa "'.$wanted.'".'];
                }
            }

            return [null, ''];
        }
        if ($topics !== null) {
            if ($topics === []) {
                return [null, ''];
            }
            $signals = is_array($original['signals'] ?? null) ? $original['signals'] : null;
            $match = is_array($signals['strategy_match'] ?? null) ? $signals['strategy_match'] : [];
            $ids = array_map('strval', array_filter(array_merge([$match['direction_id'] ?? null], (array) ($signals['strategy_topics'] ?? [])), 'is_scalar'));
            foreach ($topics as $id => $topic) {
                if (in_array((string) $id, $ids, true)) {
                    return [self::POSSIBLE, 'Mục được xếp vào chủ đề "'.($topic['name'] ?? $id).'".'];
                }
            }
            $named = $this->named($topics, array_filter([$match['name'] ?? null, $original['topic'] ?? null, $phrase], 'is_string'));
            if ($named !== null) {
                return [self::POSSIBLE, 'Mục có chữ trùng với chủ đề "'.$named.'".'];
            }

            return $signals === null ? [self::UNKNOWN, 'Mục không ghi thuộc chủ đề nào.'] : [null, ''];
        }

        return match (true) {
            in_array($layer, self::CLUSTER_LAYERS, true) => [self::UNKNOWN, 'Không có liên kết trực tiếp giữa phần này và từng mục.'],
            $planCertainty !== self::CERTAIN => [self::UNKNOWN, 'Kế hoạch của mục không ghi rõ dựa trên bản nào.'],
            default => [self::POSSIBLE, 'Mục thuộc website có thay đổi, nên xem lại.'],
        };
    }

    /**
     * Work already given out: through the items found, and for a keyword also articles assigned outside the plans.
     *
     * @param  array<int, array<string, mixed>>  $matched
     * @param  array<string, list<array<string, mixed>>>  $rows
     */
    private function tasks(array $matched, array $sites, array $change, array &$rows): void
    {
        $outside = [];
        if ($change['keywords'] !== null) {
            foreach ($sites as $id) {
                $live = app(ContentProjectKeywordGuard::class)->liveTasks($id);
                foreach ($change['keywords'] as $phrase) {
                    foreach ($phrase === null ? [] : ($live[ContentProjectKeywordGuard::key($phrase)] ?? []) as $task) {
                        $outside[$task['task_id']] = $phrase;
                    }
                }
            }
        }
        foreach (array_chunk(array_values(array_unique(array_merge(array_keys($matched), array_keys($outside)))), 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('seo_project_tasks as t')->leftJoin('articles as a', 'a.id', '=', 't.article_id')->whereIn('t.id', $chunk)->whereNull('t.deleted_at')->orderBy('t.id')
                ->get(['t.id', 't.project_id', 't.site_id', 't.article_id', 't.type', 't.status', 't.title', 't.keyword', 'a.status as article_status']) as $t) {
                $item = $matched[(int) $t->id] ?? null;
                $rows['tasks'][] = [
                    'task_id' => (int) $t->id, 'project_id' => (int) $t->project_id, 'site_id' => (int) $t->site_id, 'article_id' => $t->article_id !== null ? (int) $t->article_id : null,
                    'title' => (string) ($t->title ?: $t->keyword), 'stage' => self::stage($t), 'plan_ref' => $item['plan_ref'] ?? null, 'item_id' => $item['item_id'] ?? null,
                    'certainty' => $item['certainty'] ?? self::POSSIBLE,
                    'why' => $item !== null ? 'Bài được giao từ mục trong kế hoạch. '.$item['why'] : 'Bài đang viết cho từ khóa trùng chữ "'.$outside[(int) $t->id].'", giao ngoài kế hoạch.',
                ];
            }
        }
    }

    /** not_written | writing | written | published | cancelled */
    private static function stage(object $task): string
    {
        $status = (string) $task->status;
        if ($status === 'cancelled') {
            return 'cancelled';
        }
        // A rewrite starts from a page that is already public: it is published again only once the work is done.
        if (in_array((string) $task->article_status, SeoArticle::PUBLISHED_STATUSES, true) && ($task->type === 'create' || $status === 'completed')) {
            return 'published';
        }

        return match (true) {
            in_array($status, ['writing', 'processing'], true) => 'writing',
            in_array($status, ['reviewing', 'completed'], true) || ($status === 'archived' && $task->article_id !== null) => 'written',
            default => 'not_written',
        };
    }

    // ---------------------------------------------------------------- provenance

    /**
     * @param  array<string, mixed>  $change
     * @param  array{version: string}|null  $built
     * @return array{0: ?string, 1: string}
     */
    private function sessionCertainty(string $layer, array $change, ?array $built): array
    {
        $label = PrepareAuditService::LAYERS[$layer]['label'];
        if ($built === null) {
            return [self::UNKNOWN, 'Kế hoạch không ghi được lập từ bản '.$label.' nào nên không xác định được.'];
        }
        if ($change['has_change'] === null || ($change['drift'] && $change['now'] === null && $this->readErrors !== [])) {
            return [self::UNKNOWN, 'Kế hoạch được lập từ '.$label.' (bản '.$built['version'].'), nhưng chưa so được thay đổi.'];
        }
        if (! $change['drift']) {
            return [self::CERTAIN, 'Kế hoạch được lập từ '.$label.' của website này (bản '.$built['version'].').'];
        }
        $same = str_starts_with($built['version'], '@')
            ? $change['approved_at'] !== null && strtotime(substr($built['version'], 1)) === strtotime((string) $change['approved_at'])
            : $built['version'] === $change['now'];

        return $same ? [null, ''] : [self::CERTAIN, 'Kế hoạch được lập từ '.$label.' bản '.$built['version'].', bản đang dùng là '.($change['now'] ?? 'chưa có').'.'];
    }

    /**
     * Version of a part of Prepare the plan was made from: what the Agent cited at the last analysis, else what the
     * Prepare gate recorded when the plan was opened. Null when neither says it.
     *
     * @param  list<int>  $sites
     * @return array{version: string}|null
     */
    private function builtOn(string $layer, array $sites, array $meta, array $proposal): ?array
    {
        $cited = $this->cites($proposal, $sites, $layer);
        if ($cited !== []) {
            return ['version' => $cited[0]];
        }
        $keys = [
            'industry_context' => ['industry_core_revision_id'], 'market_research' => ['market_research_snapshot'], 'website_direction' => ['website_direction_version', 'website_direction_confirmed_at'],
            'master_strategy' => ['strategy_active_version'], 'keyword_foundation' => ['foundation_run_ref'],
        ][$layer] ?? [];
        foreach ((array) ($meta['prepare_gate']['sites'] ?? []) as $row) {
            if (in_array((int) ($row['site_id'] ?? 0), $sites, true)) {
                foreach ($keys as $key) {
                    $value = $row['provenance'][$key] ?? null;
                    if (is_scalar($value) && (string) $value !== '') {
                        return ['version' => (str_ends_with($key, '_at') ? '@' : '').$value];
                    }
                }
            }
        }

        return null;
    }

    /** @param list<int> $sites @return list<string> versions the Agent cited for a part, on these websites */
    private function cites(array $proposal, array $sites, string $layer): array
    {
        $out = [];
        foreach ((array) ($proposal['sites'] ?? []) as $row) {
            foreach (is_array($row) && in_array((int) ($row['site_id'] ?? 0), $sites, true) ? (array) ($row['sources'] ?? []) : [] as $ref) {
                $source = is_string($ref) ? PlanningAgentContextService::citeSource($ref) : null;
                if ($source !== null && in_array($source['source'], [$layer, $layer.'_topic'], true)) {
                    // Everything after "ms:<site>:", without the topic of the ref.
                    $out[] = (string) preg_replace('/:dir:.+$/', '', explode(':', $ref, 3)[2]);
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<int>|null websites the session was made for; null when it records none */
    private static function sessionSites(array $meta, array $allocations): ?array
    {
        $ids = (array) ($meta['data_sources']['site_ids'] ?? []) ?: (array) ($meta['prepare_gate']['site_ids'] ?? []) ?: array_column(array_filter($allocations, 'is_array'), 'site_id');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids === [] ? null : $ids;
    }

    /** @param list<int> $allowed @return list<int> the visible websites of the same industry */
    private function clusterSites(int $siteId, array $allowed): array
    {
        $key = $this->industryKey($siteId);
        if ($key === null) {
            return [$siteId];
        }
        $out = [$siteId];
        foreach (array_unique(array_map('intval', $allowed)) as $id) {
            if ($id !== $siteId && $this->industryKey($id) === $key) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function industryKey(int $siteId): ?string
    {
        $layer = $this->layers->layer($siteId, 'industry_context');
        if ($layer['status'] === PrepareLayerReader::UNREADABLE) {
            $this->unread($siteId, 'industry_context', 'Chưa đọc được website #'.$siteId.' thuộc ngành nào, nên có thể còn thiếu ảnh hưởng của website này.');
        }
        $key = $layer['data']['industry_context_key'] ?? null;

        return is_string($key) && $key !== '' ? $key : null;
    }

    // ---------------------------------------------------------------- texts

    /** @param array<string, array<string, int>> $counts */
    private function message(string $impact, array $change, string $layer, array $counts): string
    {
        if ($layer === 'business_facts') {
            return $change['summary'];
        }
        if ($impact === 'none') {
            return $change['has_change'] === false ? 'Không ảnh hưởng: '.lcfirst($change['summary']) : 'Không ảnh hưởng kế hoạch nào đang còn hiệu lực.';
        }
        $parts = [];
        foreach (['sessions' => 'kế hoạch tổng', 'plans' => 'kế hoạch con', 'items' => 'mục', 'tasks' => 'bài đã giao'] as $name => $label) {
            $c = $counts[$name];
            if (array_sum($c) > 0) {
                $parts[] = $label.': '.implode(', ', array_filter([
                    $c[self::CERTAIN] > 0 ? $c[self::CERTAIN].' chắc chắn' : null, $c[self::POSSIBLE] > 0 ? $c[self::POSSIBLE].' có thể' : null, $c[self::UNKNOWN] > 0 ? $c[self::UNKNOWN].' không xác định' : null,
                ]));
            }
        }

        return ($impact === 'unknown' ? 'Chưa xác định được ảnh hưởng. ' : 'Có ảnh hưởng. ').($parts === [] ? '' : ucfirst(implode('; ', $parts)).'.');
    }

    /** What a person can do next. Never done from here. @return list<array{code: string, message: string}> */
    private function suggestions(string $layer, array $change, array $rows): array
    {
        if ($layer === 'business_facts') {
            return [['code' => 'check_facts_in_articles', 'message' => 'Kiểm tra các bài đã viết có nêu dữ kiện cũ hay không ở Dữ kiện doanh nghiệp.']];
        }
        if ($change['has_change'] === false) {
            return [];
        }
        $out = [];
        if ($layer === 'market_research') {
            $out[] = ['code' => 'review_direction', 'message' => 'Nghiên cứu mới không làm mất hiệu lực định hướng website đã xác nhận. Nên xem lại định hướng, giữ nguyên hoặc xác nhận thay đổi.'];
        }
        $draft = count(array_filter($rows['sessions'], static fn (array $s): bool => $s['status'] === 'draft'));
        $open = count(array_filter($rows['sessions'], static fn (array $s): bool => $s['status'] === 'approved' && $s['waiting'] > 0));
        if ($draft > 0) {
            $out[] = ['code' => 'reanalyze_draft', 'message' => $draft.' kế hoạch chưa duyệt: phân tích lại sau khi thay đổi có hiệu lực.'];
        }
        if ($open > 0) {
            $out[] = ['code' => 'replace_or_keep', 'message' => $open.' kế hoạch đã duyệt còn bài chưa giao: lập kế hoạch thay thế, hoặc giao hết trước khi thay đổi, hoặc giữ nguyên và ghi lý do.'];
        }
        $stages = array_count_values(array_column($rows['tasks'], 'stage'));
        if (($stages['not_written'] ?? 0) > 0) {
            $out[] = ['code' => 'ask_person', 'message' => $stages['not_written'].' bài đã giao nhưng chưa viết: hỏi người phụ trách trước khi đổi.'];
        }
        if (($stages['writing'] ?? 0) + ($stages['written'] ?? 0) > 0) {
            $out[] = ['code' => 'note_for_review', 'message' => (($stages['writing'] ?? 0) + ($stages['written'] ?? 0)).' bài đang viết hoặc đã viết: giữ nguyên, ghi chú để xem khi duyệt bài.'];
        }
        if (($stages['published'] ?? 0) > 0) {
            $out[] = ['code' => 'rewrite_later', 'message' => $stages['published'].' bài đã đăng: đề xuất viết lại ở kế hoạch sau nếu cần.'];
        }

        return $out;
    }

    // ---------------------------------------------------------------- helpers

    private function unread(int $siteId, string $layer, string $message): void
    {
        $this->readErrors[$siteId.':'.$layer] ??= $message;
    }

    private function best(?string $a, ?string $b): ?string
    {
        return $a === null || ($b !== null && self::RANK[$b] < self::RANK[$a]) ? $b : $a;
    }

    /** Name of the first topic one of the texts carries (whole words, accents ignored), or null. @param array<array-key, string> $texts */
    private function named(array $topics, array $texts): ?string
    {
        // Kept apart: words at the end of one text and the start of the next are not a name.
        $text = ' '.implode(' | ', array_map(PlanningCandidatePoolService::fold(...), $texts)).' ';
        foreach ($topics as $topic) {
            $name = PlanningCandidatePoolService::fold((string) ($topic['name'] ?? ''));
            // One word is too general to tie an article to a topic (same limit as the order of the candidates).
            if (count(explode(' ', $name)) >= 2 && str_contains($text, ' '.$name.' ')) {
                return (string) $topic['name'];
            }
        }

        return null;
    }

    /** @param list<int> $ids @return array<int, ?string> */
    private function phrases(array $ids): array
    {
        $out = array_fill_keys($ids, null);
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (DB::connection(self::C)->table('keywords')->whereIn('id', $chunk)->get(['id', 'phrase']) as $row) {
                $out[(int) $row->id] = (string) $row->phrase;
            }
        }

        return $out;
    }

    /** @return array<int|string, mixed> */
    private static function decode(mixed $json): array
    {
        $value = is_string($json) ? json_decode($json, true) : $json;

        return is_array($value) ? $value : [];
    }
}
