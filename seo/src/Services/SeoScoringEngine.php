<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Services;

use Omnichannel\Addons\Seo\Enums\SeoLinkMapType;
use Omnichannel\Addons\SearchFoundation\Support\KeywordPhraseMatcher;
use Omnichannel\Addons\Seo\Support\SeoLinkMapLinkTypeClassifier;
use Omnichannel\Addons\Seo\Support\ArticleHtmlStructure;
use Omnichannel\Addons\Seo\Support\FaqHeadingMatcher;
use Omnichannel\Addons\Seo\Support\SeoReasonPresentation;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry;
use Illuminate\Support\Str;

final class SeoScoringEngine
{
    /**
     * @param  list<array{question?: string, answer?: string}>  $faqsMeta
     * @param  array{seo_title?: string, meta_description?: string, slug?: string, domain?: string, article_length_target?: int, featured_snippet_thresholds?: array<string, int>}  $context
     * @return list<string>
     */
    public function analyzeViolations(
        string $htmlContent,
        string $targetKeyword = '',
        array $faqsMeta = [],
        array $context = [],
    ): array {
        $keyword = $this->normalizeFocusKeyword($targetKeyword);

        if ($keyword === '') {
            return [SeoScoringRulesRegistry::KEY_MISSING_FOCUS_KEYWORD];
        }

        $seoTitle = trim((string) ($context['seo_title'] ?? ''));
        $metaDescription = trim((string) ($context['meta_description'] ?? ''));
        $slug = trim((string) ($context['slug'] ?? ''));
        $domain = trim((string) ($context['domain'] ?? ''));
        $lengthTarget = max(1, (int) ($context['article_length_target'] ?? 2000));

        $violations = [];

        if ($this->countH2Tags($htmlContent) < 2) {
            $violations[] = SeoScoringRulesRegistry::KEY_H2_MISSING;
        }

        if ($this->countWords($htmlContent) < $lengthTarget) {
            $violations[] = SeoScoringRulesRegistry::KEY_CONTENT_LENGTH_LOW;
        }

        foreach ($this->resolveImageRatioViolations($htmlContent) as $key) {
            $violations[] = $key;
        }

        if (! $this->hasWikiTrustExternalLink($htmlContent, $domain)) {
            $violations[] = SeoScoringRulesRegistry::KEY_WIKI_TRUST_MISSING;
        }

        if (! $this->hasFaqData($faqsMeta, $htmlContent, $context['faq_catch_keywords'] ?? [])) {
            $violations[] = SeoScoringRulesRegistry::KEY_FAQ_MISSING;
        }

        foreach ($this->resolveKeywordViolations($htmlContent, $keyword, $seoTitle, $metaDescription, $slug) as $key) {
            $violations[] = $key;
        }

        $snippetViolation = $this->resolveFeaturedSnippetViolation($htmlContent);
        if ($snippetViolation !== null) {
            $violations[] = $snippetViolation;
        }

        return array_values(array_filter(
            SeoScoringRulesRegistry::sanitizeViolations($violations),
            static fn (string $key): bool => SeoScoringRulesRegistry::isRuleEnabled($key),
        ));
    }

    /**
     * @return list<string>
     */
    private function resolveImageRatioViolations(string $html): array
    {
        $result = $this->calculateTextToImageMetrics($html);
        $violations = [];

        $missing = max(0, (int) ($result['missing_image_count'] ?? 0));
        $validCount = max(0, (int) ($result['current_image_count'] ?? 0));
        $wordCount = max(0, (int) ($result['current_word_count'] ?? 0));

        $ratioKey = match (true) {
            $wordCount >= 10 && $validCount === 0 && $missing > 0 => SeoScoringRulesRegistry::KEY_IMAGE_RATIO_MISSING,
            $missing >= 3 => SeoScoringRulesRegistry::KEY_IMAGE_RATIO_POOR,
            $missing >= 2 => SeoScoringRulesRegistry::KEY_IMAGE_RATIO_LOW,
            $missing === 1 => SeoScoringRulesRegistry::KEY_IMAGE_RATIO_SUBOPTIMAL,
            default => null,
        };

        if ($ratioKey !== null) {
            $violations[] = $ratioKey;
        }

        if ($result['missing_alt'] > 0) {
            $violations[] = SeoScoringRulesRegistry::KEY_IMAGE_ALT_MISSING;
        }

        return $violations;
    }

    /**
     * @return array{
     *   base_score: int,
     *   missing_alt: int,
     *   current_image_count: int,
     *   recommended_image_count: int,
     *   missing_image_count: int,
     *   current_word_count: int,
     *   target_words_per_image: int
     * }
     */
    private function calculateTextToImageMetrics(string $htmlContent): array
    {
        $metrics = SeoReasonPresentation::imageRatioMetrics($htmlContent);

        return [
            'base_score' => (int) $metrics['base_score'],
            'missing_alt' => (int) $metrics['missing_alt'],
            'current_image_count' => (int) $metrics['current_image_count'],
            'recommended_image_count' => (int) $metrics['recommended_image_count'],
            'missing_image_count' => (int) $metrics['missing_image_count'],
            'current_word_count' => (int) $metrics['current_word_count'],
            'target_words_per_image' => (int) $metrics['target_words_per_image'],
        ];
    }

