<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Planning agent proposal. Validates schema. Never auto-approves or auto-assigns.
 * Tests use mock payloads only. Missing metrics stay unknown.
 */
final class PlanningAgentService
{
    public function __construct(
        private readonly PlanningGscService $gsc,
        private readonly PlanningCapacityService $capacity,
        private readonly PlanningSessionService $sessions,
    ) {}

    /**
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function context(int $ownerId, array $siteIds, ?string $sessionRef = null): array
    {
        $gsc = $this->gsc->statusForSites($ownerId, $siteIds);
        $capacity = $this->capacity->snapshot($ownerId, now()->format('Y-m'));
        $previous = null;
        if ($sessionRef) {
            $previous = $this->sessions->show($ownerId, $sessionRef, $siteIds);
        }

        return [
            'industry' => $this->safePrepare('industry', $siteIds),
            'website_direction' => $this->safePrepare('website_direction', $siteIds),
            'master_strategy' => $this->safePrepare('master_strategy', $siteIds),
            'foundation' => $this->safePrepare('foundation', $siteIds),
            'market_research_1_5' => \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchFeature::gateMode(),
            // Approved immutable snapshot per website (compact). Only approved research is ever passed on.
            'market_research' => $this->safeMarketResearch($siteIds),
            'market_research_rules' => \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchContract::consumerRules(),
            'gsc' => $gsc,
            'capacity' => $capacity,
            'previous' => $previous,
            'rules' => [
                'facts_separated_from_judgement' => true,
                'unknown_when_missing' => true,
                'no_auto_approve' => true,
                'no_auto_assign' => true,
                'no_prepare_mutation' => true,
                'market_research_claim_types_respected' => true,
            ],
        ];
    }

    public function prompt(): string
    {
        $path = dirname(__DIR__, 3).'/resources/prompts/planning-overview.v1.md';

        return is_file($path) ? (string) file_get_contents($path) : 'Planning overview proposal. Return JSON only.';
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function validate(array $proposal, array $siteIds): array
    {
        $sites = $proposal['sites'] ?? null;
        if (! is_array($sites) || $sites === []) {
            throw new \InvalidArgumentException('Proposal thiếu danh sách website.');
        }
        $seen = [];
        $weight = 0.0;
        foreach ($sites as $row) {
            $siteId = (int) ($row['site_id'] ?? 0);
            if (! in_array($siteId, $siteIds, true)) {
                throw new \InvalidArgumentException('Proposal chứa website ngoài tập đã chọn.');
            }
            $seen[] = $siteId;
            $weight += (float) ($row['weight'] ?? 0);
            foreach (['clicks', 'impressions', 'position'] as $metric) {
                if (array_key_exists($metric, $row) && $row[$metric] === '') {
                    throw new \InvalidArgumentException('Số liệu trống phải ghi unknown.');
                }
            }
        }
        if (abs($weight - 100.0) > 0.05) {
            throw new \InvalidArgumentException('Tổng tỷ trọng proposal phải bằng 100.');
        }

        return [
            'ok' => true,
            'site_ids' => $seen,
            'weight_sum' => $weight,
            'auto_approved' => false,
        ];
    }

    /**
     * Persist a validated proposal onto the current session revision. Never auto-approves.
     *
     * @param  list<int>  $siteIds
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function persistProposal(int $ownerId, array $siteIds, string $sessionRef, array $proposal, int $actorId): array
    {
        $this->validate($proposal, $siteIds);
        $allocations = [];
        foreach ($proposal['sites'] as $row) {
            $allocations[] = [
                'site_id' => (int) $row['site_id'],
                'weight' => (float) ($row['weight'] ?? 0),
                'judgement' => (string) ($row['judgement'] ?? ''),
                'facts' => $row['facts'] ?? [],
                'priority' => $row['priority'] ?? null,
                'direction' => $row['direction'] ?? null,
            ];
        }

        return $this->sessions->revise($ownerId, $sessionRef, $siteIds, [
            'agent_proposal' => $proposal + ['persisted' => true, 'auto_approved' => false],
            'reason' => 'Owner lưu proposal Agent',
            'allocations' => $this->sessions->show($ownerId, $sessionRef, $siteIds)['allocations'],
        ], $actorId) + ['allocations_preview' => $allocations, 'auto_approved' => false];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function validateIdeas(array $payload): array
    {
        $ideas = $payload['ideas'] ?? null;
        if (! is_array($ideas) || $ideas === []) {
            throw new \InvalidArgumentException('Agent Ideas thiếu danh sách.');
        }
        foreach ($ideas as $idea) {
            if (! is_array($idea) || trim((string) ($idea['title'] ?? $idea['primary_keyword'] ?? '')) === '') {
                throw new \InvalidArgumentException('Mỗi Idea cần title hoặc primary_keyword.');
            }
        }

        return ['ok' => true, 'count' => count($ideas), 'auto_approved' => false];
    }

    /**
     * Deterministic mock proposal from real backend context. Used when no provider is selected.
     *
     * @param  list<int>  $siteIds
     * @return array<string, mixed>
     */
    public function manualProposal(int $ownerId, array $siteIds): array
    {
        $gsc = $this->gsc->statusForSites($ownerId, $siteIds);
        $weights = PlanningMath::allocate(100, array_fill_keys($siteIds, 1));
        $sites = [];
        foreach ($gsc['sites'] as $site) {
            $metrics = $site['metrics'];
            $sites[] = [
                'site_id' => $site['site_id'],
                'weight' => $weights[$site['site_id']] ?? 0,
                'priority' => 'this_period',
                'clicks' => $metrics['available'] ? $metrics['clicks'] : 'unknown',
                'impressions' => $metrics['available'] ? $metrics['impressions'] : 'unknown',
                'facts' => [
                    'coverage' => $site['coverage']['status'],
                    'blank' => $site['blank'],
                ],
                'judgement' => $site['blank']
                    ? 'Site Blank do Owner chọn; không dùng số liệu GSC.'
                    : 'Đánh giá thủ công vì chưa chọn provider.',
            ];
        }

        return ['sites' => $sites, 'source' => 'manual', 'provider_called' => false];
    }

