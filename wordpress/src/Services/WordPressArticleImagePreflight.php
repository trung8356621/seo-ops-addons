<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services;

use App\Models\Site;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Media\Services\SeoImageOptimizationService;
use Omnichannel\Addons\Media\Support\NativeAgentImage;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException;
use Throwable;

/**
 * Looks at the real images of an article before anything is written to its WordPress post: the files in SEO-OPS, the
 * addresses that would go out, and what those addresses answer. A post never goes public with an image that is gone.
 *
 * @phpstan-type Problem array{role: string, media_id: int|null, url: string, reason: string, retryable: bool}
 */
final class WordPressArticleImagePreflight
{
    /** A person has to replace the image; the queue does not try again on its own (PublishFailureClassifier). */
    public const CODE_BROKEN = 'media_preflight_image_broken';

    /** WordPress did not take the image this time; the next attempt may work. */
    public const CODE_UPLOAD_FAILED = 'wp_image_upload_failed';

    public const ROLE_BODY = 'body';

    public const ROLE_FEATURED = 'featured';

    public const ROLE_GALLERY = 'gallery';

    private const PROBE_TIMEOUT_SECONDS = 12;

    private const PROBE_AT_ONCE = 5;

    /** @var array<string, string> address => ok|broken reason|'' (not known), for the two sends of one publish */
    private array $probed = [];

    public function __construct(
        private readonly SeoImageOptimizationService $optimization,
        private readonly ArticleMediaLocalService $articleMedia,
        private readonly WordPressLocalMediaSyncService $localMediaSync,
    ) {}

    /**
     * Images that only exist in SEO-OPS and whose file is gone, empty or unreadable. Reads the disk, writes nothing.
     *
     * @return list<Problem>
     */
    public function missingFiles(SeoArticle $article, string $html): array
    {
        $problems = [];
        foreach ($this->imageTags($html) as $tag) {
            $src = $tag['src'];
            if (! self::isSeoOpsAddress($src) && ! ($src === '' && $tag['media_id'] > 0)) {
                continue;
            }
            $media = $this->mediaFor($tag['media_id'], $src);
            if (! $media instanceof SeoMedia) {
                $problems[] = self::problem(self::ROLE_BODY, null, $src, 'không còn trong thư viện ảnh');
            } elseif (! $this->canBeSent($media)) {
                $problems[] = self::problem(self::ROLE_BODY, (int) $media->id, $src, 'file đã mất hoặc hỏng');
            }
        }
        foreach ($this->articleMedia->pendingImageRefs($article) as $ref) {
            $media = $ref['id'] > 0 ? SeoMedia::query()->find($ref['id']) : null;
            if ($media instanceof SeoMedia ? ! $this->canBeSent($media) : ($ref['id'] <= 0 && self::isSeoOpsAddress($ref['url']))) {
                $problems[] = self::problem($ref['role'], $media instanceof SeoMedia ? (int) $media->id : null, $ref['url'], 'file đã mất hoặc hỏng');
            }
        }

        return self::unique($problems);
    }

    /**
     * What is still wrong with the text that is about to go out: addresses of SEO-OPS, placeholders, dead images.
     *
     * @return array{problems: list<Problem>, unverified: list<string>, count: int}
     */
    public function inspectOutgoingHtml(string $html): array
    {
        $problems = [];
        $addresses = [];
        $tags = $this->imageTags($html);
        foreach ($tags as $tag) {
            $src = $tag['src'];
            if ($src === '' || $src === '#' || self::isPlaceholder($src)) {
                $problems[] = self::problem(self::ROLE_BODY, $tag['media_id'] ?: null, $src, 'chỉ là khung giữ chỗ, chưa có ảnh thật');
            } elseif (self::isSeoOpsAddress($src)) {
                // The upload did not give an address of WordPress; when the file is there, trying again can help.
                $problems[] = self::problem(self::ROLE_BODY, $tag['media_id'] ?: null, $src, 'vẫn dùng địa chỉ ảnh của SEO-OPS', retryable: true);
            } elseif (preg_match('#^https?://#i', $src) === 1) {
                $addresses[] = $src;
            }
        }
        $unverified = [];
        foreach ($this->probe($addresses) as $address => $verdict) {
            if ($verdict === '') {
                $unverified[] = $address;
            } elseif ($verdict !== 'ok') {
                $problems[] = self::problem(self::ROLE_BODY, null, $address, $verdict);
            }
        }

        return ['problems' => self::unique($problems), 'unverified' => $unverified, 'count' => count($tags)];
    }

