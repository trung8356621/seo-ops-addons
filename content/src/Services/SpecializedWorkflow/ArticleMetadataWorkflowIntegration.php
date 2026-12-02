<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\SpecializedWorkflow;

use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookBindingRunner;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOwnership;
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
        // Protected existing Meta Description: the result could never be stored, so no inference.
        if ($this->decideMetaDescription($fresh, $features, $variables) === MetaDescriptionOwnership::DECISION_PROTECTED_EXISTING) {
            return ['status' => MetaDescriptionOwnership::STATUS_PROTECTED];
        }
        $variables = $this->metaDescriptionVariables($fresh, $variables);

        try {
            $value = $this->execute(
                $this->settings->getArticleMetaDescriptionSuggestionPromptId(),
                'article.meta_description_suggestion',
                $variables,
            );
            if ($value === null || $value === '') {
                return ['status' => 'empty'];
            }

            return $this->persistMetaDescription($fresh, $value, $variables);
        } catch (\Throwable $exception) {
            return ['status' => 'failed', 'message' => $exception->getMessage()];
        }
    }

    /**
     * Meta Description decision for this Article + request map (shared by the internal Generator and
     * External Agent): generate / not_requested / protected_existing / prompt_not_bound.
     *
     * @param  array<string, mixed>  $features
     * @param  array<string, mixed>  $variables
     */
    public function decideMetaDescription(?SeoArticle $article, array $features, array $variables = []): string
    {
        $requested = (bool) ($features['meta_description']['requested'] ?? false);
        if (! $this->flags->metadataEnabled() || ! $requested) {
            return MetaDescriptionOwnership::DECISION_NOT_REQUESTED;
        }

        return MetaDescriptionOwnership::decide(
            true,
            true,
            $article instanceof SeoArticle ? $this->publisher->currentMetaDescription($article) : '',
            $this->publisher->allowsArticleMetadataUpdate($variables),
            $this->resolveMetaDescriptionPrompt() instanceof SeoPrompt,
        );
    }

    /**
     * Stamp Writing variables with the Meta Description owner from the real workflow request map
     * (variables['specialized_features']) and the Article state BEFORE Writing persists.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function stampWritingOwnership(array $variables, ?SeoArticle $article): array
    {
        $features = is_array($variables['specialized_features'] ?? null) ? $variables['specialized_features'] : [];

        return MetaDescriptionOwnership::stamp($variables, $this->decideMetaDescription($article, $features, $variables));
    }

    /** Whether the internal Generator runs the meta description step for this request map. */
    public function isMetaDescriptionRequested(array $features): bool
    {
        return $this->flags->metadataEnabled() && (bool) ($features['meta_description']['requested'] ?? false);
    }

    /**
     * The Settings-bound meta description prompt, only when it really is bound to the expected hook
     * (same guard as {@see execute()}: otherwise the internal step is a silent no-op).
     */
    public function resolveMetaDescriptionPrompt(): ?SeoPrompt
    {
        return $this->resolvePrompt(
            $this->settings->getArticleMetaDescriptionSuggestionPromptId(),
            'article.meta_description_suggestion',
        );
    }

    /**
     * Variables exactly as {@see applyMetaDescription()} passes them to the hook runner. Reads only
     * attributes, so a transient (unsaved) Article works too.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    public function metaDescriptionVariables(SeoArticle $fresh, array $variables): array
    {
        $variables['post_title'] = (string) ($fresh->title ?? $variables['post_title'] ?? '');
        $variables['post_content'] = (string) ($fresh->body ?? '');
        $variables['input'] = trim(strip_tags($variables['post_content']));

        return $variables;
    }

    /**
     * Persist an already produced meta description like the AI branch does. No allow-update marker:
     * an existing (non-empty) meta description stays protected, so a replay is a no-op. The status
     * reflects what was persisted: "applied" only when written, "protected" when the guard kept it.
     *
     * @param  array<string, mixed>  $variables
     * @return array{status: string}
     */
    public function persistMetaDescription(SeoArticle $article, string $value, array $variables = []): array
    {
        $value = trim($value);
        if ($value === '') {
            return ['status' => 'empty'];
        }
        $written = $this->publisher->persistSuggestedMetaDescription($article, $value, $variables);

        return ['status' => MetaDescriptionOwnership::persistStatus($written)];
    }

    private function resolvePrompt(?int $promptId, string $expectedHook): ?SeoPrompt
    {
        if ($promptId === null || $promptId <= 0) {
            return null;
        }
        $prompt = SeoPrompt::query()->find($promptId);
        if (! $prompt instanceof SeoPrompt || trim((string) $prompt->hook_key) !== $expectedHook) {
            return null;
        }

        return $prompt;
    }

    /** @param array<string, mixed> $variables */
    private function execute(?int $promptId, string $expectedHook, array $variables): ?string
    {
        $prompt = $this->resolvePrompt($promptId, $expectedHook);
        if (! $prompt instanceof SeoPrompt) {
            return null;
        }
        $result = $this->hooks->execute($prompt, $variables, [
            'article_id' => isset($variables['article_id']) ? (int) $variables['article_id'] : null,
            'site_id' => isset($variables['site_id']) ? (int) $variables['site_id'] : null,
        ]);

        return trim((string) ($result['output'] ?? $result['raw'] ?? '')) ?: null;
    }
}
