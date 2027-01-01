<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFacts;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use Omnichannel\Addons\ContentProjects\Services\Foundation\MasterStrategyService;
use Omnichannel\Addons\ContentProjects\Services\Keywords\StrategyDifference;

/**
 * State of the approved Prepare of each website: what is in effect, what is missing, what does not fit together, and
 * where a person goes to put it right. Read only, repairs nothing, never opens raw research.
 *
 * The rules of "complete" are those of PlanningPrepareGate. Added here: a read that failed is told apart from a part
 * that is not there, and business facts nobody confirmed yet, which the gate does not look at.
 */
final class PrepareAuditService
{
    /** Name of each part of Prepare on screen, and where it is worked on (the step names of PlanningPrepareGate::STEPS). */
    public const LAYERS = [
        'industry_context' => ['label' => 'Kiến thức ngành', 'step' => 'industry'],
        'market_research' => ['label' => 'Nghiên cứu thị trường', 'step' => 'market-research'],
        'website_direction' => ['label' => 'Định hướng website', 'step' => 'website-strategy'],
        'master_strategy' => ['label' => 'Chiến lược chủ đề', 'step' => 'master-strategy'],
        'keyword_foundation' => ['label' => 'Kho từ khóa', 'step' => 'foundation'],
        'business_facts' => ['label' => 'Dữ kiện doanh nghiệp', 'step' => 'overview'],
    ];

    /** Gate reasons that mean "could not be read", not "is not there". */
    private const UNREADABLE = ['prepare_status_unavailable', 'market_research_unavailable'];

    private const SEVERITY = ['blocking' => 0, 'warning' => 1, 'info' => 2];

    /** @var (callable(int, list<int>): list<array<string, mixed>>)|null */
    private $facts = null;

    public function __construct(
        private readonly PlanningPrepareGate $gate,
        private readonly PrepareLayerReader $layers,
        private readonly PlanningAutomationService $automation,
        private readonly MasterStrategyService $strategies,
    ) {}

    /** Tests replace BusinessFactVersions::all(). */
    public function setFactsProvider(?callable $provider): void
    {
        $this->facts = $provider;
    }

