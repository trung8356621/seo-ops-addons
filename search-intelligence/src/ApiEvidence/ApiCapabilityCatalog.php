<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

/**
 * Capability taxonomy and adapter declarations for SEO-OPS API Connections.
 *
 * Capability keys reuse the Market Research taxonomy (MarketResearchContract::CAPABILITIES) and add two indirect
 * capabilities that existing SERP evidence can supply without a paid volume/traffic tool. `desktop` lists the
 * Desktop SEO taxonomy ids (skill-ecosystem/seo-taxonomy) a capability satisfies.
 *
 * A declaration says what an adapter is built to call. It is never proof the Owner's plan/key can call it: only a
 * successful, contract-checked request (Quick Audit) makes a capability "verified".
 *
 * Operation ids:
 *  - "<engine>" or "<engine>:<data_type>" for a provider request (1 request each);
 *  - "derived:<name>" for an aggregation over stored evidence (0 requests, needs stored evidence).
 */
final class ApiCapabilityCatalog
{
    public const STATE_DECLARED = 'declared';

    public const STATE_DISCOVERED = 'discovered';

    public const STATE_VERIFIED = 'verified';

    public const STATE_FAILED = 'failed';

    /** Read-time only: a verified tag whose verification is older than VERIFIED_TTL_DAYS. */
    public const STATE_STALE = 'stale';

    /** Read-time only: the connection status could not be read. Never means "capability absent". */
    public const STATE_UNKNOWN = 'unknown';

    public const STORED_STATES = [self::STATE_DECLARED, self::STATE_DISCOVERED, self::STATE_VERIFIED, self::STATE_FAILED];

    public const SOURCES = ['adapter', 'owner', 'agent', 'quick_audit', 'recovery'];

    public const VERIFIED_TTL_DAYS = 30;

    /** Sentinel capability of the per-connection discovery record (not a capability). */
    public const DISCOVERY = '__discovery__';

    /** Agent re-discovery is offered again after this many days (or when the connection changes). */
    public const DISCOVERY_TTL_DAYS = 30;

    public const CAPABILITIES = [
        'serp_snapshot' => ['label' => 'Ảnh chụp SERP', 'kind' => 'direct', 'desktop' => ['serp.analysis'], 'market_research' => 'serp_snapshot'],
        'trend_tool' => ['label' => 'Google Trends / xu hướng (chỉ số tương đối 0–100, không phải volume)', 'kind' => 'direct', 'desktop' => [], 'market_research' => 'trend_tool'],
        'keyword_volume_tool' => ['label' => 'Volume từ khóa', 'kind' => 'direct', 'desktop' => ['keyword.volume', 'keyword.research'], 'market_research' => 'keyword_volume_tool'],
        'competitor_traffic_tool' => ['label' => 'Traffic/authority đối thủ', 'kind' => 'direct', 'desktop' => ['competitor.discovery'], 'market_research' => 'competitor_traffic_tool'],
        'keyword_ideas' => ['label' => 'Gợi ý từ khóa (autocomplete, tìm kiếm liên quan, PAA; không có volume)', 'kind' => 'indirect', 'desktop' => ['keyword.research'], 'market_research' => null],
        'competitor_discovery' => ['label' => 'Đối thủ xuất hiện trên SERP (không có traffic)', 'kind' => 'indirect', 'desktop' => ['competitor.discovery'], 'market_research' => null],
        'gsc' => ['label' => 'Google Search Console (nội bộ)', 'kind' => 'direct', 'desktop' => ['search.performance'], 'market_research' => 'gsc'],
    ];

    /** Evidence contract and freshness per capability operation family. */
    public const EVIDENCE = [
        'serp_snapshot' => ['ref_prefix' => 'SERP', 'fresh_days' => 7],
        'trend_tool' => ['ref_prefix' => 'TRD', 'fresh_days' => 7],
        'keyword_ideas' => ['ref_prefix' => 'KWI', 'fresh_days' => 30],
    ];

    private const SERP_DERIVED = [
        ['capability' => 'keyword_ideas', 'operation' => 'derived:serp_related', 'requests' => 0, 'doc_url' => null, 'note' => 'Tìm kiếm liên quan và People Also Ask trong SERP đã lưu; không tốn lượt.'],
        ['capability' => 'competitor_discovery', 'operation' => 'derived:serp_domains', 'requests' => 0, 'doc_url' => null, 'note' => 'Domain xuất hiện trong organic của SERP đã lưu; không tốn lượt, không có traffic.'],
    ];

