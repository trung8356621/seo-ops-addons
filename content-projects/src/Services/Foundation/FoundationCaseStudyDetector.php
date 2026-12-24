<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;

/**
 * Expanded Case Study candidate discovery (UNION: Signal A OR Signal B).
 *
 * - Signal A: official `article_meta.wp_post_type == 'product'` (never `product_cat` or inferred).
 * - Signal B: Named Entity (company/customer brand, school/hospital/organization, named project/event,
 *   or named product sample/series) in Focus Keyword, Article Title, or SEO Focus Keyword.
 *
 * Over-inclusive by design: low-confidence / retail-brand / generic-product candidates are kept with explicit
 * `confidence`, `candidate_type`, `reason`, and `evidence` so the Owner can filter them in Manager Review.
 */
final class FoundationCaseStudyDetector
{
    /** Generic/material/geo/style phrases (longest-first for stripping) that are never a customer Named Entity. */
    private const NOISE_PHRASES = [
        'thành phố hồ chí minh', 'tp hồ chí minh', 'tp. hồ chí minh', 'thân thiện môi trường',
        'túi vải không dệt', 'vải không dệt', 'đặt hàng ngay', 'theo yêu cầu', 'chất lượng cao',
        'một xưởng may', 'xưởng sản xuất', 'bền đẹp uy tín', 'đẹp đúng chuẩn', 'hợp phát', 'hơp phát',
        'túi xách', 'túi vải', 'túi đựng', 'túi đeo', 'túi trống', 'dây rút', 'đeo chéo', 'ba lô', 'balo',
        'cặp sách', 'học sinh', 'sinh viên', 'mầm non', 'mẫu giáo', 'tiểu học', 'công sở', 'trẻ em',
        'cho bé', 'bé gái', 'du lịch', 'quảng cáo', 'quà tặng', 'qùa tặng', 'sự kiện', 'hội nghị',
        'đại biểu', 'đại hội', 'anh ngữ', 'anh văn', 'ngoại ngữ', 'in logo', 'tiếng anh', 'an ngữ', 'thể thao', 'tập gym', 'đi học',
        'đi chơi', 'đi phượt', 'leo núi', 'chống sốc', 'chống nước', 'chống thấm', 'chống trộm',
        'thời trang', 'siêu nhẹ', 'siêu bền', 'trong suốt', 'dễ thương', 'cá tính', 'đa năng',
        'giá rẻ', 'giá sỉ', 'giá tốt', 'chất lượng', 'cao cấp', 'bền đẹp', 'bền bỉ', 'tiện lợi',
        'gọn nhẹ', 'nhẹ nhỏ', 'nhỏ gọn', 'uy tín', 'độc đáo', 'độc và lạ', 'hot nhất', 'hot trend',
        'hiện nay', 'tại xưởng', 'xưởng may', 'công ty', 'các loại', 'màu hồng', 'màu xanh', 'màu đỏ',
        'màu đen', 'màu tím', 'mỹ phẩm', 'dụng cụ', 'quần áo', 'vải bố', 'không dệt', 'được ưa chuộng',
        'hồ chí minh', 'bình dương', 'cần thơ', 'hải phòng', 'bình thạnh', 'bình tân', 'tân phú',
        'hà nội', 'đà nẵng', 'việt nam', 'hàn quốc', 'sài gòn', 'quận 1', 'quận 8', 'tphcm', 'tp hcm',
        'local brand', 'slow fashion', 'office chic', 'iso 9001', 'thành công', 'doanh nghiệp', 'danh nghiệp',
        'chính hãng', 'xu hướng', 'của bạn', 'bộ đồ nghề', 'trung tâm', 'nhất hiện nay',
    ];

