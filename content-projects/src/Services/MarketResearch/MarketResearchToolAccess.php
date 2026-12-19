<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Omnichannel\Addons\Content\DataTransfer\SerpRankRequest;
use Omnichannel\Addons\SearchIntelligence\Providers\Serp\SerpApiProvider;
use Omnichannel\Addons\SearchIntelligence\Providers\Serp\SerpRankProviderRegistry;
use Omnichannel\Addons\SearchIntelligence\Services\SeoProviderConnectionStatusService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoSerpProviderConnectionService;

/**
 * Market Research tool readiness and SERP Quick Audit, on the Owner's existing SEO-OPS API Connections.
 *
 * - tools(): which API connections exist for the research capabilities (configured / active / last check). A
 *   connection is never "verified" here: only a successful Quick Audit (or an agent probe) proves it works.
 * - quickAudit(): 1–3 Google searches through the existing SerpApi connection, returned as SERP evidence with
 *   provenance. One query = one SerpApi search. dry_run returns the plan and the remaining searches (the SerpApi
 *   account endpoint is not billed) without searching. Nothing here starts research or writes the session.
 *
 * Credentials stay in the API Connections tables; no key or secret is returned.
 */
final class MarketResearchToolAccess
{
    public const MAX_QUERIES = 3;

    /** provider => research capabilities it can supply (MarketResearchContract::CAPABILITIES keys). */
    public const PROVIDERS = [
        ApiConnectionProviders::SERPAPI => ['serp_snapshot'],
        ApiConnectionProviders::SERPER => ['serp_snapshot'],
        ApiConnectionProviders::SEARCHAPI => ['serp_snapshot'],
        ApiConnectionProviders::DATAFORSEO => ['keyword_volume_tool', 'serp_snapshot', 'competitor_traffic_tool'],
        ApiConnectionProviders::KEYWORDS_EVERYWHERE => ['keyword_volume_tool'],
        ApiConnectionProviders::SE_RANKING => ['keyword_volume_tool', 'competitor_traffic_tool'],
        ApiConnectionProviders::GOOGLE_SEARCH_CONSOLE => ['gsc'],
    ];

    /** Providers with a Quick Audit implementation (full SERP evidence). */
    public const QUICK_AUDIT = [ApiConnectionProviders::SERPAPI];

    private const SERP = [ApiConnectionProviders::SERPAPI, ApiConnectionProviders::SERPER, ApiConnectionProviders::SEARCHAPI];

    public function __construct(
        private readonly SeoProviderConnectionStatusService $status,
        private readonly SeoSerpProviderConnectionService $serp,
        private readonly SerpRankProviderRegistry $registry,
    ) {}

    /** @return array<string, mixed> */
    public function tools(int $ownerId): array
    {
        $rows = [];
        foreach (self::PROVIDERS as $provider => $caps) {
            try {
                if (in_array($provider, self::SERP, true)) {
                    $st = $this->serp->statusForUser($ownerId, $provider);
                    $row = ['configured' => (bool) $st['configured'], 'active' => (bool) $st['active'], 'status' => (string) $st['status'], 'status_label' => (string) $st['label'], 'connection_id' => $st['connection_id'], 'last_checked_at' => $st['last_checked_at'], 'usage_label' => $st['usage_label']];
                } else {
                    $configured = $this->status->isConfigured($ownerId, $provider);
                    $row = ['configured' => $configured, 'active' => $configured && $this->status->isActive($ownerId, $provider), 'status' => $this->status->statusCode($ownerId, $provider), 'status_label' => $this->status->statusLabel($ownerId, $provider), 'connection_id' => null, 'last_checked_at' => null, 'usage_label' => null];
                }
            } catch (\Throwable $e) {
                $row = ['configured' => false, 'active' => false, 'status' => 'error', 'status_label' => 'Không đọc được trạng thái kết nối.', 'connection_id' => null, 'last_checked_at' => null, 'usage_label' => null];
            }
            $rows[] = ['provider' => $provider, 'label' => $this->label($provider), 'capabilities' => $caps, 'quick_audit' => in_array($provider, self::QUICK_AUDIT, true), 'config_path' => $this->configPath($provider)] + $row;
        }

        return ['tools' => $rows, 'config_path' => $this->configPath(null), 'checked_at' => now()->toIso8601String(), 'quick_audit_max_queries' => self::MAX_QUERIES];
    }