    /**
     * provider => declared operations. Provider keys are ApiConnectionProviders constants.
     *
     * @return array<string, list<array{capability: string, operation: string, requests: int, doc_url: ?string, note: string}>>
     */
    public static function declarations(): array
    {
        return [
            'serpapi' => [
                ['capability' => 'serp_snapshot', 'operation' => 'google', 'requests' => 1, 'doc_url' => 'https://serpapi.com/search-api', 'note' => 'Google Search: organic, SERP features, provenance.'],
                ['capability' => 'trend_tool', 'operation' => 'google_trends:TIMESERIES', 'requests' => 1, 'doc_url' => 'https://serpapi.com/google-trends-api', 'note' => 'Interest over time (0–100, tương đối). Tài liệu công khai dùng chung key SerpApi; gói hiện tại chưa được kiểm tra.'],
                ['capability' => 'trend_tool', 'operation' => 'google_trends:RELATED_QUERIES', 'requests' => 1, 'doc_url' => 'https://serpapi.com/google-trends-api', 'note' => 'Truy vấn liên quan top/rising. Chưa được kiểm tra trên gói hiện tại.'],
                ['capability' => 'keyword_ideas', 'operation' => 'google_autocomplete', 'requests' => 1, 'doc_url' => 'https://serpapi.com/google-autocomplete-api', 'note' => 'Gợi ý autocomplete; không có volume. Chưa được kiểm tra trên gói hiện tại.'],
                ...self::SERP_DERIVED,
            ],
            'serper' => [
                ['capability' => 'serp_snapshot', 'operation' => 'google', 'requests' => 1, 'doc_url' => 'https://serper.dev', 'note' => 'Google Search (chỉ organic trong adapter hiện tại).'],
                ...self::SERP_DERIVED,
            ],
            'searchapi' => [
                ['capability' => 'serp_snapshot', 'operation' => 'google', 'requests' => 1, 'doc_url' => 'https://www.searchapi.io/docs/google', 'note' => 'Google Search (chỉ organic trong adapter hiện tại).'],
                ...self::SERP_DERIVED,
            ],
            'dataforseo' => [
                ['capability' => 'keyword_volume_tool', 'operation' => '', 'requests' => 1, 'doc_url' => 'https://docs.dataforseo.com/v3/keywords_data/', 'note' => 'Keywords Data API.'],
                ['capability' => 'serp_snapshot', 'operation' => '', 'requests' => 1, 'doc_url' => 'https://docs.dataforseo.com/v3/serp/', 'note' => 'SERP API.'],
                ['capability' => 'competitor_traffic_tool', 'operation' => '', 'requests' => 1, 'doc_url' => 'https://docs.dataforseo.com/v3/dataforseo_labs/', 'note' => 'DataForSEO Labs.'],
            ],
            'keywords_everywhere' => [
                ['capability' => 'keyword_volume_tool', 'operation' => '', 'requests' => 1, 'doc_url' => 'https://api.keywordseverywhere.com/docs/', 'note' => 'Keyword data.'],
            ],
            'seranking' => [
                ['capability' => 'keyword_volume_tool', 'operation' => '', 'requests' => 1, 'doc_url' => 'https://seranking.com/api.html', 'note' => 'Keyword research.'],
                ['capability' => 'competitor_traffic_tool', 'operation' => '', 'requests' => 1, 'doc_url' => 'https://seranking.com/api.html', 'note' => 'Competitor research.'],
            ],
            'google_search_console' => [
                ['capability' => 'gsc', 'operation' => '', 'requests' => 0, 'doc_url' => null, 'note' => 'Dữ liệu nội bộ của website; không chứng minh khẳng định cấp thị trường.'],
            ],
        ];
    }

    /** @return list<string> capability keys a provider declares (unique, in order). */
    public static function capabilitiesFor(string $provider): array
    {
        return array_values(array_unique(array_map(static fn (array $d): string => $d['capability'], self::declarations()[$provider] ?? [])));
    }

    /** @return array{capability: string, operation: string, requests: int, doc_url: ?string, note: string}|null */
    public static function declaration(string $provider, string $capability, string $operation): ?array
    {
        foreach (self::declarations()[$provider] ?? [] as $d) {
            if ($d['capability'] === $capability && $d['operation'] === $operation) {
                return $d;
            }
        }

        return null;
    }

    public static function isCapability(string $key): bool
    {
        return isset(self::CAPABILITIES[$key]);
    }

    /** Operation ids an agent may propose: provider-native ids, no URLs, no secrets. */
    public static function isValidOperation(string $operation): bool
    {
        return $operation === '' || preg_match('/^[a-z][a-z0-9_]{0,40}(:[A-Za-z0-9_]{1,37})?$/', $operation) === 1;
    }

    public static function isDerived(string $operation): bool
    {
        return str_starts_with($operation, 'derived:');
    }

    /** API Connections list row id ("serp:1", "dfs:2", "ext:3", "gsc:4") — the stable connection reference. */
    public static function isValidConnectionRef(string $ref): bool
    {
        return preg_match('/^(serp|dfs|ext|gsc|gdrive|ai):[1-9][0-9]{0,18}$/', $ref) === 1;
    }

    public static function freshDays(string $capability): int
    {
        return (int) (self::EVIDENCE[$capability]['fresh_days'] ?? 7);
    }
}
