<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Http\Controllers;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditorLinksPayloadService;
use Omnichannel\Addons\Content\Services\ArticleEditorSeoPayloadService;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagConfirmGate;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagDiscoveryService;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagFeedbackGate;
use Omnichannel\Addons\Content\Services\InternalLink\SemanticTag\SemanticTagTargetService;
use Omnichannel\Addons\ContentProjects\Services\ProductContextResolver;
use Omnichannel\Addons\Media\Services\ArticleEditorMediaAiService;
use Omnichannel\Addons\Media\Services\ArticleEditorSupplementalImagesService;
use Omnichannel\Addons\Content\Services\ArticleFaqEditorService;
use Omnichannel\Addons\Content\Services\ArticleFaqExtractDebugService;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Media\Services\ArticlePostImagesService;
use Omnichannel\Addons\AiPrompt\Services\PromptLoaiSanPhamOptionsService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptSettingsService;
use Omnichannel\Addons\WordPress\Services\WordPressArticleContentService;
use Omnichannel\Addons\WordPress\Services\WordPressMediaCapabilityResolver;
use Omnichannel\Addons\Content\Support\ArticlePostTypeResolver;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Seo\Support\SeoScoringRulesRegistry;
use App\Http\Controllers\Controller;
use App\Services\SeoEngineService;
use App\Support\RuntimeLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Phase 2 lazy bootstrap endpoints — everything the initial editor render no
 * longer embeds inline (SEO summary, images, FAQs, meta extras, links, scoring
 * settings, media picker config). Plain HTTP controller (not Livewire) so it can
 * be fetched independently of the editor's own request/response cycle.
 *
 * Routes: see Providers/SeoPanelProvider.php (`api/seo/articles/{article}/editor/*`).
 */
final class ArticleEditorLazyPayloadController extends Controller
{
    public function seoSummary(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        return response()->json([
            'success' => true,
            'data' => app(ArticleEditorSeoPayloadService::class)->forEditorSeoSummary($article),
        ]);
    }

    public function images(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        return response()->json([
            'success' => true,
            'data' => app(ArticlePostImagesService::class)->resolveForArticle($article),
        ]);
    }

    public function faqs(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $items = app(ArticleFaqEditorService::class)->payloadForArticle($article);
        $faqSnapshot = app(\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorFaqSnapshotService::class)
            ->build($article, auth()->user() instanceof \App\Models\User ? auth()->user() : null);

        return response()->json([
            'success' => true,
            'data' => [
                // Contract: never null — empty FAQ is valid empty state.
                'cached' => false,
                'cached_at' => null,
                'items' => $items,
                'count' => count($items),
                'faq_snapshot' => $faqSnapshot,
                'can_generate' => app(SeoCreateArticleSettingsService::class)->getRenewFaqPromptId() !== null,
                // Legacy keys for older clients.
                'faqs' => $items,
                'extract_debug' => app(ArticleFaqExtractDebugService::class)->get($article),
                'can_generate_faq' => app(SeoCreateArticleSettingsService::class)->getRenewFaqPromptId() !== null,
                'can_import_markdown_faq' => SeoAccessControl::canAccessManagerFeatures(),
            ],
            'message' => null,
        ]);
    }

    /**
     * Light FAQ count only — no FAQ rows (shortcode badge / summary).
     */
    public function faqsCount(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $count = (int) $article->faqs()->count();

        return response()->json([
            'success' => true,
            'data' => [
                'count' => $count,
                'faq_count' => $count,
                'can_generate' => app(SeoCreateArticleSettingsService::class)->getRenewFaqPromptId() !== null,
                'can_generate_faq' => app(SeoCreateArticleSettingsService::class)->getRenewFaqPromptId() !== null,
            ],
        ]);
    }

