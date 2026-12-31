<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;


use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;
use Omnichannel\Addons\Agent\Automation\Data\ActionContext;
use Omnichannel\Addons\Agent\Automation\Data\ActionResult;
use Omnichannel\Addons\Agent\Automation\Migration\AutomationMigrationFlags;
use Omnichannel\Addons\Agent\Automation\Migration\AutomationMigrationWriteException;
use Omnichannel\Addons\Agent\Automation\Migration\ProjectArticleContentCallerBridge;
use Omnichannel\Addons\Agent\Automation\Migration\ProjectArticleSeoMetaCallerBridge;
use Omnichannel\Addons\Agent\Automation\Runtime\ActionRunner;
use Omnichannel\Addons\Agent\Automation\Support\ArticleContentConflictGuard;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\AiGeneratedContentNormalizer;
use Omnichannel\Addons\Content\Services\ArticleContentFaqService;
use Omnichannel\Addons\Content\Services\ArticleCtaPlaceholderService;
use Omnichannel\Addons\Content\Services\ArticleEditorPersistService;
use Omnichannel\Addons\Content\Services\ArticleEditorReadinessService;
use Omnichannel\Addons\Content\Services\ArticleLastSavedTimestampService;
use Omnichannel\Addons\Content\Services\ArticleMarkdownToHtmlService;
use Omnichannel\Addons\Content\Services\LanguageRepair\ArticleLanguageIssueScanService;
use Omnichannel\Addons\Content\Services\SeoFaqPersistenceService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordFocusAttach;
use Omnichannel\Addons\Content\Support\MarkdownOutlineParser;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\RewriteArticleOwnershipPolicy;
use Omnichannel\Addons\SearchFoundation\Support\MarkdownSemanticKeywordsParser;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService;
use Illuminate\Support\Str;
use Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract;
use Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOwnership;
use Omnichannel\Addons\Media\Services\ArticlePostImagesService;
use Omnichannel\Addons\Media\Services\InlineArticleImagePreservationService;
use Omnichannel\Addons\AiPrompt\Contracts\ArticleBodyPublishPort;

final class PromptTestPublishService implements ArticleBodyPublishPort
{
    public const VAR_PROTECT_METADATA = '_protect_article_metadata';

    public const VAR_ALLOW_METADATA_UPDATE = '_allow_article_metadata_update';

    /**
     * @internal Testing only — intercept guarded body write (final bridges cannot be mocked).
     *
     * @var null|callable(array<string, mixed>, array<string, mixed>, callable(): array<string, mixed>, callable(): ActionResult, ?string): mixed
     */
    private $bodyWriteInterceptor = null;

    /**
     * @internal Testing only — intercept guarded SEO meta write.
     *
     * @var null|callable(array<string, mixed>, array<string, mixed>, callable(): array<string, mixed>, callable(): ActionResult, ?string): mixed
     */
    private $seoMetaWriteInterceptor = null;

    public function __construct(
        private readonly MarkdownOutlineParser $outlineParser,
        private readonly MarkdownSemanticKeywordsParser $keywordsParser,
        private readonly ArticleMarkdownToHtmlService $markdownHtml,
        private readonly ProjectArticleContentCallerBridge $contentBridge,
        private readonly ProjectArticleSeoMetaCallerBridge $seoMetaBridge,
        private readonly ActionRunner $actionRunner,
        private readonly AutomationMigrationFlags $migrationFlags,
        private readonly ArticleContentConflictGuard $contentConflictGuard,
    ) {}

    /**
     * @internal Testing only.
     *
     * @param  null|callable(array<string, mixed>, array<string, mixed>, callable(): array<string, mixed>, callable(): ActionResult, ?string): mixed  $interceptor
     */
    public function interceptBodyWriteForTests(?callable $interceptor): void
    {
        $this->bodyWriteInterceptor = $interceptor;
    }

    /** @internal Testing only. */
    public function interceptSeoMetaWriteForTests(?callable $interceptor): void
    {
        $this->seoMetaWriteInterceptor = $interceptor;
    }

