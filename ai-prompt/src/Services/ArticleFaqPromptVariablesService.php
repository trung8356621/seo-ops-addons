<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptSettingsService;
use Omnichannel\Addons\Content\Support\ArticlePostTypeResolver;
use Omnichannel\Addons\AiPrompt\Support\FaqPromptSource;
use Illuminate\Support\Str;

/**
 * Biến prompt FAQ: input = tiêu đề bài, site_short_description = mô tả bài, tone = site.
 */
final class ArticleFaqPromptVariablesService
{
    public function __construct(
        private readonly SiteDomainPromptContextService $sitePromptContext,
        private readonly SeoPromptSettingsService $promptSettings,
    ) {
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    public function buildForArticle(SeoArticle $article, array $extra = []): array
    {
        $article->loadMissing(['site', 'articleMetas', 'faqs']);

        $postTitle = trim((string) ($article->title ?? ''));
        $bodyPlain = trim(strip_tags((string) ($article->body ?? '')));
        $postType = ArticlePostTypeResolver::resolve($article);
        $promptVars = $this->promptSettings->promptVariables($postType);

        $variables = array_merge(
            [
                'input' => $postTitle,
                'post_title' => $postTitle,
                'post_content' => Str::limit($bodyPlain, 8000),
                'site_domain' => trim((string) ($article->site?->domain ?? '')),
                'site_short_description' => $this->resolveArticleDescription($article),
            ],
            $promptVars,
            $this->sitePromptContext->promptVariablesForSite($article->site),
            $extra,
        );

        // Mô tả bài viết (không dùng mô tả ngắn domain từ promptVariablesForSite).
        $variables['site_short_description'] = $this->resolveArticleDescription($article);
        $variables['input'] = $postTitle;
        $variables['tone'] = $this->sitePromptContext->resolveToneForSite(
            $article->site,
            $promptVars['tone'] ?? '',
        );

        return $variables;
    }

    /**
     * Canonical variables of the FAQ prompt (article.faq.generate) for every FAQ entrypoint: internal
     * Generator, External Agent (transient Article) and Editor Generate / Renew.
     *
     * Sources, in order of authority:
     *  - body: $context['body'] (Editor HTML / transient body after the Featured Snippet) else the Article body;
     *  - title; main keyword = seo_focus_keyword, else $context['keyword'];
     *  - site context from the domain prompt context (domain, company, website type, site description);
     *  - tone: $context['tone'] (item run), else the owning Content Project Task's resolved tone, else
     *    the Settings tone;
     *  - language of the article / site.
     * The Meta Description is never used. Target audience is only set when the system holds it
     * ($context['target_audience']); nothing is inferred.
     *
     * @param  array{body?: string, tone?: string, keyword?: string, target_audience?: string, existing_faqs?: string, mode?: string, faq_question?: string, faq_answer?: string}  $context
     * @return array<string, mixed>
     */
    public function buildForFaqGeneration(SeoArticle $article, array $context = []): array
    {
        $article->loadMissing(['site', 'articleMetas']);

        $postType = ArticlePostTypeResolver::resolve($article);
        $promptVars = $this->promptSettings->promptVariables($postType);
        $site = $this->sitePromptContext->promptVariablesForSite($article->site);

        $title = trim((string) ($article->title ?? ''));
        $keyword = trim((string) ($article->articleMetas->firstWhere('meta_key', 'seo_focus_keyword')?->meta_value ?? ''));
        if ($keyword === '') {
            $keyword = trim((string) ($context['keyword'] ?? ''));
        }
        $bodyHtml = trim((string) ($context['body'] ?? ''));
        if ($bodyHtml === '') {
            $bodyHtml = (string) ($article->body ?? '');
        }
        $bodyText = FaqPromptSource::bodyText($bodyHtml);
        $mode = ($context['mode'] ?? '') === FaqPromptSource::MODE_RENEW ? FaqPromptSource::MODE_RENEW : FaqPromptSource::MODE_GENERATE;
        $audience = trim((string) ($context['target_audience'] ?? ''));
        $tone = $this->effectiveFaqTone($article, (string) ($context['tone'] ?? ''), (string) ($promptVars['tone'] ?? ''));

        $variables = array_merge($promptVars, $site, [
            'post_title' => $title,
            'post_content' => $bodyText,
            'focus_keyword' => $keyword,
            'target_audience' => $audience,
            'tone' => $tone,
            'faq_mode' => $mode,
            'faq_question' => trim((string) ($context['faq_question'] ?? '')),
            'faq_answer' => trim((string) ($context['faq_answer'] ?? '')),
            'existing_faqs' => trim((string) ($context['existing_faqs'] ?? '')),
            'language' => app(PromptLanguageVariableService::class)->resolve($article->site, (string) ($article->language ?? '')),
        ]);
        if ($article->getKey() !== null) {
            $variables['article_id'] = (int) $article->getKey();
        }
        $variables['input'] = FaqPromptSource::build([
            'mode' => $mode,
            'title' => $title,
            'keyword' => $keyword,
            'site_domain' => (string) ($site['site_domain'] ?? ''),
            'company' => (string) ($site['site_company_short_identity'] ?? ''),
            'website_type' => (string) ($site['site_website_type'] ?? ''),
            'site_description' => (string) ($site['site_short_description'] ?? ''),
            'target_audience' => $audience,
            'existing_faqs' => $variables['existing_faqs'],
            'faq_question' => $variables['faq_question'],
            'faq_answer' => $variables['faq_answer'],
            'body_text' => $bodyText,
        ]);

        return $variables;
    }

    private function effectiveFaqTone(SeoArticle $article, string $itemTone, string $settingsTone): string
    {
        $tone = trim($itemTone);
        if ($tone === '' && $article->getKey() !== null && class_exists(\Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::class)) {
            try {
                $tone = trim((string) \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()
                    ->where('article_id', (int) $article->getKey())
                    ->whereNotNull('resolved_tone')
                    ->orderByDesc('id')
                    ->value('resolved_tone'));
            } catch (\Throwable) {
                $tone = '';
            }
        }
        if ($tone === '') {
            $tone = $settingsTone;
        }

        return $this->sitePromptContext->resolveToneForSite($article->site, $tone);
    }

    /**
     * Internal FAQ Generate Compact Input (ArticleFaqGeneratorService::generate / generatePreview, the
     * internal Writing workflow): title + description (Meta Description, fallback Excerpt) + language,
     * plus the effective tone the shared prompt references. No body, site context, keyword or existing
     * FAQs. Native / External Agent and Renew keep {@see buildForFaqGeneration()}.
     *
     * @return array{input: string, post_title: string, article_description: string, language: string, tone: string, faq_mode: string, article_id?: int}
     */
    public function buildForInternalFaqGenerate(SeoArticle $article, string $itemTone = ''): array
    {
        $article->loadMissing(['site', 'articleMetas']);

        $title = trim((string) ($article->title ?? ''));
        $description = FaqPromptSource::description($this->resolveArticleDescription($article));
        $settingsTone = (string) ($this->promptSettings->promptVariables(ArticlePostTypeResolver::resolve($article))['tone'] ?? '');

        $variables = [
            'input' => FaqPromptSource::buildCompact($title, $description),
            'post_title' => $title,
            'article_description' => $description,
            'language' => app(PromptLanguageVariableService::class)->resolve($article->site, (string) ($article->language ?? '')),
            'tone' => $this->effectiveFaqTone($article, $itemTone, $settingsTone),
            'faq_mode' => FaqPromptSource::MODE_GENERATE,
        ];
        if ($article->getKey() !== null) {
            $variables['article_id'] = (int) $article->getKey();
        }

        return $variables + app(BusinessFacts\BusinessFactVersions::class)->promptVariables($article->site);
    }

    private function resolveArticleDescription(SeoArticle $article): string
    {
        $article->loadMissing('articleMetas');

        foreach (['meta_description', 'seo_meta_description', '_yoast_wpseo_metadesc', 'rank_math_description'] as $key) {
            $value = trim((string) ($article->articleMetas->firstWhere('meta_key', $key)?->meta_value ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return trim((string) ($article->excerpt ?? ''));
    }
}
