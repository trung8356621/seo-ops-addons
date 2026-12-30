<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ExternalAgent;

use App\Models\Site;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\Commerce\Services\ProductGallery\ProductGalleryPipelineService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\ContentProjects\Services\ProductArticleMetaWriter;
use Omnichannel\Addons\ContentProjects\Services\ProductContextResolver;
use Omnichannel\Addons\ContentProjects\Support\ProductImageInputMissing;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Media\Services\SeoMediaPathAllocator;
use Omnichannel\Addons\Media\Services\SeoMediaStorageService;
use Omnichannel\Addons\Media\Support\NativeAgentImage;
use Omnichannel\Addons\Media\Support\ProductGallery\ProductGalleryArtifactRole;
use Omnichannel\Addons\Media\Support\SeoMediaFileWriter;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use RuntimeException;

/**
 * Images of a product page made by a Native Agent on the Manager's computer: SEO-OPS fills the existing prompts and
 * keeps the results, it never calls an image model here (the Image API path stays as it is and is no fallback).
 *
 *   featured → one image from the parent prompt (hook product.gallery.parent.generate); also the reference of the sheet
 *   sheet    → one 3×3 contact sheet from the gallery prompt (#3), checked and cut by ProductGalleryPipelineService
 *
 * The state of the images is kept apart from the state of the text: article meta `native_product_images`. Images
 * people put into the album are never removed; a page that has some gets new ones only when the Manager asks.
 */
final class NativeProductImageService
{
    public const META = 'native_product_images';

    public const KINDS = ['featured', 'sheet'];

    public const CONCEPT_MARK = ProductContextResolver::DESIGN_MARK;

    private const MAX_BYTES = 8 * 1024 * 1024;

    private const PANELS = ['mặt trước', 'góc nghiêng 45 độ', 'mặt bên', 'mặt sau', 'bên trong khi mở', 'chi tiết chất liệu', 'khi sử dụng ngoài trời', 'góc nhìn người dùng khi mở', 'tại nơi làm việc'];

    public function __construct(
        private readonly ArticleMediaLocalService $media,
        private readonly ProductContextResolver $product,
    ) {}

    /**
     * Stores the one design an Agent settled on, below the brief of the plan: a brief lists choices ("black, grey or
     * navy"), so text and images would each pick their own. Staff can read and change it in the description of the task.
     *
     * @return array{concept: string, saved: bool}
     */
    public function saveConcept(SeoProjectTask $task, string $concept): array
    {
        if (! self::isNewProduct($task)) {
            throw new InvalidArgumentException('Chỉ sản phẩm mới cần concept thiết kế.');
        }
        $concept = trim(preg_replace('/\s+/u', ' ', strip_tags($concept)) ?? '');
        if (mb_strlen($concept) < 80 || mb_strlen($concept) > 1800) {
            throw new InvalidArgumentException('Concept sản phẩm cần dài từ 80 đến 1800 ký tự.');
        }
        $saved = DB::connection($task->getConnectionName())->transaction(static function () use ($task, $concept): bool {
            $row = SeoProjectTask::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();
            if (! self::needsConcept($row)) {
                return false;
            }

            return $row->update(['description' => ltrim(rtrim((string) $row->description)."\n\n".self::CONCEPT_MARK.' '.$concept)]);
        });

        $task = $task->fresh() ?? $task;
        if ($saved && config('seo-content-ai.native_product_meta', false)) {
            $this->conceptToPage($task);
        }

        return ['concept' => self::concept($task), 'saved' => $saved];
    }