    /**
     * @param  list<int>  $siteIds
     * @param  array{site_ids?: ?list<int>}  $input
     * @return array<string, mixed>
     */
    public function audit(int $ownerId, array $siteIds, array $input): array
    {
        $sites = PlanningSiteScope::pick($siteIds, $input['site_ids'] ?? null);
        $gate = $this->gate->evaluate($ownerId, $sites);
        $gateSites = array_column($gate['sites'], null, 'site_id');
        $businesses = $this->businesses($ownerId, $sites);
        $rows = [];
        foreach ($sites as $i => $id) {
            $rows[] = $this->site($i + 1, $id, (array) ($gateSites[$id] ?? []), $businesses);
        }
        $states = array_count_values(array_column($rows, 'state')) + ['ready' => 0, 'incomplete' => 0, 'unreadable' => 0];
        $severities = array_count_values(array_column(array_merge([], ...array_column($rows, 'issues')), 'severity')) + ['blocking' => 0, 'warning' => 0, 'info' => 0];

        return [
            'checked_at' => now()->setTimezone($this->automation->timezone())->toIso8601String(),
            'sites' => $rows,
            'summary' => [
                'total' => count($rows), 'ready' => $states['ready'], 'incomplete' => $states['incomplete'], 'unreadable' => $states['unreadable'],
                'issues' => ['blocking' => $severities['blocking'], 'warning' => $severities['warning'], 'info' => $severities['info']],
                'message' => $states['ready'].'/'.count($rows).' website đã hoàn tất Prepare'
                    .($states['incomplete'] > 0 ? ', '.$states['incomplete'].' website còn thiếu' : '')
                    .($states['unreadable'] > 0 ? ', '.$states['unreadable'].' website chưa đọc được đủ dữ liệu' : '').'.',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $gate  the website's row of PlanningPrepareGate::evaluate()
     * @param  list<array<string, mixed>>|null  $businesses  null: could not be read
     * @return array<string, mixed>
     */
    private function site(int $order, int $id, array $gate, ?array $businesses): array
    {
        $read = $this->layers->site($id);
        $issues = [];
        $add = static function (string $layer, string $code, string $severity, string $message, ?string $goTo = null) use (&$issues, $id): void {
            $issues[$layer.':'.$code] ??= ['layer' => $layer, 'code' => $code, 'severity' => $severity, 'message' => $message, 'fix' => self::fix($goTo ?? $layer, $id)];
        };
        foreach ($read['read_errors'] as $layer) {
            $add($layer, 'unreadable', 'warning', 'Chưa đọc được '.self::LAYERS[$layer]['label'].'. Đây là lỗi đọc dữ liệu, không phải là thiếu. Hãy thử kiểm tra lại.');
        }
        $unreadable = $read['read_errors'] !== [];
        foreach ((array) ($gate['checks'] ?? []) as $step => $check) {
            foreach (($check['ok'] ?? false) ? [] : (array) ($check['reasons'] ?? []) as $reason) {
                if (in_array($reason, self::UNREADABLE, true)) {
                    // The gate repeats one failed read on every step: said once.
                    $unreadable = true;
                    $layer = $reason === 'market_research_unavailable' ? 'market_research' : 'prepare';
                    if (! isset($issues[$layer.':unreadable'])) {
                        $add($layer, 'unreadable', 'warning', (PlanningPrepareGate::REASONS[$reason] ?? 'Chưa đọc được trạng thái Prepare.').' Đây là lỗi đọc dữ liệu, không phải là thiếu.');
                    }
                } elseif (! in_array($step, $read['read_errors'], true)) {
                    // A part that could not be read is never called missing, whatever the gate made of it.
                    $add(isset(self::LAYERS[$step]) ? $step : 'prepare', (string) $reason, ($check['required'] ?? true) ? 'blocking' : 'warning', PlanningPrepareGate::REASONS[$reason] ?? (string) $reason,
                        in_array($reason, ['strategy_revision_mismatch', 'foundation_apply_failed'], true) ? 'keyword_foundation' : null);
                }
            }
        }
        foreach ((array) ($gate['warnings'] ?? []) as $w) {
            $add((string) $w['step'], (string) $w['reason'], 'warning', (string) $w['message']);
        }
        $this->versions($id, (array) ($gate['provenance'] ?? []), $read, $issues, $add);
        foreach ($read['missing'] as $layer) {
            if ($layer !== 'business_facts' && array_filter($issues, static fn (array $i): bool => $i['layer'] === $layer) === []) {
                $add($layer, 'missing', 'warning', 'Chưa có '.self::LAYERS[$layer]['label'].' đã duyệt.');
            }
        }
        $this->facts($id, $read, $businesses, $add);

        $issues = array_values($issues);
        usort($issues, static fn (array $a, array $b): int => [self::SEVERITY[$a['severity']], $a['layer'], $a['code']] <=> [self::SEVERITY[$b['severity']], $b['layer'], $b['code']]);
        $blocking = array_filter($issues, static fn (array $i): bool => $i['severity'] === 'blocking') !== [];

        return [
            'order' => $order, 'site_id' => $id, 'domain' => $gate['domain'] ?? null,
            'state' => $unreadable ? 'unreadable' : ($blocking ? 'incomplete' : 'ready'),
            // State of each part only; its content is read on its own screen.
            'layers' => array_map(static fn (array $l): array => array_diff_key($l, ['data' => true]), $read['layers']),
            'basis_ref' => $read['basis_ref'],
            'read_errors' => $read['read_errors'],
            'issues' => $issues,
        ];
    }

    /**
     * Parts that rest on different versions of the same thing. Said once: not when the gate already says it.
     *
     * @param  array<string, mixed>  $p  provenance of the gate
     * @param  array<string, mixed>  $read
     */
    private function versions(int $id, array $p, array $read, array $issues, callable $add): void
    {
        $active = $p['strategy_active_version'] ?? null;
        $confirmed = $p['strategy_confirmed_version'] ?? null;
        $audited = $p['audit_strategy_version'] ?? null;
        if (in_array('master_strategy', $read['read_errors'], true) || $active === null) {
            return;
        }
        // The confirmed version is the one Prepare began with. A later one is put in effect by the Manager and carries that approval itself.
        if ($confirmed !== null && (int) $confirmed !== (int) $active && ($read['layers']['master_strategy']['approved_at'] ?? null) === null) {
            $add('master_strategy', 'strategy_version_mismatch', 'warning', 'Chiến lược đang dùng là bản '.$active.' nhưng bản đã xác nhận là bản '.$confirmed.'.');
        }
        if ($audited !== null && (int) $audited !== (int) $active && ! isset($issues['master_strategy:strategy_revision_mismatch'])) {
            $changed = $this->topicsChanged($id, (int) $audited, (int) $active);
            if ($changed !== '') {
                $add('keyword_foundation', 'foundation_strategy_mismatch', 'warning', $changed === null
                    ? 'Kho từ khóa được đánh giá theo chiến lược bản '.$audited.', chiến lược đang dùng là bản '.$active.'. Nên xem lại các từ khóa liên quan.'
                    : 'Từ lần đánh giá từ khóa gần nhất, chiến lược có '.$changed.'. Nên khảo sát lại các từ khóa liên quan.');
            }
        }
    }

    /** What changed in the topics, by the rule of the keyword store. '' = nothing that matters for keywords, null = cannot be compared. */
    private function topicsChanged(int $id, int $from, int $to): ?string
    {
        try {
            $old = $this->strategies->version($id, $from)['body']['directions'] ?? null;
            $new = $this->strategies->version($id, $to)['body']['directions'] ?? null;
        } catch (\Throwable $e) {
            Log::warning('planning.prepare_audit.strategy_versions_failed', ['site_id' => $id, 'error' => $e->getMessage()]);

            return null;
        }
        if (! is_array($old) || ! is_array($new)) {
            return null;
        }
        $topics = (new StrategyDifference($old, $new))->topics;
        $words = ['added' => 'chủ đề mới', 'changed' => 'chủ đề đổi nội dung', 'removed' => 'chủ đề không còn dùng'];
        $parts = array_filter(array_map(static fn (string $k): string => $topics[$k] === [] ? '' : count($topics[$k]).' '.$words[$k], array_keys($words)));

        return implode(', ', $parts);
    }

    /**
     * Business facts are optional in Prepare: nothing here blocks a plan.
     *
     * @param  array<string, mixed>  $read
     * @param  list<array<string, mixed>>|null  $businesses
     */
    private function facts(int $id, array $read, ?array $businesses, callable $add): void
    {
        $layer = $read['layers']['business_facts'];
        if ($layer['status'] === PrepareLayerReader::UNREADABLE) {
            return;
        }
        if ($layer['status'] === PrepareLayerReader::MISSING) {
            $add('business_facts', 'facts_not_set', 'info', 'Website chưa được gắn với doanh nghiệp nào nên bài viết không có dữ kiện doanh nghiệp để dùng.');

            return;
        }
        if ($businesses === null) {
            $add('business_facts', 'facts_pending_unknown', 'info', 'Chưa đọc được danh sách dữ kiện đang chờ xác nhận.');

            return;
        }
        if ((array) ($layer['data']['facts'] ?? []) === []) {
            $add('business_facts', 'facts_none_confirmed', 'warning', 'Doanh nghiệp của website chưa có dữ kiện nào được xác nhận.');
        }
        $key = $layer['data']['key'] ?? null;
        foreach ($businesses as $b) {
            if (($b['key'] ?? null) !== $key) {
                continue;
            }
            $pending = array_filter((array) ($b['facts'] ?? []), static fn (array $f): bool => ($f['status'] ?? '') === 'pending'
                && ((array) ($f['site_ids'] ?? []) === [] || in_array($id, array_map('intval', $f['site_ids']), true)));
            if ($pending !== []) {
                $names = array_values(array_unique(array_map(static fn (array $f): string => BusinessFacts::KINDS[$f['kind'] ?? '']['label'] ?? 'Dữ kiện khác', $pending)));
                $add('business_facts', 'facts_pending', 'warning', count($pending).' dữ kiện doanh nghiệp chưa xác nhận: '.implode(', ', $names).'. Bài viết chưa dùng các dữ kiện này.');
            }
        }
    }

    /** @param list<int> $sites @return list<array<string, mixed>>|null */
    private function businesses(int $ownerId, array $sites): ?array
    {
        try {
            return $this->facts !== null ? ($this->facts)($ownerId, $sites) : app(BusinessFactVersions::class)->all($ownerId, $sites);
        } catch (\Throwable $e) {
            Log::warning('planning.prepare_audit.facts_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** Where a person goes; nothing is repaired from here. @return array<string, mixed> */
    private static function fix(string $layer, int $siteId): array
    {
        $def = self::LAYERS[$layer] ?? ['label' => 'Prepare', 'step' => 'overview'];

        return ['view' => 'prepare', 'step' => $def['step'], 'screen' => $layer === 'business_facts' ? 'facts' : null, 'site_id' => $siteId, 'label' => 'Mở '.$def['label']];
    }
}
