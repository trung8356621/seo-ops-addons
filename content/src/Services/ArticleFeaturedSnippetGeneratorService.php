<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services;


use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptSettingsService;
use Omnichannel\Addons\AiPrompt\Services\PromptResultLinkService;
use Omnichannel\Addons\AiPrompt\Models\PromptResult;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\Content\Support\ArticlePostTypeResolver;
use Illuminate\Support\Str;

/**
 * Sinh Featured Snippet bằng prompt cấu hình tại SEO → Tùy chỉnh → Quy trình.
 * Biến {{input}} = từ khóa chính của bài.
 *
 * Markdown → editor HTML uses the canonical import path
 * ({@see ArticleContentFaqService::prepareEditorHtmlFromAiOutput}) so fenced
 * ## H2 + Markdown tables become real headings/tables for Insert-as-new-section.
 * Does not use {@see ArticleMarkdownToHtmlService::toFeaturedSnippetEditorHtml}
 * (heading downgrade is for inline-only insert).
 */
final class ArticleFeaturedSnippetGeneratorService
{
    public const EXECUTION_BOUNDS_KEY = 'article.featured_snippet.generate';

    public function __construct(
        private readonly SeoCreateArticleSettingsService $workflowSettings,
        private readonly SeoPromptSettingsService $promptSettings,
        private readonly SeoAnalyzerService $seoAnalyzer,
        private readonly PromptRunnerService $promptRunner,
        private readonly ArticleContentFaqService $contentFaq,
        private readonly SiteDomainPromptContextService $sitePromptContext,
        private readonly PromptResultLinkService $promptResultLinks,
    ) {}

    public function generate(SeoArticle $article): string
    {
        $prompt = $this->resolvePrompt();
        $variables = $this->buildPromptVariables($article);
        // Interactive editor call: bounded wall clock / per-attempt timeout / attempts (same bounds as
        // the article.featured_snippet.generate hook). Bounds only — the Settings-bound prompt's own
        // hook key, output budget and validation are unchanged.
        $variables['_execution_bounds_key'] = self::EXECUTION_BOUNDS_KEY;

        try {
            $result = $this->promptRunner->run($prompt, $variables);
        } catch (PromptRunException $exception) {
            $this->linkFailedPromptResult($article, $prompt, $exception);

            throw new \InvalidArgumentException($exception->userMessage(), 0, $exception);
        }

        $this->linkPromptResultToArticle($article, $prompt, $result);

        $output = trim((string) ($result->output_text ?? ''));
        if ($output === '') {
            throw new \InvalidArgumentException(
                'AI không trả về nội dung Featured Snippet. Kết quả prompt đã lưu — xem tại trang Prompts của bài.',
            );
        }

        return $this->convertOutputToEditorHtml($output);
    }

    /**
     * The Settings-bound Featured Snippet prompt (same resolver as {@see generate()}).
     */
    public function resolvePromptForCompile(): SeoPrompt
    {
        return $this->resolvePrompt();
    }

    /**
     * Prompt variables exactly as {@see generate()} sends them. Reads only attributes/relations of the
     * given model, so a transient (unsaved) Article works too. Throws when no focus keyword resolves.
     *
     * @return array<string, mixed>
     */
    public function buildPromptVariables(SeoArticle $article): array
    {
        $article->loadMissing(['site']);

        $focusKeyword = trim($this->seoAnalyzer->resolveFocusKeywordForArticle($article) ?? '');
        if ($focusKeyword === '') {
            throw new \InvalidArgumentException(
                __('seo-content-ai::filament.article_edit.featured_snippet_generate_no_keyword'),
            );
        }

        $postType = ArticlePostTypeResolver::resolve($article);
        $promptVars = $this->promptSettings->promptVariables($postType);
        $bodyPlain = trim(strip_tags((string) ($article->body ?? '')));

        $variables = array_merge(
            [
                'input' => $focusKeyword,
                'focus_keyword' => $focusKeyword,
                'post_title' => trim((string) ($article->title ?? '')),
                'post_content' => Str::limit($bodyPlain, 8000),
                'site_domain' => trim((string) ($article->site?->domain ?? '')),
            ],
            $promptVars,
            $this->sitePromptContext->promptVariablesForSite($article->site),
            $this->sitePromptContext->featuredSnippetVariables(),
        );
        $variables['tone'] = $this->sitePromptContext->resolveToneForSite(
            $article->site,
            $promptVars['tone'] ?? '',
        );

        return $variables;
    }

    /**
     * Canonical Markdown/HTML → editor HTML for Featured Snippet preview + Insert.
     * Preserves H2 (section heading) and Markdown tables. Unwraps outer fences.
     */
    public function convertOutputToEditorHtml(string $output): string
    {
        $prepared = $this->contentFaq->prepareEditorHtmlFromAiOutput($output);
        $html = trim((string) ($prepared['html'] ?? ''));
        if ($html === '') {
            throw new \InvalidArgumentException(
                'Không chuyển được kết quả Featured Snippet sang HTML cho editor.',
            );
        }

        return $html;
    }

    private function resolvePrompt(): SeoPrompt
    {
        $promptId = $this->workflowSettings->getFeaturedSnippetPromptId();
        if ($promptId === null) {
            throw new \InvalidArgumentException(
                __('seo-content-ai::filament.article_edit.featured_snippet_generate_no_prompt'),
            );
        }

        $prompt = SeoPrompt::query()->find($promptId);
        if ($prompt === null) {
            throw new \InvalidArgumentException(
                'Prompt Featured Snippet không tồn tại hoặc đã tắt.',
            );
        }

        return $prompt;
    }

    private function linkFailedPromptResult(SeoArticle $article, SeoPrompt $prompt, PromptRunException $exception): void
    {
        $resultId = (int) ($exception->context['prompt_result_id'] ?? 0);
        if ($resultId <= 0) {
            return;
        }
        $result = PromptResult::query()->find($resultId);
        if ($result instanceof PromptResult) {
            $this->linkPromptResultToArticle($article, $prompt, $result);
        }
    }

    private function linkPromptResultToArticle(SeoArticle $article, SeoPrompt $prompt, PromptResult $result): void
    {
        $resultId = (int) $result->getKey();
        if ($resultId <= 0) {
            return;
        }

        $this->promptResultLinks->linkPromptResult(
            promptResultId: $resultId,
            articleId: (int) $article->id,
            source: 'article_featured_snippet_generate',
            workflowStepTitle: 'Generate Featured Snippet (AI)',
            meta: [
                'prompt_id' => (int) $prompt->id,
                'prompt_name' => (string) ($prompt->name ?? ''),
                'status' => (string) ($result->status ?? ''),
            ],
        );
    }
}
