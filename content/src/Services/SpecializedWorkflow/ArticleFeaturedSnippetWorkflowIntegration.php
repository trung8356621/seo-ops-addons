<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\ArticleFeaturedSnippetGeneratorService;
use Omnichannel\Addons\Content\Support\FeaturedSnippetBodyPlacement;

final class ArticleFeaturedSnippetWorkflowIntegration
{
    public const MARKER = FeaturedSnippetBodyPlacement::MARKER;

    public function __construct(
        private readonly SpecializedWorkflowFeatureFlags $flags,
        private readonly ArticleFeaturedSnippetGeneratorService $generator,
        private readonly ArticleContentFaqService $content,
    ) {}

    /** Whether the internal Generator runs this step for the given request map. */
    public function isRequested(array $features): bool
    {
        return $this->flags->featuredSnippetEnabled()
            && (bool) ($features['featured_snippet']['requested'] ?? false);
    }

    /** @param array<string, mixed> $features @return array<string, mixed> */
    public function apply(SeoArticle $article, array $features): array
    {
        if (! $this->isRequested($features)) {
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

            return $this->applySnippetHtml($article, $snippet);
        } catch (\Throwable $exception) {
            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }

    /**
     * Persist an already generated snippet (editor HTML) exactly like {@see apply()} does after its
     * AI call. Idempotent: a body that already carries the phase2 marker is left untouched.
     *
     * @return array{status: string}
     */
    public function applySnippetHtml(SeoArticle $article, string $snippetHtml): array
    {
        $snippetHtml = trim($snippetHtml);
        if ($snippetHtml === '') {
            return ['status' => 'empty'];
        }
        $article = $article->fresh() ?? $article;
        $body = (string) ($article->body ?? '');
        if (str_contains($body, self::MARKER)) {
            return ['status' => 'already_applied'];
        }

        $this->content->persistArticleBodyHtml($article, self::insertIntoBody($body, $snippetHtml));

        return ['status' => 'applied'];
    }

    /** Pure body assembly shared by persist and transient (compile-time) previews. */
    public static function insertIntoBody(string $body, string $snippetHtml): string
    {
        // Canonical position: before the FAQ section (both FAQ markers), else before the conclusion,
        // else at the end. Idempotent on the phase2 marker.
        return FeaturedSnippetBodyPlacement::insert($body, $snippetHtml);
    }
}
