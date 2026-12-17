<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject;

use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditorHistoryService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\SeoMediaArticleSlugFixService;
use Omnichannel\Addons\Media\Services\SeoMediaUrlReplacementService;
use Illuminate\Support\Str;

/**
 * Local-only "fix slug all" parity with editor quick-fix (no WordPress rename).
 */
final class SeoMediaArticleSlugFixAllService
{
    public function __construct(
        private readonly SeoMediaArticleSlugFixService $slugFix,
        private readonly SeoMediaUrlReplacementService $urlReplacement,
    ) {}

    /**
     * @return array{
     *     skipped: bool,
     *     success: bool,
     *     message: string,
     *     applied: int,
     *     replacements: list<array<string, mixed>>
     * }
     */
    public function fixAllForArticle(SeoArticle $article, ?string $strategyOverride = null): array
    {
        $planned = $this->planFixAllItems($article, $strategyOverride);
        if ($planned['early_return'] !== null) {
            return $planned['early_return'];
        }

        $items = $planned['items'];
        $result = $this->slugFix->fixSlugs($article, $items);

        return [
            'skipped' => false,
            'success' => (bool) ($result['success'] ?? false),
            'message' => (string) ($result['message'] ?? ''),
            'applied' => count($result['replacements'] ?? []),
            'replacements' => is_array($result['replacements'] ?? null) ? $result['replacements'] : [],
        ];
    }

    /**
     * @return array{
     *     early_return: array{skipped: bool, success: bool, message: string, applied: int, replacements: list<array<string, mixed>>}|null,
     *     items: list<array{seo_media_id: int|null, url: string, new_slug: string, old_slug: string}>
     * }
     */
    public function planFixAllItems(SeoArticle $article, ?string $strategyOverride = null): array
    {
        $images = $this->collectLocalImages($article);
        if ($images === []) {
            return [
                'early_return' => [
                    'skipped' => true,
                    'success' => true,
                    'message' => 'Không có ảnh local cần chuẩn hóa.',
                    'applied' => 0,
                    'replacements' => [],
                ],
                'items' => [],
            ];
        }

        $keyword = $this->resolveKeyword($article);
        $strategy = $this->resolveSlugStrategy($strategyOverride);
        if ($keyword === '' && $strategy === ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_KEYWORD) {
            return [
                'early_return' => [
                    'skipped' => true,
                    'success' => true,
                    'message' => 'Không có từ khóa để chuẩn hóa slug ảnh.',
                    'applied' => 0,
                    'replacements' => [],
                ],
                'items' => [],
            ];
        }

        $items = [];
        $ordinal = 0;
        $usedSlugs = [];
        $articleTitle = (string) ($article->title ?? '');
        $h2Counts = [];
        if ($strategy === ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_H2) {
            foreach ($images as $img) {
                $h2Base = $this->keywordToImageSlugBase((string) ($img['h2_text'] ?? ''));
                if ($h2Base !== '') {
                    $h2Counts[$h2Base] = ($h2Counts[$h2Base] ?? 0) + 1;
                }
            }
        }

        foreach ($images as $image) {
            $ordinal++;
            if ($strategy === ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_H2) {
                $h2Text = (string) ($image['h2_text'] ?? '');
                $h2Base = $this->keywordToImageSlugBase($h2Text);
                $targetSlug = $this->resolveH2BasedSlug(
                    h2Text: $h2Text,
                    alt: (string) ($image['alt'] ?? ''),
                    caption: (string) ($image['caption'] ?? ''),
                    keyword: $keyword,
                    fallbackOrdinal: $ordinal,
                    usedSlugs: $usedSlugs,
                    articleTitle: $articleTitle,
                    sameH2Count: $h2Base !== '' ? ($h2Counts[$h2Base] ?? 1) : 1,
                );
            } else {
                $targetSlug = $this->imageSlugFromKeyword($keyword, $ordinal);
                if ($targetSlug !== '') {
                    while (isset($usedSlugs[$targetSlug])) {
                        $targetSlug = $this->imageSlugFromKeyword($keyword, $ordinal).'-'.count($usedSlugs);
                    }
                }
            }

            if ($targetSlug === '') {
                continue;
            }

            $currentSlug = Str::slug((string) ($image['old_slug'] ?? ''));
            if ($currentSlug === $targetSlug) {
                $usedSlugs[$targetSlug] = true;

                continue;
            }

            $usedSlugs[$targetSlug] = true;
            $items[] = [
                'seo_media_id' => $image['seo_media_id'],
                'url' => $image['url'],
                'new_slug' => $targetSlug,
                'old_slug' => (string) ($image['old_slug'] ?? ''),
            ];
        }

        if ($items === []) {
            return [
                'early_return' => [
                    'skipped' => false,
                    'success' => true,
                    'message' => 'Slug ảnh đã chuẩn.',
                    'applied' => 0,
                    'replacements' => [],
                ],
                'items' => [],
            ];
        }

        return [
            'early_return' => null,
            'items' => $items,
        ];
    }

