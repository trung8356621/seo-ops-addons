<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;

final class ArticleFaqWorkflowIntegration
{
    public function __construct(
        private readonly SpecializedWorkflowFeatureFlags $flags,
        private readonly ArticleFaqGeneratorService $generator,
        private readonly ArticleContentFaqService $contentFaq,
    ) {}

    /** @param array<string, mixed> $features @return array<string, mixed> */
    public function apply(SeoArticle $article, array $features): array
    {
        if (! $this->flags->faqEnabled()) {
            return ['status' => 'legacy'];
        }

        $article = $article->fresh() ?? $article;
        $body = (string) ($article->body ?? '');
        $hasFaqData = $article->faqs()->exists();
        $requested = (bool) ($features['faq']['requested'] ?? false);

        if ($hasFaqData) {
            $materialized = $this->contentFaq->materializePlannedFaqSlot($body);
            if ($materialized !== $body) {
                $this->contentFaq->persistArticleBodyHtml($article, $materialized);
            }

            return ['status' => 'materialized_existing'];
        }
        if (! $requested) {
            $clean = $this->contentFaq->removePlannedFaqSlot($body);
            if ($clean !== trim($body)) {
                $this->contentFaq->persistArticleBodyHtml($article, $clean);
            }

            return ['status' => 'not_requested'];
        }

        try {
            $result = $this->generator->generate($article, $body);

            return (int) ($result['faq_count'] ?? 0) > 0
                ? ['status' => 'generated', 'faq_count' => (int) $result['faq_count']]
                : ['status' => 'empty'];
        } catch (\Throwable $exception) {
            $clean = $this->contentFaq->removePlannedFaqSlot($body);
            if ($clean !== trim($body)) {
                $this->contentFaq->persistArticleBodyHtml($article, $clean);
            }

            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }
}