    /**
     * @param  array<string, mixed>  $input  {queries[], gl?, hl?, device?, location?, num?, dry_run?}
     * @return array<string, mixed>
     */
    public function quickAudit(int $ownerId, array $input): array
    {
        $queries = array_values(array_unique(array_filter(array_map(static fn ($q): string => trim(mb_substr((string) $q, 0, 120)), (array) ($input['queries'] ?? [])), static fn (string $q): bool => $q !== '')));
        if ($queries === [] || count($queries) > self::MAX_QUERIES) {
            throw new MarketResearchException('quick_audit_queries_invalid', 'Quick Audit cần 1–'.self::MAX_QUERIES.' truy vấn.', 422);
        }
        $connection = $this->serp->resolveForUser($ownerId, ApiConnectionProviders::SERPAPI);
        if ($connection === null || ! $connection->isActive()) {
            throw new MarketResearchException('tool_not_connected', 'SerpApi chưa được kết nối hoặc đang tắt trong API Connections của SEO-OPS.', 409, ['provider' => ApiConnectionProviders::SERPAPI, 'config_path' => $this->configPath(ApiConnectionProviders::SERPAPI)]);
        }
        $provider = $this->registry->get(ApiConnectionProviders::SERPAPI);
        if (! $provider instanceof SerpApiProvider) {
            throw new MarketResearchException('quick_audit_unsupported', 'SerpApi provider không hỗ trợ lấy SERP đầy đủ.', 422);
        }
        $device = in_array($input['device'] ?? null, ['desktop', 'mobile', 'tablet'], true) ? (string) $input['device'] : null;
        $gl = isset($input['gl']) && preg_match('/^[a-z]{2}$/i', (string) $input['gl']) ? strtolower((string) $input['gl']) : null;
        $hl = isset($input['hl']) && preg_match('/^[a-z]{2}(-[A-Za-z]{2})?$/', (string) $input['hl']) ? (string) $input['hl'] : null;
        $location = isset($input['location']) ? (mb_substr(trim((string) $input['location']), 0, 120) ?: null) : null;
        $num = max(10, min(20, (int) ($input['num'] ?? 10)));
        $before = $provider->getUsageOrCredits($connection);
        $plan = [
            'provider' => ApiConnectionProviders::SERPAPI,
            'label' => $this->label(ApiConnectionProviders::SERPAPI),
            'connection_id' => (int) $connection->id,
            'queries' => $queries,
            'requests' => count($queries),
            'config' => array_filter(['engine' => 'google', 'gl' => $gl ?: $connection->default_country, 'hl' => $hl ?: $connection->default_language, 'location' => $location ?: $connection->default_location, 'device' => $device ?: ($connection->default_device ?: 'desktop'), 'num' => $num], static fn ($v): bool => $v !== null && $v !== ''),
            'credits_remaining' => $before?->creditsRemaining,
            'plan_label' => $before?->planLabel,
            'usage_checked' => (bool) $before?->available,
        ];
        if (($input['dry_run'] ?? false) === true || ($input['dry_run'] ?? null) === '1' || ($input['dry_run'] ?? null) === 1) {
            return ['dry_run' => true, 'plan' => $plan];
        }
        $lock = Cache::lock('market-research:serp-quick-audit:'.$ownerId, 180);
        if (! $lock->get()) {
            throw new MarketResearchException('conflict', 'Đang chạy một Quick Audit khác.', 409);
        }
        try {
            $results = [];
            foreach ($queries as $q) {
                $r = $provider->fetchSerpEvidence($connection, new SerpRankRequest(keyword: $q, country: $gl, language: $hl, location: $location, device: $device, depth: $num));
                $results[] = [
                    'query' => $q,
                    'ok' => $r['ok'],
                    'status' => $r['status'],
                    'http_status' => $r['http_status'],
                    'error' => $r['error'],
                    'duration_ms' => $r['duration_ms'],
                    'evidence' => $r['ok'] && is_array($r['body']) ? MarketResearchSerpEvidence::normalize($r['body'], $r['params']) : null,
                ];
            }
            $after = $provider->getUsageOrCredits($connection);
            Log::info('market_research.serp_quick_audit', ['owner_id' => $ownerId, 'connection_id' => (int) $connection->id, 'queries' => count($queries), 'ok' => count(array_filter($results, static fn (array $r): bool => $r['ok']))]);

            return [
                'dry_run' => false,
                'plan' => $plan,
                'ran_at' => now()->toIso8601String(),
                'requests_used' => count($queries),
                'credits_after' => $after?->creditsRemaining,
                'results' => $results,
            ];
        } finally {
            $lock->release();
        }
    }

    private function label(string $provider): string
    {
        return match ($provider) {
            ApiConnectionProviders::SERPAPI => 'SerpApi',
            ApiConnectionProviders::SERPER => 'Serper',
            ApiConnectionProviders::SEARCHAPI => 'SearchApi',
            ApiConnectionProviders::DATAFORSEO => 'DataForSEO',
            ApiConnectionProviders::KEYWORDS_EVERYWHERE => 'Keywords Everywhere',
            ApiConnectionProviders::SE_RANKING => 'SE Ranking',
            ApiConnectionProviders::GOOGLE_SEARCH_CONSOLE => 'Google Search Console',
            default => $provider,
        };
    }

    /** Path of the SEO-OPS API Connections page for a provider (Desktop opens it on the configured SEO-OPS host). */
    private function configPath(?string $provider): string
    {
        try {
            $url = match ($provider) {
                ApiConnectionProviders::SERPAPI, ApiConnectionProviders::SERPER, ApiConnectionProviders::SEARCHAPI => AiConnectionResource::getUrl('edit-serp', ['provider' => $provider]),
                ApiConnectionProviders::DATAFORSEO => AiConnectionResource::getUrl('edit-dataforseo'),
                ApiConnectionProviders::KEYWORDS_EVERYWHERE, ApiConnectionProviders::SE_RANKING => AiConnectionResource::getUrl('edit-extended', ['provider' => $provider]),
                default => AiConnectionResource::getUrl('index'),
            };
            $path = (string) parse_url($url, PHP_URL_PATH);

            return $path !== '' ? $path : '/seo/settings/api';
        } catch (\Throwable) {
            return '/seo/settings/api';
        }
    }
}