    /**
     * Product gallery / category options / supplemental images — the parts of the
     * old eager `getEditorMetaPayload()` that only the Images/Product panels need.
     */
    public function meta(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $siteId = (int) $article->site_id;
        $supportsProductGallery = $this->supportsProductGallery($article);

        try {
            $productGallery = $supportsProductGallery
                ? app(ArticleMediaLocalService::class)->resolveProductAlbum($article)
                : [];
            $featuredImageUrl = $supportsProductGallery
                ? (string) ($productGallery[0]['url'] ?? '')
                : (string) (app(WordPressArticleContentService::class)->resolveFeaturedImageUrl($article) ?? '');

            $productCategoryOptions = $siteId > 0
                ? app(PromptLoaiSanPhamOptionsService::class)->productCategoryOptionsForSite($siteId)
                : [];

            $supplemental = app(ArticleEditorSupplementalImagesService::class)
                ->forArticle($article, $featuredImageUrl, $productGallery);

            // Suggested in the album image dialog; read only, never saved back to the article meta.
            $product = $supportsProductGallery ? app(ProductContextResolver::class)->forArticle($article) : [];
        } catch (\Throwable $exception) {
            RuntimeLogger::report($exception, [
                'action' => 'editor.meta',
                'article_id' => (int) $article->id,
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'supports_product_gallery' => $supportsProductGallery,
                    'product_category_options' => [],
                    'product_gallery' => [],
                    'supplemental_images' => [],
                    'warning' => 'Không tải đủ meta images — thử lại sau.',
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'supports_product_gallery' => $supportsProductGallery,
                'product_category_options' => collect($productCategoryOptions)
                    ->map(static fn (string $label, int $id): array => ['id' => $id, 'label' => $label])
                    ->values()
                    ->all(),
                'product_gallery' => collect($productGallery)
                    ->map(static fn (array $item): array => [
                        'url' => (string) ($item['url'] ?? ''),
                        'id' => max(0, (int) ($item['id'] ?? 0)),
                    ])
                    ->filter(static fn (array $item): bool => $item['url'] !== '')
                    ->values()
                    ->all(),
                'supplemental_images' => $supplemental,
                'product_context' => [
                    'product_type' => $product['product_type'] ?? '',
                    'description' => $product['description'] ?? '',
                ],
            ],
        ]);
    }

    public function links(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        return response()->json([
            'success' => true,
            'data' => app(ArticleEditorLinksPayloadService::class)->base($article),
        ]);
    }

    public function linksSuggestions(SeoArticle $article, Request $request): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $submitted = $this->submittedEditorContent($request);
        $mode = strtolower(trim((string) $request->input('mode', 'full')));
        $service = app(ArticleEditorLinksPayloadService::class);

        if ($mode === 'advanced' || $mode === 'fallback') {
            $existing = $request->input('existing_internal', []);
            if (! is_array($existing)) {
                $existing = [];
            }

            $cursor = $request->input('discovery_cursor', []);
            if (! is_array($cursor)) {
                $cursor = [];
            }

            return response()->json([
                'success' => true,
                'data' => $service->withFallbackOnly($article, $submitted, $existing, $cursor),
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $service->withSuggestions(
                $article,
                $submitted,
                ArticleEditorLinksPayloadService::normalizeScope((string) $request->input('scope', 'both')),
            ),
        ]);
    }

    /**
     * Task 2A: Semantic Tag discovery for the live editor content. Writes no business data.
     */
    public function semanticTagsDiscover(SeoArticle $article, Request $request): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        // Coverage-only refresh (panel restored from the session): no extraction, no Semantic call.
        $coverageIds = $request->input('coverage_keyword_ids');
        if (is_array($coverageIds)) {
            return response()->json(['success' => true, 'status' => 'ok', 'reason' => null, 'data' => [
                'coverage' => app(SemanticTagDiscoveryService::class)->coverageForKeywords($article, array_slice(array_values($coverageIds), 0, 1000)),
            ]]);
        }

        $result = app(SemanticTagDiscoveryService::class)->discover(
            $article,
            $this->submittedEditorContent($request) ?? (string) ($article->body ?? ''),
            $request->boolean('refresh'),
        );

