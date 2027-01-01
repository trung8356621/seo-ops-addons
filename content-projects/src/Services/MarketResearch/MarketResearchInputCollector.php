<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage;
use Omnichannel\Addons\ContentProjects\Services\Foundation\IndustryContextNativeService;

/**
 * Builds the research input automatically from data the Owner already approved or synced:
 * the active Industry Context (compact core + branches), each website's profile and any confirmed direction,
 * and GSC intelligence (12-month performance, seasonality, 28/90-day comparisons, bounded query lists).
 * Read-only. Each source degrades to "unavailable" instead of failing the start.
 *
 * Emits the internal sources (industry_context / website / gsc) the agent may cite for site-scoped facts, the
 * research plan (objectives, evidence requirements, fallbacks) and the capability statuses: declared tools are
 * NOT available until verified (server-side here, or by the agent's probe at claim).
 */
final class MarketResearchInputCollector
{
    private const C = 'omi_seo_ai';

    private const BRANCH_BYTES = 30000;

    /** @var (callable(int $siteId): array<string, mixed>)|null */
    private $industrySource = null;

    /** @var (callable(list<int> $siteIds): array<string, mixed>)|null  MarketResearchGscIntelligence::forSites() shape */
    private $gscSource = null;

    /** @var (callable(int $ownerId): array<string, mixed>)|null */
    private $driveStatusSource = null;

    public function setIndustrySource(?callable $source): void
    {
        $this->industrySource = $source;
    }

    public function setGscSource(?callable $source): void
    {
        $this->gscSource = $source;
    }

    public function setDriveStatusSource(?callable $source): void
    {
        $this->driveStatusSource = $source;
    }

    /**
     * @param  array<string, mixed>  $cluster  MarketResearchClusterResolver::cluster()
     * @param  array<string, mixed>|null  $previous  compact previous snapshot (refresh)
     * @param  array{language?: ?string, market?: ?string, capabilities?: list<string>, notes?: ?string}  $options
     * @return array{input: array<string, mixed>, sources: list<array<string, mixed>>, capabilities: array<string, mixed>}
     */
    public function collect(int $ownerId, array $cluster, ?array $previous, array $options = []): array
    {
        $siteIds = array_map('intval', $cluster['site_ids']);
        $now = now()->toIso8601String();
        $industry = $this->industry($siteIds[0]);
        $gsc = $this->gsc($siteIds);
        $sources = [];
        if (($industry['available'] ?? false) === true) {
            $sources[] = ['ref' => 'SYS-INDUSTRY', 'source_type' => 'industry_context', 'title' => 'Industry Context: '.$cluster['name'].' (revision '.($industry['core_revision_id'] ?? '?').')', 'retrieved_at' => $now, 'origin' => 'system'];
        }
        $sites = [];
        foreach ($cluster['sites'] as $site) {
            $sid = (int) $site['site_id'];
            $siteGsc = self::gscState($gsc['sites'][$sid] ?? ['available' => false], ($gsc['read_failed'] ?? false) === true);
            $gsc['sites'][$sid] = $siteGsc;
            $sites[] = [
                'site_id' => $sid,
                'domain' => $site['domain'],
                'website_direction' => $industry['directions'][$sid] ?? null,
                'gsc' => $siteGsc,
            ];
            $sources[] = ['ref' => 'SYS-WEB-'.$sid, 'source_type' => 'website', 'title' => 'Website '.($site['domain'] ?? $sid), 'url' => ($site['domain'] ?? '') !== '' ? 'https://'.ltrim((string) $site['domain'], '/') : null, 'retrieved_at' => $now, 'origin' => 'system'];
            if ((int) ($siteGsc['performance']['days_with_data'] ?? 0) > 0) {
                $sources[] = ['ref' => 'SYS-GSC-'.$sid, 'source_type' => 'gsc', 'title' => 'GSC Website Performance '.($site['domain'] ?? $sid).' '.($gsc['window']['start'] ?? '').'→'.($gsc['window']['end'] ?? '').' ('.($siteGsc['performance']['source'] ?? 'gsc').')', 'retrieved_at' => $siteGsc['captured_at'] ?? $now, 'origin' => 'system'];
            }
            if (($siteGsc['queries']['available'] ?? false) === true) {
                $sources[] = ['ref' => 'SYS-GSCQ-'.$sid, 'source_type' => 'gsc', 'title' => 'GSC query intelligence '.($site['domain'] ?? $sid).' (90 ngày, '.(int) ($siteGsc['queries']['distinct_queries'] ?? 0).' truy vấn)', 'retrieved_at' => $siteGsc['captured_at'] ?? $now, 'origin' => 'system'];
            }
        }
        $capabilities = $this->capabilities($ownerId, $options['capabilities'] ?? [], $gsc);

        $input = [
            'cluster' => [
                'industry_context_key' => $cluster['industry_context_key'],
                'name' => $cluster['name'],
                'site_ids' => $siteIds,
                'core_revision_id' => $cluster['core_revision_id'],
            ],
            'research_language' => $options['language'] ?? 'vi',
            'research_market' => $options['market'] ?? null,
            'owner_notes' => isset($options['notes']) ? mb_substr((string) $options['notes'], 0, 2000) : null,
            'industry_context' => $industry['payload'] ?? ['available' => false],
            'sites' => $sites,
            'gsc_window' => $gsc['window'] ?? null,
            'evidence_scopes' => [
                'internal' => 'industry_context, website, gsc: describe the Owner websites; verify site-scoped findings only.',
                'external' => 'web, serp, tool, import: describe the market, competitors, products, prices and trends.',
            ],
            'research_plan' => $this->plan($capabilities),
            'previous_snapshot' => $previous,
            'collected_at' => $now,
        ];

        return ['input' => $input, 'sources' => $sources, 'capabilities' => $capabilities];
    }

