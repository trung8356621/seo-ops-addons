<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\MarketResearch;

/**
 * Prepare Step 1.5 — Market Research: stable vocabulary and versioned agent contracts.
 *
 * Agent input  : market-research.agent-input.v1  (built by the backend, read by the Desktop agent)
 * Agent output : market-research.agent-output.v1 (submitted by the Desktop agent, validated by the backend)
 * Snapshot     : market-research.snapshot.v1     (immutable, produced on Owner approval, consumed downstream)
 * Import       : seo-data.dataset.v1             (Desktop SEO data import, attached as evidence; no server parser)
 */
final class MarketResearchContract
{
    public const INPUT = 'market-research.agent-input.v1';

    public const OUTPUT = 'market-research.agent-output.v1';

    public const SNAPSHOT = 'market-research.snapshot.v1';

    /** v2 adds: approval (single version, draft_hash), unresolved_gaps, finding_revisions, withdrawn_findings; finding id/revision. */
    public const SNAPSHOT_V2 = 'market-research.snapshot.v2';

    /** Snapshot contracts consumers may read (v1 snapshots stay readable unchanged). */
    public const SNAPSHOTS = [self::SNAPSHOT, self::SNAPSHOT_V2];

    /** Claim types that are analytical input downstream. missing_evidence and withdrawn findings never are. */
    public const ANALYTICAL_CLAIM_TYPES = ['verified_fact', 'inference', 'assumption'];

    public const COMPACT = 'market-research.compact.v1';

    public const PROBE = 'market-research.capability-probe.v1';

    public const DATASET = 'seo-data.dataset.v1';

    /** Required analysis sections, in report order. */
    public const SECTIONS = [
        'market_demand' => 'Nhu cầu thị trường',
        'customer_segments' => 'Phân khúc khách hàng',
        'search_intent' => 'Ý định tìm kiếm',
        'competitors' => 'Đối thủ cạnh tranh',
        'products_pricing' => 'Sản phẩm & giá',
        'opportunities' => 'Cơ hội',
        'seasonality' => 'Tính mùa vụ',
        'market_trends' => 'Xu hướng thị trường',
        'content_gaps' => 'Khoảng trống nội dung',
        'business_implications' => 'Hàm ý kinh doanh',
    ];

    /** verified_fact needs a resolvable dated source; inference cites evidence or findings; missing_evidence states what is missing. */
    public const CLAIM_TYPES = [
        'verified_fact' => 'Dữ kiện đã kiểm chứng',
        'inference' => 'Suy luận',
        'assumption' => 'Giả định',
        'missing_evidence' => 'Thiếu bằng chứng',
    ];

    public const CONFIDENCE = ['high', 'medium', 'low'];

    /** Source types. Internal types (gsc, website, industry_context) need no URL; every other type needs http(s). */
    public const SOURCE_TYPES = ['web', 'serp', 'tool', 'import', 'gsc', 'website', 'industry_context', 'manual'];

    /** Evidence about the Owner's own websites/knowledge. Never proves a market-level claim on its own. */
    public const INTERNAL_SOURCE_TYPES = ['gsc', 'website', 'industry_context'];

    /** Source types that must name the research capability that produced them (verified for the session). */
    public const CAPABILITY_SOURCE_TYPES = ['web', 'serp', 'tool'];

    /**
     * Research capabilities. None is required. A capability counts as available only when verified:
     * by the server (gsc, google_drive, imported_research) or by the agent's probe at claim time.
     * `desktop` lists the Desktop SEO taxonomy capabilities (skill-ecosystem/seo-taxonomy) that satisfy it.
     */
    public const CAPABILITIES = [
        'web_search' => ['label' => 'Tìm kiếm web', 'verified_by' => 'agent', 'desktop' => []],
        'web_fetch' => ['label' => 'Đọc trang web (sản phẩm, giá, báo cáo)', 'verified_by' => 'agent', 'desktop' => []],
        'serp_snapshot' => ['label' => 'Ảnh chụp SERP', 'verified_by' => 'agent', 'desktop' => ['serp.analysis']],
        'keyword_volume_tool' => ['label' => 'Công cụ volume từ khóa (trả phí)', 'verified_by' => 'agent', 'desktop' => ['keyword.volume', 'keyword.research']],
        'competitor_traffic_tool' => ['label' => 'Công cụ traffic đối thủ (trả phí)', 'verified_by' => 'agent', 'desktop' => ['competitor.discovery']],
        'trend_tool' => ['label' => 'Google Trends / công cụ xu hướng', 'verified_by' => 'agent', 'desktop' => []],
        'imported_research' => ['label' => 'Dữ liệu nhập từ Desktop (SEO data import)', 'verified_by' => 'server', 'desktop' => []],
        'gsc' => ['label' => 'Google Search Console (nội bộ)', 'verified_by' => 'server', 'desktop' => ['search.performance']],
        'google_drive' => ['label' => 'Google Drive lưu trữ', 'verified_by' => 'server', 'desktop' => []],
    ];

