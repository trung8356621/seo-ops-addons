<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\BusinessFacts;

use Omnichannel\Addons\Seo\Support\ArticleHtmlStructure;

/**
 * Finds what an article says about the company (figures and promises) and compares it with the confirmed facts.
 * Plain rules, no AI, nothing is changed and nothing is blocked:
 *
 *   red    = the text clearly says something else than a confirmed fact
 *   yellow = a figure or promise that somebody has to confirm, or that the rules cannot judge
 *   ok     = what the article says agrees with a confirmed fact
 *
 * When in doubt the answer is yellow or nothing. It only knows the wordings below; a wrong sentence without a figure or
 * a known promise is not found.
 */
final class BusinessClaims
{
    /** Said of a sentence about one person: it is no evidence for the company. */
    public const PERSON_YEARS = 'Đây là số năm của một cá nhân, không phải của doanh nghiệp. Cần xác nhận người này có thật.';

    private const RANK = ['red' => 0, 'yellow' => 1, 'ok' => 2];

    private const N = '(?:\d{1,3}(?:[.,]\d{3})+|\d+)';

    private const RANGE = self::N.'(?:\s*(?:[-–—~]|đến|tới)\s*'.self::N.')?';

    private const PIECE = '(?:cái|chiếc|sản phẩm|sp|túi|balo|ba lô|bộ|đơn vị)';

    /** Somebody else's workshop, or the trade in general. */
    private const GENERIC = '/(?:nhiều|các|một số|mỗi|những|đa số|phần lớn|hầu hết|từng|bất kỳ|một)\s+(?:xưởng|công ty|đơn vị|nhà may|cơ sở|nhà cung cấp|nhà sản xuất|thương hiệu)|trên thị trường|thông thường|nên (?:chọn|hỏi|ưu tiên|tìm|kiểm tra|yêu cầu)|hãy (?:chọn|hỏi|tìm|yêu cầu|kiểm tra)/iu';

    private const OWN = '/chúng tôi|chúng mình|bên mình|(?<!nhiều )(?<!các )(?<!mỗi )(?<!những )(?<!một )(?<!số )(?<!phần )(?<!hết )(?<!từng )(?<!kỳ )(?<!chọn )(?<!hỏi )(?<!tìm )xưởng(?! nào| khác| uy tín nào)/iu';

    private const PERSON = '/(?:^|[\s(“"—–-])(?:anh|chị|ông|bà|cô|chú|Anh|Chị|Ông|Bà|Cô|Chú)\s+\p{Lu}|(?:chuyên gia|trưởng phòng|trưởng nhóm|quản lý|giám đốc|kỹ thuật viên|nghệ nhân|tổ trưởng|người thợ|thợ (?:may|cắt|chính|cả|lành nghề)|nhà thiết kế)/u';

    private const SAMPLE = '/(?:làm|may|ra|lên|nhận|hoàn thành|hoàn thiện|gửi|duyệt|có|thử)\s+(?:bản\s+)?mẫu|mẫu thử|may thử|bản mẫu|sản phẩm mẫu|làm sample/iu';

    private const PRODUCTION = '/(?<!nhà )(?<!lỗi )sản xuất|hàng loạt|hoàn thành|hoàn thiện|gia công|giao hàng|giao đơn|lô hàng|đơn hàng|tiến độ|may xong|xuất xưởng|lộ trình|đơn\s+(?:tiêu chuẩn|\d)/iu';

    private const OTHER_TIME = '/đổi|hoàn trả|trả hàng|báo giá|thiết kế|phản hồi|tư vấn|vận chuyển|ship|giặt|phơi|khô|bảo quản|chuyến đi|du lịch|đặt trước|trước sự kiện|sử dụng|công tác|nghỉ|bảo hành|khiếu nại|thanh toán/iu';