    /** A page written before its design was settled gets the design, while nobody has approved or published it. */
    private function conceptToPage(SeoProjectTask $task): void
    {
        $article = $task->article_id ? SeoArticle::query()->find((int) $task->article_id) : null;
        if (! $article instanceof SeoArticle || (string) $article->status !== 'draft' || in_array((string) ($article->review_status ?? ''), ['approved', 'pending_review'], true)) {
            return;
        }
        $releases = app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class);
        $releases->ensureCurrent($article, 'native_agent.concept');
        if (app(ProductArticleMetaWriter::class)->store($article, $task)) {
            $releases->record($article, \Omnichannel\Addons\Content\Models\SeoArticleRelease::SYSTEM_EDIT, null, ['channel' => 'native', 'step' => 'concept', 'task_id' => (int) $task->id]);
        }
    }

    /** The settled design, '' when there is none yet. */
    public static function concept(SeoProjectTask $task): string
    {
        return self::isNewProduct($task) ? ProductContextResolver::design($task->description) : '';
    }

    /** What the plan says about a new product, without the settled design; a rewrite holds the reason of the audit there. */
    public static function brief(SeoProjectTask $task): string
    {
        return self::isNewProduct($task) ? ProductContextResolver::brief($task->description) : '';
    }

    public static function needsConcept(SeoProjectTask $task): bool
    {
        return self::isNewProduct($task) && self::concept($task) === '';
    }

    private static function isNewProduct(SeoProjectTask $task): bool
    {
        return ProductContextResolver::describesProduct($task);
    }

    /**
     * Image state for the list of a month (one query).
     *
     * @param  list<int>  $articleIds
     * @return array<int, array{state: string, count: int, reason: ?string}> article id => state
     */
    public function states(array $articleIds): array
    {
        $rows = $articleIds === [] ? [] : DB::connection('omi_seo_ai')->table('article_meta')->whereIn('article_id', $articleIds)
            ->whereIn('meta_key', [self::META, ArticleMediaLocalService::META_FEATURED_URL, ArticleMediaLocalService::META_PRODUCT_GALLERY])
            ->get(['article_id', 'meta_key', 'meta_value'])->groupBy('article_id');
        $out = [];
        foreach ($articleIds as $id) {
            $meta = isset($rows[$id]) ? $rows[$id]->pluck('meta_value', 'meta_key')->all() : [];
            $album = json_decode((string) ($meta[ArticleMediaLocalService::META_PRODUCT_GALLERY] ?? ''), true);
            $out[$id] = self::describe(
                json_decode((string) ($meta[self::META] ?? ''), true) ?: [],
                (trim((string) ($meta[ArticleMediaLocalService::META_FEATURED_URL] ?? '')) !== '' ? 1 : 0) + (is_array($album) ? count($album) : 0),
            );
        }

        return $out;
    }

    /**
     * none → featured_only → ready, sheet_rejected (the cutter refused it), own (only images of people / WordPress).
     *
     * @param  array<string, mixed>  $state
     * @return array{state: string, count: int, reason: ?string}
     */
    private static function describe(array $state, int $count): array
    {
        $sheet = $state['sheet'] ?? null;

        return [
            'state' => match (true) {
                ($sheet['status'] ?? null) === 'ready' => 'ready',
                $sheet !== null => 'sheet_rejected',
                isset($state['featured']) => 'featured_only',
                $count > 0 => 'own',
                default => 'none',
            },
            'count' => $count,
            'reason' => $sheet['reason'] ?? null,
        ];
    }

    /**
     * What the Agent needs for one image: the compiled prompt and, when there is one, the reference image.
     *
     * @param  string  $description  typed by the Manager for this image, not saved
     * @return array<string, mixed>
     */
    public function input(SeoProjectTask $task, string $kind, bool $redo, bool $existing, string $description = ''): array
    {
        $article = $this->article($task, $kind, $existing);
        $state = $this->state($article);
        $done = $kind === 'sheet' ? ($state['sheet']['status'] ?? null) === 'ready' : isset($state['featured']);
        if ($done && ! $redo) {
            return ['task_id' => (int) $task->id, 'article_id' => (int) $article->id, 'kind' => $kind, 'done' => true] + $this->view($article);
        }
        $reference = $kind === 'sheet'
            ? $this->localImage(SeoMedia::query()->find((int) ($state['featured']['media_id'] ?? 0)))
            : ($this->isRewrite($task) ? $this->photo($article) : null);
        if ($kind === 'sheet' && $reference === null) {
            throw new RuntimeException('FEATURED_REQUIRED: chưa có ảnh đại diện để làm ảnh tham chiếu cho bộ 9 góc.', 409);
        }
        $prompt = $this->prompt($kind);
        $title = trim((string) ($article->title ?: $task->title ?: $task->keyword));
        try {
            $product = $this->product->forImages($article, description: $description);
        } catch (ProductImageInputMissing $e) {
            throw new RuntimeException($e->reason.': '.$e->getMessage(), 409, $e);
        }
        $type = $product['product_type'];
        $design = mb_substr($product['description'], 0, 1800);
        $text = trim(app(PromptRunnerService::class)->compilePrompt($prompt, [
            'product_title' => $title, 'title' => $title, 'post_title' => $title, 'keyword' => (string) $task->keyword,
            'loai_san_pham' => $type, 'LOAI_SAN_PHAM' => $type, 'product_category' => $type,
            'gallery_description' => $design, 'product_description' => $design, 'distinctive_features' => $design, 'input' => $design,
        ]));
        if ($text === '' || preg_match('/\{\{.*?\}\}/s', $text) === 1) {
            throw new RuntimeException("IMAGE_PROMPT_INCOMPLETE: prompt #{$prompt->id} còn biến chưa có dữ liệu.", 409);
        }

        return [
            'task_id' => (int) $task->id, 'article_id' => (int) $article->id, 'kind' => $kind, 'done' => false,
            'title' => $title, 'prompt' => $text, 'prompt_id' => (int) $prompt->id, 'reference' => $reference,
        ] + $this->view($article);
    }

    /**
     * Keeps one image the Agent made. The same request_id again returns what the first one stored.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function submit(SeoProjectTask $task, array $input, ?int $userId): array
    {
        // Checking and cutting a sheet takes about 15 s and 90 MB, close to the limits of a web request.
        set_time_limit(180);
        ini_set('memory_limit', '256M');
        $kind = $this->kind($input['kind'] ?? null);
        $requestId = trim((string) ($input['request_id'] ?? ''));
        if (preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $requestId) !== 1) {
            throw new InvalidArgumentException('request_id is required (8–120 chars, letters/digits/._:-).');
        }
        [$binary, $extension] = self::decode((string) ($input['image_base64'] ?? ''), $kind === 'sheet');
        $article = $this->article($task, $kind, ($input['for_existing_images'] ?? false) === true);

        return $this->locked($article, function () use ($task, $article, $input, $kind, $requestId, $binary, $extension, $userId): array {
            $state = $this->state($article);
            if (($state[$kind]['request_id'] ?? null) === $requestId) {
                return ['replayed' => true] + $this->view($article);
            }
            if ($kind === 'sheet' && ! isset($state['featured'])) {
                throw new RuntimeException('FEATURED_REQUIRED: chưa có ảnh đại diện.', 409);
            }
            $mark = array_filter([
                'kind' => $kind, 'request_id' => $requestId, 'task_id' => (int) $task->id, 'actor_id' => $userId,
                'provider' => mb_substr(trim((string) ($input['provider'] ?? '')), 0, 80), 'model' => mb_substr(trim((string) ($input['model'] ?? '')), 0, 120),
            ], static fn ($v): bool => $v !== null && $v !== '');
            $prompt = $this->prompt($kind);
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->ensureCurrent($article, 'native_agent.image');
            $image = $this->store($article, $prompt, $binary, $extension, $mark);
            $entry = ['media_id' => (int) $image->id, 'request_id' => $requestId, 'prompt_id' => (int) $prompt->id, 'at' => now()->toIso8601String()];
            if ($kind === 'featured') {
                // Cut-outs show the design of the previous featured image: a new one starts the set again.
                $this->saveAlbum($article, [$image]);
                $this->saveState($article, ['featured' => $entry]);
            } else {
                $this->saveState($article, ['featured' => $state['featured'], 'sheet' => $entry + $this->cut($article, $image, $prompt, $mark, (int) $state['featured']['media_id'])]);
            }
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::class)->record($article, \Omnichannel\Addons\Content\Models\SeoArticleRelease::AI_IMAGE, $userId, [
                'channel' => 'native', 'request_id' => $requestId, 'slot' => $kind, 'media_id' => (int) $image->id, 'prompt_id' => (int) $prompt->id,
            ] + \Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder::origin($input));

            return ['replayed' => false] + $this->view($article);
        });
    }

    /**
     * Existing check, cutter and child validator (ProductGalleryPipelineService). It writes the album itself, so the
     * album is put together again afterwards: images of people, featured image, cut-outs.
     *
     * @param  array<string, mixed>  $mark
     * @return array{status: string, reason: ?string, confidence: ?float, children: list<int>}
     */
    private function cut(SeoArticle $article, SeoMedia $sheet, SeoPrompt $prompt, array $mark, int $featuredId): array
    {
        $before = $this->media->resolveProductAlbum($article);
        $result = app(ProductGalleryPipelineService::class)->runAfterSpriteSaved($sheet, $prompt, $article);
        $article->unsetRelation('articleMetas');
        $children = ($result['gallery_source'] ?? null) === 'ai_children' ? SeoMedia::query()->whereIn('id', (array) ($result['selected_media_ids'] ?? []))->orderBy('id')->get()->all() : [];
        $validation = (array) ($result['sprite_validation'] ?? []);
        $confidence = isset($validation['confidence']) ? round((float) $validation['confidence'], 2) : null;
        if ($children === []) {
            $this->media->saveProductAlbumLocal($article, $before);

            return ['status' => 'rejected', 'reason' => mb_substr((string) (($result['split']['reason'] ?? null) ?: ($validation['reason'] ?? 'Ảnh 9 góc không cắt được.')), 0, 300), 'confidence' => $confidence, 'children' => []];
        }
        foreach ($children as $i => $child) {
            $label = count($children) === count(self::PANELS) ? ': '.self::PANELS[$i] : '';
            $child->update([
                'alt_text' => $this->alt($article).$label,
                'prompt_variables' => array_merge((array) $child->prompt_variables, [NativeAgentImage::KEY => $mark]),
            ]);
        }
        $this->media->saveProductAlbumLocal($article, $before);
        $featured = SeoMedia::query()->find($featuredId);
        $this->saveAlbum($article, array_merge($featured instanceof SeoMedia ? [$featured] : [], $children));

        return ['status' => 'ready', 'reason' => null, 'confidence' => $confidence, 'children' => array_map(static fn (SeoMedia $m): int => (int) $m->id, $children)];
    }

    /**
     * Images of people first, then the given ones: earlier Agent images leave the album but stay in the library.
     *
     * @param  list<SeoMedia>  $images
     */
    private function saveAlbum(SeoArticle $article, array $images): void
    {
        $article->unsetRelation('articleMetas');
        $album = $this->media->resolveProductAlbum($article);
        $native = SeoMedia::query()->whereIn('id', array_filter(array_map(static fn (array $i): int => (int) ($i['id'] ?? 0), $album)))->get()
            ->filter(static fn (SeoMedia $m): bool => NativeAgentImage::is($m))->map(static fn (SeoMedia $m): string => $m->publicUrl())->all();
        $own = array_values(array_filter($album, static fn (array $i): bool => ! in_array((string) ($i['url'] ?? ''), $native, true)));
        foreach ($images as $image) {
            $this->media->linkSeoMediaToArticle($image, $article);
        }
        $this->media->saveProductAlbumLocal($article, array_merge($own, array_map(static fn (SeoMedia $m): array => ['id' => (int) $m->id, 'url' => $m->publicUrl()], $images)));
        $article->unsetRelation('articleMetas');
    }

    /** @param  array<string, mixed>  $mark */
    private function store(SeoArticle $article, SeoPrompt $prompt, string $binary, string $extension, array $mark): SeoMedia
    {
        // Kept exactly as the Agent returned it: the sheet has to be cut and the featured image is the next reference.
        $path = app(SeoMediaPathAllocator::class)->allocate(Str::slug((string) $article->title).($mark['kind'] === 'sheet' ? '-9-goc' : '-minh-hoa'), $extension);
        app(SeoMediaFileWriter::class)->writeNew($path['relative_path'], $binary, ['article_id' => (int) $article->id, 'source' => NativeAgentImage::SOURCE]);
        try {
            return SeoMedia::query()->create([
                'site_id' => (int) $article->site_id, 'article_id' => [(int) $article->id],
                'filename' => $path['filename'], 'slug' => $path['slug'], 'path' => $path['relative_path'],
                'url' => app(SeoMediaStorageService::class)->urlForPath($path['relative_path']),
                'source' => NativeAgentImage::SOURCE, 'status' => 'completed', 'alt_text' => $this->alt($article),
                'prompt_id' => (int) $prompt->id, 'ai_generator' => trim(($mark['provider'] ?? '').' '.($mark['model'] ?? '')) ?: NativeAgentImage::SOURCE,
                'prompt_variables' => [
                    NativeAgentImage::KEY => $mark,
                    ProductGalleryArtifactRole::KEY => $mark['kind'] === 'sheet' ? ProductGalleryArtifactRole::GENERATED_SPRITE : ProductGalleryArtifactRole::GENERATED_PARENT,
                ],
            ]);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path['relative_path']);
            throw $e;
        }
    }

    private function alt(SeoArticle $article): string
    {
        return 'Ảnh minh họa thiết kế '.mb_substr(trim((string) $article->title), 0, 120);
    }

    /** @return array{0: string, 1: string} */
    public static function decode(string $base64, bool $square = false): array
    {
        $binary = strlen($base64) <= (int) (self::MAX_BYTES * 1.4) ? base64_decode($base64, true) : false;
        $size = is_string($binary) && $binary !== '' ? @getimagesizefromstring($binary) : false;
        $extension = is_array($size) ? (['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$size['mime'] ?? ''] ?? null) : null;
        if ($extension === null || strlen((string) $binary) > self::MAX_BYTES) {
            throw new InvalidArgumentException('image_base64 phải là ảnh JPG, PNG hoặc WebP, tối đa 8 MB.');
        }
        if (min($size[0], $size[1]) < 512 || max($size[0], $size[1]) > 4096 || ($square && $size[0] !== $size[1])) {
            throw new InvalidArgumentException("Kích thước ảnh {$size[0]}×{$size[1]} không dùng được (512–4096 px, bộ 9 góc phải vuông).");
        }

        return [(string) $binary, $extension];
    }

    private function article(SeoProjectTask $task, mixed $kind, bool $existing): SeoArticle
    {
        $this->kind($kind);
        if (app(PlanItemContentType::class)->forTask($task)['content_type'] !== PlanItemContentType::PRODUCT) {
            throw new RuntimeException('IMAGES_ONLY_FOR_PRODUCTS: chỉ trang sản phẩm có bộ ảnh.', 409);
        }
        $article = $task->article_id ? SeoArticle::query()->with('articleMetas')->find((int) $task->article_id) : null;
        if (! $article instanceof SeoArticle) {
            throw new RuntimeException('ARTICLE_REQUIRED: bài chưa được viết nên chưa tạo ảnh.', 409);
        }
        if ((string) ($article->review_status ?? '') === 'approved') {
            throw new RuntimeException('ARTICLE_APPROVED: bài đã được duyệt, ảnh chỉ sửa trên Web.', 409);
        }
        if (! $existing && ($this->isRewrite($task) || ($this->state($article) === [] && $this->media->resolveProductAlbum($article) !== []))) {
            throw new RuntimeException('IMAGES_ALREADY_EXIST: sản phẩm viết lại hoặc đã có ảnh; chỉ tạo ảnh mới khi Manager yêu cầu.', 409);
        }

        return $article;
    }

    private function kind(mixed $kind): string
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind must be one of: '.implode(', ', self::KINDS).'.');
        }

        return $kind;
    }

    private function isRewrite(SeoProjectTask $task): bool
    {
        return ! SeoProjectTask::isNewArticleType($task->type);
    }

    /** Settings first; without one the Owner's own prompt of that hook, then the default that ships with SEO-OPS. */
    private function prompt(string $kind): SeoPrompt
    {
        $id = $kind === 'sheet' ? app(SeoCreateArticleSettingsService::class)->getCreateProductGalleryImagePromptId() : null;
        $prompt = $id ? SeoPrompt::query()->find($id) : null;
        $prompt ??= SeoPrompt::query()->where('hook_key', $kind === 'sheet' ? 'product.gallery.generate' : 'product.gallery.parent.generate')->where('is_active', true)->orderByDesc('id')->get()
            ->sortBy(static fn (SeoPrompt $p): int => ($p->settings['is_system_default'] ?? false) ? 1 : 0)->first();
        if (! $prompt instanceof SeoPrompt) {
            throw new RuntimeException('IMAGE_PROMPT_MISSING: chưa có prompt ảnh sản phẩm đang bật.', 409);
        }

        return $prompt;
    }

    /** @return array{mime: string, base64: string}|null */
    private function localImage(?SeoMedia $media): ?array
    {
        $path = $media instanceof SeoMedia ? ltrim(str_replace('\\', '/', (string) $media->path), '/') : '';

        return $path !== '' && Storage::disk('public')->exists($path) ? self::asReference((string) Storage::disk('public')->get($path)) : null;
    }

    /** The real photo of a product that is on the website. Read only from the website itself. */
    private function photo(SeoArticle $article): ?array
    {
        $first = $this->media->resolveProductAlbum($article)[0] ?? null;
        $url = trim((string) ($first['url'] ?? ''));
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '/storage/')) {
            return $this->localImage(SeoMedia::query()->where('path', mb_substr($url, 9))->first());
        }
        $bare = static fn (?string $host): string => preg_replace('/^www\./', '', strtolower((string) $host)) ?? '';
        $domain = (string) Site::query()->whereKey((int) $article->site_id)->value('domain');
        $own = $bare(parse_url(str_contains($domain, '://') ? $domain : 'https://'.$domain, PHP_URL_HOST) ?: '');
        if ($own === '' || $bare(parse_url($url, PHP_URL_HOST) ?: '') !== $own || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return null;
        }
        try {
            $response = Http::timeout(20)->withOptions(['allow_redirects' => false])->get($url);
        } catch (\Throwable) {
            return null;
        }

        return $response->successful() ? self::asReference($response->body()) : null;
    }

    /** @return array{mime: string, base64: string}|null */
    private static function asReference(string $binary): ?array
    {
        $size = $binary !== '' && strlen($binary) <= self::MAX_BYTES ? @getimagesizefromstring($binary) : false;

        return is_array($size) && in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp'], true) ? ['mime' => $size['mime'], 'base64' => base64_encode($binary)] : null;
    }

    /** @return array<string, mixed> */
    private function state(SeoArticle $article): array
    {
        return json_decode((string) $article->articleMetas()->where('meta_key', self::META)->value('meta_value'), true) ?: [];
    }

    /** @param  array<string, mixed>  $state */
    private function saveState(SeoArticle $article, array $state): void
    {
        $article->articleMetas()->updateOrCreate(['meta_key' => self::META], ['meta_value' => json_encode($state, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array{images: array<string, mixed>} */
    private function view(SeoArticle $article): array
    {
        $article->unsetRelation('articleMetas');
        $state = $this->state($article);

        return ['images' => self::describe($state, count($this->media->resolveProductAlbum($article))) + ['confidence' => $state['sheet']['confidence'] ?? null]];
    }

    private function locked(SeoArticle $article, Closure $do): array
    {
        $lock = Cache::lock('native-product-image:'.$article->id, 120);
        if (! $lock->get()) {
            throw new RuntimeException('IMAGE_BUSY: ảnh của bài này đang được lưu.', 409);
        }
        try {
            return $do();
        } finally {
            $lock->release();
        }
    }
}
