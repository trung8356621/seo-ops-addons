<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

/**
 * Normalizes one SerpApi Google response into SERP evidence (shared; Market Research is the first consumer): organic results, SERP features and
 * provenance (query configuration, search metadata). A feature that this response does not contain is reported as
 * "not_observed" for this one query, location, device and time — never as absent from the market. Top-level blocks
 * the normalizer does not know are listed as "present_unparsed", not dropped.
 */
final class SerpEvidenceNormalizer
{
    public const CONTRACT = 'seo-ops.market-research-serp-evidence.v1';

    /** SerpApi Google blocks treated as SERP features. key => label */
    public const FEATURES = [
        'ads' => 'Quảng cáo (Ads)',
        'local_results' => 'Local Pack / bản đồ',
        'related_questions' => 'People Also Ask',
        'knowledge_graph' => 'Knowledge Graph',
        'answer_box' => 'Answer box / featured snippet',
        'ai_overview' => 'AI Overview',
        'shopping_results' => 'Shopping',
        'immersive_products' => 'Sản phẩm (immersive)',
        'top_stories' => 'Top stories',
        'inline_videos' => 'Video',
        'inline_images' => 'Hình ảnh',
        'discussions_and_forums' => 'Thảo luận / diễn đàn',
        'related_searches' => 'Tìm kiếm liên quan',
    ];

    /** Response blocks that are metadata or pagination, not SERP features. */
    private const META = ['search_metadata', 'search_parameters', 'search_information', 'organic_results', 'pagination', 'serpapi_pagination', 'error', 'filters', 'local_map'];

    /**
     * @param  array<string, mixed>  $body  SerpApi response
     * @param  array<string, mixed>  $params  request parameters (no api key)
     * @return array<string, mixed>
     */
    public static function normalize(array $body, array $params, int $maxOrganic = 10): array
    {
        $organic = [];
        foreach (array_slice(is_array($body['organic_results'] ?? null) ? $body['organic_results'] : [], 0, $maxOrganic) as $i => $r) {
            if (! is_array($r)) {
                continue;
            }
            $link = (string) ($r['link'] ?? '');
            $organic[] = array_filter([
                'position' => (int) ($r['position'] ?? $i + 1),
                'title' => self::clip($r['title'] ?? null, 200),
                'link' => $link !== '' ? self::clip($link, 500) : null,
                'domain' => $link !== '' ? (parse_url($link, PHP_URL_HOST) ?: null) : null,
                'displayed_link' => self::clip($r['displayed_link'] ?? null, 200),
                'source' => self::clip($r['source'] ?? null, 120),
                'snippet' => self::clip($r['snippet'] ?? null, 320),
                'date' => self::clip($r['date'] ?? null, 40),
            ], static fn ($v): bool => $v !== null && $v !== '');
        }
        $features = [];
        foreach (self::FEATURES as $key => $label) {
            $v = $body[$key] ?? null;
            if ($v === null || $v === [] || $v === '') {
                $features[$key] = ['label' => $label, 'status' => 'not_observed'];

                continue;
            }
            $features[$key] = ['label' => $label, 'status' => 'present', 'count' => is_array($v) && array_is_list($v) ? count($v) : 1, 'sample' => self::sample($key, $v)];
        }
        if (isset($body['local_map']) && ($features['local_results']['status'] ?? null) !== 'present') {
            $features['local_results'] = ['label' => self::FEATURES['local_results'], 'status' => 'present', 'count' => 1, 'sample' => []];
        }
        $unparsed = [];
        foreach (array_keys($body) as $k) {
            if (! isset(self::FEATURES[$k]) && ! in_array($k, self::META, true) && $body[$k] !== null && $body[$k] !== []) {
                $unparsed[] = (string) $k;
            }
        }
        $meta = is_array($body['search_metadata'] ?? null) ? $body['search_metadata'] : [];
        $info = is_array($body['search_information'] ?? null) ? $body['search_information'] : [];
        $endpoint = isset($meta['json_endpoint']) ? strtok((string) $meta['json_endpoint'], '?') : null;

        return [
            'contract' => self::CONTRACT,
            'query' => (string) ($params['q'] ?? ''),
            'config' => array_filter([
                'engine' => $params['engine'] ?? 'google',
                'gl' => $params['gl'] ?? null,
                'hl' => $params['hl'] ?? null,
                'location' => $params['location'] ?? null,
                'device' => $params['device'] ?? null,
                'num' => $params['num'] ?? null,
            ], static fn ($v): bool => $v !== null && $v !== ''),
            'provenance' => array_filter([
                'provider' => 'serpapi',
                'search_id' => $meta['id'] ?? null,
                'status' => $meta['status'] ?? null,
                'created_at' => $meta['created_at'] ?? null,
                'processed_at' => $meta['processed_at'] ?? null,
                'google_url' => isset($meta['google_url']) ? self::clip($meta['google_url'], 600) : null,
                'json_endpoint' => $endpoint ?: null,
                'total_time_taken' => $meta['total_time_taken'] ?? null,
            ], static fn ($v): bool => $v !== null && $v !== ''),
            'search_information' => array_filter([
                'total_results' => $info['total_results'] ?? null,
                'query_displayed' => $info['query_displayed'] ?? null,
                'organic_results_state' => $info['organic_results_state'] ?? null,
                'spelling_fix' => $info['spelling_fix'] ?? null,
            ], static fn ($v): bool => $v !== null && $v !== ''),
            'organic' => $organic,
            'organic_count' => count(is_array($body['organic_results'] ?? null) ? $body['organic_results'] : []),
            'features' => $features,
            'present_unparsed' => $unparsed,
            'limits' => 'Một truy vấn, một vị trí/thiết bị, một thời điểm. Tính năng "not_observed" chỉ là không thấy trong lần lấy này, không có nghĩa thị trường không có. AI Overview có thể cần yêu cầu riêng và không phải lúc nào cũng trả về.',
        ];
    }

    /** @return list<string> */
    private static function sample(string $key, mixed $v): array
    {
        if (! is_array($v)) {
            return [self::clip($v, 160) ?? ''];
        }
        $list = array_is_list($v) ? $v : [$v];
        $out = [];
        foreach (array_slice($list, 0, 4) as $item) {
            if (! is_array($item)) {
                $out[] = self::clip($item, 160) ?? '';

                continue;
            }
            $text = $item['question'] ?? $item['title'] ?? $item['query'] ?? $item['name'] ?? $item['snippet'] ?? null;
            $where = $item['link'] ?? $item['source'] ?? $item['displayed_link'] ?? null;
            $out[] = trim((self::clip($text, 160) ?? '').($where ? ' · '.self::clip(is_string($where) ? $where : '', 200) : ''));
        }

        return array_values(array_filter($out, static fn (string $s): bool => $s !== ''));
    }

    private static function clip(mixed $v, int $n): ?string
    {
        if ($v === null || is_array($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : mb_substr($s, 0, $n);
    }
}
