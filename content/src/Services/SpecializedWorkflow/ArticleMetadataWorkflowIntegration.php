<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;

final class ArticleMetadataWorkflowIntegration
{
    public function __construct(
        private readonly SpecializedWorkflowFeatureFlags $flags,
        private readonly SeoCreateArticleSettingsService $settings,
        private readonly PromptHookBindingRunner $hooks,
        private readonly PromptTestPublishService $publisher,
    ) {}

    /** @param array<string, mixed> $variables @param array<string, mixed> $features */
    public function suggestTitle(array $variables, array $features): ?string
    {
        if (! $this->flags->metadataEnabled() || ! (bool) ($features['title']['requested'] ?? false)) {
            return null;
        }

        return $this->execute(
            $this->settings->getArticleTitleSuggestionPromptId(),
            'article.title_suggestion',
            $variables,
        );
    }

    /** @param array<string, mixed> $variables @param array<string, mixed> $features @return array<string, mixed> */
    public function applyMetaDescription(SeoArticle $article, array $variables, array $features): array
    {
        if (! $this->flags->metadataEnabled() || ! (bool) ($features['meta_description']['requested'] ?? false)) {
            return ['status' => 'not_requested'];
        }

        $fresh = $article->fresh() ?? $article;
        $variables['post_title'] = (string) ($fresh->title ?? $variables['post_title'] ?? '');
        $variables['post_content'] = (string) ($fresh->body ?? '');
        $variables['input'] = trim(strip_tags($variables['post_content']));

        try {
            $value = $this->execute(
                $this->settings->getArticleMetaDescriptionSuggestionPromptId(),
                'article.meta_description_suggestion',
                $variables,
            );
            if ($value === null || $value === '') {
                return ['status' => 'empty'];
            }
            // No allow-update marker: existing metadata remains protected.
            $this->publisher->persistSuggestedMetaDescription($fresh, $value, $variables);

            return ['status' => 'applied'];
        } catch (\Throwable $exception) {
            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }

    /** @param array<string, mixed> $variables */
    private function execute(?int $promptId, string $expectedHook, array $variables): ?string
    {
        if ($promptId === null || $promptId <= 0) {
            return null;
        }
        $prompt = SeoPrompt::query()->find($promptId);
        if (! $prompt instanceof SeoPrompt || trim((string) $prompt->hook_key) !== $expectedHook) {
            return null;
        }
        $result = $this->hooks->execute($prompt, $variables, [
            'article_id' => isset($variables['article_id']) ? (int) $variables['article_id'] : null,
            'site_id' => isset($variables['site_id']) ? (int) $variables['site_id'] : null,
        ]);

        return trim((string) ($result['output'] ?? $result['raw'] ?? '')) ?: null;
    }
}
