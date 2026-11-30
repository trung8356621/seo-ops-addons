<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\ArticleFeaturedSnippetGeneratorService;

final class ArticleFeaturedSnippetWorkflowIntegration
{
    private const MARKER = 'data-omi-featured-snippet="phase2"';

    public function __construct(
        private readonly SpecializedWorkflowFeatureFlags $flags,
        private readonly ArticleFeaturedSnippetGeneratorService $generator,
        private readonly ArticleContentFaqService $content,
    ) {}

    /** @param array<string, mixed> $features @return array<string, mixed> */
    public function apply(SeoArticle $article, array $features): array
    {
        if (! $this->flags->featuredSnippetEnabled()
            || ! (bool) ($features['featured_snippet']['requested'] ?? false)
        ) {
            return ['status' => 'not_requested'];
        }

        $article = $article->fresh() ?? $article;
        $body = (string) ($article->body ?? '');
        if (str_contains($body, self::MARKER)) {
            return ['status' => 'already_applied'];
        }

        try {
            $snippet = trim($this->generator->generate($article));
            if ($snippet === '') {
                return ['status' => 'empty'];
            }
            $wrapped = '<section '.self::MARKER.'>'.$snippet.'</section>';
            $slot = '<!-- omi:faq-slot -->';
            $nextBody = str_contains($body, $slot)
                ? str_replace($slot, $wrapped."\n".$slot, $body)
                : rtrim($body)."\n\n".$wrapped;
            $this->content->persistArticleBodyHtml($article, $nextBody);

            return ['status' => 'applied'];
        } catch (\Throwable $exception) {
            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }
}
