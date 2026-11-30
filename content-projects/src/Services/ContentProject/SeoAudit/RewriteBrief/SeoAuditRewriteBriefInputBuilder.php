<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionOptions;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionStructuredResult;

/**
 * Rewrite-specific input for the shared Planning prompt (Prompt #25).
 *
 * Prompt Definition does not branch Create/Rewrite: Rewrite business rules travel in {{brief}}
 * (like Writing). Four data groups stay separate:
 *   1. existing article data (live snapshot)           → "Existing article data"
 *   2. SEO Audit improvement reasons (diagnostics)       → "SEO Audit improvement reasons"
 *   3/4. proposed title/keyword + new Content Brief      → AI output only (never input)
 * The SEO Audit reason is never offered as the Content Brief.
 */
final class SeoAuditRewriteBriefInputBuilder
{
    public const DIRECTION = 'rewrite_existing';

    public const MAX_HEADINGS = 15;

    public const MAX_HEADING_CHARS = 120;

    public const MAX_REASONS = 8;

    public static function articleRef(int $articleId): string
    {
        return 'article:'.$articleId;
    }

    public static function articleIdFromRef(string $ref): int
    {
        $ref = trim($ref);
        if (preg_match('/^article:(\d+)$/', $ref, $m) !== 1) {
            return 0;
        }

        return (int) $m[1];
    }

    /**
     * @param  list<array{key?: string, task?: SeoProjectTask|null, article: SeoArticle|null, item: array<string, mixed>, focus_keyword?: string|null, permalink?: string|null, seo_score?: int|null}>  $entries
     *         intake entries carry no task (Draft task is created only after a valid AI result)
     * @return array{
     *   brief: string,
     *   seed_topic: string,
     *   count: int,
     *   content_type: string,
     *   allowed_refs: list<string>,
     *   ref_to_task: array<string, int>,
     *   ref_to_item: array<string, string>,
     *   legacy_variables: array<string, string>
     * }
     */
    public function build(array $entries, string $domain, string $primaryLanguage, string $contentType): array
    {
        $contentType = $contentType === NewContentSuggestionOptions::CONTENT_TYPE_PRODUCT
            ? NewContentSuggestionOptions::CONTENT_TYPE_PRODUCT
            : NewContentSuggestionOptions::CONTENT_TYPE_POST;
        $isProduct = $contentType === NewContentSuggestionOptions::CONTENT_TYPE_PRODUCT;
        $domain = trim($domain);

        $lines = $this->header($domain, $primaryLanguage, $contentType, $isProduct);
        $lines[] = 'Existing articles to rebuild (exactly one result per article_ref):';

        $refs = [];
        $refToTask = [];
        $refToItem = [];
        foreach ($entries as $entry) {
            $task = ($entry['task'] ?? null) instanceof SeoProjectTask ? $entry['task'] : null;
            $article = $entry['article'] ?? null;
            $item = $entry['item'];
            $articleId = (int) ($item['article_id'] ?? $task?->article_id ?? 0);
            if ($articleId <= 0) {
                continue;
            }
            $ref = self::articleRef($articleId);
            $refs[] = $ref;
            if ($task !== null) {
                $refToTask[$ref] = (int) $task->getKey();
            }
            $refToItem[$ref] = (string) ($entry['key'] ?? ($task !== null ? (string) $task->getKey() : $ref));

            foreach ($this->articleBlock($ref, $task, $article, $item, $entry) as $line) {
                $lines[] = $line;
            }
        }

        $count = max(1, count($refs));
        $brief = implode("\n", $lines)."\n".NewContentSuggestionStructuredResult::outputContractFooter(
            $contentType,
            $count,
            $refs,
            true,
        );

        $seedTopic = $domain !== '' ? $domain : 'existing content rewrite';
        $quantity = (string) $count;

        return [
            'brief' => $brief,
            'seed_topic' => $seedTopic,
            'count' => $count,
            'content_type' => $contentType,
            'allowed_refs' => $refs,
            'ref_to_task' => $refToTask,
            'ref_to_item' => $refToItem,
            // Same Prompt Management variable set as Create (Prompt #25 has no Create/Rewrite branch).
            'legacy_variables' => [
                'seed_topic' => $seedTopic,
                'count' => $quantity,
                'keyword_count' => $quantity,
                'requested_quantity' => $quantity,
                'brief' => $brief,
                'user_brief' => $brief,
                'planning_context' => $brief,
                'notes' => '',
                'primary_language' => $primaryLanguage,
                'post_type' => $contentType,
                'content_type' => $contentType,
                // Runner must not shrink count below the article_ref list (skip route instead).
                '_planning_exact_count' => '1',
            ],
        ];
    }

    /**
     * Live snapshot of the existing article used for one batch (also stored for audit).
     *
     * @return array{url: string, title: string, focus_keyword: string, word_count: int, headings: list<string>, seo_score: int|null}
     */
    public function existingSnapshot(?SeoArticle $article, ?string $focusKeyword, ?string $permalink, ?int $seoScore): array
    {
        $body = $article instanceof SeoArticle ? (string) ($article->body ?? '') : '';

        return [
            'url' => trim((string) $permalink),
            'title' => $article instanceof SeoArticle ? trim((string) ($article->title ?? '')) : '',
            'focus_keyword' => trim((string) $focusKeyword),
            'word_count' => $this->wordCount($body),
            'headings' => $this->headings($body),
            'seo_score' => $seoScore,
        ];
    }