    private const NOISE_TOKENS = [
        'hp', 'hcm', 'canvas', 'oxford', 'tyvek', 'polyester', 'pvc', 'eva', 'abs', 'sbr', 'neoprene',
        'cotton', 'kate', 'ykk', 'sbs', 'hkk', 'juki', 'iso', 'aatcc', 'kcs', 'aca', 'dtg', 'seo',
        'oem', 'odm', 'b2b', 'vat', 'ulzzang', 'minimalist', 'vintage', 'coquette', 'athleisure',
        'typography', 'rococo', 'viktorian', 'aesthetic', 'aesthetics', 'handmade', 'halloween', 'pattern',
        'gaming', 'laptop', 'cấp', '1', '2', '3', 'da', 'nữ', 'nam', 'cho', 'tại', 'của', 'và', 'là', 'gì',
        'đẹp', 'nhất', 'mới', 'tốt', 'rẻ', 'mini', 'may', 'túi', 'xách', 'vải', 'cặp', 'bé', 'em', 'khác',
        'nên', 'chọn', 'bên', 'bền', 'được', 'các', 'bạn', 'trẻ', 'hiện', 'nay', 'năm', '2024', '2025', '2026',
        '2017', 'từ', 'đến', 'lớn', 'nhỏ', 'lượng', 'giá', 'siêu', 'với', 'trong', 'ngoài', 'theo', 'yêu', 'cầu',
        'disposable', 'publish', 'graph', 'system', 'workflow', 'hội', 'đủ', 'bộ', 'đồ', 'nghề',
        'mà', 'người', 'sử', 'dụng', 'cần', 'biết', 'đến', 'sử dụng',
    ];

    /** Retail / consumer / competitor brands that should be flagged as low-confidence / info rather than OEM customer. */
    private const RETAIL_OR_INFO_BRANDS = [
        'gucci', 'converse', 'zara', 'belkin', 'crumpler', 'natoli', 'coolbell',
        'jack wolfskin', 'the north face', 'north face', 'jansport', 'puma', 'adidas',
        'national geographic', 'fahasa', 'vogue', 'exo', 'bobby', 'nike',
    ];

    /** Internal/catalog sample or character names (kept as candidates, downgraded from high to medium). */
    private const AMBIGUOUS_SAMPLE_OR_CHAR_TERMS = [
        'kuromi', 'canvas camel', 'we bag', 'home stay', 'dưa hấu đỏ',
    ];

    /** Named samples / customer brands that may appear in lowercase or Title-Cased headlines. */
    private const KNOWN_SAMPLE_OR_CUSTOMER_TERMS = [
        'huggies', 'samsung', 'kuromi', 'reminder', 'uncage', 'the linq', 'jumger kids', 'uni dry',
        'speedlink', 'tinedu', 'proace', 'tiger', 'xxme', 'eagle', 'colkids club', 'alphabet',
        'macbook', 'viettel', 'sacombank', 'bidv', 'vnpt', 'acb', 'sobek', 'gota', 'tobi',
        'ziczac', 'hurricane', 'the huricane', 'lumitel', 'pin collection', 'canvas camel',
        'we bag', 'home stay', 'dưa hấu đỏ', 'xmen', 'fresenius kabi', 'phinam land', 'phi nam land',
        'vietnam trade alliance', 'viet nam trade alliance', 'pacific links foundation',
        'chân-thiện-mỹ', 'chân-thiện -mỹ', 'green wich', 'đại đồng tiến', 'dược phẩm đông á',
        'honda sông trà', 'gấu đỏ', 'đông ấm', 'sơn ca 6', 'sao mai', 'sắc màu', 'xứ sở xanh',
        'hello kids dn', 'nhà xã hội long hải', 'happiness at the border', 'judy drap',
        'thái dương', 'refresh', 'beat box', 'milano', 'milanno', "kid's club", 'xúc xích teen',
        'lock &lock', 'lock & lock',
    ];

