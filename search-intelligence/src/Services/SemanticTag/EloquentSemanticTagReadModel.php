<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\SemanticTag;

use Omnichannel\Addons\SearchIntelligence\Contracts\SemanticTagReadModel;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTag;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSemanticTagKeyword;

final class EloquentSemanticTagReadModel implements SemanticTagReadModel
{
    public function tagsForKeywords(int $siteId, string $language, array $keywordIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $keywordIds),
            static fn (int $id): bool => $id > 0,
        )));
        if ($siteId <= 0 || $ids === []) {
            return [];
        }

        $tags = SeoSemanticTag::query()
            ->where('site_id', $siteId)
            ->where('language', $language)
            ->whereHas('memberships', static function ($q) use ($siteId, $ids): void {
                $q->where('site_id', $siteId)->whereIn('keyword_id', $ids);
            })
            ->with(['memberships' => static function ($q) use ($siteId, $ids): void {
                $q->where('site_id', $siteId)->whereIn('keyword_id', $ids);
            }])
            ->orderBy('id')
            ->get();

        $out = [];
        foreach ($tags as $tag) {
            foreach ($tag->memberships as $membership) {
                $out[(int) $membership->keyword_id][] = [
                    'id' => (int) $tag->id,
                    'label' => (string) $tag->label,
                    'label_key' => (string) $tag->label_key,
                ];
            }
        }

        return $out;
    }

    public function find(int $siteId, string $language, int $tagId): ?array
    {
        if ($siteId <= 0 || $tagId <= 0) {
            return null;
        }
        $tag = SeoSemanticTag::query()
            ->whereKey($tagId)
            ->where('site_id', $siteId)
            ->where('language', $language)
            ->first();
        if (! $tag instanceof SeoSemanticTag) {
            return null;
        }

        return [
            'id' => (int) $tag->id,
            'site_id' => (int) $tag->site_id,
            'language' => (string) $tag->language,
            'label' => (string) $tag->label,
            'label_key' => (string) $tag->label_key,
            'keyword_ids' => $tag->memberships()
                ->where('site_id', $siteId)
                ->orderBy('keyword_id')
                ->pluck('keyword_id')
                ->map(static fn ($id): int => (int) $id)
                ->all(),
        ];
    }
}
