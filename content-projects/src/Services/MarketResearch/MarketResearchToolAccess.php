<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceException;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceRedactor;
use Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceService;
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
        private readonly ApiEvidenceService $evidence,
    ) {}

    /** @return array<string, mixed> */
    public function tools(int $ownerId): array
    {
        $rows = [];
        $tags = $this->capabilityTags($ownerId);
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
            $rows[] = ['provider' => $provider, 'label' => $this->label($provider), 'capabilities' => $caps, 'quick_audit' => in_array($provider, self::QUICK_AUDIT, true), 'config_path' => $this->configPath($provider), 'capability_tags' => $tags[$provider] ?? $tags['*'] ?? []] + $row;
        }

        return ['tools' => $rows, 'config_path' => $this->configPath(null), 'checked_at' => now()->toIso8601String(), 'quick_audit_max_queries' => self::MAX_QUERIES];
    }

    /**
     * SERP Quick Audit through the shared API Evidence layer: queries with fresh stored evidence are reused (0
     * requests), the rest are searched once each under the quota guard, and every result is persisted server-side
     * with its ref so any Desktop client of the owner sees it. Response shape is a superset of the previous one.
     *
     * @param  array<string, mixed>  $input  {queries[], gl?, hl?, device?, location?, num?, dry_run?, force_refresh?, session_ref?}
     * @return array<string, mixed>
     */
    public function quickAudit(int $ownerId, array $input, ?int $actorUserId = null): array
    {
        try {
            return $this->evidence->serpSearch($ownerId, $input, [
                'consumer' => 'market-research',
                'consumer_ref' => isset($input['session_ref']) ? mb_substr((string) $input['session_ref'], 0, 64) : null,
                'actor_user_id' => $actorUserId,
                'created_via' => 'market-research.serp-quick-audit',
            ]);
        } catch (ApiEvidenceException $e) {
            throw match ($e->errorCode()) {
                'queries_invalid' => new MarketResearchException('quick_audit_queries_invalid', 'Quick Audit cần 1–'.self::MAX_QUERIES.' truy vấn.', 422),
                'tool_not_connected' => new MarketResearchException('tool_not_connected', $e->getMessage(), 409, ['provider' => ApiConnectionProviders::SERPAPI, 'config_path' => $this->configPath(ApiConnectionProviders::SERPAPI)]),
                'provider_unsupported' => new MarketResearchException('quick_audit_unsupported', $e->getMessage(), 422),
                default => new MarketResearchException($e->errorCode(), $e->getMessage(), $e->httpStatus(), $e->details()),
            };
        }
    }

    /**
     * Capability tags (declared / discovered / verified / failed / stale) per provider, from the shared store.
     * Unreadable state is reported as "unknown", never as "absent".
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function capabilityTags(int $ownerId): array
    {
        try {
            $tags = [];
            foreach ($this->evidence->overview($ownerId)['connections'] as $c) {
                $tags[$c['provider']] = array_map(static fn (array $t): array => ['capability' => $t['capability'], 'operation' => $t['operation'], 'state' => $t['effective_state'], 'source' => $t['source'], 'verified_at' => $t['verified_at'], 'evidence_ref' => $t['evidence_ref'], 'last_error' => $t['last_error']], $c['capabilities']);
            }

            return $tags;
        } catch (\Throwable $e) {
            Log::warning('market_research.capability_tags_unavailable', ['error' => ApiEvidenceRedactor::redact($e->getMessage())]);

            return ['*' => [['capability' => '*', 'operation' => '', 'state' => 'unknown', 'source' => null, 'verified_at' => null, 'evidence_ref' => null, 'last_error' => null]]];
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