    /**
     * @param  array{wp_post_type?: ?string, page_type?: ?string, title?: ?string, seo_focus_keyword?: ?string}  $target
     * @return array<string, mixed>|null
     */
    public function detect(string $phrase, array $target = [], ?string $groupRef = null): ?array
    {
        $phrase = trim($phrase);
        $title = trim((string) ($target['title'] ?? ''));
        $seoFocus = trim((string) ($target['seo_focus_keyword'] ?? ''));
        $joined = trim(implode(' ', array_filter([$phrase, $title, $seoFocus], static fn (string $v): bool => $v !== '')));

        if (preg_match('/\bdisposable\b|\bSW_AW_PUBLISH_GRAPH\b/i', $joined) === 1) {
            return null;
        }

        $wpPostType = $target['wp_post_type'] ?? null;
        $pageType = $target['page_type'] ?? null;
        $signalA = $wpPostType !== null
            ? mb_strtolower($wpPostType) === 'product'
            : mb_strtolower((string) $pageType) === 'product';

        $entity = $this->detectNamedEntity($phrase, $title, $seoFocus);
        $signalB = $entity !== null;

        if (! $signalA && ! $signalB) {
            return null;
        }

        $signals = [];
        if ($signalA) {
            $signals[] = 'post_type_product';
        }
        if ($signalB) {
            $signals[] = 'named_entity';
        }
        $candidateType = ($signalA && $signalB) ? 'both' : ($signalA ? 'product_only' : 'named_entity_only');

        $reasons = [];
        $evidence = [];
        if ($signalA) {
            $reasons[] = 'article_meta.wp_post_type = product';
            $evidence['wp_post_type'] = $wpPostType ?? $pageType;
            if ($title !== '') {
                $evidence['article_title'] = $title;
            }
        }
        if ($signalB) {
            $reasons[] = $entity['reason'];
            $evidence['entity'] = $entity['entity'];
            $evidence['entity_kind'] = $entity['kind'];
            $evidence['matched_in'] = $entity['source'];
        }

        return array_filter([
            'tag' => 'CASE_STUDY',
            'source' => 'expanded_discovery_v1',
            'group_ref' => $groupRef !== null ? (string) $groupRef : null,
            'signals' => $signals,
            'candidate_type' => $candidateType,
            'confidence' => $this->computeConfidence($signalA, $entity),
            'reason' => implode('; ', $reasons),
            'evidence' => $evidence,
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * @return array{entity: string, kind: string, source: string, reason: string, retail_brand: bool}|null
     */
    private function detectNamedEntity(string $phrase, string $title, string $seoFocus): ?array
    {
        $sources = [
            'focus_keyword' => $phrase,
            'article_title' => $title,
            'seo_focus_keyword' => $seoFocus,
        ];

        // 1. Explicit organization / school / hospital / union / charity / export project patterns
        $orgPatterns = [
            'school_org' => '/\b(?:trường\s+(?:mầm\s+non|tiểu\s+học|thcs|thpt|cao\s+đẳng|đại\s+học)|trung\s+tâm\s+anh\s+ngữ|nhà\s+xã\s+hội|công\s+đoàn|bệnh\s+viện|ngân\s+hàng|dược\s+phẩm|tập\s+đoàn)\s+([^\|\:\–\-\(\)\?\!]{2,60})/ui',
            'charity_or_preschool' => '/\b(?:từ\s+thiện|mầm\s+non)\s+([\p{Lu}Đ][^\|\:\–\-\(\)\?\!]{2,45})/u',
            'export_project' => '/\b(?:xuất\s+khẩu|dự\s+án|đơn\s+hàng)\s+([\p{Lu}Đ][^\|\:\–\-\(\)\?\!]{1,45})/u',
        ];
        foreach ($sources as $srcName => $text) {
            if ($text === '') {
                continue;
            }
            foreach ($orgPatterns as $kind => $pattern) {
                if (preg_match($pattern, $text, $m) === 1) {
                    $tail = $this->cleanEntity($m[1]);
                    $isInternalUnion = str_contains(mb_strtolower($m[0]), 'công đoàn') && str_contains(mb_strtolower($m[0]), 'hợp phát');
                    if ($tail !== null && ! $this->isNoise($tail, allowOwnBrand: $isInternalUnion)) {
                        return [
                            'entity' => trim($m[0]),
                            'kind' => $isInternalUnion ? 'internal_org_event' : $kind,
                            'source' => $srcName,
                            'reason' => $isInternalUnion
                                ? 'Sự kiện công đoàn nội bộ ('.trim($m[0]).') — cần Owner xác nhận'
                                : 'Phát hiện định danh tổ chức/trường học/dự án: '.trim($m[0]),
                            'retail_brand' => false,
                        ];
                    }
                }
            }
        }

        // 2. Known customer / named sample terms (works across lowercase & Title-Case)
        foreach ($sources as $srcName => $text) {
            if ($text === '') {
                continue;
            }
            foreach (self::KNOWN_SAMPLE_OR_CUSTOMER_TERMS as $term) {
                if (preg_match('/(?<![\p{L}\d])'.preg_quote($term, '/').'(?![\p{L}\d])/ui', $text, $m) === 1) {
                    $isAmbiguous = in_array(mb_strtolower($term), self::AMBIGUOUS_SAMPLE_OR_CHAR_TERMS, true);

                    return [
                        'entity' => trim($m[0]),
                        'kind' => $isAmbiguous ? 'ambiguous_sample_or_character' : 'named_customer_or_sample',
                        'source' => $srcName,
                        'reason' => $isAmbiguous
                            ? 'Tên mẫu/nhân vật cần Owner xác nhận có phải Case Study: '.trim($m[0])
                            : 'Phát hiện tên riêng khách hàng/mẫu định danh: '.trim($m[0]),
                        'retail_brand' => false,
                    ];
                }
            }
        }

        // 3. Numbered own-brand samples & zodiac series ("Hợp Phát 2", "tuổi Dần")
        foreach ($sources as $srcName => $text) {
            if ($text === '') {
                continue;
            }
            if (preg_match('/\b(Hợp\s+Phát\s+\d+|tuổi\s+(?:Dần|Dậu|Hợi))\b/ui', $text, $m) === 1) {
                return [
                    'entity' => trim($m[1]),
                    'kind' => 'named_sample_series',
                    'source' => $srcName,
                    'reason' => 'Mẫu định danh/đánh số ('.trim($m[1]).') — cần xác nhận',
                    'retail_brand' => false,
                ];
            }
        }

        // 4. Generic uppercase acronym or non-noise Title-Cased entity in focus_keyword (case-insensitive prefix, case-sensitive tail)
        $productPrefix = '(?:may|sản\s+xuất|đặt\s+may)?\s*(?:balo|ba\s+lô|túi\s+xách|túi\s+vải(?:\s+không\s+dệt)?|túi\s+đeo(?:\s+chéo)?|túi\s+giữ\s+nhiệt|túi\s+dây\s+rút|túi\s+đựng(?:\s+loa|\s+bia|\s+dụng\s+cụ|\s+mỹ\s+phẩm)?|túi\s+giao\s+hàng|túi\s+thời\s+trang(?:\s+nam)?|túi\s+du\s+lịch|cặp\s+học\s+sinh|cặp\s+sách|đai\s+địu\s+em\s+bé|mẫu\s+(?:balo|túi(?:\s+đeo\s+chéo|\s+dây\s+rút|\s+du\s+lịch)?|cặp(?:\s+cấp\s+1)?))\s*(?:quà\s+tặng|qùa\s+tặng|quảng\s+cáo|trẻ\s+em|mầm\s+non|thời\s+trang(?:\s+nam)?|du\s+lịch|anh\s+ngữ|học\s+sinh|sự\s+kiện)?';
        foreach (['focus_keyword' => $phrase, 'seo_focus_keyword' => $seoFocus] as $srcName => $text) {
            if ($text === '') {
                continue;
            }
            if (preg_match('/(?i:'.$productPrefix.')\s+([A-ZĐ0-9][\p{L}\d&\.\-\'\s]{1,50})/u', $text, $m) === 1) {
                $tail = $this->cleanEntity($m[1]);
                if ($tail !== null && ! $this->isNoise($tail) && ! $this->isRetailBrand($tail) && ! $this->isHeadline($text, $tail)) {
                    if (preg_match('/\b[A-ZĐ][A-ZĐ0-9]{1,}\b/u', $tail) === 1 || preg_match('/\b[\p{Lu}Đ][\p{L}\d\'\-]+(?:\s+[\p{Lu}Đ][\p{L}\d\'\-]+)+\b/u', $tail) === 1) {
                        return [
                            'entity' => $tail,
                            'kind' => 'named_customer_or_sample',
                            'source' => $srcName,
                            'reason' => 'Phát hiện tên riêng/mẫu định danh: '.$tail,
                            'retail_brand' => false,
                        ];
                    }
                }
            }
        }

        // 5. Retail / consumer / competitor brands (kept with low confidence so Owner can filter)
        foreach ($sources as $srcName => $text) {
            if ($text === '') {
                continue;
            }
            foreach (self::RETAIL_OR_INFO_BRANDS as $brand) {
                if (preg_match('/\b'.preg_quote($brand, '/').'\b/ui', $text, $m) === 1) {
                    return [
                        'entity' => trim($m[0]),
                        'kind' => 'retail_or_info_brand',
                        'source' => $srcName,
                        'reason' => 'Nhắc thương hiệu bán lẻ/đối thủ ('.trim($m[0]).') — cần Owner lọc',
                        'retail_brand' => true,
                    ];
                }
            }
        }

        return null;
    }

    private function cleanEntity(string $raw): ?string
    {
        $clean = trim(preg_split('/[\|\:\–\-\(\)\?\!]+/u', $raw)[0] ?? '');
        $clean = trim($clean, " \t\n\r\0\x0B.,;:\"'");
        $prev = null;
        while ($prev !== $clean) {
            $prev = $clean;
            $clean = trim((string) preg_replace('/\s+(?:theo\s+yêu\s+cầu|giá\s+rẻ|giá\s+tốt|giá\s+sỉ|chất\s+lượng(?:\s+cao)?|bền\s+đẹp|uy\s+tín|tại\s+hợp\s+phát|tại\s+hcm|tại\s+tphcm|tại\s+hà\s+nội|tại\s+xưởng.*|hà\s+nội|tphcm|hcm|đen|đỏ|xám|hồng|xanh|khác|chính\s+hãng)$/ui', '', $clean));
        }

        return $clean !== '' ? $clean : null;
    }

    private function isNoise(string $s, bool $allowOwnBrand = false): bool
    {
        $lower = mb_strtolower(trim($s, " \t\n\r\0\x0B.,;:!?\"'()[]"));
        if ($lower === '' || mb_strlen($lower) < 2) {
            return true;
        }
        if ($allowOwnBrand && str_contains($lower, 'hợp phát')) {
            return false;
        }
        foreach (self::NOISE_PHRASES as $phrase) {
            $lower = trim((string) preg_replace('/(?<![\p{L}\d])'.preg_quote($phrase, '/').'(?![\p{L}\d])/u', ' ', $lower));
        }
        $lower = trim((string) preg_replace('/\s+/u', ' ', trim($lower, " \t\n\r\0\x0B.,;:!?\"'()[]")));
        if ($lower === '') {
            return true;
        }
        $tokens = preg_split('/\s+/u', $lower) ?: [];
        $nonNoise = array_filter($tokens, static function (string $t): bool {
            $t = trim($t, ".,;:!?\"'()[]");

            return $t !== '' && ! in_array($t, self::NOISE_TOKENS, true);
        });

        return $nonNoise === [];
    }

    /**
     * "Balo Cho Bé Đi Nhà Trẻ Đẹp" is a heading with every word capitalised: its capitals name nobody. A heading only
     * counts when a word of its tail is neither Vietnamese nor a known term ("Balo Quảng Cáo Crow Beer").
     */
    private function isHeadline(string $text, string $tail): bool
    {
        $words = static fn (string $s): array => preg_split('/\s+/u', trim($s)) ?: [];
        $all = $words($text);
        $capital = array_filter($all, static fn (string $w): bool => preg_match('/^[\p{Lu}\d]/u', $w) === 1);
        if (count($all) < 3 || count($all) - count($capital) > 1) {
            return false;
        }
        foreach ($words($tail) as $word) {
            if (PlanningCandidatePoolService::isForeignName($word) && ! $this->isNoise($word)) {
                return false;
            }
        }

        return true;
    }

    private function isRetailBrand(string $s): bool
    {
        $lower = mb_strtolower($s);
        foreach (self::RETAIL_OR_INFO_BRANDS as $b) {
            if (str_contains($lower, $b)) {
                return true;
            }
        }

        return false;
    }

    private function computeConfidence(bool $signalA, ?array $entity): string
    {
        if ($entity !== null) {
            if ($entity['retail_brand']) {
                return 'low';
            }
            if (in_array($entity['kind'], ['school_org', 'charity_or_preschool', 'named_customer_or_sample'], true)) {
                return $signalA ? 'high' : 'medium';
            }
            if (in_array($entity['kind'], ['export_project', 'internal_org_event', 'ambiguous_sample_or_character'], true)) {
                return 'medium';
            }

            return 'low';
        }

        return 'low';
    }
}