    /**
     * Brings the featured and gallery images into the media library of WordPress while the post is still untouched, and
     * checks that the featured image opens. The post itself gets them after its text, as before.
     *
     * @return array{problems: list<Problem>, unverified: list<string>, featured: bool}
     */
    public function uploadAlbum(SeoArticle $article): array
    {
        $problems = [];
        $unverified = [];
        $featured = false;
        $article->loadMissing('site');
        foreach ($this->articleMedia->pendingImageRefs($article) as $ref) {
            $featured = $featured || $ref['role'] === self::ROLE_FEATURED;
            $address = self::isSeoOpsAddress($ref['url']) ? '' : $ref['url'];
            $media = $ref['id'] > 0 ? SeoMedia::query()->find($ref['id']) : null;
            if ($media instanceof SeoMedia && (int) $media->wp_attachment_id <= 0) {
                try {
                    $sent = $this->localMediaSync->syncAttachmentRef($article, (int) $media->id);
                } catch (PublishingGateBlockedException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    $sent = ['success' => false, 'message' => $e->getMessage()];
                }
                if (! ($sent['success'] ?? false) || (int) ($sent['attachment_id'] ?? 0) <= 0) {
                    $problems[] = self::problem($ref['role'], (int) $media->id, $ref['url'], 'chưa tải được lên WordPress: '.trim((string) ($sent['message'] ?? '')), retryable: true);

                    continue;
                }
                $address = trim((string) ($sent['wp_url'] ?? ''));
            } elseif ($ref['role'] === self::ROLE_FEATURED && $ref['id'] > 0 && $article->site instanceof Site) {
                $address = $this->localMediaSync->attachmentUrl($article->site, $media instanceof SeoMedia ? (int) $media->wp_attachment_id : $ref['id']);
            }
            if ($ref['role'] !== self::ROLE_FEATURED) {
                continue;
            }
            $verdict = $address === '' ? '' : ($this->probe([$address])[$address] ?? '');
            if ($verdict === '') {
                $unverified[] = $address !== '' ? $address : 'ảnh đại diện';
            } elseif ($verdict !== 'ok') {
                $problems[] = self::problem(self::ROLE_FEATURED, $media instanceof SeoMedia ? (int) $media->id : null, $address, $verdict);
            }
        }

        return ['problems' => self::unique($problems), 'unverified' => $unverified, 'featured' => $featured];
    }

    /**
     * @param  list<Problem>  $problems
     * @param  list<string>  $details  what the upload itself answered
     * @return array{success: false, message: string, error_code: string, failed_stage: string, image_problems: list<Problem>}
     */
    public function refusal(SeoArticle $article, array $problems, array $details = []): array
    {
        $parts = [];
        foreach ([self::ROLE_BODY => 'ảnh thân', self::ROLE_FEATURED => 'ảnh đại diện', self::ROLE_GALLERY => 'ảnh album'] as $role => $label) {
            $own = array_values(array_filter($problems, static fn (array $p): bool => $p['role'] === $role));
            if ($own !== []) {
                $parts[] = count($own).' '.$label.' lỗi ('.implode('; ', array_map(self::describe(...), array_slice($own, 0, 5))).(count($own) > 5 ? '; …' : '').')';
            }
        }
        $retryable = $problems !== [] && array_filter($problems, static fn (array $p): bool => ! $p['retryable']) === [];

        return [
            'success' => false,
            'message' => 'Chưa gửi lên WordPress: '.implode(', ', $parts).'. '
                .((int) ($article->wordpressLink?->wp_post_id ?? 0) > 0 ? 'Bài đang có trên WordPress được giữ nguyên.' : 'Chưa tạo bài trên WordPress.')
                .($retryable ? '' : ' Hãy thay ảnh lỗi rồi gửi lại.')
                .($details === [] ? '' : ' Chi tiết: '.mb_strimwidth(implode(' | ', $details), 0, 300, '…')),
            'error_code' => $retryable ? self::CODE_UPLOAD_FAILED : self::CODE_BROKEN,
            'failed_stage' => 'image_preflight',
            'image_problems' => $problems,
        ];
    }

    /** Has a readable file, is on WordPress already, or can be fetched again from where it came from. */
    private function canBeSent(SeoMedia $media): bool
    {
        if (NativeAgentImage::isHeld($media) || (int) $media->wp_attachment_id > 0) {
            return true;
        }
        $path = ltrim(str_replace('\\', '/', (string) $media->path), '/');
        if ($path !== '' && Storage::disk('public')->exists($path)) {
            return $this->optimization->isValidImageFile(Storage::disk('public')->path($path));
        }
        $origin = trim((string) $media->url);

        return filter_var($origin, FILTER_VALIDATE_URL) !== false && ! self::isSeoOpsAddress($origin);
    }