    /**
     * @return list<string>
     */
    private function resolveKeywordViolations(
        string $html,
        string $keyword,
        string $seoTitle,
        string $metaDescription,
        string $slug,
    ): array {
        $violations = [];

        if (! KeywordPhraseMatcher::contains($seoTitle, $keyword)) {
            $violations[] = SeoScoringRulesRegistry::KEY_KEYWORD_MISSING_IN_TITLE;
        }

        // Keyword always lowercased before meta compare (matcher also normalizes).
        $keywordForMeta = mb_strtolower(trim($keyword), 'UTF-8');
        if (! KeywordPhraseMatcher::contains($metaDescription, $keywordForMeta)) {
            $violations[] = SeoScoringRulesRegistry::KEY_KEYWORD_MISSING_IN_META;
        }

        if (! $this->slugContainsFocusKeyword($slug, $keyword)) {
            $violations[] = SeoScoringRulesRegistry::KEY_KEYWORD_MISSING_IN_SLUG;
        }

        if (! KeywordPhraseMatcher::contains($this->sliceFirstWords($html, 100), $keyword)) {
            $violations[] = SeoScoringRulesRegistry::KEY_KEYWORD_MISSING_IN_INTRO;
        }

        return $violations;
    }

    private function resolveFeaturedSnippetViolation(string $content): ?string
    {
        return preg_match('/<table\b/i', $content) === 1
            ? null
            : SeoScoringRulesRegistry::KEY_FEATURED_SNIPPET_MISSING;
    }

    /**
     * @param  list<array{question?: string, answer?: string}>  $faqsMeta
     */
    private function hasFaqData(array $faqsMeta, string $html = '', array $faqCatchKeywords = []): bool
    {
        foreach ($faqsMeta as $item) {
            if (! is_array($item)) {
                continue;
            }

            $question = trim((string) ($item['question'] ?? ''));
            $answer = trim((string) ($item['answer'] ?? ''));

            if ($question !== '' && $answer !== '') {
                return true;
            }
        }

        $html = trim($html);
        if ($html === '') {
            return false;
        }

        $matcher = new FaqHeadingMatcher($faqCatchKeywords !== [] ? $faqCatchKeywords : [
            'FAQ', 'Câu hỏi thường gặp', 'Frequently Asked Questions',
        ]);

        return ArticleHtmlStructure::countFaqPairs($html, $matcher) >= ArticleHtmlStructure::MIN_FAQ_PAIRS;
    }

    private function hasWikiTrustExternalLink(string $html, string $domain): bool
    {
        $pattern = '/<a\b[^>]*\bhref\s*=\s*(["\'])([^"\']+)\1/iu';
        if (preg_match_all($pattern, $html, $matches) === false) {
            return false;
        }

        foreach ($matches[2] as $href) {
            $href = trim(html_entity_decode((string) $href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($href === '' || str_starts_with($href, '#') || $this->isSpecialSchemeLink($href)) {
                continue;
            }

            if ($this->isInternalLink($href, $domain)) {
                continue;
            }

            if (SeoLinkMapLinkTypeClassifier::forUnresolvedUrl($href) === SeoLinkMapType::WikiTrust) {
                return true;
            }
        }

        return false;
    }

    private function isInternalLink(string $href, string $domain): bool
    {
        if (str_starts_with($href, '/')) {
            return true;
        }

        if (str_starts_with($href, '//')) {
            $href = 'https:'.$href;
        }

        $host = parse_url($href, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return false;
        }

        $host = SeoLinkMapLinkTypeClassifier::normalizeDomainHost($host);
        $normalizedDomain = SeoLinkMapLinkTypeClassifier::normalizeDomainHost($domain);

        return $host !== '' && $normalizedDomain !== '' && $host === $normalizedDomain;
    }

    private function isSpecialSchemeLink(string $href): bool
    {
        $lower = strtolower($href);

        if (str_starts_with($lower, 'javascript:')) {
            return true;
        }

        $scheme = parse_url($href, PHP_URL_SCHEME);
        if (! is_string($scheme) || $scheme === '') {
            return false;
        }

        return in_array(strtolower($scheme), [
            'tel', 'mailto', 'sms', 'fax', 'callto', 'geo', 'skype', 'whatsapp', 'viber', 'data', 'cid',
        ], true);
    }

    private function countH2Tags(string $html): int
    {
        if (trim($html) === '') {
            return 0;
        }

        if (preg_match_all('/<h2\b[^>]*>/iu', $html, $matches) === false) {
            return 0;
        }

        return count($matches[0] ?? []);
    }

    private function countWords(string $html): int
    {
        return count(ArticleHtmlStructure::words($html));
    }

    private function sliceFirstWords(string $html, int $wordLimit): string
    {
        return implode(' ', array_slice(ArticleHtmlStructure::words($html), 0, max(1, $wordLimit)));
    }

    private function slugContainsFocusKeyword(string $slug, string $focusKeyword): bool
    {
        $keywordSlug = Str::slug($this->normalizeFocusKeyword($focusKeyword));
        $articleSlug = Str::slug(trim($slug));

        if ($keywordSlug === '' || $articleSlug === '') {
            return false;
        }

        return str_contains($articleSlug, $keywordSlug);
    }

    private function normalizeFocusKeyword(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }

        if (str_contains($raw, ',')) {
            $parts = array_map(static fn (string $part): string => trim($part), explode(',', $raw));

            return $parts[0] ?? '';
        }

        return $raw;
    }
}
