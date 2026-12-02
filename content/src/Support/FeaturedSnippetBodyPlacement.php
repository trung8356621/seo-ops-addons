<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Support;

/**
 * Canonical position of the phase2 Featured Snippet section in an article body (pure).
 *
 * Business order (Outline FAQ instruction): sections → FAQ → conclusion. The snippet goes:
 *  1. before the FAQ section — its "## Câu hỏi thường gặp" heading when it directly precedes the
 *     FAQ marker, else the marker itself. Markers: `<!-- omi:faq-slot -->` (Free Split planned slot),
 *     `[omi_faq]` (Paid Single / External Agent), optionally wrapped in `<p class="omi-faq-placeholder">`;
 *  2. without FAQ: before the conclusion heading (last H2 named Kết luận / Lời kết / Tổng kết …);
 *  3. otherwise at the end of the body (there is no conclusion to stay ahead of).
 * Never inside the FAQ section, never between its heading and marker; idempotent via the marker.
 */
final class FeaturedSnippetBodyPlacement
{
    public const MARKER = 'data-omi-featured-snippet="phase2"';

    public const FAQ_SLOT = '<!-- omi:faq-slot -->';

    public const FAQ_SHORTCODE = '[omi_faq]';

    public const POSITION_BEFORE_FAQ = 'before_faq';

    public const POSITION_BEFORE_CONCLUSION = 'before_conclusion';

    public const POSITION_END = 'end';

    public const POSITION_ALREADY_PRESENT = 'already_present';

    private const CONCLUSION_TITLES = ['kết luận', 'lời kết', 'tổng kết', 'kết bài', 'tóm lại', 'conclusion', 'final thoughts'];

    public static function insert(string $body, string $snippetHtml): string
    {
        return self::place($body, $snippetHtml)['body'];
    }

    /**
     * @return array{body: string, position: string}
     */
    public static function place(string $body, string $snippetHtml): array
    {
        if (str_contains($body, self::MARKER)) {
            return ['body' => $body, 'position' => self::POSITION_ALREADY_PRESENT];
        }
        $wrapped = '<section '.self::MARKER.'>'.trim($snippetHtml).'</section>';

        $offset = self::faqSectionOffset($body);
        if ($offset !== null) {
            return ['body' => self::insertAt($body, $offset, $wrapped), 'position' => self::POSITION_BEFORE_FAQ];
        }

        $offset = self::conclusionOffset($body);
        if ($offset !== null) {
            return ['body' => self::insertAt($body, $offset, $wrapped), 'position' => self::POSITION_BEFORE_CONCLUSION];
        }

        return ['body' => rtrim($body)."\n\n".$wrapped, 'position' => self::POSITION_END];
    }

    /** Offset where the FAQ section starts (its heading or wrapping element), null without a marker. */
    private static function faqSectionOffset(string $body): ?int
    {
        $marker = self::firstMarkerOffset($body);
        if ($marker === null) {
            return null;
        }
        $start = self::elementStart($body, $marker);

        // The FAQ heading belongs to the section when only blank space / empty paragraphs separate it.
        $before = substr($body, 0, $start);
        if (preg_match_all('/<h([1-6])\b[^>]*>.*?<\/h\1>|^#{1,6}[ \t]+[^\n]*$/isum', $before, $m, PREG_OFFSET_CAPTURE) > 0) {
            $last = end($m[0]);
            $gap = substr($before, $last[1] + strlen($last[0]));
            if (trim((string) preg_replace('/<p\b[^>]*>\s*(?:<br\s*\/?>)?\s*<\/p>/iu', '', $gap)) === '') {
                return $last[1];
            }
        }

        return $start;
    }

    private static function firstMarkerOffset(string $body): ?int
    {
        $found = [];
        foreach ([self::FAQ_SLOT, self::FAQ_SHORTCODE] as $needle) {
            $pos = strpos($body, $needle);
            if ($pos !== false) {
                $found[] = $pos;
            }
        }

        return $found === [] ? null : min($found);
    }

    /** Start of the `<p …>` that wraps the marker (placeholder markup), else the marker itself. */
    private static function elementStart(string $body, int $marker): int
    {
        $open = strrpos(substr($body, 0, $marker), '<p');
        if ($open !== false) {
            $between = substr($body, $open, $marker - $open);
            if (preg_match('/^<p\b[^>]*>\s*$/iu', $between) === 1) {
                return $open;
            }
        }

        return $marker;
    }

    private static function conclusionOffset(string $body): ?int
    {
        if (preg_match_all('/<h2\b[^>]*>(.*?)<\/h2>|^##[ \t]+([^\n]*)$/isum', $body, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === 0) {
            return null;
        }
        $last = end($m);
        $title = isset($last[2]) && $last[2][1] >= 0 ? $last[2][0] : $last[1][0];
        $title = mb_strtolower(trim(html_entity_decode(strip_tags($title), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        foreach (self::CONCLUSION_TITLES as $prefix) {
            if (str_starts_with($title, $prefix)) {
                return $last[0][1];
            }
        }

        return null;
    }

    private static function insertAt(string $body, int $offset, string $wrapped): string
    {
        return substr($body, 0, $offset).$wrapped."\n".substr($body, $offset);
    }
}