    /** @return array{available: bool, core_revision_id?: ?int, payload?: array<string, mixed>, directions?: array<int, mixed>} */
    private function industry(int $siteId): array
    {
        try {
            $payload = $this->industrySource !== null
                ? ($this->industrySource)($siteId)
                : app(IndustryContextNativeService::class)->payloadForSite($siteId, true);
        } catch (\Throwable $e) {
            Log::warning('market_research.input.industry_failed', ['site_id' => $siteId, 'error' => $e->getMessage()]);

            return ['available' => false, 'payload' => ['available' => false, 'reason' => 'read_failed']];
        }
        if (! is_array($payload) || ($payload['available'] ?? false) !== true) {
            return ['available' => false, 'payload' => ['available' => false, 'reason' => $payload['reason'] ?? 'unavailable']];
        }
        $directions = [];
        foreach ((array) ($payload['cluster_website_directions'] ?? []) as $row) {
            if (is_array($row) && isset($row['site_id'])) {
                $directions[(int) $row['site_id']] = $row;
            }
        }

        return [
            'available' => true,
            'core_revision_id' => isset($payload['core_revision_id']) ? (int) $payload['core_revision_id'] : null,
            'directions' => $directions,
            'payload' => [
                'available' => true,
                'industry_context_key' => $payload['industry_context_key'] ?? null,
                'name' => $payload['name'] ?? null,
                'core_revision_id' => $payload['core_revision_id'] ?? null,
                'core' => $payload['core'] ?? null,
                'discovery' => $this->bounded($payload['discovery'] ?? null),
                'breakout' => $this->bounded($payload['breakout'] ?? null),
                'match' => $this->bounded($payload['match'] ?? null),
            ],
        ];
    }

    /** Keeps branch JSON within a size budget so one input stays small enough for any agent. */
    private function bounded(mixed $branch): mixed
    {
        if (! is_array($branch)) {
            return $branch;
        }
        $json = json_encode($branch, JSON_UNESCAPED_UNICODE) ?: '';
        if (strlen($json) <= self::BRANCH_BYTES) {
            return $branch;
        }
        $out = [];
        foreach ($branch as $k => $v) {
            $out[$k] = is_array($v) ? array_slice($v, 0, 10, true) : (is_string($v) ? mb_substr($v, 0, 1000) : $v);
        }

        return ['_truncated' => true] + $out;
    }

    /**
     * @param  list<int>  $siteIds
     * @return array{window: ?array<string, mixed>, sites: array<int, array<string, mixed>>}
     */
    private function gsc(array $siteIds): array
    {
        try {
            return $this->gscSource !== null
                ? ($this->gscSource)($siteIds)
                : app(MarketResearchGscIntelligence::class)->forSites($siteIds);
        } catch (\Throwable $e) {
            Log::warning('market_research.input.gsc_failed', ['error' => $e->getMessage()]);

            return ['window' => null, 'sites' => [], 'read_failed' => true];
        }
    }

    /**
     * A website whose Search Console data could not be read says so, in words the Agent reads too. It is not a website
     * without Search Console. MarketResearchGscIntelligence reports a failed part as source `error` / error `read_failed`.
     *
     * @param  array<string, mixed>  $site
     * @return array<string, mixed>
     */
    private static function gscState(array $site, bool $allFailed): array
    {
        $daily = $allFailed || ($site['performance']['source'] ?? null) === 'error';
        $queries = $allFailed || ($site['queries']['error'] ?? null) === 'read_failed';
        if (! $daily && ! $queries) {
            return $site;
        }
        $what = $daily && $queries ? 'dữ liệu Search Console' : ($daily ? 'số liệu theo ngày của Search Console' : 'danh sách truy vấn của Search Console');
        $say = 'Chưa đọc được '.$what.' của website này khi mở phiên. Đây là lỗi đọc dữ liệu: không kết luận website không có Search Console hoặc không có lượt tìm kiếm.';
        // forSites() counts an unread year as 0 days of data; that sentence would contradict this one.
        $other = $daily ? array_filter((array) ($site['limitations'] ?? []), static fn ($l): bool => ! str_starts_with((string) $l, 'Dữ liệu hiệu suất có 0/')) : (array) ($site['limitations'] ?? []);

        return ['status' => 'unreadable', 'reason' => 'read_failed', 'limitations' => [$say, ...array_values($other)]] + $site;
    }

