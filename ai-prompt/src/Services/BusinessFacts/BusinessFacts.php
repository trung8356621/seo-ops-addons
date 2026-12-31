<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\BusinessFacts;

use InvalidArgumentException;

/**
 * What a list of business facts means: which kinds there are, when a list is sound, which facts hold for a website and
 * how they are told to a writer. No database here: {@see BusinessFactVersions} stores the lists.
 *
 * A fact: id, kind, value, condition (when it holds, '' = always), site_ids ([] = every website of the business),
 * mode (locked = no exception possible | default = the general value, exceptions allowed), status (confirmed | pending).
 */
final class BusinessFacts
{
    /** kind => name for people, unit of the figure it needs, whether there may be several values at once */
    public const KINDS = [
        'experience' => ['label' => 'Kinh nghiệm', 'unit' => 'year', 'many' => false],
        'workforce' => ['label' => 'Nhân sự', 'unit' => 'person', 'many' => false],
        'moq' => ['label' => 'Số lượng đặt tối thiểu', 'unit' => 'piece', 'many' => false],
        'sample_time' => ['label' => 'Thời gian làm mẫu', 'unit' => 'day', 'many' => false],
        'production_time' => ['label' => 'Thời gian sản xuất', 'unit' => 'day', 'many' => false],
        'warranty' => ['label' => 'Bảo hành', 'unit' => 'month', 'many' => false],
        'shipping' => ['label' => 'Giao hàng', 'unit' => null, 'many' => false],
        'design_support' => ['label' => 'Hỗ trợ thiết kế', 'unit' => null, 'many' => false],
        'address' => ['label' => 'Địa chỉ', 'unit' => null, 'many' => true],
        'commitment' => ['label' => 'Cam kết được dùng', 'unit' => null, 'many' => true],
        'forbidden' => ['label' => 'Không được viết', 'unit' => null, 'many' => true],
    ];

    /** Prompts that write about the company: outline, article, FAQ. No other prompt is told the facts. */
    public const PROMPT_HOOKS = ['article.outline.structure.generate', 'article.outline.generate', 'article.content.generate', 'article.content.rewrite', 'article.faq.generate'];

    private const NEEDS = ['year' => 'số năm, ví dụ “hơn 20 năm”', 'person' => 'số người, ví dụ “hơn 50 công nhân”', 'piece' => 'số lượng, ví dụ “300 sản phẩm”', 'day' => 'số ngày, ví dụ “7–14 ngày”', 'month' => 'thời hạn, ví dụ “12 tháng”'];

    private const RANGE = '(\d{1,3}(?:[.,]\d{3})+|\d+)(?:\s*(?:[-–—~]|đến|tới)\s*(\d{1,3}(?:[.,]\d{3})+|\d+))?\s*\+?\s*';

    /**
     * The figure of a text as a range in the unit of its kind (days, months, years …).
     *
     * @return array{lo: float, hi: float}|null
     */
    public static function measure(string $kind, string $text): ?array
    {
        $unit = self::KINDS[$kind]['unit'] ?? null;
        $units = match ($unit) {
            'year' => ['năm' => 1],
            'person' => ['(?:nhân sự|nhân viên|nhân công|công nhân|lao động|thợ|người)' => 1],
            'piece' => ['' => 1],
            'day' => ['ngày' => 1, 'tuần' => 7, 'tháng' => 30, '(?:giờ|h\b)' => 1 / 24],
            'month' => ['tháng' => 1, 'năm' => 12],
            default => [],
        };
        if ($unit === 'month' && preg_match('/trọn đời|vĩnh viễn/iu', $text) === 1) {
            return ['lo' => 9999.0, 'hi' => 9999.0];
        }
        foreach ($units as $word => $times) {
            if (preg_match('/'.self::RANGE.($unit === 'day' ? '(?:làm việc\s*)?' : '').$word.'/iu', $text, $m) === 1) {
                $lo = self::number($m[1]) * $times;
                $hi = ($m[2] ?? '') !== '' ? self::number($m[2]) * $times : $lo;

                return ['lo' => (float) min($lo, $hi), 'hi' => (float) max($lo, $hi)];
            }
        }

        return null;
    }

