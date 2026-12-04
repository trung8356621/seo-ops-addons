<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Support;

/**
 * Canonical {{input}} of the FAQ prompt (article.faq.generate), shared by the internal Generator,
 * External Agent (transient body) and the Editor (Generate / Renew one FAQ). Pure, no I/O.
 *
 * The article body is the primary source. Only facts the system actually holds are listed: an empty
 * field is omitted (never invented). The Meta Description is NOT used as audience or context.
 */
final class FaqPromptSource
{
    public const MODE_GENERATE = 'generate';

    public const MODE_RENEW = 'renew';

    public const BODY_START = '[START_ARTICLE_CONTENT]';

    public const BODY_END = '[END_ARTICLE_CONTENT]';

    /** Characters of article text sent to the model (short hook: bounded). */
    public const BODY_LIMIT = 15000;

    public const TASK_GENERATE = 'Write a new FAQ section for this article.';

    /** Characters of article description in the internal Compact Input. */
    public const DESCRIPTION_LIMIT = 500;

    /**
     * Internal FAQ Generate only (Free-first micro task): title + description between the markers,
     * no article body. Native / External Agent and Renew keep {@see build()}.
     */
    public const TASK_COMPACT = 'Write a new FAQ section of 4 to 6 short items about the topic of this article. Only the article title and description are given between the START/END markers (no article body): stay on that topic and keep each answer short and general.';

    /**
     * Internal FAQ Generate only: output ceiling (reasoning + JSON) requested through this route
     * variable. Read by PromptRunnerService for article.faq.generate only; the registry default (800)
     * still applies to every other caller (Native Agent, Renew, Hook runtime).
     */
    public const OUTPUT_TOKENS_VARIABLE = '_faq_output_tokens';

    public const INTERNAL_OUTPUT_TOKENS = 2048;

    public const TASK_RENEW = 'Rewrite only the FAQ item under "FAQ to rewrite": keep its topic, improve the question and the answer, and do not duplicate the other FAQ items. Return exactly one item as a JSON object with the keys "question" and "answer", and nothing else.';

    /**
     * @param  array{
     *     mode?: string, title?: string, keyword?: string, site_domain?: string, company?: string,
     *     website_type?: string, site_description?: string, target_audience?: string,
     *     existing_faqs?: string, faq_question?: string, faq_answer?: string, body_text?: string
     * }  $data
     */
    public static function build(array $data): string
    {
        $mode = ($data['mode'] ?? self::MODE_GENERATE) === self::MODE_RENEW ? self::MODE_RENEW : self::MODE_GENERATE;
        $field = static fn (string $key): string => trim((string) ($data[$key] ?? ''));

        $lines = ['FAQ task: '.($mode === self::MODE_RENEW ? self::TASK_RENEW : self::TASK_GENERATE)];
        foreach ([
            'Article title' => $field('title'),
            'Main keyword' => $field('keyword'),
            'Website' => implode(' · ', array_filter([$field('site_domain'), $field('company'), $field('website_type')])),
            'Website context' => $field('site_description'),
            'Target audience' => $field('target_audience'),
        ] as $label => $value) {
            if ($value !== '') {
                $lines[] = $label.': '.$value;
            }
        }

        $existing = $field('existing_faqs');
        if ($mode === self::MODE_RENEW) {
            $lines[] = '';
            $lines[] = 'FAQ to rewrite:';
            $lines[] = 'Q: '.$field('faq_question');
            $lines[] = 'A: '.$field('faq_answer');
            if ($existing !== '') {
                $lines[] = '';
                $lines[] = 'Other FAQ items in this article (do not duplicate):';
                $lines[] = $existing;
            }
        } elseif ($existing !== '') {
            $lines[] = '';
            $lines[] = 'FAQ items already in this article (do not repeat):';
            $lines[] = $existing;
        }

        $lines[] = '';
        $lines[] = self::BODY_START;
        $lines[] = $field('body_text');
        $lines[] = self::BODY_END;

        return implode("\n", $lines);
    }

    /**
     * Internal FAQ Generate Compact Input (same {{input}} slot and markers as {@see build()}, so the
     * shared FAQ prompt works unchanged). An empty description is omitted (title only).
     */
    public static function buildCompact(string $title, string $description): string
    {
        $lines = ['FAQ task: '.self::TASK_COMPACT, '', self::BODY_START, 'Article title: '.trim($title)];
        if (trim($description) !== '') {
            $lines[] = 'Article description: '.trim($description);
        }
        $lines[] = self::BODY_END;

        return implode("\n", $lines);
    }

    /** Meta Description / Excerpt → one bounded plain-text line. */
    public static function description(string $value, int $limit = self::DESCRIPTION_LIMIT): string
    {
        $s = html_entity_decode(strip_tags(str_replace('[omi_faq]', '', $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));

        return mb_strlen($s) > $limit ? rtrim(mb_substr($s, 0, $limit)).'…' : $s;
    }

    /**
     * Article HTML (or Markdown) → readable text that keeps the structure the model needs: headings,
     * list items and table rows. Drops FAQ placeholders / slots, CTA placeholders and HTML comments.
     */
    public static function bodyText(string $html, int $limit = self::BODY_LIMIT): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $html);
        $s = (string) preg_replace('/<!--.*?-->/su', '', $s);
        $s = (string) preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/isu', '', $s);
        $s = str_replace('[omi_faq]', '', $s);
        $s = (string) preg_replace('/\[\[cta:[^\]]*\]\]/u', '', $s);
        $s = (string) preg_replace_callback('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/isu', static fn (array $m): string => "\n\n".str_repeat('#', max(2, (int) $m[1])).' '.trim(strip_tags($m[2]))."\n\n", $s);
        $s = (string) preg_replace('/<li\b[^>]*>/iu', "\n- ", $s);
        $s = (string) preg_replace_callback('/<tr\b[^>]*>(.*?)<\/tr>/isu', static function (array $m): string {
            preg_match_all('/<t[hd]\b[^>]*>(.*?)<\/t[hd]>/isu', $m[1], $cells);

            return "\n".implode(' | ', array_map(static fn (string $c): string => trim(strip_tags($c)), $cells[1]));
        }, $s);
        $s = (string) preg_replace('/<br\s*\/?>/iu', "\n", $s);
        $s = (string) preg_replace('/<\/(p|div|section|ul|ol|table|blockquote)>/iu', "\n\n", $s);
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = (string) preg_replace('/[ \t]+/u', ' ', $s);
        $s = (string) preg_replace('/ *\n */u', "\n", $s);
        $s = (string) preg_replace('/\n{3,}/u', "\n\n", $s);
        $s = self::dropEmptyFaqHeading(trim($s));

        if (mb_strlen($s) > $limit) {
            $s = rtrim(mb_substr($s, 0, $limit))."\n[… article text truncated]";
        }

        return $s;
    }

    /** The planned FAQ heading carries no content once the placeholder is removed. */
    private static function dropEmptyFaqHeading(string $text): string
    {
        return trim((string) preg_replace('/(^|\n)#{2,6} (Câu hỏi thường gặp|FAQ|Frequently Asked Questions)\s*(?=\n#{2,6} |\z)/iu', '$1', $text));
    }
}