    /**
     * @param  array<string, string>  $variables
     * @return array{success: bool, message: string}
     */
    public function publishSkeleton(SeoArticle $article, string $aiOutput, array $variables = []): array
    {
        $markdown = trim($aiOutput);
        if ($markdown === '') {
            return ['success' => false, 'message' => 'Kết quả AI trống.'];
        }

        $this->persistOutlineAndKeywords($article, $markdown);
        $this->syncFocusKeyword($article, $variables, $markdown);

        return [
            'success' => true,
            'message' => 'Đã lưu sườn bài (dàn ý + từ khóa ngữ nghĩa) vào meta bài viết #'.$article->id.'.',
        ];
    }

    /**
     * Side-effect-free twin of {@see prepareArticleContent()} for dry-runs and prompt compile
     * (External Agent result_write validation, prompt.step_input). Same parser / CTA replacement /
     * normalizer / canonicalize / content-loss guard, but never registers blank CTA types on the Site.
     *
     * @return array{markdown: string, html: string, content_hash: string, faqs: list<array<string, mixed>>, meta_description: ?string, h1_title: string, image_preservation: array<string, mixed>}
     */
    public function previewArticleContent(SeoArticle $article, string $aiOutput): array
    {
        return $this->prepareArticleContent($article, $aiOutput, false);
    }

    /**
     * Pure preview of the Article fields {@see publishArticle()} would commit for this output: body HTML,
     * title (same title-protection rules), focus keyword phrase and the meta description candidate.
     * Used to build transient compile contexts (External Agent specialized steps). No writes.
     *
     * @param  array<string, mixed>  $variables
     * @return array{html: string, title: string, focus_keyword: string, meta_description: ?string}
     */
    public function previewPublishedArticle(SeoArticle $article, string $aiOutput, array $variables = []): array
    {
        $prepared = $this->previewArticleContent($article, $aiOutput);
        $bodyOnly = ArticleWritingContract::isBodyOnly($variables);
        $title = $this->resolvePublishTitle($article, $variables, $prepared['markdown'], $bodyOnly ? '' : $prepared['h1_title']);
        $phrase = trim((string) ($variables['focus_keyword'] ?? ''));
        if ($phrase === '') {
            $phrase = trim((string) ($variables['post_title'] ?? ''));
        }

        return [
            'html' => $prepared['html'],
            'title' => $title,
            'focus_keyword' => $phrase,
            'meta_description' => $bodyOnly ? null : MetaDescriptionOwnership::writingCandidate($prepared['meta_description'], $variables),
        ];
    }

    /**
     * Canonical markdown → HTML pipeline shared by publish + persist verification.
     *
     * @return array{
     *     markdown: string,
     *     html: string,
     *     content_hash: string,
     *     faqs: list<array<string, mixed>>,
     *     meta_description: ?string,
     *     h1_title: string,
     *     image_preservation: array<string, mixed>
     * }
     */
    public function prepareArticleContent(SeoArticle $article, string $aiOutput, bool $registerBlankCtaTypes = true): array
    {
        $markdown = trim($aiOutput);
        if ($markdown === '') {
            throw new \InvalidArgumentException('Kết quả AI trống.');
        }

        $import = app(ArticleContentFaqService::class)->convertMarkdownToBodyHtml($markdown);
        $cta = app(ArticleCtaPlaceholderService::class)->applyForPublish(
            (int) $article->site_id > 0 ? (int) $article->site_id : null,
            $import['html'],
            [],
            $registerBlankCtaTypes,
        );
        $html = app(AiGeneratedContentNormalizer::class)->normalizeHtml($cta['html']);
        // Hash + write must use the same representation articles.body stores
        // (stripTransientEditorMarkup / CTA blank unwrap). Writer re-runs this
        // canonicalize idempotently.
        $html = app(ArticleEditorPersistService::class)->canonicalizeBodyForPersist($html);
        $imagePreservation = app(InlineArticleImagePreservationService::class)->restore(
            (string) ($article->body ?? ''),
            $html,
        );
        // Restored original markup (e.g. WordPress `<img ... />`) is not yet in the stored
        // representation. Re-canonicalize (idempotent) so the expected hash equals the body
        // the writer persists after its own canonicalizeBodyForPersist().
        $html = app(ArticleEditorPersistService::class)->canonicalizeBodyForPersist($imagePreservation['html']);
        if ($imagePreservation['unmatched'] !== []) {
            \Illuminate\Support\Facades\Log::warning('writing.inline_images.unmatched', [
                'article_id' => (int) ($article->id ?? 0),
                'unmatched' => $imagePreservation['unmatched'],
            ]);
        }
        $faqs = [];

        $this->assertNoUnexpectedContentLoss($article, $markdown, $html, $faqs);

        return [
            'markdown' => $markdown,
            'html' => $html,
            'content_hash' => $this->contentConflictGuard->contentHash($html),
            'faqs' => $faqs,
            'meta_description' => isset($import['meta_description'])
                ? (trim((string) $import['meta_description']) !== '' ? trim((string) $import['meta_description']) : null)
                : null,
            'h1_title' => trim((string) ($import['h1_title'] ?? '')),
            'image_preservation' => $imagePreservation,
        ];
    }