    /**
     * Objectives, evidence requirements and the fallback chain per section, annotated with what is verified now.
     *
     * @param  array<string, mixed>  $capabilities
     * @return array<string, mixed>
     */
    public function plan(array $capabilities): array
    {
        $verified = (array) ($capabilities['verified'] ?? []);
        $plan = [];
        foreach (MarketResearchContract::OBJECTIVES as $section => $o) {
            $chain = [];
            foreach ($o['fallback'] as $step) {
                $cap = explode(':', $step)[0];
                $chain[] = ['step' => $step, 'status' => array_key_exists($cap, MarketResearchContract::CAPABILITIES) ? (in_array($cap, $verified, true) ? 'verified' : 'needs_probe_or_unavailable') : 'always'];
            }
            $plan[$section] = [
                'label' => MarketResearchContract::SECTIONS[$section],
                'questions' => $o['questions'],
                'evidence' => [
                    'market_level_verified_fact_needs_external_source' => true,
                    'external_required' => $o['external_required'],
                    'max_source_age_days' => $o['max_source_age_days'],
                    'record' => ['url', 'published_at', 'retrieved_at', 'market', 'capability'],
                ],
                'fallback' => $chain,
            ];
        }

        return $plan;
    }

    /**
     * Capability statuses. Server-verifiable ones are checked here; agent tools declared at start stay "declared"
     * until the agent's probe verifies them (MarketResearchService::claim). Nothing is required.
     *
     * @param  list<string>  $declared
     * @param  array<string, mixed>  $gsc
     * @return array{statuses: array<string, array<string, mixed>>, verified: list<string>, declared: list<string>, missing: list<string>, available: list<string>, drive: array<string, mixed>, required: list<string>}
     */
    private function capabilities(int $ownerId, array $declared, array $gsc): array
    {
        $now = now()->toIso8601String();
        $declared = array_values(array_intersect(MarketResearchContract::capabilityKeys(), array_map('strval', $declared)));
        $statuses = [];
        foreach (MarketResearchContract::CAPABILITIES as $cap => $def) {
            $statuses[$cap] = ['status' => in_array($cap, $declared, true) ? 'declared' : 'unverified', 'verified_by' => null, 'checked_at' => null];
        }
        $drive = $this->driveStatus($ownerId);
        $statuses['google_drive'] = ['status' => ($drive['available'] ?? false) === true ? 'verified' : 'unavailable', 'verified_by' => 'server', 'checked_at' => $now, 'detail' => $drive['status'] ?? null];
        $gscOk = false;
        $unread = [];
        foreach ((array) ($gsc['sites'] ?? []) as $sid => $row) {
            $gscOk = $gscOk || ($row['available'] ?? false) === true;
            if (($row['reason'] ?? null) === 'read_failed') {
                $unread[] = (int) $sid;
            }
        }
        $statuses['gsc'] = ['status' => $gscOk ? 'verified' : 'unavailable', 'verified_by' => 'server', 'checked_at' => $now]
            + ($unread !== [] ? ['detail' => 'read_failed', 'unreadable_site_ids' => $unread] : []);
        $statuses['imported_research'] = ['status' => 'unavailable', 'verified_by' => 'server', 'checked_at' => $now, 'detail' => 'no dataset imported yet'];

        return MarketResearchCapabilities::summarize($statuses, $drive);
    }

    /** @return array<string, mixed> */
    private function driveStatus(int $ownerId): array
    {
        try {
            if ($this->driveStatusSource !== null) {
                return ($this->driveStatusSource)($ownerId);
            }
            if (! interface_exists(GoogleDriveStorage::class) || ! app()->bound(GoogleDriveStorage::class)) {
                return ['available' => false, 'status' => 'not_installed'];
            }
            $s = app(GoogleDriveStorage::class)->status($ownerId);

            return ['available' => (bool) ($s['available'] ?? false), 'status' => (string) ($s['status'] ?? 'unknown'), 'root_folder_name' => $s['root_folder_name'] ?? null];
        } catch (\Throwable $e) {
            return ['available' => false, 'status' => 'error'];
        }
    }
}