    /**
     * @return list<string>
     */
    private function header(string $domain, string $primaryLanguage, string $contentType, bool $isProduct): array
    {
        $lines = [
            'Primary language (write ALL keyword, suggested_title and description values in this language): '.$primaryLanguage,
            'Domain: '.($domain !== '' ? $domain : '(unknown)'),
            'Direction: '.self::DIRECTION,
            'Content type: '.$contentType,
            'Post type target: '.$contentType,
            'Mode: REWRITE EXISTING ARTICLES — rebuild the content direction of each existing published '
                .($isProduct ? 'product page' : 'article').' listed below. Each result re-plans that SAME page (same article, same URL); never propose a separate new page.',
            'Return JSON only — see OUTPUT CONTRACT at the end of this brief.',
            'For each page you may propose a new focus keyword, a new suggested_title and a new Content Brief. You are NOT bound by the old title, structure, headings or outdated content.',
            'keyword = the single focus keyword the rewritten page should target (short concrete phrase).',
            $isProduct
                ? 'suggested_title = the new product / product-page title (commercial), not a blog headline.'
                : 'suggested_title = the new article title.',
            $isProduct
                ? 'description = PRODUCT CONTENT BRIEF for the rewritten product page (what it should cover and how it should be positioned) — not a full outline, not the SEO Audit reason.'
                : 'description = Content Brief for the rewritten article (search intent, target reader, angle and the main points it must cover) — not a full outline, not the SEO Audit reason.',
            'SEO Audit improvement reasons describe problems of the CURRENT page. Use them as evidence only; never copy them into description.',
            'suggestion_reason = short user-facing why the new direction is better (gap/signal). Keep distinct from description. No chain-of-thought.',
            'Do not invent ranking/volume data. Do not fabricate prices, SKU, specifications or other factual product data.',
        ];

        if ($isProduct) {
            $lines[] = 'product_type = concise product type/category description for planning (loai_san_pham). Do not invent WordPress taxonomy IDs.';
            $lines[] = 'gallery_description = concise gallery/image direction without fabricating factual product attributes.';
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $entry
     * @return list<string>
     */
    private function articleBlock(string $ref, ?SeoProjectTask $task, ?SeoArticle $article, array $item, array $entry): array
    {
        $snapshot = $this->existingSnapshot(
            $article,
            isset($entry['focus_keyword']) ? (string) $entry['focus_keyword'] : null,
            isset($entry['permalink']) ? (string) $entry['permalink'] : null,
            isset($entry['seo_score']) && $entry['seo_score'] !== null ? (int) $entry['seo_score'] : null,
        );
        $postType = SeoProjectTask::normalizePostType($task?->post_type ?? ($item['post_type'] ?? null));

        $lines = [
            '- article_ref='.$ref.' · post_type='.($postType !== '' ? $postType : 'post'),
            '  Existing article data:',
        ];
        if ($snapshot['url'] !== '') {
            $lines[] = '  - URL: '.$snapshot['url'];
        }
        $lines[] = '  - Current title: '.($snapshot['title'] !== '' ? $snapshot['title'] : '(empty)');
        if ($snapshot['focus_keyword'] !== '') {
            $lines[] = '  - Current focus keyword: '.$snapshot['focus_keyword'];
        }
        $lines[] = '  - Approx. word count: '.$snapshot['word_count'];
        if ($snapshot['headings'] !== []) {
            $lines[] = '  - Current headings: '.implode(' | ', $snapshot['headings']);
        }

        $audit = is_array($item['audit'] ?? null) ? $item['audit'] : [];
        $labels = array_values(array_filter(array_map(
            static fn (mixed $v): string => trim((string) $v),
            is_array($audit['labels'] ?? null) && $audit['labels'] !== [] ? $audit['labels'] : ($audit['codes'] ?? []),
        )));
        $lines[] = '  SEO Audit improvement reasons (diagnostics only — not the Content Brief):';
        if ($labels === []) {
            $lines[] = '  - (no specific audit issue recorded)';
        }
        foreach (array_slice($labels, 0, self::MAX_REASONS) as $label) {
            $lines[] = '  - '.$label;
        }
        if ($snapshot['seo_score'] !== null) {
            $lines[] = '  - SEO score: '.$snapshot['seo_score'];
        }

        return $lines;
    }

    private function wordCount(string $html): int
    {
        $text = trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($text === '') {
            return 0;
        }
        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? count($parts) : 0;
    }

    /**
     * @return list<string>
     */
    private function headings(string $html): array
    {
        if ($html === '' || preg_match_all('/<h([23])\b[^>]*>(.*?)<\/h\1>/isu', $html, $m, PREG_SET_ORDER) === false) {
            return [];
        }
        $out = [];
        foreach ($m as $row) {
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $row[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > self::MAX_HEADING_CHARS) {
                $text = mb_substr($text, 0, self::MAX_HEADING_CHARS - 1).'…';
            }
            $out[] = 'H'.$row[1].' '.$text;
            if (count($out) >= self::MAX_HEADINGS) {
                break;
            }
        }

        return $out;
    }
}