    /**
     * @param  list<array{question?: string, answer?: string}>  $faqs
     * @param  list<string>  $names  how the company calls itself
     * @return list<array{kind: string, value: string, lo: ?float, hi: ?float, who: string, order: bool, quote: string, place: string, section: ?int, heading: string, near: string}>
     */
    public static function find(string $html, array $faqs = [], array $names = []): array
    {
        $names = self::aliases($names);
        $out = [];
        foreach (ArticleHtmlStructure::sections($html) as $section) {
            foreach (self::lines($section['html']) as [$text, $near]) {
                self::read($text, trim($section['heading'].'. '.$near, '. '), $names, ['place' => 'body', 'section' => $section['index'], 'heading' => $section['heading']], $out);
            }
        }
        foreach ($faqs as $faq) {
            $question = ArticleHtmlStructure::plainText((string) ($faq['question'] ?? ''));
            foreach (self::lines((string) ($faq['answer'] ?? '')) as [$text, $near]) {
                self::read($text, trim($question.' '.$near), $names, ['place' => 'faq', 'section' => null, 'heading' => $question], $out);
            }
        }
        $seen = [];

        return array_values(array_filter($out, static function (array $c) use (&$seen): bool {
            $key = $c['kind'].'|'.BusinessFacts::fold($c['value']).'|'.BusinessFacts::fold($c['quote']);

            return isset($seen[$key]) ? false : $seen[$key] = true;
        }));
    }

    /**
     * @param  list<array<string, mixed>>  $claims  from {@see find()}
     * @param  list<array<string, mixed>>  $facts  confirmed facts of the website, {@see BusinessFacts::forSite()}
     * @return list<array{level: string, kind: string, label: string, message: string, value: string, approved: ?string, quote: string, place: string, section: ?int, heading: string}>
     */
    public static function judge(array $claims, array $facts): array
    {
        $out = [];
        foreach ($claims as $c) {
            $of = array_values(array_filter($facts, static fn (array $f): bool => $f['kind'] === $c['kind']));
            [$level, $message] = self::verdict($c, $of) ?? ['ok', 'Khớp với dữ kiện được duyệt.'];
            $out[] = ['level' => $level, 'kind' => $c['kind'], 'label' => BusinessFacts::KINDS[$c['kind']]['label'], 'message' => $message, 'value' => $c['value'],
                'approved' => $of === [] ? null : implode('; ', array_map(static fn (array $f): string => $f['value'].($f['condition'] !== '' ? " (khi {$f['condition']})" : ''), $of)),
                'quote' => $c['quote'], 'place' => $c['place'], 'section' => $c['section'], 'heading' => $c['heading']];
        }

        return self::ranked($out);
    }

