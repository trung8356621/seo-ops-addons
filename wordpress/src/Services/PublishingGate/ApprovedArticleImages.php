<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\PublishingGate;

use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Enums\ArticleReviewStatus;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService as Media;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\WordPress\Services\WordPressMediaLibraryService;

/** Which approved articles show an image of the WordPress library? Changing the image would change those articles. */
final class ApprovedArticleImages
{
    private const C = 'omi_seo_ai';

    /** @var array<int, list<array{id: int, title: string, text: string, ids: list<int>}>> */
    private array $sites = [];

    /**
     * @param  array<int, string|null>  $attachments  id of the image in WordPress => its address, when known
     * @return list<array{id: int, title: string}>
     */
    public function using(Site $site, array $attachments, ?int $exceptArticleId = null): array
    {
        $articles = $this->sites[(int) $site->id] ??= $this->load((int) $site->id);
        if ($articles === []) {
            return [];
        }
        $found = [];
        foreach ($attachments as $id => $url) {
            $pattern = $this->pattern($site, (int) $id, $url);
            foreach ($articles as $a) {
                if ($a['id'] !== $exceptArticleId && (in_array((int) $id, $a['ids'], true) || preg_match($pattern, $a['text']) === 1)) {
                    $found[$a['id']] = ['id' => $a['id'], 'title' => $a['title']];
                }
            }
        }

        return array_values($found);
    }

    private function pattern(Site $site, int $id, ?string $url): string
    {
        // SEO-OPS may hold its own copy of the image, and an article may still show that copy.
        $copies = SeoMedia::query()->where('site_id', (int) $site->id)->where('wp_attachment_id', $id)->pluck('path', 'id');
        $media = $copies->keys()->all();
        $urls = $media === [] ? [] : DB::connection(self::C)->table('seo_media_meta')->whereIn('media_id', $media)->where('meta_key', 'wp_url')->pluck('meta_value')->all();
        $urls = array_filter([$url, ...$urls]);
        if ($urls === []) {
            $urls = array_filter([(string) (app(WordPressMediaLibraryService::class)->fetchAttachmentById($site, $id)['url'] ?? '')]);
        }
        $any = ['wp-image-'.$id.'\b', 'attachment[-_]id["\']?\s*[=:]\s*["\']?'.$id.'\b'];
        foreach ($media as $own) {
            $any[] = 'data-seo-media-id=["\']'.(int) $own.'["\']';
        }
        foreach ([...$urls, ...$copies->filter()->values()->all()] as $u) {
            $name = preg_replace('/(?:-\d+x\d+|-scaled)?\.[a-z0-9]+$/i', '', rawurldecode(basename((string) parse_url($u, PHP_URL_PATH))));
            if ($name !== '' && $name !== null) {
                $any[] = '\/'.preg_quote($name, '~').'(?:-\d+x\d+|-scaled)?\.[a-z0-9]+';
            }
        }

        return '~'.implode('|', $any).'~i';
    }

    /** @return list<array{id: int, title: string, text: string, ids: list<int>}> */
    private function load(int $siteId): array
    {
        $db = DB::connection(self::C);

        return SeoArticle::query()->where('site_id', $siteId)->whereIn('review_status', [ArticleReviewStatus::Approved->value, ArticleReviewStatus::Archived->value])
            ->get(['id', 'title', 'body'])->map(static function (SeoArticle $a) use ($db): array {
                $release = ArticleReleaseRecorder::latest((int) $a->id);
                $meta = $a->articleMetas()->whereIn('meta_key', [Media::META_FEATURED_URL, Media::META_PRODUCT_GALLERY, Media::META_FEATURED_ATTACHMENT_ID, Media::META_PRODUCT_GALLERY_IDS])->pluck('meta_value', 'meta_key');
                $gallery = json_decode((string) ($meta[Media::META_PRODUCT_GALLERY_IDS] ?? ''), true);

                return [
                    'id' => (int) $a->id, 'title' => (string) $a->title,
                    'ids' => array_values(array_filter(array_map('intval', [$meta[Media::META_FEATURED_ATTACHMENT_ID] ?? 0, ...(is_array($gallery) ? array_filter($gallery, 'is_scalar') : [])]))),
                    'text' => rawurldecode(implode("\n", [
                        (string) $a->body, (string) $release?->body, json_encode($release?->snapshot['images'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        (string) ($meta[Media::META_FEATURED_URL] ?? ''), (string) ($meta[Media::META_PRODUCT_GALLERY] ?? ''),
                        (string) $db->table('article_wp_content_cache')->where('article_id', (int) $a->id)->value('rendered_html'),
                    ])),
                ];
            })->all();
    }
}