    /**
     * Guard against silent post-processing truncation (e.g. FAQ/HTML stripping eating body sections).
     *
     * @param  list<array<string, mixed>>  $faqs
     */
    private function assertNoUnexpectedContentLoss(
        SeoArticle $article,
        string $markdown,
        string $html,
        array $faqs,
    ): void {
        $sourceWords = $this->countWords($markdown);
        if ($sourceWords < 300) {
            return;
        }

        $bodyWords = $this->countWords(strip_tags($html));
        $faqWords = 0;
        foreach ($faqs as $faq) {
            if (! is_array($faq)) {
                continue;
            }
            $faqWords += $this->countWords((string) ($faq['question'] ?? '').' '.(string) ($faq['answer'] ?? ''));
        }

        $retainedWords = $bodyWords + $faqWords;
        $minExpected = (int) floor($sourceWords * 0.55);

        if ($retainedWords >= $minExpected) {
            return;
        }

        \Illuminate\Support\Facades\Log::warning('writing.trace.content_loss_detected', [
            'article_id' => (int) ($article->id ?? 0),
            'source_words' => $sourceWords,
            'body_words' => $bodyWords,
            'faq_words' => $faqWords,
            'retained_words' => $retainedWords,
            'min_expected_words' => $minExpected,
            'faq_count' => count($faqs),
        ]);

        throw new \InvalidArgumentException(sprintf(
            'Nội dung sau xử lý bị thiếu hụt bất thường (%d/%d từ, giữ lại %d%%).',
            $retainedWords,
            $sourceWords,
            (int) round(($retainedWords / max(1, $sourceWords)) * 100),
        ));
    }

    private function countWords(string $text): int
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($plain === '') {
            return 0;
        }

        $parts = preg_split('/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? count($parts) : 0;
    }