    /**
     * Red first, then yellow; the order in the text is kept.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function ranked(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => self::RANK[$a['level']] <=> self::RANK[$b['level']]);

        return $rows;
    }

    /**
     * How a text may call the company: each name, and its proper part without the words of the trade
     * (“Xưởng May Balo Túi Xách Hợp Phát” is “Hợp Phát” in most sentences).
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function aliases(array $names): array
    {
        $out = [];
        foreach ($names as $name) {
            $name = trim($name);
            $core = trim(preg_replace(['/(?<!\p{L})(?:công ty|tnhh|cổ phần|cp|mtv|một thành viên|doanh nghiệp|cơ sở|xưởng|nhà máy|sản xuất|thương mại|dịch vụ|gia công|may mặc|may|balo|ba lô|túi xách|túi|vải|quà tặng|giá rẻ|và|&)(?!\p{L})/iu', '/[^\p{L}\p{N}]+/u'], ' ', $name) ?? '');
            array_push($out, $name, str_contains($core, ' ') ? $core : '');
        }

        return array_values(array_unique(array_filter($out, static fn (string $n): bool => mb_strlen($n) >= 4)));
    }

    /**
     * Both steps, with the phrases the owner does not want to read anywhere.
     *
     * @param  list<array{question?: string, answer?: string}>  $faqs
     * @param  list<string>  $names
     * @param  list<array<string, mixed>>  $facts
     * @return list<array<string, mixed>>
     */
    public static function check(string $html, array $faqs, array $names, array $facts): array
    {
        $out = self::judge(self::find($html, $faqs, $names), $facts);
        $ban = array_values(array_filter($facts, static fn (array $f): bool => $f['kind'] === 'forbidden'));
        $names = self::aliases($names);
        $scan = static function (string $text, string $place, ?int $section, string $heading) use ($ban, $names, &$out): void {
            foreach ($ban as $f) {
                $at = mb_stripos($text, $f['value'], 0, 'UTF-8');
                if ($at !== false) {
                    $own = self::who($text, $heading, $names) === 'company';
                    $out[] = ['level' => $own ? 'red' : 'yellow', 'kind' => 'forbidden', 'label' => BusinessFacts::KINDS['forbidden']['label'], 'message' => $own ? 'Cụm từ này không được dùng khi nói về doanh nghiệp.' : 'Có cụm từ không được dùng. Kiểm tra xem câu này có nói về doanh nghiệp không.',
                        'value' => mb_substr($text, $at, mb_strlen($f['value'])), 'approved' => null, 'quote' => self::quote($text), 'place' => $place, 'section' => $section, 'heading' => $heading];
                }
            }
        };
        if ($ban !== []) {
            foreach (ArticleHtmlStructure::sections($html) as $s) {
                foreach (self::lines($s['html']) as [$text]) {
                    $scan($text, 'body', $s['index'], $s['heading']);
                }
            }
            foreach ($faqs as $faq) {
                $scan(ArticleHtmlStructure::plainText(($faq['question'] ?? '').' '.($faq['answer'] ?? '')), 'faq', null, (string) ($faq['question'] ?? ''));
            }
            $out = self::ranked($out);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $c
     * @param  list<array<string, mixed>>  $facts  of the same kind
     * @return array{0: string, 1: string}|null
     */
    private static function verdict(array $c, array $facts): ?array
    {
        if ($c['kind'] === 'experience' && $c['who'] === 'person') {
            return ['yellow', self::PERSON_YEARS];
        }
        if ($facts === []) {
            return ['yellow', 'Chưa có dữ kiện được duyệt cho nội dung này.'];
        }
        $general = array_values(array_filter($facts, static fn (array $f): bool => $f['condition'] === ''));
        $partly = false;
        foreach ($general as $f) {
            $r = self::compare($c, $f);
            if ($r === 'same') {
                return null;
            }
            $partly = $partly || $r === 'unsure';
        }
        foreach ($facts as $f) {
            if ($f['condition'] !== '' && self::compare($c, $f) === 'same') {
                return self::names($c['quote'].' '.$c['near'], $f['condition']) ? null : ['yellow', "Chỉ đúng khi: {$f['condition']}. Câu này chưa nêu điều kiện."];
            }
        }
        if ($general === []) {
            return ['yellow', 'Dữ kiện được duyệt chỉ có trường hợp kèm điều kiện. Cần xác nhận câu này.'];
        }

        return match (true) {
            $partly => ['yellow', 'Khác một phần với dữ kiện được duyệt.'],
            $c['order'] => ['yellow', 'Câu này nói về một cỡ đơn cụ thể. Cần xác nhận.'],
            $c['who'] !== 'company' => ['yellow', 'Khác dữ kiện được duyệt, nhưng câu này có thể không nói về doanh nghiệp.'],
            default => ['red', 'Trái với dữ kiện được duyệt.'],
        };
    }

    /**
     * @param  array<string, mixed>  $c
     * @param  array<string, mixed>  $f
     * @return string same | unsure | other
     */
    private static function compare(array $c, array $f): string
    {
        $claim = BusinessFacts::fold($c['value']);
        $fact = BusinessFacts::fold($f['value']);
        if ($c['kind'] === 'address') {
            [$a, $b] = [self::house($claim), self::house($fact)];
            if ($a === null || $b === null || $a[1] !== $b[1]) {
                return str_contains($claim, $fact) || str_contains($fact, $claim) ? 'same' : 'unsure';
            }

            return $a[0] === $b[0] ? 'same' : 'other';
        }
        if (BusinessFacts::KINDS[$c['kind']]['unit'] === null) {
            if (str_contains($claim, 'miễn phí') || str_contains($claim, 'free')) {
                return preg_match('/không miễn phí|tính phí|có phí|khách (?:hàng )?(?:chịu|trả)/u', $fact) === 1 ? 'other' : (str_contains($fact, 'miễn phí') ? 'same' : 'unsure');
            }

            return self::names($fact, $claim) || self::names($claim, $fact) ? 'same' : 'unsure';
        }
        $m = BusinessFacts::measure($c['kind'], (string) $f['value']);
        if ($c['lo'] === null || $m === null) {
            return $c['lo'] === null ? 'same' : 'unsure'; // “có bảo hành” without a term agrees with any term
        }
        if (abs($c['lo'] - $m['lo']) < 0.01 && abs($c['hi'] - $m['hi']) < 0.01) {
            return 'same';
        }

        return $c['lo'] <= $m['hi'] && $m['lo'] <= $c['hi'] ? 'unsure' : 'other';
    }

    /**
     * @param  list<string>  $names
     * @param  array{place: string, section: ?int, heading: string}  $at
     * @param  list<array<string, mixed>>  $out
     */
    private static function read(string $text, string $near, array $names, array $at, array &$out): void
    {
        $who = self::who($text, $near, $names);
        $order = preg_match('/(?:đơn(?: hàng)?|số lượng|lô)\s+(?:từ|dưới|trên|khoảng|lớn hơn|nhỏ hơn)?\s*'.self::N.'\s*(?:[-–]\s*\d+\s*)?'.self::PIECE.'/iu', $text) === 1;
        $add = static function (string $kind, string $value, ?array $m = null, ?string $of = null) use ($text, $near, $who, $order, $at, &$out): void {
            $m ??= BusinessFacts::measure($kind, $value);
            $out[] = ['kind' => $kind, 'value' => trim($value, " \t,;:–-"), 'lo' => $m['lo'] ?? null, 'hi' => $m['hi'] ?? null, 'who' => $of ?? $who, 'order' => $order && $kind !== 'moq', 'quote' => self::quote($text), 'near' => mb_substr($near, 0, 300)] + $at;
        };
        $generic = $who === 'other';

        // Years of experience.
        $years = '(?:hơn |trên |gần |khoảng )?(?:'.self::RANGE.'\s*\+?\s*năm|(?:một|hai|ba|\d) thập (?:kỷ|kỉ|niên))';
        if (! $generic && (preg_match('/('.$years.')\s+(?:kinh nghiệm|trong nghề|trong ngành|trong lĩnh vực|hoạt động|phát triển|hình thành|làm nghề|theo nghề|gắn bó|đồng hành|may|sản xuất|gia công|uy tín)/iu', $text, $m) === 1
            || preg_match('/(?:kinh nghiệm|hoạt động|thâm niên|tuổi nghề)(?:\s+\p{L}+){0,4}\s+('.$years.')/iu', $text, $m) === 1)) {
            $m[1] = trim($m[1]);
            $tens = preg_match('/(một|hai|ba|\d) thập/iu', $m[1], $t) === 1 ? 10 * (['một' => 1, 'hai' => 2, 'ba' => 3][mb_strtolower($t[1])] ?? (int) $t[1]) : null;
            $person = preg_match(self::PERSON, $text) === 1 || preg_match('/mỗi người|từng người|người có/iu', $text) === 1;
            $add('experience', $m[1], $tens !== null ? ['lo' => (float) $tens, 'hi' => (float) $tens] : null, $person ? 'person' : null);
        }

        // Staff: only of the company itself, never the staff of a customer.
        if ($who === 'company' && preg_match('/(?:đội ngũ|quy mô|hơn|trên|gần|có|với)\s+((?:hơn |trên |gần |khoảng )?'.self::N.'\s*\+?\s*(?:công nhân|thợ|nhân sự|lao động|nhân công|nhân viên))/iu', $text, $m) === 1
            && ! preg_match('/(?:cho|tặng|của|trang bị|công ty|doanh nghiệp|trường)\s+(?:\p{L}+\s+){0,3}'.preg_quote($m[1], '/').'/iu', $text) && (BusinessFacts::measure('workforce', $m[1])['lo'] ?? 0) >= 10) {
            $add('workforce', $m[1]);
        }

        // Minimum order: the number stands right behind the words that make it a minimum. Price steps are not one.
        if (! $generic) {
            $min = '/(?:\bMOQ\b|(?:số lượng|đơn hàng|đơn|đặt|đặt hàng|sản lượng)(?:\s+\p{L}+){0,3}\s+(?:tối thiểu|ít nhất)|tối thiểu|nhận\s+(?:\p{L}+\s+){1,6}?(?:chỉ\s+)?từ|đặt(?:\s+\p{L}+){0,5}\s+(?:chỉ\s+)?từ)(?:(?:\s+\p{L}+){0,4}\s*:)?[\s:(]*(?:chỉ |là |từ |khoảng |ở mức |thường là )*('.self::N.')\s*('.self::PIECE.')?(?!\s*(?:[-–]\s*\d+\s*)?(?:đồng|đ\b|k\b|vnđ|vnd|%|cm|mm|m\b|kg|g\b|gsm|lít|l\b|ngày|giờ|tuần|tháng|năm|phút|lần|màu|ngăn|mũi|lớp|denier|d\b|inch|người|triệu|nghìn|ngàn))/iu';
            if (preg_match($min, $text, $m, PREG_OFFSET_CAPTURE) === 1) {
                $n = BusinessFacts::number($m[1][0]);
                $clear = ($m[2][0] ?? '') !== '' || stripos($m[0][0], 'MOQ') !== false;
                // “tối thiểu 100 túi, giảm giá từ 500 túi”: behind a plain minimum the price steps are another matter.
                $clause = self::clause($text, $m[0][1], preg_match('/MOQ|tối thiểu|ít nhất/iu', $m[0][0]) === 1);
                if ($n >= 10 && $clear && preg_match('/chiết khấu|giảm giá|giá sỉ|giá tốt|đơn giá|ưu đãi|miễn phí|bậc giá|mức giá|được giảm|\d\s*(?:đồng|đ\b|vnđ|%)/iu', $clause) !== 1) {
                    $add('moq', trim($m[1][0].' '.($m[2][0] ?? 'sản phẩm')), ['lo' => (float) $n, 'hi' => (float) $n]);
                }
            } elseif (preg_match('/không\s+(?:giới hạn|yêu cầu|quy định|cần|bắt buộc|áp dụng|áp)\s+(?:về\s+)?(?:số lượng(?: đặt)?(?: hàng)?(?: tối thiểu)?|MOQ|đơn tối thiểu)/iu', $text, $m) === 1) {
                $add('moq', $m[0], ['lo' => 1.0, 'hi' => 1.0]);
            }
        }

        // Days and weeks: for a sample or for production, whichever is named nearest.
        if (! $generic && preg_match_all('/(?:hơn |trên |khoảng |chỉ )?'.self::RANGE.'\s*(?:ngày|tuần)(?:\s+làm việc)?/iu', $text, $all, PREG_OFFSET_CAPTURE)) {
            foreach ($all[0] as [$value, $pos]) {
                $kind = self::timeKind($text, $pos, strlen($value), $near);
                if ($kind !== null) {
                    $add($kind, $value);
                }
            }
        }

        // Warranty: a term, or the promise that there is one.
        if (! $generic && preg_match('/bảo hành[^.;]{0,40}?('.self::RANGE.'\s*(?:tháng|năm)|trọn đời|vĩnh viễn)|('.self::RANGE.'\s*(?:tháng|năm))\s+bảo hành/iu', $text, $m) === 1) {
            $add('warranty', ($m[1] ?? '') !== '' ? $m[1] : $m[2]);
        } elseif ($who === 'company' && preg_match('/(?:chính sách|chế độ|cam kết|hỗ trợ|được|có|nhận)\s+bảo hành(?!\s*(?:không|như thế nào|ra sao|hay))[^.,;]{0,40}/iu', $text, $m) === 1 && ! str_ends_with($text, '?')) {
            $add('warranty', $m[0]);
        }

        if ($who === 'company' && ! str_ends_with($text, '?')) {
            if (preg_match('/(?:miễn phí|free)\s*(?:vận chuyển|giao hàng|giao|ship)[^.,;]{0,40}|(?:giao hàng|vận chuyển|giao)(?:\s+\p{L}+){0,3}\s+miễn phí|freeship/iu', $text, $m) === 1) {
                $add('shipping', $m[0]);
            } elseif (preg_match('/(?:giao hàng|vận chuyển|giao)(?:\s+\p{L}+){0,2}\s+toàn quốc/iu', $text, $m) === 1) {
                $add('shipping', $m[0]);
            }
            if (preg_match('/miễn phí\s+(?:\p{L}+\s+){0,2}(?:thiết kế|mẫu|demo|market|maquette)[^.,;]{0,30}|(?:thiết kế|làm mẫu|lên mẫu|may mẫu|demo)(?:\s+\p{L}+){0,3}\s+miễn phí/iu', $text, $m) === 1) {
                $add('design_support', $m[0]);
            }
            if (preg_match('/hoàn (?:lại )?(?:tiền|100)[^.,;]{0,40}|(?:1|một) đổi (?:1|một)|đền (?:bù|gấp|100)[^.,;]{0,40}|đổi (?:trả|mới)[^.,;]{0,40}?(?:miễn phí|'.self::N.'\s*ngày)|(?<!không )(?<!chưa )cam kết[^.;]{3,90}|100%\s+(?:sản phẩm|đơn hàng|hàng|đường may|balo|túi)[^.,;]{0,50}(?:kiểm|đúng|đạt)[^.,;]{0,30}/iu', $text, $m) === 1) {
                $add('commitment', $m[0]);
            }
        }
        if (preg_match('/địa chỉ(?:\s+\p{L}+){0,3}\s*:\s*(\d[^|;]{8,120})/iu', $text, $m) === 1 && $who !== 'other') {
            $add('address', $m[1]);
        }
    }

    /** sample_time | production_time | null when the days are about something else */
    private static function timeKind(string $text, int $pos, int $length, string $near): ?string
    {
        // “sau khi chốt mẫu” says when the days start, not that they are for the sample.
        $clean = preg_replace_callback('/(?:sau khi|từ khi|kể từ|từ lúc|từ ngày|sau|khi)\s+(?:\p{L}+\s+){0,4}?(?:chốt|duyệt|ký|xác nhận|thống nhất|đồng ý|nhận)\s+(?:\p{L}+\s+){0,2}?(?:mẫu|sample)/iu', static fn (array $m): string => str_repeat(' ', strlen($m[0])), $text) ?? $text;
        // “Đổi trả: … trong 30 ngày”: the label says what the days are for.
        if (preg_match('/^[^:]{2,40}:/u', $clean, $label) === 1 && preg_match(self::OTHER_TIME, $label[0]) === 1 && preg_match(self::SAMPLE, $label[0]) !== 1 && preg_match(self::PRODUCTION, $label[0]) !== 1) {
            return null;
        }
        $best = null;
        $least = 90; // bytes, about half a sentence
        foreach (['sample_time' => self::SAMPLE, 'production_time' => self::PRODUCTION, 'other' => self::OTHER_TIME] as $kind => $pattern) {
            preg_match_all($pattern, $clean, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$word, $at]) {
                $gap = $at < $pos ? $pos - $at - strlen($word) : ($at - $pos - $length) + 12; // words before the number belong to it more often
                if ($gap < $least) {
                    [$best, $least] = [$kind, $gap];
                }
            }
        }
        if ($best === null) {
            $best = preg_match(self::OTHER_TIME, $near) === 1 ? null : (preg_match('/thời gian[^.]{0,30}mẫu|làm mẫu|may mẫu/iu', $near) === 1 ? 'sample_time' : (preg_match('/thời gian[^.]{0,30}(?:sản xuất|hoàn thành|giao|gia công|may)|tiến độ/iu', $near) === 1 ? 'production_time' : null));
        }

        return $best === 'other' ? null : $best;
    }

    /**
     * Who a sentence is about: company | other | unclear.
     *
     * @param  list<string>  $names
     */
    private static function who(string $text, string $near, array $names): string
    {
        $named = static function (string $t) use ($names): bool {
            foreach ($names as $n) {
                if (mb_stripos($t, $n, 0, 'UTF-8') !== false) {
                    return true;
                }
            }

            return false;
        };
        if ($named($text) || preg_match('/chúng tôi|bên mình|chúng mình/iu', $text) === 1) {
            return 'company';
        }
        if (preg_match(self::GENERIC, $text) === 1) {
            return 'other';
        }

        return preg_match(self::OWN, $text) === 1 || $named($near) || preg_match('/chúng tôi/iu', $near) === 1 ? 'company' : 'unclear';
    }

    /**
     * The sentences of a piece of HTML, each with what stands above it: the last subheading and the line that opens
     * the list. A table cell is read with the names of its row and its column.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function lines(string $html): array
    {
        $html = preg_replace(['/<!--[\s\S]*?-->/u', '/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/iu'], ' ', $html) ?? $html;
        $html = preg_replace_callback('/<table\b[\s\S]*?<\/table\s*>/iu', static function (array $t): string {
            preg_match_all('/<tr\b[^>]*>([\s\S]*?)<\/tr\s*>/iu', $t[0], $rows);
            $head = [];
            $lines = '';
            foreach ($rows[1] as $i => $row) {
                preg_match_all('/<(t[hd])\b[^>]*>([\s\S]*?)<\/\1\s*>/iu', $row, $cells);
                $texts = array_map(ArticleHtmlStructure::plainText(...), $cells[2]);
                if ($i === 0 && ! in_array('td', array_map('strtolower', $cells[1]), true)) {
                    $head = $texts;

                    continue;
                }
                foreach (array_slice($texts, 1) as $k => $cell) {
                    $lines .= '<p>'.htmlspecialchars(trim($texts[0].(count($head) > 2 ? ', '.($head[$k + 1] ?? '') : '').': '.$cell)).'</p>';
                }
            }

            return $lines;
        }, $html) ?? $html;
        $parts = preg_split('/(<\/?(?:p|li|h[1-6]|div|ul|ol|blockquote|figcaption|figure|section|dt|dd)\b[^>]*>|<br\s*\/?>)/iu', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = [];
        $sub = $intro = $tag = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $tag = strtolower(preg_replace('/[<>\s\/].*$/su', '', ltrim($part, '<')) ?? '');
                if (preg_match('/^<\/(?:ul|ol)/iu', $part) === 1) {
                    $intro = '';
                }

                continue;
            }
            $text = ArticleHtmlStructure::plainText($part);
            if ($text === '') {
                continue;
            }
            $near = trim($sub.' '.($tag === 'li' ? $intro : ''));
            if (preg_match('/^h[1-6]$/', $tag) === 1) {
                [$sub, $intro] = [$text, ''];
            } elseif ($tag !== 'li') {
                $intro = str_ends_with($text, ':') ? $text : '';
            }
            foreach (preg_split('/(?<=[.!?…])\s+(?=[\p{Lu}\d“"(])/u', $text) ?: [] as $sentence) {
                $out[] = [trim($sentence), $near];
            }
        }

        return $out;
    }

    /** The part of a sentence around a byte position, from the last comma to the next semicolon or “và” ($short: or comma). */
    private static function clause(string $text, int $at, bool $short): string
    {
        $start = max((int) strrpos(substr($text, 0, $at), ', '), (int) strrpos(substr($text, 0, $at), '; '));
        $end = preg_match('/['.($short ? ',' : '').';.]\s|\s(?:và|đồng thời|nhưng)\s/u', $text, $m, PREG_OFFSET_CAPTURE, $at) === 1 ? $m[0][1] : strlen($text);

        return substr($text, $start, $end - $start);
    }

    /** Whether a text names a condition: most of its words of substance are there. */
    private static function names(string $text, string $condition): bool
    {
        $text = ' '.BusinessFacts::fold(preg_replace('/[^\p{L}\p{N}%]+/u', ' ', $text) ?? '').' ';
        $words = array_filter(explode(' ', BusinessFacts::fold(preg_replace('/[^\p{L}\p{N}%]+/u', ' ', $condition) ?? '')), static fn (string $w): bool => $w !== '' && ! in_array($w, ['khi', 'nếu', 'với', 'cho', 'là', 'và', 'của', 'có', 'các', 'đơn', 'được', 'từ', 'cam', 'kết'], true));
        if ($words === []) {
            return false;
        }

        return count(array_filter($words, static fn (string $w): bool => str_contains($text, " {$w} "))) >= 0.75 * count($words);
    }

    /** @return array{0: string, 1: string}|null house number and the first two words of the street */
    public static function house(string $folded): ?array
    {
        return preg_match('/(?:số\s*)?(\d+[a-z]?(?:\/\d+[a-z]?)*)[\s,]+(?:đường\s+|đ\.\s*)?([\p{L}\d]+\s+[\p{L}\d]+)/u', $folded, $m) === 1 ? [$m[1], $m[2]] : null;
    }

    private static function quote(string $text): string
    {
        return mb_strlen($text) > 320 ? mb_substr($text, 0, 319).'…' : $text;
    }
}
