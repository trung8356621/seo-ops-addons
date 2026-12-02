<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\ArticleFaqGeneratorService;

final class ArticleFaqWorkflowIntegration
{
    /** Phase 2 FAQ disabled: legacy behaviour, nothing happens. */
    public const DECISION_LEGACY = 'legacy';

    /** Article already holds FAQ data: only the planned slot is materialized (no AI call). */
    public const DECISION_MATERIALIZE_EXISTING = 'materialize_existing';

    /** FAQ not requested by the workflow: the planned slot is removed. */
    public const DECISION_NOT_REQUESTED = 'not_requested';

    /** FAQ requested and no FAQ data yet: article.faq.generate runs. */
    public const DECISION_GENERATE = 'generate';

    public function __construct(
        private readonly SpecializedWorkflowFeatureFlags $flags,
        private readonly ArticleFaqGeneratorService $generator,
        private readonly ArticleContentFaqService $contentFaq,
    ) {}

    /**
     * The branch {@see apply()} takes for this Article + request map. Shared with External Agent so
     * both sides agree on whether the FAQ AI step is required.
     *
     * @param  array<string, mixed>  $features
     */
    public function decide(SeoArticle $article, array $features): string
    {
        if (! $this->flags->faqEnabled()) {
            return self::DECISION_LEGACY;
        }
        if ($article->exists && $article->faqs()->exists()) {
            return self::DECISION_MATERIALIZE_EXISTING;
        }

        $requested = (bool) ($features['faq']['requested'] ?? false);
        if (! $requested) {
            return self::DECISION_NOT_REQUESTED;
        }

        return self::DECISION_GENERATE;
    }

    /**
     * FAQ prompt context of an item run (tone, keyword) taken from the Writing variables, so the FAQ
     * step uses the item's effective tone like External Agent does.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, string>
     */
    public static function promptContextFromVariables(array $variables): array
    {
        $context = [];
        $tone = trim((string) (is_scalar($variables['tone'] ?? null) ? $variables['tone'] : ''));
        if ($tone !== '') {
            $context['tone'] = $tone;
        }
        foreach (['focus_keyword', 'keyword'] as $key) {
            $value = trim((string) (is_scalar($variables[$key] ?? null) ? $variables[$key] : ''));
            if ($value !== '') {
                $context['keyword'] = $value;
                break;
            }
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $features
     * @param  array<string, string>  $promptContext  promptContextFromVariables()
     * @return array<string, mixed>
     */
    public function apply(SeoArticle $article, array $features, array $promptContext = []): array
    {
        $article = $article->fresh() ?? $article;
        $decision = $this->decide($article, $features);
        if ($decision !== self::DECISION_GENERATE) {
            return $this->applyWithoutGeneration($article, $decision);
        }

        $body = (string) ($article->body ?? '');
        try {
            $result = $this->generator->generate($article, $body, promptContext: $promptContext);

            return (int) ($result['faq_count'] ?? 0) > 0
                ? ['status' => 'generated', 'faq_count' => (int) $result['faq_count']]
                : ['status' => 'empty'];
        } catch (\Throwable $exception) {
            $this->removeSlot($article, $body);

            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }

    /**
     * Branches that never call AI (legacy / materialize_existing / not_requested).
     *
     * @return array<string, mixed>
     */
    public function applyWithoutGeneration(SeoArticle $article, string $decision): array
    {
        $article = $article->fresh() ?? $article;
        $body = (string) ($article->body ?? '');

        if ($decision === self::DECISION_LEGACY) {
            return ['status' => 'legacy'];
        }
        if ($decision === self::DECISION_MATERIALIZE_EXISTING) {
            $materialized = $this->contentFaq->materializePlannedFaqSlot($body);
            if ($materialized !== $body) {
                $this->contentFaq->persistArticleBodyHtml($article, $materialized);
            }

            return ['status' => 'materialized_existing'];
        }

        $this->removeSlot($article);

        return ['status' => 'not_requested'];
    }

    /**
     * Apply an FAQ result produced outside SEO-OPS (External Agent) through the same persistence as
     * the generate branch. $faqs = normalized items (empty list = valid but empty result); $failure =
     * the agent reported the step as failed. Both empty and failed remove the planned slot, exactly
     * like the internal empty/failed outcomes.
     *
     * @param  list<array<string, mixed>>  $faqs
     * @return array<string, mixed>
     */
    public function applyExternalResult(SeoArticle $article, array $faqs, ?string $failure = null): array
    {
        $article = $article->fresh() ?? $article;
        if ($failure !== null) {
            $this->removeSlot($article);

            return ['status' => 'failed', 'message' => $failure];
        }
        if ($faqs === []) {
            $this->removeSlot($article);

            return ['status' => 'empty'];
        }

        $result = $this->generator->applyGeneratedFaqs($article, $faqs, (string) ($article->body ?? ''));

        return ['status' => 'generated', 'faq_count' => (int) ($result['faq_count'] ?? count($faqs))];
    }

    private function removeSlot(SeoArticle $article, ?string $body = null): void
    {
        $body ??= (string) ($article->body ?? '');
        $clean = $this->contentFaq->removePlannedFaqSlot($body);
        if ($clean !== trim($body)) {
            $this->contentFaq->persistArticleBodyHtml($article, $clean);
        }
    }
}