    public function contentHash(string $body): string
    {
        return $this->contentConflictGuard->contentHash($body);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array{
     *     success: bool,
     *     message: string,
     *     expected_content_hash?: string,
     *     persisted_content_hash?: string,
     *     body_length?: int,
     *     conflict?: bool,
     *     ancillary_status?: string,
     *     ancillary_failures?: list<string>
     * }
     */
    public function publishArticle(SeoArticle $article, string $aiOutput, array $variables = []): array
    {
        $markdown = trim($aiOutput);
        if ($markdown === '') {
            return ['success' => false, 'message' => 'Kết quả AI trống.'];
        }

        try {
            $prepared = $this->prepareArticleContent($article, $markdown);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }

        // PURE resolution only — no FAQ/keyword/meta/title-protection mutations before body commit.
        $html = $prepared['html'];
        $faqs = $prepared['faqs'];
        $intendedHash = $prepared['content_hash'];
        $bodyOnly = ArticleWritingContract::isBodyOnly($variables);
        $h1Title = $bodyOnly ? '' : $prepared['h1_title'];
        $title = $this->resolvePublishTitle($article, $variables, $prepared['markdown'], $h1Title);
        $slug = $this->resolveSlugForPublish($article, $variables, $title);

        // Rewrite keeps the original owner; Create / Improve keep the actor as owner.
        $update = RewriteArticleOwnershipPolicy::withOwner([
            'title' => $title,
            'body' => $html,
        ], (int) $article->id, auth()->id() !== null ? (int) auth()->id() : null);
        if ($slug !== null) {
            $update['slug'] = $slug;
        }

        $articleId = (int) $article->id;
        $siteId = (int) ($article->site_id ?? 0);
        $baselineHash = $this->contentConflictGuard->contentHash((string) ($article->body ?? ''));
        $expectedUpdatedAt = $article->updated_at?->toIso8601String();
        $correlationId = Str::uuid()->toString();

        $contentInput = [
            'article_id' => $articleId,
            'content' => $html,
            'title' => $title,
            'expected_content_hash' => $baselineHash,
            'expected_updated_at' => $expectedUpdatedAt,
        ];
        if ($slug !== null) {
            $contentInput['slug'] = $slug;
        }

        $articleState = [
            'article_id' => $articleId,
            'status' => (string) ($article->status ?? 'draft'),
            'body' => (string) ($article->body ?? ''),
            'title' => (string) ($article->title ?? ''),
            'updated_at' => $expectedUpdatedAt,
        ];

        try {
            $runBodyWrite = $this->bodyWriteInterceptor
                ?? fn (
                    array $input,
                    array $state,
                    callable $legacyWrite,
                    callable $actionWrite,
                    ?string $correlationId = null,
                ): mixed => $this->contentBridge->run(
                    input: $input,
                    articleState: $state,
                    legacyWrite: $legacyWrite,
                    actionWrite: $actionWrite,
                    correlationId: $correlationId,
                );

            $runBodyWrite(
                $contentInput,
                $articleState,
                function () use ($article, $update, $html, $title, $baselineHash): array {
                    $currentHash = $this->contentConflictGuard->contentHash((string) ($article->body ?? ''));
                    $currentTitle = trim((string) ($article->title ?? ''));
                    $noop = $currentHash === $this->contentConflictGuard->contentHash($html)
                        && trim($title) === $currentTitle
                        && ! array_key_exists('slug', $update);

                    if (! $noop) {
                        $docWriter = app(\Omnichannel\Addons\Content\Services\ArticleEditor\Document\ArticleEditorDocumentWriter::class);
                        $docWriter->invalidateForLegacyBodyWrite($article, 'prompt_test_publish_legacy');
                        if ($docWriter->columnsReady($article) && $article->isDirty('editor_document_status')) {
                            $update['editor_document_status'] = $article->editor_document_status;
                        }
                        $article->update($update);
                    }

                    $fresh = $article->fresh() ?? $article;

                    return [
                        'article_id' => (int) $fresh->id,
                        'status' => (string) ($fresh->status ?? 'draft'),
                        'noop' => $noop,
                        'changed_fields' => $noop ? [] : array_values(array_filter([
                            $currentHash !== $this->contentConflictGuard->contentHash($html) ? 'content' : null,
                            trim($title) !== $currentTitle ? 'title' : null,
                            array_key_exists('slug', $update) ? 'slug' : null,
                        ])),
                        'content_hash' => $this->contentConflictGuard->contentHash((string) ($fresh->body ?? $html)),
                        'updated_at' => $fresh->updated_at?->toIso8601String(),
                        'expected_content_hash' => $baselineHash,
                    ];
                },
                fn (): ActionResult => $this->actionRunner->run(
                    'article.content.update',
                    ActionContext::fromArray([
                        'origin' => AutomationMigrationFlags::AI_ARTICLE_CONTENT_ORIGIN,
                        'actor_id' => auth()->id() !== null ? (int) auth()->id() : null,
                        'site_id' => $siteId > 0 ? $siteId : null,
                        'correlation_id' => $correlationId,
                    ]),
                    $contentInput,
                ),
                $correlationId,
            );
        } catch (AutomationMigrationWriteException $exception) {
            $message = $exception->getMessage();
            $isConflict = str_contains(strtolower($message), 'conflict')
                || str_contains($message, 'conflict_content_hash')
                || str_contains($message, 'conflict_updated_at')
                || str_contains(strtolower($message), 'hash mismatch')
                || str_contains(strtolower($message), 'refusing silent overwrite');

            // Guaranteed: ZERO ancillary AI mutations when guarded body write fails/stales.
            return [
                'success' => false,
                'message' => $message,
                'expected_content_hash' => $intendedHash,
                'persisted_content_hash' => $this->contentConflictGuard->contentHash((string) ($article->fresh()?->body ?? $article->body ?? '')),
                'body_length' => strlen((string) ($article->fresh()?->body ?? $article->body ?? '')),
                'conflict' => $isConflict,
                'ancillary_status' => 'skipped',
            ];
        }

        $fresh = $article->fresh() ?? $article;
        $persistedBody = (string) ($fresh->body ?? '');
        $persistedHash = $this->contentConflictGuard->contentHash($persistedBody);
        if ($persistedHash !== $intendedHash) {
            return [
                'success' => false,
                'message' => 'Article body hash mismatch after publish.',
                'expected_content_hash' => $intendedHash,
                'persisted_content_hash' => $persistedHash,
                'body_length' => strlen($persistedBody),
                'ancillary_status' => 'skipped',
            ];
        }

        // Body commit verified — retain original inline images the regeneration could not place
        // (article media library, for manual insertion). Never blocks the verified body write.
        $this->retainUnmatchedInlineImages($fresh, $prepared['image_preservation'] ?? [], $persistedBody);

        // Body commit verified — only now commit ancillary AI state.
        $ancillary = $this->commitAncillaryAfterBodyVerified(
            $fresh,
            $prepared['markdown'],
            $faqs,
            // Specialized Meta ownership: Writing's "Meta description:" line is never persisted, even
            // when the model outputs it against the compiled instruction.
            $bodyOnly ? null : MetaDescriptionOwnership::writingCandidate($prepared['meta_description'], $variables),
            $variables,
            $title,
            $html,
            $baselineHash,
            $persistedHash,
        );

        return [
            'success' => true,
            'message' => sprintf(
                'Đã lưu nội dung bài «%s» vào editor (chỉ Laravel, không đồng bộ WordPress).',
                $title,
            ),
            'expected_content_hash' => $intendedHash,
            'persisted_content_hash' => $persistedHash,
            'body_length' => strlen($persistedBody),
            'ancillary_status' => $ancillary['status'],
            'ancillary_failures' => $ancillary['failures'],
        ];
    }

    /**
     * @param  array<string, mixed>  $imagePreservation
     */
    private function retainUnmatchedInlineImages(SeoArticle $article, array $imagePreservation, string $persistedBody): void
    {
        $unmatched = is_array($imagePreservation['unmatched'] ?? null) ? $imagePreservation['unmatched'] : [];
        try {
            $retention = app(\Omnichannel\Addons\Media\Services\RewriteUnmatchedImageRetentionService::class)
                ->retain($article, $unmatched, $persistedBody);
            if ($unmatched !== [] || $retention['released'] > 0) {
                \Illuminate\Support\Facades\Log::info('writing.inline_images.retained', [
                    'article_id' => (int) $article->id,
                    'matched' => count((array) ($imagePreservation['matched'] ?? [])),
                    'unmatched' => count($unmatched),
                ] + $retention);
            }
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('writing.inline_images.retain_failed', [
                'article_id' => (int) $article->id,
                'unmatched' => count($unmatched),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Post-body ancillary order (explicit):
     * 1 focus keyword
     * 2 FAQ
     * 3 meta description
     * 4 generated title protection
     * 5 media sync from HTML
     * 6 SEO analysis
     * 7 local-edit-pending marker
     * 8 editor readiness (local only — no WP HTTP)
     * 9 AI saved timestamp
     *
     * @param  list<array<string, mixed>>  $faqs
     * @param  array<string, mixed>  $variables
     * @return array{status: string, failures: list<string>}
     */
    private function commitAncillaryAfterBodyVerified(
        SeoArticle $article,
        string $markdown,
        array $faqs,
        ?string $metaDescription,
        array $variables,
        string $title,
        string $html,
        string $baselineHash,
        string $persistedHash,
    ): array {
        $failures = [];

        $failures = array_merge($failures, $this->safeAncillary('language_issue_scan', function () use ($article, $html, $variables): void {
            app(ArticleLanguageIssueScanService::class)->scan($article->fresh() ?? $article, $html, $variables);
        }));

        $failures = array_merge($failures, $this->safeAncillary('focus_keyword', function () use ($article, $variables, $markdown): void {
            $this->syncFocusKeyword($article, $variables, $markdown);
        }));

        // FAQ is an independent feature — Writing persistence must never auto-extract,
        // create, overwrite, or delete article FAQs.

        $failures = array_merge($failures, $this->safeAncillary('meta_description', function () use ($article, $metaDescription, $variables): void {
            $this->persistMetaDescription($article, $metaDescription, $variables);
        }));

        $failures = array_merge($failures, $this->safeAncillary('title_protection', function () use ($variables, $title): void {
            $this->persistGeneratedTitleProtection($variables, $title);
        }));

        $wroteViaAction = $this->migrationFlags
            ->mode(AutomationMigrationFlags::PROJECT_ARTICLE_CONTENT_UPDATE)
            ->writesViaAction();

        if (! $wroteViaAction) {
            $failures = array_merge($failures, $this->safeAncillary('media_images', function () use ($article, $html): void {
                app(ArticlePostImagesService::class)->syncFromHtml($article->fresh() ?? $article, $html);
            }));
            $failures = array_merge($failures, $this->safeAncillary('seo_analysis', function () use ($article): void {
                app(SeoAnalyzerService::class)->analyze($article->fresh() ?? $article);
            }));
            $failures = array_merge($failures, $this->safeAncillary('local_edit_pending', function () use ($article): void {
                app(ArticleWordPressSyncFlagService::class)->markLocalEditPending($article->fresh() ?? $article);
            }));
        }

        $failures = array_merge($failures, $this->safeAncillary('editor_readiness', function () use ($article): void {
            app(ArticleEditorReadinessService::class)->syncWpPostContentFromBody($article->fresh() ?? $article);
        }));

        if ($persistedHash !== $baselineHash) {
            $failures = array_merge($failures, $this->safeAncillary('ai_saved_timestamp', function () use ($article): void {
                app(ArticleLastSavedTimestampService::class)->touchAiContent($article->fresh() ?? $article);
            }));
        }

        if ($failures !== []) {
            \Illuminate\Support\Facades\Log::warning('writing.trace.ancillary_partial', [
                'article_id' => (int) $article->getKey(),
                'ancillary_status' => 'partial',
                'ancillary_failures' => $failures,
                'expected_content_hash' => $persistedHash,
                'persisted_content_hash' => $persistedHash,
            ]);
        }

        return [
            'status' => $failures === [] ? 'applied' : 'partial',
            'failures' => $failures,
        ];
    }

    /**
     * @param  callable(): void  $callback
     * @return list<string>
     */
    private function safeAncillary(string $name, callable $callback): array
    {
        try {
            $callback();

            return [];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('writing.trace.ancillary_failure', [
                'operation' => $name,
                'message' => $e->getMessage(),
            ]);

            return [$name.': '.$e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return bool true only when the value was written (false: empty value or protected existing meta)
     */
    private function persistMetaDescription(SeoArticle $article, ?string $metaDescription, array $variables = []): bool
    {
        $metaDescription = trim((string) $metaDescription);
        if ($metaDescription === '') {
            return false;
        }

        $articleId = (int) $article->id;
        $siteId = (int) ($article->site_id ?? 0);
        $correlationId = Str::uuid()->toString();

        $currentMeta = '';
        foreach (['seo_meta_description', 'meta_description'] as $key) {
            $value = trim((string) ($article->articleMetas()
                ->where('meta_key', $key)
                ->value('meta_value') ?? ''));
            if ($value !== '') {
                $currentMeta = $value;
                break;
            }
        }

        // Existing SEO metadata is user/business state. Writing may fill an empty
        // value, but replacing a populated value requires an explicit workflow action.
        if ($currentMeta !== '' && ! $this->allowsMetadataUpdate($variables)) {
            return false;
        }

        $input = [
            'article_id' => $articleId,
            'meta_description' => $metaDescription,
            'dispatch_scoring' => false,
        ];

        $metaState = [
            'article_id' => $articleId,
            'status' => (string) ($article->status ?? 'draft'),
            'slug' => (string) ($article->slug ?? ''),
            'focus_keyword' => '',
            'meta_description' => $currentMeta,
            'updated_at' => $article->updated_at?->toIso8601String(),
        ];

        try {
            $legacyWrite = function () use ($article, $metaDescription, $articleId): array {
                    foreach (['seo_meta_description', 'meta_description'] as $key) {
                        $article->articleMetas()->updateOrCreate(
                            ['meta_key' => $key],
                            ['meta_value' => $metaDescription],
                        );
                    }

                    return [
                        'article_id' => $articleId,
                        'meta_description' => $metaDescription,
                        'focus_keyword' => '',
                        'slug' => (string) ($article->slug ?? ''),
                        'seo_analysis_pending' => false,
                        'changed_fields' => ['meta_description'],
                    ];
                };
            $actionWrite = fn (): ActionResult => $this->actionRunner->run(
                    'article.seo_meta.update',
                    ActionContext::fromArray([
                        'origin' => 'migration.project_article_seo_meta_update',
                        'actor_id' => auth()->id() !== null ? (int) auth()->id() : null,
                        'site_id' => $siteId > 0 ? $siteId : null,
                        'correlation_id' => $correlationId,
                    ]),
                    $input,
                );

            if (is_callable($this->seoMetaWriteInterceptor)) {
                ($this->seoMetaWriteInterceptor)($input, $metaState, $legacyWrite, $actionWrite, $correlationId);
            } else {
                $this->seoMetaBridge->run(
                    input: $input,
                    metaState: $metaState,
                    legacyWrite: $legacyWrite,
                    actionWrite: $actionWrite,
                    correlationId: $correlationId,
                );
            }
        } catch (AutomationMigrationWriteException $exception) {
            throw new \InvalidArgumentException($exception->getMessage(), 0, $exception);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return bool true only when the value was written (an existing Meta Description stays protected)
     */
    public function persistSuggestedMetaDescription(SeoArticle $article, string $metaDescription, array $variables = []): bool
    {
        return $this->persistMetaDescription($article, $metaDescription, $variables);
    }

    /** Current Meta Description of the Article (seo_meta_description, then meta_description). */
    public function currentMetaDescription(SeoArticle $article): string
    {
        if (! $article->exists) {
            return '';
        }
        foreach (['seo_meta_description', 'meta_description'] as $key) {
            $value = trim((string) ($article->articleMetas()->where('meta_key', $key)->value('meta_value') ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** @param array<string, mixed> $variables */
    public function allowsArticleMetadataUpdate(array $variables): bool
    {
        return $this->allowsMetadataUpdate($variables);
    }

    private function persistOutlineAndKeywords(SeoArticle $article, string $markdown): void
    {
        $outlineJson = $this->outlineParser->parse($markdown);
        $keywordGroups = $this->keywordsParser->parse($markdown);

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'seo_article_outline'],
            ['meta_value' => $markdown],
        );

        app(\Omnichannel\Addons\Content\Services\ArticleOutlineResolver::class)
            ->persistStructuredRows($article, $markdown);

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'seo_outline_json'],
            [
                'meta_value' => json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
        );

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'seo_semantic_keywords'],
            [
                'meta_value' => json_encode($keywordGroups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
        );
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function syncFocusKeyword(SeoArticle $article, array $variables, string $markdown): void
    {
        $phrase = trim((string) ($variables['focus_keyword'] ?? ''));
        if ($phrase === '') {
            $phrase = trim((string) ($variables['post_title'] ?? ''));
        }

        if ($phrase === '') {
            return;
        }

        $article->articleMetas()->updateOrCreate(
            ['meta_key' => 'seo_focus_keyword'],
            ['meta_value' => $phrase],
        );

        KeywordFocusAttach::attachMainKeyword(
            $article,
            (int) $article->site_id,
            $phrase,
        );
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function resolveSlugForPublish(SeoArticle $article, array $variables, string $title): ?string
    {
        if (filled($article->slug)) {
            return null;
        }

        $source = trim((string) ($variables['focus_keyword'] ?? ''));
        if ($source === '') {
            $source = trim((string) ($variables['post_title'] ?? ''));
        }
        if ($source === '') {
            $source = trim($title);
        }

        $slug = Str::slug($source);

        return $slug !== '' ? $slug : null;
    }

    /**
     * Title lifecycle for Content Project items:
     * - user / reviewed / generated (already set) → do not overwrite from AI H1
     * - otherwise first successful AI title may land, then sticky as generated
     *
     * @param  array<string, mixed>  $variables
     */
    private function resolvePublishTitle(
        SeoArticle $article,
        array $variables,
        string $markdown,
        string $h1Title,
    ): string {
        $existingTitle = trim((string) ($article->title ?? ''));
        $protect = ! $this->allowsMetadataUpdate($variables) && (
            (string) ($variables['_protect_article_title'] ?? '') === '1'
            || in_array(
                strtolower(trim((string) ($variables['_item_title_protection'] ?? ''))),
                ['user', 'reviewed', 'generated'],
                true,
            )
        );

        if ($protect) {
            $userTitle = trim((string) ($variables['post_title'] ?? ''));
            $protection = strtolower(trim((string) ($variables['_item_title_protection'] ?? '')));
            if ($protection === 'existing_article' && $existingTitle !== '') {
                return $existingTitle;
            }
            if (in_array($protection, ['user', 'reviewed'], true) && $userTitle !== '') {
                return $userTitle;
            }
            if ($existingTitle !== '') {
                return $existingTitle;
            }
        }

        // Pure resolution only — title_protection sticky is persisted after verified body commit.
        return $h1Title !== ''
            ? $h1Title
            : $this->resolveTitle($variables, $markdown, $article);
    }

    /** @param array<string, mixed> $variables */
    private function allowsMetadataUpdate(array $variables): bool
    {
        return (string) ($variables[self::VAR_ALLOW_METADATA_UPDATE] ?? '') === '1';
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function persistGeneratedTitleProtection(array $variables, string $title): void
    {
        if ($title === '') {
            return;
        }

        if ((string) ($variables['_protect_article_title'] ?? '') === '1') {
            return;
        }

        $taskId = \Omnichannel\Addons\ContentProjects\Support\ProjectTaskOriginVariables::read($variables);
        if ($taskId === null) {
            return;
        }

        try {
            $task = \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()->find($taskId);
            if (! $task instanceof \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask) {
                return;
            }
            if (! \Illuminate\Support\Facades\Schema::connection($task->getConnectionName())
                ->hasColumn($task->getTable(), 'title_protection')) {
                return;
            }
            $current = trim((string) ($task->title_protection ?? ''));
            if ($current !== '') {
                return;
            }
            $task->forceFill([
                'title_protection' => \Omnichannel\Addons\ContentProjects\Support\ContentProject\Generation\ItemTitleProtection::Generated->value,
            ])->saveQuietly();
        } catch (\Throwable) {
            // Title protection sticky is best-effort.
        }
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function resolveTitle(array $variables, string $markdown, SeoArticle $article): string
    {
        $fromVar = trim((string) ($variables['post_title'] ?? ''));
        if ($fromVar !== '') {
            return $fromVar;
        }

        foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: [] as $line) {
            if (preg_match('/^#\s+(.+)$/u', trim($line), $matches) === 1) {
                return trim($matches[1]);
            }
        }

        $firstH2 = $this->outlineParser->parse($markdown)['sections'][0]['title'] ?? '';

        if ($firstH2 !== '') {
            return $firstH2;
        }

        return (string) ($article->title ?: 'Bài viết mới');
    }
}
