<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

/**
 * What an alias really is to its canonical name, and which topics Discovery and Expansion both cover.
 *
 * Read-only and pure: it never merges, renames or asks. The result tells the next Agent run (Match regeneration,
 * Skill Catalog) what to correct or cover once, and lets the Owner look when curious. A concept of another nature
 * (recycled vs reusable, waterproof vs water-repellent, OEM vs ODM) is reported as distinct, never as a synonym.
 */
final class IndustryTaxonomyRelations
{
    public const VERSION = 'industry.taxonomy_relations.v1';

    public const LABELS = [
        'variant' => 'Biến thể cách viết',
        'synonym' => 'Đồng nghĩa',
        'material' => 'Khác vật liệu',
        'attribute' => 'Thêm thuộc tính',
        'narrower' => 'Nghĩa hẹp hơn (con)',
        'broader' => 'Nghĩa rộng hơn (cha)',
        'distinct' => 'Khác bản chất, không được gộp',
        'shared' => 'Cùng một tên thuộc nhiều mục',
    ];

    /** Near in wording, different in nature. A pair fires when one side names only A and the other only B. */
    private const CONTRASTS = [
        ['tái chế', 'tái sử dụng'], ['tái chế', 'phân hủy sinh học'], ['tái sử dụng', 'phân hủy sinh học'],
        ['chống thấm', 'trượt nước'], ['oem', 'odm'], ['gsm', 'denier'], ['định lượng', 'denier'],
        ['không dệt', 'dệt thoi'], ['da thật', 'da tổng hợp'], ['in chuyển nhiệt', 'ép nhiệt siêu âm'],
    ];

    /** Words that name a group or a style of speech, not a concept. */
    private const FILLER = ['dòng', 'nhóm', 'loại', 'các', 'và', 'cho', 'của', 'theo', 'tại', 'trong', 'từ', 'một', 'khi',
        'văn', 'hóa', 'thói', 'quen', 'hành', 'trang', 'phong', 'trào', 'cách', 'tâm', 'lý', 'nghi', 'thức', 'hằng', 'ngày'];

    /**
     * @param  array<string, mixed>|null  $match  active Match context (taxonomy, aliases)
     * @param  array<string, mixed>|null  $discovery
     * @param  array<string, mixed>|null  $breakout
     * @return array{version: string, counts: array<string, int>, review: list<array<string, mixed>>, topic_links: list<array<string, mixed>>}
     */
    public static function check(?array $match, ?array $discovery, ?array $breakout): array
    {
        $taxonomy = (array) ($match['taxonomy'] ?? []);
        $materials = self::vocabulary($taxonomy['materials'] ?? []);
        $features = self::vocabulary($taxonomy['features'] ?? []);
        $counts = array_fill_keys(array_keys(self::LABELS), 0);
        $review = [];
        foreach ($taxonomy + ['aliases' => $match['aliases'] ?? []] as $axis => $rows) {
            $rows = array_values(array_filter((array) $rows, static fn ($r): bool => is_array($r) && trim((string) ($r['canonical'] ?? '')) !== ''));
            $owners = [];
            foreach ($rows as $r) {
                foreach (array_merge([$r['canonical']], (array) ($r['aliases'] ?? [])) as $name) {
                    $owners[self::norm((string) $name)][self::norm((string) $r['canonical'])] = (string) $r['canonical'];
                }
            }
            foreach ($rows as $r) {
                $canonical = (string) $r['canonical'];
                foreach (self::CONTRASTS as [$x, $y]) {
                    if (self::has(self::norm($canonical), $x) && self::has(self::norm($canonical), $y)) {
                        // One entry named after two different concepts.
                        $counts['distinct']++;
                        $review[] = ['axis' => (string) $axis, 'canonical' => $canonical, 'alias' => $x.' / '.$y, 'relation' => 'distinct', 'label' => self::LABELS['distinct']];
                    }
                }
                foreach ((array) ($r['aliases'] ?? []) as $alias) {
                    $also = array_values(array_diff_key($owners[self::norm((string) $alias)] ?? [], [self::norm($canonical) => true]));
                    $relation = $also !== [] ? 'shared' : self::relation($canonical, (string) $alias, $materials, $features);
                    $counts[$relation]++;
                    if (in_array($relation, ['distinct', 'shared'], true)) {
                        $review[] = array_filter(['axis' => (string) $axis, 'canonical' => $canonical, 'alias' => (string) $alias, 'relation' => $relation, 'label' => self::LABELS[$relation], 'also_in' => $also ?: null]);
                    }
                }
            }
        }

        return ['version' => self::VERSION, 'counts' => $counts, 'review' => $review,
            'topic_links' => self::topicLinks((array) ($discovery['items'] ?? []), (array) ($breakout['items'] ?? []))];
    }

