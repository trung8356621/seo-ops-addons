<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Services;

use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Support\NativeAgentImage;

/**
 * The one answer to "is this a real image of the article?". The Image Assistant, the SEO score and the check before a
 * WordPress send all ask here, so an image cannot be fine in one place and dead in another. Reads only.
 *
 * Images outside SEO-OPS are taken as they are: only the check before a send opens their addresses.
 *
 * @phpstan-type ImageTag array{src: string, media_id: int}
 * @phpstan-type BodyImage array{position: int, src: string, media_id: int|null, state: string, usable: bool, reason: string, wp_attachment_id: int|null, held: bool}
 */
final class ArticleBodyImageInspector
{
    public const OK = 'ok';

    /** The file here is gone, but WordPress has the image: nothing to replace. */
    public const ON_WORDPRESS = 'on_wordpress';

    /** The file here is gone, but it is fetched again from where it came from when the article is sent. */
    public const REFETCH = 'refetch';

    public const MISSING = 'missing';

    public const PLACEHOLDER = 'placeholder';

    public function __construct(private readonly SeoImageOptimizationService $optimization) {}

    /** @return list<BodyImage> */
    public function inspect(string $html): array
    {
        return $this->classify(self::tags($html));
    }

    /**
     * @param  list<ImageTag>  $tags
     * @return list<BodyImage>
     */
    public function classify(array $tags): array
    {
        $library = $this->library($tags);
        $images = [];
        foreach ($tags as $index => $tag) {
            $src = $tag['src'];
            $media = null;
            $held = false;
            if ($src === '' ? $tag['media_id'] <= 0 : self::isPlaceholder($src)) {
                [$state, $reason] = [self::PLACEHOLDER, 'chỉ là khung giữ chỗ, chưa có ảnh thật'];
            } elseif ($src !== '' && ! self::isSeoOpsAddress($src)) {
                [$state, $reason] = [self::OK, ''];
            } else {
                $path = self::pathOf($src);
                $media = $library['ids'][$tag['media_id']] ?? $library['paths'][rawurldecode($path)] ?? $library['paths'][$path] ?? null;
                $held = $media instanceof SeoMedia && NativeAgentImage::isHeld($media);
                [$state, $reason] = $media instanceof SeoMedia ? $this->stateOf($media) : [self::MISSING, 'không còn trong thư viện ảnh'];
            }
            $images[] = [
                'position' => $index + 1,
                'src' => $src,
                'media_id' => $media instanceof SeoMedia ? (int) $media->id : ($tag['media_id'] ?: null),
                'state' => $state,
                'usable' => self::isUsable($state),
                'reason' => $reason,
                'wp_attachment_id' => ((int) ($media->wp_attachment_id ?? 0)) ?: null,
                'held' => $held,
            ];
        }

        return $images;
    }

    /**
     * What a library image can still be used for.
     *
     * @return array{0: string, 1: string} state, reason
     */
    public function stateOf(SeoMedia $media): array
    {
        $file = $this->fileAnswers(ltrim(str_replace('\\', '/', (string) $media->path), '/'));
        if ($file === true) {
            return [self::OK, ''];
        }
        if ((int) $media->wp_attachment_id > 0) {
            return [self::ON_WORDPRESS, 'đã có trên WordPress, file trong SEO-OPS đã mất'];
        }
        $origin = trim((string) $media->url);
        if ($file === null && filter_var($origin, FILTER_VALIDATE_URL) !== false && ! self::isSeoOpsAddress($origin)) {
            return [self::REFETCH, 'file trong SEO-OPS đã mất, sẽ tải lại từ nguồn khi gửi'];
        }

        return [self::MISSING, 'file đã mất hoặc hỏng'];
    }

    public static function isUsable(string $state): bool
    {
        return ! in_array($state, [self::MISSING, self::PLACEHOLDER], true);
    }

    /** @return list<ImageTag> */
    public static function tags(string $html): array
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $tags);

        return array_map(static fn (string $tag): array => [
            'src' => preg_match('/(?<![\w-])src\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/i', $tag, $m) === 1
                ? trim(html_entity_decode((string) end($m), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : '',
            'media_id' => preg_match('/\bdata-seo-media-id\s*=\s*["\']?(\d+)/i', $tag, $id) === 1 ? (int) $id[1] : 0,
        ], $tags[0]);
    }

    /** Same words as PLACEHOLDER_SRC in articleBodyImages.js. */
    public static function isPlaceholder(string $src): bool
    {
        return $src === '' || $src === '#' || preg_match('#placeholder|^data:image/svg|^blob:#i', $src) === 1;
    }

    /** An address that only works while SEO-OPS serves the file. */
    public static function isSeoOpsAddress(string $src): bool
    {
        if (self::isOwnFile($src)) {
            return true;
        }
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $own !== '' && strtolower((string) parse_url($src, PHP_URL_HOST)) === $own && str_starts_with((string) parse_url($src, PHP_URL_PATH), '/storage/');
    }

    /** The addresses the library gives out itself; needs no configuration. */
    public static function isOwnFile(string $src): bool
    {
        return preg_match('#(^|/)uploads/seo_media/#i', $src) === 1 || str_starts_with($src, '/storage/');
    }

    /** true = a readable image, false = there but empty or no image, null = no file. */
    private function fileAnswers(string $path): ?bool
    {
        if ($path === '') {
            return null;
        }
        $disk = Storage::disk('public');

        return $disk->exists($path) ? $this->optimization->isValidImageFile($disk->path($path)) : null;
    }

    private static function pathOf(string $src): string
    {
        return preg_match('#uploads/seo_media/[^?\#]+#i', $src, $m) === 1 ? $m[0] : '';
    }

    /**
     * The library rows of all images in one or two queries; the newest row wins when a path occurs twice.
     *
     * @param  list<ImageTag>  $tags
     * @return array{ids: array<int, SeoMedia>, paths: array<string, SeoMedia>}
     */
    private function library(array $tags): array
    {
        $own = array_filter($tags, static fn (array $t): bool => $t['src'] === '' ? $t['media_id'] > 0 : self::isSeoOpsAddress($t['src']));
        $ids = array_values(array_unique(array_filter(array_column($own, 'media_id'))));
        $paths = array_values(array_filter(array_map(static fn (array $t): string => self::pathOf($t['src']), $own)));
        $paths = array_values(array_unique([...$paths, ...array_map(rawurldecode(...), $paths)]));

        return [
            'ids' => $ids === [] ? [] : SeoMedia::query()->whereIn('id', $ids)->get()->keyBy('id')->all(),
            'paths' => $paths === [] ? [] : SeoMedia::query()->whereIn('path', $paths)->orderBy('id')->get()->keyBy('path')->all(),
        ];
    }
}