    /** @param list<int> $siteIds @return array<string, mixed> */
    /**
     * @param  list<int>  $siteIds
     * @return array<int, array<string, mixed>>
     */
    private function safeMarketResearch(array $siteIds): array
    {
        $out = [];
        $reader = \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchReadiness::class;
        if (! class_exists($reader)) {
            return $out;
        }
        $byCluster = [];
        foreach (array_slice($siteIds, 0, 50) as $siteId) {
            $compact = app($reader)->compactForSite((int) $siteId);
            $ref = $compact['snapshot_ref'] ?? null;
            // One copy of each cluster snapshot; other websites point at it.
            $out[(int) $siteId] = $ref !== null && isset($byCluster[$ref])
                ? ['available' => true, 'same_as_site_id' => $byCluster[$ref], 'snapshot_ref' => $ref, 'readiness' => $compact['readiness'] ?? null]
                : $compact;
            if ($ref !== null) {
                $byCluster[$ref] ??= (int) $siteId;
            }
        }

        return $out;
    }

    private function safePrepare(string $kind, array $siteIds): array
    {
        try {
            if ($kind === 'foundation' && class_exists(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class) && $siteIds !== []) {
                return ['status' => 'read', 'site' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\SiteFoundationService::class)->status((int) $siteIds[0])];
            }
            if ($kind === 'industry' && class_exists(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class) && $siteIds !== []) {
                return ['status' => 'read', 'payload' => app(\Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService::class)->payloadForSite((int) $siteIds[0])];
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('planning.agent.prepare_read_failed', ['kind' => $kind, 'error' => $e->getMessage()]);

            return ['status' => 'unavailable', 'error' => $e->getMessage()];
        }

        return ['status' => 'not_loaded', 'rule' => 'confirmed_only'];
    }
}