    /**
     * @param  list<list<string>>  $materials
     * @param  list<list<string>>  $features
     */
    public static function relation(string $canonical, string $alias, array $materials = [], array $features = []): string
    {
        $c = self::norm($canonical);
        $a = self::norm($alias);
        foreach (self::CONTRASTS as [$x, $y]) {
            [$cx, $cy, $ax, $ay] = [self::has($c, $x), self::has($c, $y), self::has($a, $x), self::has($a, $y)];
            if (($cx && ! $cy && $ay && ! $ax) || ($cy && ! $cx && $ax && ! $ay)) {
                return 'distinct';
            }
        }
        $ct = self::tokens($c);
        $at = self::tokens($a);
        $extra = array_values(array_diff($at, $ct));
        $lost = array_values(array_diff($ct, $at));
        if ($extra === [] && $lost === []) {
            return 'variant';
        }
        if ($lost === []) {
            foreach ([['material', $materials], ['attribute', $features]] as [$relation, $vocabulary]) {
                foreach ($vocabulary as $words) {
                    if (array_diff($extra, $words) === []) {
                        return $relation;
                    }
                }
            }

            return 'narrower';
        }

        return $extra === [] ? 'broader' : 'synonym';
    }

    /**
     * Topics both branches cover: same name = duplicate, strong overlap = related. Both stay; the pair is a link.
     *
     * @return list<array<string, mixed>>
     */
    private static function topicLinks(array $discovery, array $breakout): array
    {
        $links = [];
        foreach ($discovery as $d) {
            foreach ($breakout as $b) {
                $x = self::norm((string) ($d['topic'] ?? ''));
                $y = self::norm((string) ($b['topic'] ?? ''));
                if ($x === '' || $y === '') {
                    continue;
                }
                $xt = self::tokens($x);
                $yt = self::tokens($y);
                $shared = count(array_intersect($xt, $yt));
                $score = $shared / max(1, min(count($xt), count($yt)));
                // Shared words must also stand next to each other: loose common words do not make a common topic.
                if ($x === $y || ($shared >= 3 && $score >= 0.6 && self::sharesPhrase($xt, $yt))) {
                    $links[] = ['relation' => $x === $y ? 'duplicate' : 'related', 'discovery' => ['id' => $d['id'] ?? null, 'topic' => $d['topic']],
                        'breakout' => ['id' => $b['id'] ?? null, 'topic' => $b['topic']]];
                }
            }
        }

        return $links;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function sharesPhrase(array $a, array $b): bool
    {
        $pairs = static fn (array $t): array => array_map(static fn (int $i): string => $t[$i].' '.$t[$i + 1], range(0, max(0, count($t) - 2)));

        return count($a) > 1 && count($b) > 1 && array_intersect($pairs($a), $pairs($b)) !== [];
    }

    /** @return list<list<string>> */
    private static function vocabulary(mixed $rows): array
    {
        $out = [];
        foreach ((array) $rows as $r) {
            foreach (array_merge([$r['canonical'] ?? ''], (array) ($r['aliases'] ?? [])) as $name) {
                $t = self::tokens(self::norm((string) $name));
                if ($t !== []) {
                    $out[] = $t;
                }
            }
        }

        return $out;
    }

    private static function norm(string $v): string
    {
        $v = class_exists(\Normalizer::class) ? (\Normalizer::normalize($v, \Normalizer::FORM_C) ?: $v) : $v;
        $v = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($v));

        return trim((string) preg_replace('/\bba lô\b/u', 'balo', $v));
    }

    /** @return list<string> */
    private static function tokens(string $normalized): array
    {
        return array_values(array_unique(array_diff(array_filter(explode(' ', $normalized), static fn (string $w): bool => $w !== ''), self::FILLER)));
    }

    private static function has(string $text, string $phrase): bool
    {
        return str_contains(' '.$text.' ', ' '.$phrase.' ');
    }
}