    /** Probe statuses an agent may report. Only "verified" makes a capability usable. */
    public const PROBE_STATUSES = ['verified', 'unavailable', 'failed', 'untested'];

    /** Desktop seo-data vendors and dataset types accepted by import (mirrors desktop seo-data/profiles.js). */
    public const DATASET_VENDORS = ['ahrefs', 'semrush', 'dataforseo', 'serpapi', 'majestic', 'screaming-frog', 'sitebulb', 'gsc-export', 'generic'];

    public const DATASET_TYPES = [
        'keywords' => ['keyword_volume_tool'],
        'organic_positions' => ['keyword_volume_tool'],
        'competitors' => ['competitor_traffic_tool'],
        'serp' => ['serp_snapshot'],
        'search_performance' => [],
        'backlinks' => [],
        'referring_domains' => [],
        'crawl' => [],
    ];

    /**
     * What each section must answer, the evidence it needs and how to degrade when a capability is missing.
     * external_required: a verified_fact about the market (no site_ids) needs ≥1 external source.
     * max_source_age_days: older publications are flagged (warning) as possibly outdated.
     */
    public const OBJECTIVES = [
        'market_demand' => [
            'questions' => ['Quy mô và xu hướng nhu cầu cho các nhóm sản phẩm/dịch vụ chính trong thị trường mục tiêu?', 'Nhu cầu tìm kiếm ngoài website (volume) so với phần website đang nhận (GSC)?'],
            'external_required' => true, 'max_source_age_days' => 365,
            'fallback' => ['keyword_volume_tool', 'imported_research', 'trend_tool', 'web_search', 'missing_evidence'],
        ],
        'customer_segments' => [
            'questions' => ['Ai mua, ai ảnh hưởng quyết định, động cơ và rào cản?', 'Phân khúc nào website đang phục vụ (GSC/nội dung) và phân khúc nào bị bỏ ngỏ?'],
            'external_required' => true, 'max_source_age_days' => 730,
            'fallback' => ['web_search', 'web_fetch', 'industry_context:inference', 'assumption'],
        ],
        'search_intent' => [
            'questions' => ['Phân bố ý định (thông tin, so sánh, giao dịch, địa phương) cho cụm truy vấn chính?', 'SERP đang ưu tiên dạng nội dung nào?'],
            'external_required' => false, 'max_source_age_days' => 90,
            'fallback' => ['serp_snapshot', 'imported_research', 'gsc:site_scoped', 'inference'],
        ],
        'competitors' => [
            'questions' => ['Ai chiếm SERP cho các cụm truy vấn chính (website, sàn, báo)?', 'Quy mô traffic/từ khóa của đối thủ chính?'],
            'external_required' => true, 'max_source_age_days' => 180,
            'fallback' => ['serp_snapshot', 'competitor_traffic_tool', 'imported_research', 'web_fetch', 'missing_evidence'],
        ],
        'products_pricing' => [
            'questions' => ['Dòng sản phẩm/dịch vụ chính trên thị trường và khoảng giá hiện hành?', 'Website định vị giá/sản phẩm thế nào so với đối thủ?'],
            'external_required' => true, 'max_source_age_days' => 90,
            'fallback' => ['web_fetch', 'web_search', 'imported_research', 'missing_evidence'],
        ],
        'opportunities' => [
            'questions' => ['Nhu cầu/phân khúc/ý định nào đối thủ phục vụ kém mà website có thể chiếm?', 'Cơ hội nào có bằng chứng đủ mạnh để ưu tiên?'],
            'external_required' => false, 'max_source_age_days' => 365,
            'fallback' => ['inference_from_findings', 'serp_snapshot', 'gsc:site_scoped', 'assumption'],
        ],
        'seasonality' => [
            'questions' => ['Tháng cao/thấp điểm của nhu cầu?', 'Mùa vụ của website (GSC 12 tháng) có khớp mùa vụ thị trường không?'],
            'external_required' => false, 'max_source_age_days' => 730,
            'fallback' => ['gsc:site_scoped', 'trend_tool', 'keyword_volume_tool', 'missing_evidence'],
        ],
        'market_trends' => [
            'questions' => ['Xu hướng sản phẩm, công nghệ, hành vi mua đang lên/xuống?', 'Xu hướng nào ảnh hưởng tới nội dung cần có?'],
            'external_required' => true, 'max_source_age_days' => 730,
            'fallback' => ['trend_tool', 'web_search', 'imported_research', 'missing_evidence'],
        ],
        'content_gaps' => [
            'questions' => ['Chủ đề/ý định nào thị trường tìm nhưng website chưa đáp ứng?', 'Truy vấn GSC có hiển thị cao nhưng vị trí/CTR thấp?'],
            'external_required' => false, 'max_source_age_days' => 180,
            'fallback' => ['serp_snapshot', 'gsc:site_scoped', 'web_fetch', 'inference'],
        ],
        'business_implications' => [
            'questions' => ['Điều gì nên thay đổi trong định hướng website, chiến lược và kế hoạch nội dung?'],
            'external_required' => false, 'max_source_age_days' => null,
            'fallback' => ['inference_from_findings'],
        ],
    ];

