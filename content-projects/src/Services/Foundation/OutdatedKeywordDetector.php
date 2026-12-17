<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

/**
 * Deterministic Semantic temporal-expiration detector for the OUTDATED System Tag.
 *
 * Rules:
 * - Never calls external AI Providers (zero token cost).
 * - Never flags a keyword solely because it contains digits or a past year.
 * - Requires an expired 4-digit year (<= currentYear - 2) combined with temporal/trend/campaign/price context,
 *   and excludes technical specs, software/standards, model/proper-noun identifiers without expiration evidence,
 *   and historical/archival queries.
 */
final class OutdatedKeywordDetector
{
    public const TAG = 'OUTDATED';

    public const DETECTION_SOURCE = 'semantic_temporal_detector.v1';

    /** @var list<string> */
    private const HISTORICAL_MARKERS = [
        'lịch sử', 'lich su', 'nguồn gốc', 'nguon goc', 'ra đời', 'ra doi', 'thành lập', 'thanh lap',
        'kỷ niệm', 'ky niem', 'tổng kết', 'tong ket', 'sự kiện', 'su kien', 'quá trình', 'qua trinh',
        'history', 'timeline', 'founded', 'origin', 'retrospective', 'archive', 'cổ điển', 'co dien', 'vintage',
    ];

    /** @var list<string> */
    private const TECH_OR_SPEC_MARKERS = [
        'inch', 'cm', 'mm', 'kg', 'gram', 'ml', 'lit', 'mah', 'watt', 'hz', 'gb', 'tb', 'mb',
        'iso', 'iec', 'tcvn', 'ieee', 'rfc', 'windows', 'office', 'excel', 'word', 'server',
        'sql', 'autocad', 'photoshop', 'corel', 'euro', 'world cup', 'olympic', 'covid',
        'model', 'sku', 'phiên bản', 'phien ban', 'version', 'ver ', 'đời ', 'doi ',
    ];

    /** @var list<string> */
    private const TEMPORAL_TREND_MARKERS = [
        'hot', 'trend', 'xu hướng', 'xu huong', 'mốt', 'mot', 'bảng giá', 'bang gia',
        'giá mới nhất', 'gia moi nhat', 'mới nhất', 'moi nhat', 'cập nhật', 'cap nhat',
        'tuyển sinh', 'tuyen sinh', 'khuyến mãi', 'khuyen mai', 'sale', 'ưu đãi', 'uu dai',
        'đẹp nhất', 'dep nhat', 'bán chạy', 'ban chay', 'đáng mua', 'dang mua', 'nên mua', 'nen mua',
        'hiện nay', 'hien nay', 'năm nay', 'nam nay', 'mùa', 'mua ', 'tết', 'tet',
        'thu đông', 'thu dong', 'back to school', 'top ', 'review', 'thịnh hành', 'thinh hanh',
    ];

    /**
     * @param  array{title?: string|null, topic?: string|null, current_year?: int|null}  $context
     * @return array{tag: string, year: int, matched_markers: list<string>, reason: string, evidence: array<string, mixed>, detection_source: string}|null
     */
    public function detect(string $phrase, array $context = []): ?array
    {
        $phraseTrim = trim($phrase);
        if ($phraseTrim === '') {
            return null;
        }

        $currentYear = (int) ($context['current_year'] ?? date('Y'));
        $maxExpiredYear = $currentYear - 2;
        $combined = mb_strtolower(trim($phraseTrim.' '.(string) ($context['title'] ?? '')), 'UTF-8');

        // 1. Exclude historical / archival intent.
        foreach (self::HISTORICAL_MARKERS as $marker) {
            if ($this->containsPhrase($combined, $marker)) {
                return null;
            }
        }

        // 2. Find explicit 4-digit year tokens (2000..2099) not immediately followed by technical units (e.g. "17 inch").
        if (preg_match_all('/(?<!\d)(20\d{2})(?!\d)/u', $phraseTrim, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return null;
        }

        $candidateYear = null;
        foreach ($matches[1] as [$rawYear, $offset]) {
            $year = (int) $rawYear;
            if ($year < 2000 || $year > $maxExpiredYear) {
                continue;
            }
            $after = mb_strtolower(mb_substr($phraseTrim, (int) $offset + 4, 24), 'UTF-8');
            $before = mb_strtolower(mb_substr($phraseTrim, max(0, (int) $offset - 24), min(24, (int) $offset)), 'UTF-8');
            if ($this->looksLikeSpecOrModelAroundYear($before, $after)) {
                continue;
            }
            $candidateYear = $year;
            break;
        }

        if ($candidateYear === null) {
            return null;
        }

        // 3. Require explicit temporal / trend / campaign / price context (no naive year-only tagging).
        $matchedMarkers = [];
        foreach (self::TEMPORAL_TREND_MARKERS as $marker) {
            if ($this->containsPhrase($combined, $marker)) {
                $matchedMarkers[] = trim($marker);
            }
        }
        $matchedMarkers = array_values(array_unique($matchedMarkers));
        if ($matchedMarkers === []) {
            return null;
        }

        // 4. Even with a trend marker, reject if strong technical/software standard markers dominate without trend phrase.
        $lowerPhrase = mb_strtolower($phraseTrim, 'UTF-8');
        foreach (self::TECH_OR_SPEC_MARKERS as $tech) {
            if ($this->containsPhrase($lowerPhrase, $tech)) {
                return null;
            }
        }

        return [
            'tag' => self::TAG,
            'year' => $candidateYear,
            'matched_markers' => $matchedMarkers,
            'reason' => sprintf(
                'Từ khóa mang yếu tố thời điểm/xu hướng đã hết hiệu lực (%s, năm %d).',
                implode(', ', $matchedMarkers),
                $candidateYear
            ),
            'evidence' => [
                'phrase' => $phraseTrim,
                'expired_year' => $candidateYear,
                'reference_year' => $currentYear,
                'temporal_markers' => $matchedMarkers,
            ],
            'detection_source' => self::DETECTION_SOURCE,
        ];
    }

    private function looksLikeSpecOrModelAroundYear(string $before, string $after): bool
    {
        foreach (['inch', 'cm', 'mm', 'kg', 'ml', 'mah', 'watt', 'hz', 'gb', 'tb', 'mb'] as $unit) {
            if (preg_match('/^\s*'.preg_quote($unit, '/').'\b/u', $after) === 1) {
                return true;
            }
        }
        foreach (['iso', 'iec', 'tcvn', 'model', 'mã', 'ma', 'sku', 'series', 'phiên bản', 'phien ban', 'version', 'đời', 'doi'] as $prefix) {
            if (preg_match('/\b'.preg_quote($prefix, '/').'\s*$/u', $before) === 1) {
                return true;
            }
        }

        return false;
    }

    private function containsPhrase(string $haystack, string $needle): bool
    {
        $needle = trim($needle);
        if ($needle === '') {
            return false;
        }

        return preg_match('/(?<!\p{L})'.preg_quote($needle, '/').'(?!\p{L})/u', $haystack) === 1;
    }
}