        return response()->json(['success' => true, 'status' => $result['status'], 'reason' => $result['reason'] ?? null, 'data' => $result['data']]);
    }

    /**
     * Task 2A: target articles for one (user-edited) tag. Read-only.
     */
    public function semanticTagsTargets(SeoArticle $article, Request $request): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $tag = $request->input('tag', []);
        $existing = $request->input('existing_internal', []);
        $result = app(SemanticTagTargetService::class)->targets(
            $article,
            $this->submittedEditorContent($request) ?? (string) ($article->body ?? ''),
            is_array($tag) ? $tag : [],
            is_array($existing) ? array_values($existing) : [],
            $request->filled('limit') ? (int) $request->input('limit') : null,
        );

        return response()->json(['success' => true, 'status' => $result['status'], 'reason' => $result['reason'] ?? null, 'data' => $result['data']]);
    }

    /**
     * Task 2A: persist the tag after the link was SAVED (document_version acknowledged).
     */
    public function semanticTagsConfirm(SeoArticle $article, Request $request): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        [$status, $body] = app(SemanticTagConfirmGate::class)->confirm(
            $article,
            $request->only(['document_version', 'link', 'tag']),
            auth()->id() !== null ? (int) auth()->id() : null,
        );

        return response()->json(['success' => $status === 200] + ($status === 200 ? ['data' => $body] : $body), $status);
    }

    /**
     * Semantic Behavioral Learning V1: batched editor feedback (tag dismiss / custom tag / phrase edits /
     * saved link removal). Idempotent per batch_id; returns status "disabled" while collection is off.
     */
    public function semanticTagsFeedback(SeoArticle $article, Request $request): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        [$status, $body] = app(SemanticTagFeedbackGate::class)->record(
            $article,
            $request->only(['batch_id', 'attempt', 'events']),
            auth()->id() !== null ? (int) auth()->id() : null,
        );

        return response()->json(['success' => $status === 200] + $body, $status);
    }

    private function submittedEditorContent(Request $request): ?string
    {
        $content = $request->input('content');
        if (! is_string($content)) {
            return null;
        }

        $content = trim($content);

        return $content !== '' ? $content : null;
    }

    /**
     * Scoring rules / messages — heavy static registries kept out of the initial
     * bootstrap; loaded once alongside (or right after) the SEO summary fetch.
     */
    public function settings(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $promptSettings = app(SeoPromptSettingsService::class);

        return response()->json([
            'success' => true,
            'data' => [
                'seo_scoring_rules' => SeoScoringRulesRegistry::publicRulesForClient(),
                'seo_rule_messages' => SeoScoringRulesRegistry::messagesForLocale(),
                'seo_scoring_messages' => SeoEngineService::scoringMessagesForLocale(),
                'featured_snippet_thresholds' => $promptSettings->getFeaturedSnippetThresholds(),
                'article_length_product' => $promptSettings->resolveArticleLengthTarget('product'),
                'article_length_default' => $promptSettings->resolveArticleLengthTarget('article'),
                'can_generate_faq' => app(SeoCreateArticleSettingsService::class)->getRenewFaqPromptId() !== null,
            ],
        ]);
    }

    public function mediaPromptPreview(SeoArticle $article, Request $request): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $validated = $request->validate([
            'user_brief' => ['required', 'string', 'max:20000'],
            'selection_text' => ['nullable', 'string', 'max:20000'],
            'media_type' => ['nullable', 'string', 'in:image,video'],
            'target' => ['nullable', 'string', 'max:64'],
        ]);

        $userBrief = trim((string) $validated['user_brief']);
        $selectionText = trim((string) ($validated['selection_text'] ?? ''));
        $mediaType = strtolower(trim((string) ($validated['media_type'] ?? 'image')));
        $target = trim((string) ($validated['target'] ?? 'editor'));
        if ($target === '') {
            $target = 'editor';
        }

        $service = app(ArticleEditorMediaAiService::class);
        $payload = $mediaType === 'video'
            ? $service->previewRenderedVideoPrompt($article, $userBrief, $selectionText !== '' ? $selectionText : $userBrief)
            : $service->previewRenderedImagePrompt(
                $article,
                $userBrief,
                $target,
                0,
                '',
                $selectionText !== '' ? $selectionText : $userBrief,
            );

        $rendered = trim((string) ($payload['rendered'] ?? ''));
        $contextLength = mb_strlen($userBrief);
        $renderedLength = mb_strlen($rendered);
        $promptId = (int) ($payload['prompt_id'] ?? 0);

        if ($rendered === '' || $promptId <= 0) {
            return response()->json([
                'success' => false,
                'message' => (string) ($payload['error'] ?? 'Không thể tạo prompt hoàn chỉnh.'),
                'data' => $payload,
            ], 422);
        }

        if ($rendered === $userBrief || ($contextLength > 0 && $renderedLength <= $contextLength)) {
            return response()->json([
                'success' => false,
                'message' => 'Prompt đã merge không hợp lệ — thiếu template Settings.',
                'data' => $payload,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
        ]);
    }

    public function mediaPickerConfig(SeoArticle $article): JsonResponse
    {
        abort_unless(SeoAccessControl::canAccessArticle($article), 403);

        $article->loadMissing('site');
        $capability = app(WordPressMediaCapabilityResolver::class)->forSite($article->site);

        return response()->json([
            'success' => true,
            'data' => [
                'articleId' => (int) $article->id,
                'siteId' => (int) $article->site_id,
                'endpoint' => route('seo.articles.media-picker', ['article' => $article->id]),
                // BC alias — site-level WP media library, NOT article wp_post_id.
                'wordPressLinked' => $capability['available'],
                'wordpress_media_available' => $capability['available'],
                'wordpress_media_unavailable_reason' => $capability['reason'],
            ],
        ]);
    }

    private function supportsProductGallery(SeoArticle $article): bool
    {
        return ArticlePostTypeResolver::isProduct($article)
            && ! ArticlePostTypeResolver::isTerm($article)
            && ! app(WordPressArticleContentService::class)->isTaxonomyRecord($article);
    }
}