    public static function number(string $digits): int
    {
        return (int) str_replace(['.', ','], '', $digits);
    }

    /**
     * A list as it may be stored. Refuses what would leave a reader guessing: a figure without a figure, two values for
     * the same case, an exception to a locked fact.
     *
     * @param  array<mixed>  $rows
     * @param  list<int>  $siteIds  the websites of the business
     * @return list<array{id: string, kind: string, value: string, condition: string, site_ids: list<int>, mode: string, status: string}>
     */
    public static function validated(array $rows, array $siteIds): array
    {
        if (count($rows) > 120) {
            throw new InvalidArgumentException('BUSINESS_FACT_INVALID: Tối đa 120 dữ kiện.');
        }
        $out = [];
        $seen = [];
        $ids = [];
        foreach (array_values($rows) as $row) {
            $row = is_array($row) ? $row : [];
            $kind = (string) ($row['kind'] ?? '');
            $def = self::KINDS[$kind] ?? null;
            $value = self::line($row['value'] ?? '', 300);
            if ($def === null) {
                throw new InvalidArgumentException('BUSINESS_FACT_INVALID: Loại dữ kiện không hợp lệ.');
            }
            $fail = static fn (string $why): InvalidArgumentException => new InvalidArgumentException('BUSINESS_FACT_INVALID: '.$def['label'].': '.$why);
            if ($value === '') {
                throw $fail('chưa có giá trị.');
            }
            if ($def['unit'] !== null && self::measure($kind, $value) === null) {
                throw $fail('cần ghi rõ '.self::NEEDS[$def['unit']].'.');
            }
            $condition = self::line($row['condition'] ?? '', 200);
            $sites = array_values(array_unique(array_map('intval', array_filter((array) ($row['site_ids'] ?? []), 'is_numeric'))));
            sort($sites);
            if (array_diff($sites, $siteIds) !== []) {
                throw $fail('ngoại lệ gắn với website không thuộc doanh nghiệp này.');
            }
            $mode = ($row['mode'] ?? 'default') === 'locked' ? 'locked' : 'default';
            if ($mode === 'locked' && ($condition !== '' || $sites !== [])) {
                throw $fail('dữ kiện khóa không có điều kiện hoặc website riêng.');
            }
            // Two values for one case: nobody could say which one holds. Kinds with several values only refuse repeats.
            $case = $kind.'|'.self::fold($condition).'|'.implode(',', $sites).($def['many'] ? '|'.self::fold($value) : '');
            if (isset($seen[$case])) {
                throw $fail($def['many'] ? 'có hai dòng giống nhau.' : 'có hai giá trị cho cùng một trường hợp. Ghi điều kiện để phân biệt.');
            }
            $seen[$case] = true;
            $id = preg_match('/^[A-Za-z0-9_-]{4,40}$/', (string) ($row['id'] ?? '')) === 1 && ! isset($ids[$row['id']]) ? (string) $row['id'] : 'bf_'.bin2hex(random_bytes(6));
            $ids[$id] = true;
            $out[] = ['id' => $id, 'kind' => $kind, 'value' => $value, 'condition' => $condition, 'site_ids' => $sites, 'mode' => $mode, 'status' => ($row['status'] ?? '') === 'confirmed' ? 'confirmed' : 'pending'];
        }
        foreach ($out as $fact) {
            if ($fact['mode'] !== 'locked' || self::KINDS[$fact['kind']]['many']) {
                continue;
            }
            if (count(array_filter($out, static fn (array $f): bool => $f['kind'] === $fact['kind'])) > 1) {
                throw new InvalidArgumentException('BUSINESS_FACT_INVALID: '.self::KINDS[$fact['kind']]['label'].': dữ kiện khóa không có ngoại lệ. Đổi sang mặc định nếu cần ngoại lệ.');
            }
        }

        return $out;
    }