    public function articleHasLocalImages(SeoArticle $article): bool
    {
        $body = (string) ($article->body ?? '');
        if ($body === '' || ! preg_match_all('/<img[^>]+>/iu', $body, $matches)) {
            return false;
        }

        foreach ($matches[0] as $tag) {
            $url = $this->extractAttribute($tag, 'src');
            if ($url === '') {
                continue;
            }

            if ($this->urlReplacement->storagePathFromUrl($url) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Deterministic local-media slug normalization for publishing preflight.
     * Reuses SeoMediaArticleSlugFixService — covers readiness-pending IDs even when
     * the media is article-linked but not currently rendered as a body <img>.
     *
     * @param  list<int>  $pendingMediaIds
     * @return array{
     *     skipped: bool,
     *     success: bool,
     *     message: string,
     *     applied: int,
     *     replacements: list<array<string, mixed>>,
     *     not_auto_fixable_ids: list<int>,
     *     failed_ids: list<int>
     * }
     */
    public function fixPendingMediaForPublish(SeoArticle $article, array $pendingMediaIds): array
    {
        $pendingMediaIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): int => (int) $id,
            $pendingMediaIds,
        ), static fn (int $id): bool => $id > 0)));

        if ($pendingMediaIds === []) {
            return [
                'skipped' => true,
                'success' => true,
                'message' => 'Không có media pending cần chuẩn hóa.',
                'applied' => 0,
                'replacements' => [],
                'not_auto_fixable_ids' => [],
                'failed_ids' => [],
            ];
        }

        $keyword = $this->resolveKeyword($article);
        if ($keyword === '') {
            return [
                'skipped' => false,
                'success' => false,
                'message' => 'Không có từ khóa/tiêu đề để chuẩn hóa slug ảnh trước khi xuất bản.',
                'applied' => 0,
                'replacements' => [],
                'not_auto_fixable_ids' => $pendingMediaIds,
                'failed_ids' => $pendingMediaIds,
            ];
        }

        $usedSlugs = $this->collectUsedSlugs($article, $pendingMediaIds);
        $items = [];
        $notAutoFixable = [];
        $ordinal = 0;

        foreach ($pendingMediaIds as $mediaId) {
            $media = SeoMedia::query()->find($mediaId);
            if (! $media instanceof SeoMedia) {
                $notAutoFixable[] = $mediaId;
                continue;
            }

            $path = ltrim(str_replace('\\', '/', (string) ($media->path ?? '')), '/');
            $isLocalPath = str_starts_with($path, 'uploads/seo_media/');
            $wpAttachmentId = (int) ($media->wp_attachment_id ?? 0);
            if (! $isLocalPath || ($wpAttachmentId > 0 && ! $isLocalPath)) {
                $notAutoFixable[] = $mediaId;
                continue;
            }

            $ordinal++;
            $targetSlug = $this->allocateUniqueSlug($keyword, $ordinal, $usedSlugs);
            if ($targetSlug === '') {
                $notAutoFixable[] = $mediaId;
                continue;
            }

            $oldSlug = trim((string) ($media->slug ?? ''));
            if ($oldSlug === '') {
                $oldSlug = pathinfo($path, PATHINFO_FILENAME);
            }

            $usedSlugs[$targetSlug] = true;
            $items[] = [
                'seo_media_id' => $mediaId,
                'url' => (string) ($media->url ?: '/storage/'.$path),
                'new_slug' => $targetSlug,
                'old_slug' => $oldSlug,
            ];
        }

        if ($items === []) {
            return [
                'skipped' => false,
                'success' => false,
                'message' => 'Media pending không thể chuẩn hóa tự động (cần xử lý thủ công).',
                'applied' => 0,
                'replacements' => [],
                'not_auto_fixable_ids' => array_values(array_unique($notAutoFixable)),
                'failed_ids' => array_values(array_unique($notAutoFixable)),
            ];
        }

        $result = $this->slugFix->fixSlugs($article, $items, [
            'system_publish_preflight' => true,
        ]);
        $failedFromSkip = [];
        foreach (is_array($result['skipped'] ?? null) ? $result['skipped'] : [] as $skip) {
            if (! is_array($skip)) {
                continue;
            }
            $id = (int) ($skip['seo_media_id'] ?? 0);
            if ($id > 0) {
                $failedFromSkip[] = $id;
                if (($skip['reason'] ?? '') === 'wordpress_media_requires_explicit_rename') {
                    $notAutoFixable[] = $id;
                }
            }
        }

        $success = (bool) ($result['success'] ?? false) && $failedFromSkip === [] && $notAutoFixable === [];

        return [
            'skipped' => false,
            'success' => $success,
            'message' => (string) ($result['message'] ?? ($success
                ? 'Đã chuẩn hóa slug media local trước khi xuất bản.'
                : 'Chuẩn hóa slug media không hoàn tất.')),
            'applied' => count($result['replacements'] ?? []),
            'replacements' => is_array($result['replacements'] ?? null) ? $result['replacements'] : [],
            'not_auto_fixable_ids' => array_values(array_unique($notAutoFixable)),
            'failed_ids' => array_values(array_unique(array_merge($failedFromSkip, $notAutoFixable))),
        ];
    }

    /**
     * @param  list<int>  $pendingMediaIds
     * @return array<string, true>
     */
    private function collectUsedSlugs(SeoArticle $article, array $pendingMediaIds): array
    {
        $used = [];
        foreach ($this->collectLocalImages($article) as $image) {
            $slug = Str::slug((string) ($image['old_slug'] ?? ''));
            if ($slug !== '') {
                $used[$slug] = true;
            }
        }

        $articleId = (int) $article->getKey();
        $siteId = (int) ($article->site_id ?? 0);
        $linked = SeoMedia::query()
            ->when($siteId > 0, static function ($query) use ($siteId): void {
                $query->where(function ($siteQuery) use ($siteId): void {
                    $siteQuery->where('site_id', $siteId)->orWhereNull('site_id');
                });
            })
            ->limit(500)
            ->get();

        foreach ($linked as $media) {
            if (! $media instanceof SeoMedia) {
                continue;
            }
            $id = (int) $media->getKey();
            if (in_array($id, $pendingMediaIds, true)) {
                continue;
            }
            $linkedToArticle = in_array($articleId, SeoMedia::normalizeArticleIds($media->article_id), true)
                || (int) ($media->primary_article_id ?? 0) === $articleId;
            if (! $linkedToArticle) {
                continue;
            }
            $slug = Str::slug(trim((string) ($media->slug ?? '')));
            if ($slug !== '') {
                $used[$slug] = true;
            }
        }

        return $used;
    }

    /**
     * @param  array<string, true>  $usedSlugs
     */
    private function allocateUniqueSlug(string $keyword, int $ordinal, array &$usedSlugs): string
    {
        $candidate = $this->imageSlugFromKeyword($keyword, max(1, $ordinal));
        if ($candidate === '') {
            return '';
        }

        $n = 0;
        $slug = $candidate;
        while (isset($usedSlugs[$slug])) {
            $n++;
            $slug = $candidate.'-'.$n;
        }

        return $slug;
    }

    /**
     * @return list<array{seo_media_id: int|null, url: string, old_slug: string, h2_text: string, alt: string, caption: string}>
     */
    private function collectLocalImages(SeoArticle $article): array
    {
        $body = (string) ($article->body ?? '');
        if ($body === '') {
            return [];
        }

        $domImages = $this->extractImagesInDomOrder($body);
        $seen = [];
        $out = [];

        foreach ($domImages as $imgNode) {
            $url = $imgNode['src'];
            if ($url === '') {
                continue;
            }

            $path = $this->urlReplacement->storagePathFromUrl($url);
            if ($path === '') {
                continue;
            }

            $mediaId = $imgNode['seo_media_id'];
            $key = $mediaId > 0 ? 'id:'.$mediaId : 'url:'.$url;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $media = $this->resolveLocalMedia($article, $mediaId, $path);
            $oldSlug = $media instanceof SeoMedia
                ? trim((string) ($media->slug ?? ''))
                : Str::slug(pathinfo($path, PATHINFO_FILENAME));

            $out[] = [
                'seo_media_id' => $media instanceof SeoMedia
                    ? (int) $media->id
                    : ($mediaId > 0 ? $mediaId : null),
                'url' => $url,
                'old_slug' => $oldSlug,
                'h2_text' => $imgNode['h2_text'],
                'alt' => $imgNode['alt'],
                'caption' => $imgNode['caption'],
            ];
        }

        return $out;
    }

    /**
     * Traverse HTML in DOM order, tracking nearest preceding <h2> and image alt/caption.
     *
     * @return list<array{src: string, seo_media_id: int, alt: string, caption: string, h2_text: string}>
     */
    private function extractImagesInDomOrder(string $body): array
    {
        if (class_exists(\DOMDocument::class)) {
            $dom = new \DOMDocument('1.0', 'UTF-8');
            $prev = libxml_use_internal_errors(true);
            $loaded = $dom->loadHTML(
                '<?xml encoding="utf-8" ?><div>'.$body.'</div>',
                LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
            libxml_clear_errors();
            libxml_use_internal_errors($prev);

            if ($loaded) {
                $images = [];
                $currentH2 = '';
                $this->walkDomForImages($dom->documentElement, $currentH2, $images);

                return $images;
            }
        }

        if (! preg_match_all('/<img[^>]+>/iu', $body, $matches)) {
            return [];
        }

        $fallback = [];
        foreach ($matches[0] as $tag) {
            $fallback[] = [
                'src' => $this->extractAttribute($tag, 'src'),
                'seo_media_id' => (int) ($this->extractAttribute($tag, 'data-seo-media-id') ?: 0),
                'alt' => $this->extractAttribute($tag, 'alt'),
                'caption' => $this->extractAttribute($tag, 'data-caption'),
                'h2_text' => '',
            ];
        }

        return $fallback;
    }

    /**
     * @param  list<array{src: string, seo_media_id: int, alt: string, caption: string, h2_text: string}>  $images
     */
    private function walkDomForImages(?\DOMNode $node, string &$currentH2, array &$images): void
    {
        if (! $node instanceof \DOMNode) {
            return;
        }

        if ($node instanceof \DOMElement) {
            $tag = strtolower($node->tagName);
            if ($tag === 'h2') {
                $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
                if ($text !== '') {
                    $currentH2 = $text;
                }
            } elseif ($tag === 'img') {
                $src = trim((string) $node->getAttribute('src'));
                $alt = trim((string) $node->getAttribute('alt'));
                $caption = trim((string) $node->getAttribute('data-caption'));
                if ($caption === '') {
                    $caption = $this->findFigureCaption($node);
                }

                $images[] = [
                    'src' => html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'seo_media_id' => (int) ($node->getAttribute('data-seo-media-id') ?: 0),
                    'alt' => html_entity_decode($alt, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'caption' => html_entity_decode($caption, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'h2_text' => $currentH2,
                ];

                return;
            }
        }

        foreach ($node->childNodes as $child) {
            $this->walkDomForImages($child, $currentH2, $images);
        }
    }

    private function findFigureCaption(\DOMElement $img): string
    {
        $parent = $img->parentNode;
        while ($parent instanceof \DOMElement) {
            if (strtolower($parent->tagName) === 'figure') {
                foreach ($parent->getElementsByTagName('figcaption') as $figcaption) {
                    $text = trim((string) preg_replace('/\s+/u', ' ', $figcaption->textContent));
                    if ($text !== '') {
                        return $text;
                    }
                }

                return '';
            }
            $parent = $parent->parentNode;
        }

        return '';
    }

    private function resolveSlugStrategy(?string $strategyOverride = null): string
    {
        if ($strategyOverride !== null) {
            return strtolower(trim($strategyOverride)) === ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_H2
                ? ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_H2
                : ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_KEYWORD;
        }

        try {
            if (function_exists('app') && app()->bound(ArticleEditorHistoryService::class)) {
                return app(ArticleEditorHistoryService::class)->getImageSlugStrategy();
            }

            if (class_exists(\App\Models\WpOption::class)) {
                return (new ArticleEditorHistoryService())->getImageSlugStrategy();
            }
        } catch (\Throwable) {
            // Fall back to keyword-based when DB/WpOption is unavailable (unit tests).
        }

        return ArticleEditorHistoryService::DEFAULT_IMAGE_SLUG_STRATEGY;
    }

    private const MAX_H2_SLUG_LENGTH = 80;

    private const MAX_SHORT_DETAIL_LENGTH = 40;

    private const MAX_SHORT_DETAIL_WORDS = 6;

    public function truncateSlugAtWordBoundary(string $slug, int $maxLength = self::MAX_H2_SLUG_LENGTH): string
    {
        $clean = trim($slug, '-');
        if ($clean === '' || strlen($clean) <= $maxLength) {
            return $clean;
        }
        if ($maxLength < 1) {
            return '';
        }
        if ($clean[$maxLength] === '-') {
            return rtrim(substr($clean, 0, $maxLength), '-');
        }
        $lastDash = strrpos(substr($clean, 0, $maxLength), '-');
        if ($lastDash !== false && $lastDash > 0) {
            return rtrim(substr($clean, 0, $lastDash), '-');
        }

        return rtrim(substr($clean, 0, $maxLength), '-');
    }

    /**
     * @param  array<string, true>  $usedSlugs
     */
    public function resolveH2BasedSlug(
        string $h2Text,
        string $alt,
        string $caption,
        string $keyword,
        int $fallbackOrdinal,
        array $usedSlugs = [],
        string $articleTitle = '',
        ?int $sameH2Count = null,
    ): string {
        $h2Base = $this->keywordToImageSlugBase($h2Text);
        if ($h2Base === '') {
            $candidate = $this->imageSlugFromKeyword($keyword, max(1, $fallbackOrdinal));
        } else {
            $trimmedH2 = $this->truncateSlugAtWordBoundary($h2Base, self::MAX_H2_SLUG_LENGTH);
            $candidate = $trimmedH2;

            $allowDisambiguation = $sameH2Count === null || $sameH2Count > 1;
            if ($allowDisambiguation) {
                $detailText = trim($alt) !== '' ? trim($alt) : trim($caption);
                $detailBase = $this->keywordToImageSlugBase($detailText);
                if (str_starts_with($detailBase, $h2Base.'-')) {
                    $detailBase = substr($detailBase, strlen($h2Base) + 1);
                } elseif (str_starts_with($detailBase, $trimmedH2.'-')) {
                    $detailBase = substr($detailBase, strlen($trimmedH2) + 1);
                }

                $titleBase = $this->keywordToImageSlugBase($articleTitle);
                $keywordBase = $this->keywordToImageSlugBase($keyword);
                $isTitleLike = $titleBase !== ''
                    && ($detailBase === $titleBase
                        || (strlen($titleBase) >= 15 && str_contains($detailBase, $titleBase))
                        || (strlen($detailBase) >= 15 && str_contains($titleBase, $detailBase)));
                $isKeywordLike = $keywordBase !== ''
                    && ($detailBase === $keywordBase
                        || (strlen($keywordBase) >= 15 && str_contains($detailBase, $keywordBase)));

                $wordCount = $detailBase !== '' ? count(array_filter(explode('-', $detailBase))) : 0;
                $isShortSuitable = $detailBase !== ''
                    && $detailBase !== $h2Base
                    && $detailBase !== $trimmedH2
                    && ! $isTitleLike
                    && ! $isKeywordLike
                    && strlen($detailBase) <= self::MAX_SHORT_DETAIL_LENGTH
                    && $wordCount <= self::MAX_SHORT_DETAIL_WORDS
                    && (strlen($trimmedH2) + 1 + strlen($detailBase)) <= self::MAX_H2_SLUG_LENGTH;

                if ($isShortSuitable) {
                    $candidate = $trimmedH2.'-'.$detailBase;
                }
            }
        }

        if ($candidate === '') {
            return '';
        }

        if (! isset($usedSlugs[$candidate])) {
            return $candidate;
        }

        $n = 2;
        while (true) {
            $suffix = '-'.$n;
            $base = $h2Base !== ''
                ? $this->truncateSlugAtWordBoundary($candidate, self::MAX_H2_SLUG_LENGTH - strlen($suffix))
                : $candidate;
            $slug = $base.$suffix;
            if (! isset($usedSlugs[$slug])) {
                return $slug;
            }
            $n++;
        }
    }

    private function resolveLocalMedia(SeoArticle $article, int $mediaId, string $path): ?SeoMedia
    {
        try {
            if ($mediaId > 0) {
                $media = SeoMedia::query()->find($mediaId);
                if ($media instanceof SeoMedia) {
                    return $media;
                }
            }

            $siteId = (int) ($article->site_id ?? 0);
            $query = SeoMedia::query()->where('path', $path);
            if ($siteId > 0) {
                $query->where(function ($q) use ($siteId): void {
                    $q->where('site_id', $siteId)->orWhereNull('site_id');
                });
            }

            $media = $query->first();

            return $media instanceof SeoMedia ? $media : null;
        } catch (\Throwable) {
            // Unit tests / missing DB resolver — fall back to path-derived slug.
            return null;
        }
    }

    private function resolveKeyword(SeoArticle $article): string
    {
        if ($article->relationLoaded('articleMetas')) {
            $fromMeta = trim((string) ($article->articleMetas->firstWhere('meta_key', 'seo_focus_keyword')?->meta_value ?? ''));
            if ($fromMeta !== '') {
                return $fromMeta;
            }

            return trim((string) ($article->title ?? ''));
        }

        try {
            $article->loadMissing('articleMetas');
            $fromMeta = trim((string) ($article->articleMetas->firstWhere('meta_key', 'seo_focus_keyword')?->meta_value ?? ''));
            if ($fromMeta !== '') {
                return $fromMeta;
            }
        } catch (\Throwable) {
            // Ignore — use title fallback.
        }

        return trim((string) ($article->title ?? ''));
    }

    public function keywordToImageSlugBase(string $keyword): string
    {
        $text = trim(mb_strtolower($keyword));
        if ($text === '') {
            return '';
        }

        if (class_exists(\Normalizer::class)) {
            $normalized = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if (is_string($normalized)) {
                $text = (string) preg_replace('/[\x{0300}-\x{036f}]/u', '', $normalized);
            }
        }

        $text = str_replace('đ', 'd', $text);
        $text = (string) preg_replace('/[^a-z0-9\s-]/u', ' ', $text);
        $text = trim(preg_replace('/\s+/u', '-', $text) ?? '');
        $text = (string) preg_replace('/-+/', '-', $text);

        return trim($text, '-');
    }

    public function imageSlugFromKeyword(string $keyword, int $index): string
    {
        $base = $this->keywordToImageSlugBase($keyword);
        if ($base === '') {
            return '';
        }

        if ($index < 1) {
            return $base;
        }

        return $base.'-'.$index;
    }

    private function extractAttribute(string $tag, string $name): string
    {
        $pattern = '/'.preg_quote($name, '/').'\s*=\s*("|\')(.*?)\1/iu';
        if (preg_match($pattern, $tag, $match) !== 1) {
            return '';
        }

        return trim(html_entity_decode($match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
