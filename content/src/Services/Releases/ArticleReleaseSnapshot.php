<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\Releases;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRelease;
use Omnichannel\Addons\Content\Models\SeoFaq;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\WordPress\Support\WordPressImageUrl;

/**
 * Everything of an article that a reader or WordPress gets, with two hashes: one for the text, one for the rest.
 * Scores, dates and sync marks are left out: they are worked out from the content, they are not content.
 *
 * Images are known by their library record and the bytes of the file, not by their address: a sync replaces the
 * address, and a file can be replaced behind the same address.
 */
final class ArticleReleaseSnapshot
{
    private const C = 'omi_seo_ai';

    private const ATTRIBUTES = ['content_type', 'category_ids', 'wp_parent_id', 'loai_san_pham', 'gallery_description'];

    /**
     * @param  string|null  $body  the text to use instead of the one in the article (after a sync SEO-OPS empties it)
     * @return array{title: string, body: string, body_hash: string, rest_hash: string, snapshot: array<string, mixed>}
     */
    public function of(SeoArticle $article, ?string $body = null, ?SeoArticleRelease $previous = null): array
    {
        $article = SeoArticle::query()->findOrFail((int) $article->getKey());
        $meta = $article->articleMetas()->whereIn('meta_key', [...self::ATTRIBUTES, 'seo_meta_description', 'meta_description', 'seo_focus_keyword'])->pluck('meta_value', 'meta_key');
        $body = trim($body ?? (string) $article->body);
        $title = trim((string) $article->title);

        preg_match_all('/<img\b[^>]*>/iu', $body, $m);
        $inBody = array_map(static fn (string $tag): array => ['role' => 'body', 'url' => self::attribute($tag, 'src'), 'alt' => self::attribute($tag, 'alt')], $m[0]);
        $album = app(ArticleMediaLocalService::class)->resolveProductAlbum($article);
        $featured = trim((string) $article->articleMetas()->where('meta_key', 'wp_featured_image_url')->value('meta_value'));
        $outside = array_map(static fn (array $i): array => ['role' => (string) $i['url'] === $featured ? 'featured' : 'album', 'url' => (string) $i['url'], 'alt' => ''], $album);
        $images = $this->identify([...$inBody, ...$outside], $previous);

        $at = 0;
        $normal = (string) preg_replace_callback('/<img\b[^>]*>/iu', static function () use ($images, &$at): string {
            $image = $images[$at++];

            return '<img '.$image['key'].' '.$image['alt'].'>';
        }, $body);
        $normal = trim((string) preg_replace('/\s+/u', ' ', $normal));

        $snapshot = [
            'slug' => trim((string) $article->slug),
            'meta_description' => trim((string) ($meta['seo_meta_description'] ?? $meta['meta_description'] ?? '')),
            'focus_keyword' => trim((string) ($meta['seo_focus_keyword'] ?? '')),
            'faqs' => SeoFaq::query()->where('article_id', (int) $article->id)->orderBy('sort_order')->orderBy('id')->get(['question', 'answer'])
                ->map(static fn (SeoFaq $f): array => ['question' => trim((string) $f->question), 'answer' => trim((string) $f->answer)])->all(),
            'parent_id' => (int) $article->parent_id,
            'attributes' => array_map(static fn (string $k): string => trim((string) ($meta[$k] ?? '')), array_combine(self::ATTRIBUTES, self::ATTRIBUTES)),
            'images' => $images,
        ];
        $rest = ['title' => $title, 'images' => array_values(array_map(
            static fn (array $i): string => $i['role'].' '.$i['key'],
            array_filter($images, static fn (array $i): bool => $i['role'] !== 'body'),
        ))] + $snapshot;

        return [
            'title' => $title, 'body' => $body, 'snapshot' => $snapshot,
            'body_hash' => hash('sha256', $normal),
            'rest_hash' => hash('sha256', (string) json_encode($rest, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        ];
    }

    /**
     * Hash of what the text says, for the case where the HTML differs: {@see ArticleContentMeaning}.
     *
     * @param  list<array<string, mixed>>  $images  the images of the snapshot that belongs to this text
     */
    public static function meaning(string $body, array $images): string
    {
        return ArticleContentMeaning::hash($body, array_values(array_map(
            static fn (array $i): string => (string) ($i['key'] ?? ''),
            array_filter($images, static fn (array $i): bool => ($i['role'] ?? '') === 'body'),
        )));
    }

    /**
     * Hash of everything but the text, for the case where the stored value differs and says the same: the editor saves
     * "no category" as an empty list. The hash of a stored release never changes, so older approvals keep standing.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function restMeaning(string $title, array $snapshot): string
    {
        $attributes = self::attributes($snapshot);
        $images = array_filter((array) ($snapshot['images'] ?? []), static fn (array $i): bool => ($i['role'] ?? '') !== 'body');

        return hash('sha256', (string) json_encode([
            mb_substr($title, 0, 500), $snapshot['slug'] ?? '', $snapshot['meta_description'] ?? '', $snapshot['focus_keyword'] ?? '',
            array_map(static fn (array $f): array => [$f['question'] ?? '', $f['answer'] ?? ''], (array) ($snapshot['faqs'] ?? [])),
            (int) ($snapshot['parent_id'] ?? 0), $attributes,
            array_values(array_map(static fn (array $i): string => ($i['role'] ?? '').' '.($i['key'] ?? ''), $images)),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** @return array<string, string> the attributes that say something, in a fixed order */
    public static function attributes(array $snapshot): array
    {
        $said = array_filter(array_map(
            static fn (mixed $v): string => in_array(trim((string) $v), ['[]', '{}', 'null'], true) ? '' : trim((string) $v),
            (array) ($snapshot['attributes'] ?? []),
        ), static fn (string $v): bool => $v !== '');
        ksort($said);

        return $said;
    }

    /**
     * @param  list<array{role: string, url: string, alt: string}>  $images
     * @return list<array<string, mixed>>
     */
    private function identify(array $images, ?SeoArticleRelease $previous): array
    {
        $paths = [];
        foreach ($images as $i) {
            $path = (string) parse_url($i['url'], PHP_URL_PATH);
            $paths[$i['url']] = str_contains($path, '/storage/') ? rawurldecode(substr($path, strpos($path, '/storage/') + 9)) : null;
        }
        $db = DB::connection(self::C);
        $byPath = $db->table('seo_media')->whereIn('path', array_values(array_filter($paths)))->orderByDesc('id')->pluck('id', 'path');
        $byUrl = $db->table('seo_media_meta')->where('meta_key', 'wp_url')->whereIn('meta_value', array_keys($paths))->orderByDesc('media_id')->pluck('media_id', 'meta_value');
        $files = $db->table('seo_media')->whereIn('id', [...$byPath->values(), ...$byUrl->values()])->pluck('path', 'id');
        // A file that was cleaned up after the sync is still the file of the release before.
        $known = collect($previous?->snapshot['images'] ?? [])->whereNotNull('sha256')->pluck('sha256', 'media_id');

        return array_map(function (array $i) use ($paths, $byPath, $byUrl, $files, $known): array {
            $id = (int) (($paths[$i['url']] !== null ? ($byPath[$paths[$i['url']]] ?? null) : null) ?? $byUrl[$i['url']] ?? 0);
            $sha = $id > 0 ? ($this->fileHash((string) ($files[$id] ?? '')) ?? $known[$id] ?? null) : null;
            $address = WordPressImageUrl::toFullSize($i['url']);

            return $i + [
                'media_id' => $id ?: null, 'sha256' => $sha,
                'key' => $id > 0 ? 'media:'.$id.':'.$sha : 'url:'.mb_strtolower(parse_url($address, PHP_URL_HOST).parse_url($address, PHP_URL_PATH)),
            ];
        }, $images);
    }

    private function fileHash(string $path): ?string
    {
        $disk = Storage::disk('public');

        return $path !== '' && $disk->exists($path) ? (hash_file('sha256', $disk->path($path)) ?: null) : null;
    }

    private static function attribute(string $tag, string $name): string
    {
        return preg_match('/\s'.$name.'\s*=\s*(["\'])(.*?)\1/isu', $tag, $m) === 1 ? trim(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }
}