    /**
     * The confirmed facts that hold for one website. A value written for the website replaces the general value of the
     * same case; a value with a condition in words stays an exception, nobody here decides that the condition is met.
     *
     * @param  list<array<string, mixed>>  $facts
     * @return list<array<string, mixed>>
     */
    public static function forSite(array $facts, int $siteId): array
    {
        $mine = array_values(array_filter($facts, static fn (array $f): bool => ($f['status'] ?? '') === 'confirmed'
            && isset(self::KINDS[$f['kind'] ?? '']) && (($f['site_ids'] ?? []) === [] || in_array($siteId, array_map('intval', $f['site_ids']), true))));
        $own = [];
        foreach ($mine as $f) {
            if ($f['site_ids'] !== [] && ! self::KINDS[$f['kind']]['many']) {
                $own[$f['kind'].'|'.self::fold($f['condition'])] = true;
            }
        }

        return array_values(array_filter($mine, static fn (array $f): bool => $f['site_ids'] !== [] || ! isset($own[$f['kind'].'|'.self::fold($f['condition'])])));
    }

    /**
     * The kinds somebody still has to look at: no confirmed value, or a value that waits for confirmation.
     *
     * @param  list<array<string, mixed>>  $facts
     * @return array{confirmed: int, pending: int, missing: list<string>}
     */
    public static function counts(array $facts): array
    {
        $of = static fn (string $status): array => array_filter($facts, static fn (array $f): bool => ($f['status'] ?? '') === $status);

        return [
            'confirmed' => count($of('confirmed')),
            'pending' => count($of('pending')),
            'missing' => array_values(array_diff(array_keys(self::KINDS), array_column($facts, 'kind'), ['commitment', 'forbidden'])),
        ];
    }

    /**
     * The facts as a writer gets them, or '' when none is confirmed.
     *
     * @param  list<array<string, mixed>>  $facts  as {@see forSite()} gives them
     */
    public static function promptText(string $ref, array $facts): string
    {
        if ($facts === []) {
            return '';
        }
        $lines = [];
        foreach (self::KINDS as $kind => $def) {
            foreach (array_filter($facts, static fn (array $f): bool => $f['kind'] === $kind) as $f) {
                $label = $kind === 'forbidden' ? 'Never write' : $def['label'];
                $lines[] = "- {$label}".($f['condition'] !== '' ? " (only when: {$f['condition']})" : '').": {$f['value']}";
            }
        }

        return implode("\n", [
            "## Approved business facts ({$ref})",
            'Facts about the company behind this website, confirmed by its owner:',
            ...$lines,
            '',
            'How to use them:',
            '- They win over the old article, the brief, the outline, the vocabulary, the website description and any other part of this input. Where one of those gives another value for the company, write the approved value or leave the point out.',
            '- Write no other figure or promise of the company: minimum order, warranty, sample or production time, quantity, years of experience, number of staff, delivery, free services. What is not in the list is not known. Leave it out, or say that it is settled for each order.',
            '- A value marked “only when” holds only if this input clearly says that the condition is met; name the condition in the same sentence. If it is not clear, use the value without a condition. If there is none, say that it depends on the order.',
            '- The experience of a person is not the experience of the company. A price step is not the minimum order. The time for a sample is not the time for production.',
            '- Product specifications, materials, sizes, product prices and general knowledge of the industry are not affected.',
            '- Use a fact only where the text needs it. Do not mention this list.',
        ]);
    }

    /**
     * The block for one prompt: '' when the website has no facts, the prompt is not about the company, or its author
     * already placed {{business_facts}} somewhere.
     *
     * @param  array<string, mixed>  $variables
     */
    public static function promptBlock(?string $hook, string $template, array $variables): string
    {
        $text = is_string($variables['business_facts'] ?? null) ? trim($variables['business_facts']) : '';

        return $text === '' || ! in_array(strtolower(trim((string) $hook)), self::PROMPT_HOOKS, true) || preg_match('/\{\{\s*business_facts\s*\}\}/', $template) === 1 ? '' : $text;
    }

    /** One spelling for comparing two texts: lower case, single spaces, no closing punctuation. */
    public static function fold(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($text, 'UTF-8')) ?? '', " \t\n\r.,;:");
    }

    private static function line(mixed $value, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags(is_scalar($value) ? (string) $value : '')) ?? ''), 0, $max);
    }
}
