<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

/**
 * Normalizes SerpApi Google Trends (TIMESERIES, RELATED_QUERIES) and Google Autocomplete responses into evidence.
 *
 * Google Trends values are relative interest (0–100, scaled per request, per geo and period): they are never search
 * volume and cannot be compared across separate requests. Autocomplete suggestions carry no volume. Each payload
 * states its unit and limits so a consumer cannot present them as volume.
 */
final class SerpApiTrendsNormalizer
{
    public const TRENDS_CONTRACT = 'seo-ops.api-evidence-trends.v1';

    public const AUTOCOMPLETE_CONTRACT = 'seo-ops.api-evidence-autocomplete.v1';

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $params  request parameters without api key
     * @return array<string, mixed>
     */
    public static function trends(array $body, array $params): array
    {
        $type = strtoupper((string) ($params['data_type'] ?? 'TIMESERIES'));
        $out = [
            'contract' => self::TRENDS_CONTRACT,
            'data_type' => $type,
            'query' => (string) ($params['q'] ?? ''),
            'config' => self::config($params, ['geo', 'date', 'hl', 'tz', 'cat', 'gprop']),
            'provenance' => self::provenance($body),
            'unit' => 'relative_interest_0_100',
        ];
        if ($type === 'RELATED_QUERIES') {
            $rq = is_array($body['related_queries'] ?? null) ? $body['related_queries'] : [];
            foreach (['top', 'rising'] as $bucket) {
                $out['related_queries'][$bucket] = array_values(array_filter(array_map(static fn ($r): ?array => is_array($r) && isset($r['query']) ? array_filter([
                    'query' => mb_substr((string) $r['query'], 0, 160),
                    'value' => isset($r['value']) ? mb_substr((string) $r['value'], 0, 40) : null,
                    'extracted_value' => is_numeric($r['extracted_value'] ?? null) ? (int) $r['extracted_value'] : null,
                ], static fn ($v): bool => $v !== null) : null, array_slice(is_array($rq[$bucket] ?? null) ? $rq[$bucket] : [], 0, 50))));
            }
        } else {
            $timeline = is_array($body['interest_over_time']['timeline_data'] ?? null) ? $body['interest_over_time']['timeline_data'] : [];
            $points = [];
            foreach (array_slice($timeline, 0, 400) as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $vals = [];
                foreach ((array) ($p['values'] ?? []) as $v) {
                    if (is_array($v) && isset($v['query'])) {
                        $vals[(string) $v['query']] = is_numeric($v['extracted_value'] ?? null) ? (int) $v['extracted_value'] : null;
                    }
                }
                $points[] = ['date' => mb_substr((string) ($p['date'] ?? ''), 0, 60), 'timestamp' => isset($p['timestamp']) ? (string) $p['timestamp'] : null, 'values' => $vals, 'partial' => (bool) ($p['partial_data'] ?? false)];
            }
            $out['timeline'] = $points;
            $out['averages'] = array_values(array_filter(array_map(static fn ($a): ?array => is_array($a) && isset($a['query']) ? ['query' => (string) $a['query'], 'value' => is_numeric($a['value'] ?? null) ? (int) $a['value'] : null] : null, (array) ($body['interest_over_time']['averages'] ?? []))));
        }
        $out['limits'] = 'Google Trends là chỉ số quan tâm tương đối 0–100, chuẩn hóa theo từng yêu cầu, khu vực và khoảng thời gian. Không phải volume tìm kiếm; không so sánh giữa các yêu cầu khác nhau.';

        return $out;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public static function autocomplete(array $body, array $params): array
    {
        $s = [];
        foreach (array_slice(is_array($body['suggestions'] ?? null) ? $body['suggestions'] : [], 0, 30) as $x) {
            if (is_array($x) && isset($x['value'])) {
                $s[] = array_filter(['value' => mb_substr((string) $x['value'], 0, 160), 'relevance' => is_numeric($x['relevance'] ?? null) ? (int) $x['relevance'] : null, 'type' => isset($x['type']) ? (string) $x['type'] : null], static fn ($v): bool => $v !== null);
            }
        }

        return [
            'contract' => self::AUTOCOMPLETE_CONTRACT,
            'query' => (string) ($params['q'] ?? ''),
            'config' => self::config($params, ['gl', 'hl', 'client']),
            'provenance' => self::provenance($body),
            'suggestions' => $s,
            'limits' => 'Gợi ý autocomplete tại một thời điểm/khu vực; không có volume, thứ tự không phải mức độ phổ biến đo được.',
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private static function config(array $params, array $keys): array
    {
        $c = ['engine' => (string) ($params['engine'] ?? '')];
        foreach ($keys as $k) {
            if (isset($params[$k]) && $params[$k] !== '') {
                $c[$k] = $params[$k];
            }
        }

        return $c;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private static function provenance(array $body): array
    {
        $m = is_array($body['search_metadata'] ?? null) ? $body['search_metadata'] : [];

        return array_filter([
            'provider' => 'serpapi',
            'search_id' => $m['id'] ?? null,
            'status' => $m['status'] ?? null,
            'created_at' => $m['created_at'] ?? null,
            'processed_at' => $m['processed_at'] ?? null,
            'json_endpoint' => isset($m['json_endpoint']) ? strtok((string) $m['json_endpoint'], '?') : null,
            'total_time_taken' => $m['total_time_taken'] ?? null,
        ], static fn ($v): bool => $v !== null && $v !== '' && $v !== false);
    }
}