    /** Retrieval must be recent relative to research_date (warning beyond this). */
    public const MAX_RETRIEVAL_LAG_DAYS = 30;

    public const STATUS_AWAITING_AGENT = 'awaiting_agent';

    public const STATUS_RESEARCHING = 'researching';

    public const STATUS_REVIEW = 'review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    /** Sessions that still count as "in progress" for a cluster (one at a time). */
    public const OPEN_STATUSES = [self::STATUS_AWAITING_AGENT, self::STATUS_RESEARCHING, self::STATUS_REVIEW];

    public const LIMITS = [
        'findings' => 450,
        'findings_per_section' => 80,
        'sources' => 500,
        'statement_chars' => 2000,
        'summary_chars' => 4000,
        'excerpt_chars' => 2000,
        'import_rows' => 5000,
        'import_bytes' => 2_000_000,
        'payload_bytes' => 4_000_000,
        'gsc_query_terms' => 20,
        'gsc_query_rows' => 500,
    ];

    /** @return list<string> */
    public static function capabilityKeys(): array
    {
        return array_keys(self::CAPABILITIES);
    }

    /** @return array<string, string> */
    public static function capabilityLabels(): array
    {
        return array_map(static fn (array $c): string => $c['label'], self::CAPABILITIES);
    }

    /**
     * Machine-readable output contract handed to the agent with every input.
     *
     * @return array<string, mixed>
     */
    public static function outputSchema(): array
    {
        $finding = [
            'type' => 'object',
            'required' => ['key', 'statement', 'claim_type'],
            'properties' => [
                'key' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_.-]{0,119}$', 'description' => 'Stable id within the section; reused across refreshes so versions can be compared.'],
                'statement' => ['type' => 'string', 'maxLength' => self::LIMITS['statement_chars']],
                'claim_type' => ['enum' => array_keys(self::CLAIM_TYPES)],
                'confidence' => ['enum' => self::CONFIDENCE],
                'evidence_refs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Source refs (sources[].ref, SYS-*, IMP-*) or finding refs "section/key".'],
                'site_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Websites the finding is about. Empty = market/cluster level. Internal-only evidence (GSC, website) can verify site-scoped facts only.'],
                'missing' => ['type' => 'object', 'properties' => ['what' => ['type' => 'string'], 'why' => ['type' => 'string'], 'how_to_obtain' => ['type' => 'string'], 'capability' => ['enum' => self::capabilityKeys()]]],
                'data' => ['type' => 'object', 'description' => 'Optional structured values (volumes, prices, shares, months…).'],
            ],
        ];

        return [
            'contract' => self::OUTPUT,
            'type' => 'object',
            'required' => ['contract', 'session_ref', 'research_date', 'summary', 'sections', 'sources'],
            'properties' => [
                'contract' => ['const' => self::OUTPUT],
                'session_ref' => ['type' => 'string'],
                'lease_token' => ['type' => 'string'],
                'research_date' => ['type' => 'string', 'format' => 'date'],
                'language' => ['type' => 'string'],
                'summary' => ['type' => 'string', 'maxLength' => self::LIMITS['summary_chars']],
                'sections' => [
                    'type' => 'object',
                    'required' => array_keys(self::SECTIONS),
                    'additionalProperties' => ['type' => 'object', 'required' => ['findings'], 'properties' => ['summary' => ['type' => 'string'], 'findings' => ['type' => 'array', 'minItems' => 1, 'items' => $finding]]],
                ],
                'sources' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'required' => ['ref', 'source_type'],
                        'properties' => [
                            'ref' => ['type' => 'string'],
                            'source_type' => ['enum' => self::SOURCE_TYPES],
                            'capability' => ['enum' => self::capabilityKeys(), 'description' => 'Required for web/serp/tool sources: the verified capability that produced this evidence.'],
                            'url' => ['type' => 'string', 'format' => 'uri'],
                            'title' => ['type' => 'string'],
                            'publisher' => ['type' => 'string'],
                            'retrieved_at' => ['type' => 'string', 'format' => 'date-time'],
                            'published_at' => ['type' => 'string', 'format' => 'date'],
                            'tool' => ['type' => 'string', 'description' => 'Desktop tool id (seo-tool-catalog) or product name.'],
                            'market' => ['type' => 'string', 'description' => 'Country/market the evidence is about (e.g. VN).'],
                            'excerpt' => ['type' => 'string', 'maxLength' => self::LIMITS['excerpt_chars']],
                        ],
                    ],
                ],
                'capabilities_used' => ['type' => 'array', 'items' => ['enum' => self::capabilityKeys()]],
                'capabilities_missing' => ['type' => 'array', 'items' => ['enum' => self::capabilityKeys()]],
                'agent' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'version' => ['type' => 'string'], 'model' => ['type' => 'string'], 'run_id' => ['type' => 'string']]],
            ],
        ];
    }

    /** Capability probe the agent sends with claim. @return array<string, mixed> */
    public static function probeSchema(): array
    {
        return [
            'contract' => self::PROBE,
            'type' => 'array',
            'items' => [
                'type' => 'object',
                'required' => ['capability', 'status', 'checked_at'],
                'properties' => [
                    'capability' => ['enum' => self::capabilityKeys()],
                    'status' => ['enum' => self::PROBE_STATUSES],
                    'checked_at' => ['type' => 'string', 'format' => 'date-time'],
                    'tool_id' => ['type' => 'string', 'description' => 'Desktop seo-tool-catalog id or provider tool name actually called.'],
                    'evidence' => ['type' => 'string', 'description' => 'What the test call returned (no credentials), e.g. "search returned 10 results for test query".'],
                    'limitations' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
        ];
    }

    /** @return list<string> */
    public static function rules(): array
    {
        return [
            'Research the external market actively with the capabilities marked verified. A capability that is only registered or declared is NOT available: probe it with a real test call at claim time.',
            'Every section must be present with at least one finding. When evidence cannot be obtained, follow the section fallback chain; when the chain is exhausted, write a missing_evidence finding. Never invent numbers, prices or competitors.',
            'Internal data (GSC, website, Industry Context) describes the Owner websites, not the market. It may verify a fact only when the finding is scoped with site_ids. Market-level verified facts need external sources.',
            'verified_fact: cite at least one source with retrieved_at; web/serp/tool/import sources need an http(s) url (imports: the dataset). Web/serp/tool sources must name the verified capability that produced them.',
            'inference: cite the sources or findings ("section/key") it is drawn from.',
            'assumption: state it explicitly; it will be shown to the Owner as an assumption.',
            'missing_evidence: fill missing.what (and capability when a missing tool caused it).',
            'Record published_at and retrieved_at for every external source and the market/country it describes.',
            'Keep finding keys stable across refreshes so versions can be compared.',
            'Use the gsc-queries action for targeted query retrieval instead of asking for complete query exports.',
            'Never include credentials, tokens or personal data in statements, excerpts or data.',
            'Write statements in the research language of the input.',
            ...MarketResearchClaimDiscipline::principles(),
        ];
    }

    /**
     * Rules every downstream prompt (Website Direction, Master Strategy, Planning) must apply to research.
     *
     * @return list<string>
     */
    public static function consumerRules(): array
    {
        return [
            'Market Research below is an Owner-approved immutable snapshot; cite it by snapshot_ref and finding key.',
            'verified_fact: may be stated as fact; keep its source refs.',
            'inference: present as an assessment ("có khả năng", "nhận định"), never as fact.',
            'assumption: use only when labelled as an assumption; do not build mandatory targets on it.',
            'Only verified_fact, inference and assumption findings are analytical input. missing_evidence topics appear only in evidence_gaps: they are not findings; never use them as input or estimate them. You may recommend obtaining the evidence.',
            'If a recommendation directly depends on an evidence gap, list the gap id (section/key) in depends_on_gaps so the Owner sees it flagged.',
            'Withdrawn or disproven findings are not part of the research; never reintroduce them.',
            'Findings with site_ids apply to those websites only; findings without site_ids describe the market.',
            'Internal GSC numbers describe the Owner websites, not market size.',
            'An opportunity is a content topic worth covering, not a verified business capability: never turn it into a claim about certificates, capacity, price, MOQ or lead time. Use every reasonable opportunity; do not ask the Owner to confirm each one.',
            'If research is stale or not approved (available=false), say so and do not use unapproved research.',
        ];
    }
}
