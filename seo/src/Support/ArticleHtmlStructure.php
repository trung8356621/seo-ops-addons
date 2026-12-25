<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Support;

/**
 * How an article is read from its HTML: plain text, H2 sections, questions with answers, images it should have.
 * One reading for the score, the audit and the placing of images. The editor mirrors the scoring part in
 * resources/js/utils/articleHtmlStructure.js; tests/Fixtures/seo_score_parity_cases.json keeps both equal.
 *
 * A section is a range of the original string, so a changed section leaves every other byte of the article as it was.
 */
final class ArticleHtmlStructure
{
    /** More images than this are welcome but never asked for. */
    public const MAX_RECOMMENDED_IMAGES = 3;

    public const MIN_FAQ_PAIRS = 2;

    private const HEADING = '/<h([2-6])\b[^>]*>([\s\S]*?)<\/h\1\s*>/iu';

    private const FAQ_WORDS = ['faq', 'faqs', 'câu hỏi thường gặp', 'hỏi đáp', 'giải đáp thắc mắc', 'frequently asked questions'];

    private const CLOSING_WORDS = ['kết luận', 'tổng kết', 'lời kết', 'kết bài', 'tạm kết', 'conclusion'];

    /** Words a reader sees: no media captions, a tag never glues two words together, entities are decoded. */
    public static function plainText(string $html): string
    {
        $text = preg_replace([
            '/<!--[\s\S]*?-->/u',
            '/<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>/iu',
            '/<figure\b[^>]*>(?:(?!<\/figure)[\s\S])*?<img\b[\s\S]*?<\/figure\s*>/iu',
            '/<[^>]+>/u',
        ], ' ', $html) ?? '';
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $text) ?? '');
    }

    /** @return list<string> */
    public static function words(string $html): array
    {
        preg_match_all('/\p{L}[\p{L}\p{N}\-]*/u', self::plainText($html), $m);

        return $m[0] ?? [];
    }

    /**
     * The introduction (when there is one) and every H2 with what follows it.
     *
     * @return list<array{index: int, kind: string, heading: string, start: int, length: int, html: string, has_image: bool, has_table: bool}>
     *   kind: intro | body | faq | closing; start and length are bytes of $html
     */
    public static function sections(string $html): array
    {
        preg_match_all('/<h2\b[^>]*>/iu', $html, $m, PREG_OFFSET_CAPTURE);
        $starts = array_column($m[0] ?? [], 1);
        if ($starts === [] || trim(substr($html, 0, $starts[0])) !== '') {
            array_unshift($starts, 0);
            $intro = true;
        }
        $rows = [];
        foreach ($starts as $i => $start) {
            $length = ($starts[$i + 1] ?? strlen($html)) - $start;
            $part = substr($html, $start, $length);
            $isIntro = $i === 0 && isset($intro);
            $heading = ! $isIntro && preg_match('/^<h2\b[^>]*>([\s\S]*?)<\/h2\s*>/iu', $part, $h) === 1 ? self::plainText($h[1]) : '';
            $rows[] = [
                'index' => $i,
                'kind' => $isIntro ? 'intro' : self::kind($heading),
                'heading' => $heading,
                'start' => $start,
                'length' => $length,
                'html' => $part,
                'has_image' => self::hasImage($part),
                'has_table' => preg_match('/<table\b/iu', $part) === 1,
            ];
        }

        return $rows;
    }

    /** A section that a picture can explain: not the introduction, the FAQ or the closing, and no table of its own. */
    public static function wantsImage(array $section): bool
    {
        return $section['kind'] === 'body' && ! $section['has_table'];
    }

    /** How many images the body should have; words alone never ask for more than the sections can carry. */
    public static function recommendedImages(string $html, int $words, int $wordsPerImage): int
    {
        if ($words <= 0) {
            return 0;
        }

        return min(max(1, (int) ceil($words / max(1, $wordsPerImage))), self::imageCap($html));
    }

    public static function imageCap(string $html): int
    {
        $sections = array_filter(self::sections($html), static fn (array $s): bool => $s['kind'] !== 'intro');

        return $sections === []
            ? self::MAX_RECOMMENDED_IMAGES
            : min(self::MAX_RECOMMENDED_IMAGES, count(array_filter($sections, self::wantsImage(...))));
    }

    /**
     * Questions with an answer below an FAQ heading: sub-headings, or bold questions when there are none.
     * A heading that only sounds like an FAQ has none.
     */
    public static function countFaqPairs(string $html, FaqHeadingMatcher $matcher): int
    {
        if (preg_match_all('/class\s*=\s*["\'][^"\']*\bomi-faq-item__answer\b/iu', $html) >= self::MIN_FAQ_PAIRS) {
            return self::MIN_FAQ_PAIRS;
        }
        preg_match_all(self::HEADING, $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $best = 0;
        foreach ($m as $i => $h) {
            if (! $matcher->matches(self::plainText($h[2][0]))) {
                continue;
            }
            $level = (int) $h[1][0];
            $from = $h[0][1] + strlen($h[0][0]);
            $questions = [];
            $end = strlen($html);
            foreach (array_slice($m, $i + 1) as $next) {
                if ((int) $next[1][0] <= $level) {
                    $end = $next[0][1];
                    break;
                }
                $questions[] = [self::plainText($next[2][0]), $next[0][1], $next[0][1] + strlen($next[0][0])];
            }
            if ($questions === []) {
                $block = substr($html, $from, $end - $from);
                preg_match_all('/<(strong|b)\b[^>]*>([\s\S]*?)<\/\1\s*>/iu', $block, $bold, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($bold as $b) {
                    if (self::isQuestion(self::plainText($b[2][0]))) {
                        $questions[] = [self::plainText($b[2][0]), $from + $b[0][1], $from + $b[0][1] + strlen($b[0][0])];
                    }
                }
            }
            $pairs = 0;
            foreach ($questions as $q => [$text, , $after]) {
                $until = $questions[$q + 1][1] ?? $end;
                if (self::isQuestion($text) && self::plainText(substr($html, $after, $until - $after)) !== '') {
                    $pairs++;
                }
            }
            $best = max($best, $pairs);
        }

        return $best;
    }

    private static function isQuestion(string $text): bool
    {
        return preg_match('/[?？]\s*$/u', $text) === 1;
    }

    private static function hasImage(string $html): bool
    {
        preg_match_all('/<img\b[^>]*?\bsrc\s*=\s*(["\'])([\s\S]*?)\1/iu', $html, $m);
        foreach ($m[2] ?? [] as $src) {
            if (trim($src) !== '' && stripos($src, 'placeholder') === false) {
                return true;
            }
        }

        return false;
    }

    private static function kind(string $heading): string
    {
        return match (true) {
            self::has($heading, self::FAQ_WORDS) => 'faq',
            self::has($heading, self::CLOSING_WORDS) => 'closing',
            default => 'body',
        };
    }

    /** @param  list<string>  $phrases */
    private static function has(string $heading, array $phrases): bool
    {
        $text = ' '.trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($heading, 'UTF-8')) ?? '').' ';
        foreach ($phrases as $phrase) {
            if (str_contains($text, ' '.$phrase.' ')) {
                return true;
            }
        }

        return false;
    }
}
