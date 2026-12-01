<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Services;

use Omnichannel\Addons\Content\Models\SeoArticle;

/**
 * Article media library entries for original inline images that body regeneration could not place
 * with confidence (see InlineArticleImagePreservationService). Stored on the article itself
 * (article_meta, owned by Media) — no file is deleted, copied or re-uploaded; the original URL and
 * markup are kept so the image can be inserted manually from the Editor Images tab / media picker.
 *
 * Idempotent across repeated Rewrite runs: entries are keyed by image identity (media id / src path),
 * merged with earlier runs, and dropped as soon as the image is back in the article body.
 */
final class RewriteUnmatchedImageRetentionService
{
    public const META_KEY = 'media_rewrite_unmatched_images';

    public function __construct(
        private readonly InlineArticleImagePreservationService $preservation,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $unmatched  `unmatched` of InlineArticleImagePreservationService::restore()
     * @return array{retained: int, added: int, released: int}
     */
    public function retain(SeoArticle $article, array $unmatched, string $persistedBodyHtml): array
    {
        $existing = $this->entries($article);
        $bodyIdentities = array_flip($this->preservation->imageIdentities($persistedBodyHtml));
        $now = now()->toIso8601String();

        $byKey = [];
        foreach ($existing as $entry) {
            $byKey[(string) $entry['key']] = $entry;
        }

        $added = 0;
        foreach ($unmatched as $item) {
            $src = trim((string) ($item['src'] ?? ''));
            $identities = array_values(array_filter(array_map('strval', (array) ($item['identities'] ?? []))));
            if ($src === '' || $identities === []) {
                continue;
            }
            $key = $this->entryKey($identities);
            if (isset($byKey[$key])) {
                $byKey[$key]['last_seen_at'] = $now;
                continue;
            }
            foreach ($byKey as $entryKey => $entry) {
                if (array_intersect($identities, (array) ($entry['identities'] ?? [])) !== []) {
                    $byKey[$entryKey]['last_seen_at'] = $now;
                    continue 2;
                }
            }
            $byKey[$key] = [
                'key' => $key,
                'src' => $src,
                'wp_attachment_id' => (int) ($item['media_id'] ?? 0) > 0 ? (int) $item['media_id'] : null,
                'alt' => (string) ($item['alt'] ?? ''),
                'title' => (string) ($item['title'] ?? ''),
                'caption' => (string) ($item['caption'] ?? ''),
                'html' => (string) ($item['html'] ?? ''),
                'source_heading' => (string) ($item['heading'] ?? ''),
                'source_parent_heading' => (string) ($item['parent_heading'] ?? ''),
                'source_level' => (int) ($item['level'] ?? 2),
                'reason' => (string) ($item['reason'] ?? ''),
                'identities' => $identities,
                'first_seen_at' => $now,
                'last_seen_at' => $now,
            ];
            $added++;
        }

        $kept = [];
        $released = 0;
        foreach ($byKey as $entry) {
            if (array_intersect((array) ($entry['identities'] ?? []), array_keys($bodyIdentities)) !== []) {
                $released++;
                continue;
            }
            $kept[] = $entry;
        }

        if ($kept === [] && $existing === []) {
            return ['retained' => 0, 'added' => 0, 'released' => 0];
        }

        $this->write($article, $kept);

        return ['retained' => count($kept), 'added' => $added, 'released' => $released];
    }

    /**
     * Retained images that are not (or no longer) in the given body — what the Editor should offer.
     *
     * @return list<array<string, mixed>>
     */
    public function availableFor(SeoArticle $article, ?string $bodyHtml = null): array
    {
        $entries = $this->entries($article);
        if ($entries === []) {
            return [];
        }
        $body = $bodyHtml ?? (string) ($article->body ?? '');
        $bodyIdentities = $this->preservation->imageIdentities($body);

        return array_values(array_filter(
            $entries,
            static fn (array $entry): bool => array_intersect((array) ($entry['identities'] ?? []), $bodyIdentities) === [],
        ));
    }

    /** @return list<array<string, mixed>> */
    public function entries(SeoArticle $article): array
    {
        $raw = $article->articleMetas()->where('meta_key', self::META_KEY)->value('meta_value');
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_filter(
            $decoded,
            static fn (mixed $entry): bool => is_array($entry) && trim((string) ($entry['src'] ?? '')) !== '' && trim((string) ($entry['key'] ?? '')) !== '',
        ));
    }

    /** @param list<array<string, mixed>> $entries */
    private function write(SeoArticle $article, array $entries): void
    {
        $article->articleMetas()->updateOrCreate(
            ['meta_key' => self::META_KEY],
            ['meta_value' => json_encode(array_values($entries), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
        );
        $article->unsetRelation('articleMetas');
    }

    /** @param list<string> $identities */
    private function entryKey(array $identities): string
    {
        $media = array_values(array_filter($identities, static fn (string $id): bool => str_starts_with($id, 'media:')));

        return 'img_'.substr(hash('sha256', $media[0] ?? $identities[0]), 0, 16);
    }
}