    private function mediaFor(int $mediaId, string $src): ?SeoMedia
    {
        $media = $mediaId > 0 ? SeoMedia::query()->find($mediaId) : null;
        if ($media instanceof SeoMedia || preg_match('#uploads/seo_media/[^?\#]+#i', $src, $m) !== 1) {
            return $media;
        }

        return SeoMedia::query()->whereIn('path', array_unique([$m[0], rawurldecode($m[0])]))->orderByDesc('id')->first();
    }

    /** @return list<array{src: string, media_id: int}> */
    private function imageTags(string $html): array
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $tags);

        return array_map(static fn (string $tag): array => [
            'src' => preg_match('/(?<![\w-])src\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/i', $tag, $m) === 1
                ? trim(html_entity_decode((string) end($m), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : '',
            'media_id' => preg_match('/\bdata-seo-media-id\s*=\s*["\']?(\d+)/i', $tag, $id) === 1 ? (int) $id[1] : 0,
        ], $tags[0]);
    }

    /**
     * Only an answer that proves the image is dead counts against it. A timeout, a refusal or a server error says
     * nothing about the image: '' = not known.
     *
     * @param  list<string>  $addresses
     * @return array<string, string>
     */
    private function probe(array $addresses): array
    {
        $addresses = array_values(array_unique($addresses));
        $open = array_values(array_filter($addresses, fn (string $a): bool => ($this->probed[$a] ?? '') !== 'ok' && $this->articleMedia->isSafeRemoteImageUrl($a)));
        foreach (array_chunk($open, self::PROBE_AT_ONCE) as $chunk) {
            try {
                $answers = Http::pool(static fn (Pool $pool): array => array_map(
                    static fn (string $a) => $pool->timeout(self::PROBE_TIMEOUT_SECONDS)->connectTimeout(5)->get($a),
                    $chunk,
                ));
            } catch (Throwable) {
                $answers = [];
            }
            foreach ($chunk as $i => $address) {
                $this->probed[$address] = self::verdict($answers[$i] ?? null);
            }
        }

        return array_combine($addresses, array_map(fn (string $a): string => $this->probed[$a] ?? '', $addresses));
    }

    private static function verdict(mixed $answer): string
    {
        if (! $answer instanceof Response) {
            return '';
        }
        if (in_array($answer->status(), [404, 410], true)) {
            return 'địa chỉ ảnh trả lỗi '.$answer->status();
        }
        if ($answer->status() !== 200) {
            return '';
        }
        $body = $answer->body();
        if ($body === '') {
            return 'file ảnh rỗng (0 byte)';
        }
        $type = strtolower($answer->header('Content-Type'));
        if (@getimagesizefromstring($body) !== false || str_contains($type, 'svg')) {
            return 'ok';
        }

        return str_starts_with($type, 'text/html') ? 'địa chỉ không trả về ảnh' : '';
    }

    private static function isPlaceholder(string $src): bool
    {
        return preg_match('#placeholder-loading|^data:image/svg#i', $src) === 1;
    }

    /** An address that only works while SEO-OPS serves the file. */
    public static function isSeoOpsAddress(string $src): bool
    {
        if (preg_match('#(^|/)uploads/seo_media/#i', $src) === 1 || str_starts_with($src, '/storage/')) {
            return true;
        }
        $own = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $own !== '' && strtolower((string) parse_url($src, PHP_URL_HOST)) === $own && str_starts_with((string) parse_url($src, PHP_URL_PATH), '/storage/');
    }

    /** @return Problem */
    private static function problem(string $role, ?int $mediaId, string $url, string $reason, bool $retryable = false): array
    {
        return ['role' => $role, 'media_id' => $mediaId, 'url' => $url, 'reason' => $reason, 'retryable' => $retryable];
    }

    /** @param  Problem  $problem */
    private static function describe(array $problem): string
    {
        $name = $problem['media_id'] !== null ? '#'.$problem['media_id'] : mb_strimwidth(basename((string) parse_url($problem['url'], PHP_URL_PATH)) ?: 'không có địa chỉ', 0, 80, '…');

        return $name.' '.mb_strimwidth($problem['reason'], 0, 200, '…');
    }

    /**
     * @param  list<Problem>  $problems
     * @return list<Problem>
     */
    private static function unique(array $problems): array
    {
        $seen = [];
        foreach ($problems as $p) {
            $seen[$p['role'].'|'.($p['media_id'] ?? $p['url'])] ??= $p;
        }

        return array_values($seen);
    }
}
