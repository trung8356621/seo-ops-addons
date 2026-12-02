<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence;

use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchFoundation\Models\KeywordMeta;
use Omnichannel\Addons\SearchFoundation\Services\KeywordMetaRepository;

/**
 * Site-scoped Vocabulary System Tag — durable inventory role, orthogonal to Focus/Anchor/Suggest type.
 */
final class VocabularySystemTagService
{
    public const META_VALUE = '1';

    public function __construct(
        private readonly KeywordMetaRepository $metaRepository,
    ) {}

    public function metaKey(int $siteId): string
    {
        return KeywordMetaKey::siteSystemTagVocabulary($siteId);
    }

    public function stamp(Keyword $keyword, int $siteId): void
    {
        if ($siteId <= 0 || (int) $keyword->id <= 0) {
            return;
        }

        $this->metaRepository->set((int) $keyword->id, $this->metaKey($siteId), self::META_VALUE);
    }

    public function has(Keyword $keyword, int $siteId): bool
    {
        if ($siteId <= 0 || (int) $keyword->id <= 0) {
            return false;
        }

        $value = trim((string) ($this->metaRepository->get((int) $keyword->id, $this->metaKey($siteId)) ?? ''));

        return $value !== '';
    }

    public function hasAnySite(Keyword $keyword): bool
    {
        if ((int) $keyword->id <= 0) {
            return false;
        }

        if ($keyword->relationLoaded('metas')) {
            foreach ($keyword->metas as $meta) {
                $key = (string) ($meta->meta_key ?? '');
                if (str_contains($key, '.system_tag.vocabulary')) {
                    return trim((string) ($meta->meta_value ?? '')) !== '';
                }
            }

            return false;
        }

        return KeywordMeta::query()
            ->where('keyword_id', (int) $keyword->id)
            ->where('meta_key', 'like', 'site.%.system_tag.vocabulary')
            ->whereNotNull('meta_value')
            ->where('meta_value', '!=', '')
            ->exists();
    }

    /**
     * Phrases tagged Vocabulary for a site (fallback when article_meta is gone).
     *
     * @return list<string>
     */
    public function phrasesForSite(int $siteId, int $limit = 80): array
    {
        if ($siteId <= 0 || $limit <= 0) {
            return [];
        }

        $keywordIds = KeywordMeta::query()
            ->where('meta_key', $this->metaKey($siteId))
            ->whereNotNull('meta_value')
            ->where('meta_value', '!=', '')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('keyword_id');

        if ($keywordIds->isEmpty()) {
            return [];
        }

        $phrases = [];
        $seen = [];
        $rows = Keyword::query()
            ->whereIn('id', $keywordIds->all())
            ->get(['id', 'phrase']);

        foreach ($rows as $keyword) {
            if (! $keyword instanceof Keyword) {
                continue;
            }
            $phrase = trim(Keyword::decodePhrase((string) $keyword->phrase));
            $norm = mb_strtolower($phrase);
            if ($phrase === '' || isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $phrases[] = $phrase;
        }

        return $phrases;
    }
}
