<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Foundation;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use Omnichannel\Addons\SearchFoundation\Models\Keyword;
use Omnichannel\Addons\SearchFoundation\Support\InternalAnchorKeywordFilter;
use Omnichannel\Addons\SearchIntelligence\Filament\Resources\KeywordResource;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordUiInventoryQuery;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordWorkspace\KeywordWorkspaceLanguageScope;

/**
 * Foundation Initialization inventory = Dictionary/anchor scope ∪ site focus keywords (main article meta).
 *
 * {@see KeywordUiInventoryQuery} semantics are unchanged; this service only extends the Foundation survey set.
 */
final class FoundationInventoryQuery
{
    private const C = 'omi_seo_ai';

    private function dictionary(): object
    {
        return app(KeywordUiInventoryQuery::class);
    }

    /**
     * @param  list<string>|null  $languageVariants
     * @return Builder<Keyword>
     */
    public function baseQuery(?int $siteId, ?array $languageVariants = null): Builder
    {
        if ($siteId === null || $siteId <= 0) {
            return Keyword::on(self::C)->whereRaw('0 = 1');
        }

        $union = $this->dictionary()->baseQuery($siteId, $languageVariants)->select('keywords.id')->toBase()
            ->union($this->focusScopedQuery($siteId, $languageVariants)->select('keywords.id')->toBase());

        $ids = DB::connection(self::C)->query()->fromSub($union, 'foundation_kw')->select('id');

        return Keyword::on(self::C)->whereIn('keywords.id', $ids);
    }

    /**
     * @param  list<string>|null  $languageVariants
     */
    public function count(?int $siteId, ?array $languageVariants = null): int
    {
        if ($siteId === null || $siteId <= 0) {
            return 0;
        }

        return (int) $this->baseQuery($siteId, $languageVariants)->count();
    }

    /**
     * @param  list<string>|null  $languageVariants
     * @return list<int>
     */
    public function keywordIds(?int $siteId, ?array $languageVariants = null): array
    {
        if ($siteId === null || $siteId <= 0) {
            return [];
        }

        return $this->baseQuery($siteId, $languageVariants)
            ->pluck('keywords.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  list<string>|null  $languageVariants
     * @return array{focus_only: int, anchor_only: int, focus_and_anchor: int, total: int}
     */
    public function roleBreakdown(int $siteId, ?array $languageVariants = null): array
    {
        $anchor = array_fill_keys($this->dictionary()->keywordIds($siteId, $languageVariants), true);
        $focus = array_fill_keys($this->focusKeywordIds($siteId, $languageVariants), true);
        $focusOnly = $anchorOnly = $both = 0;
        foreach ($focus as $id => $_) {
            if (isset($anchor[$id])) {
                $both++;
            } else {
                $focusOnly++;
            }
        }
        foreach ($anchor as $id => $_) {
            if (! isset($focus[$id])) {
                $anchorOnly++;
            }
        }

        return [
            'focus_only' => $focusOnly,
            'anchor_only' => $anchorOnly,
            'focus_and_anchor' => $both,
            'total' => $focusOnly + $anchorOnly + $both,
        ];
    }

    /**
     * @param  list<int>  $keywordIds
     * @return array<int, list<string>>
     */
    public function rolesForKeywordIds(int $siteId, array $keywordIds, ?array $languageVariants = null): array
    {
        if ($keywordIds === []) {
            return [];
        }
        $anchor = array_fill_keys($this->dictionary()->keywordIds($siteId, $languageVariants), true);
        $focus = array_fill_keys($this->focusKeywordIds($siteId, $languageVariants), true);
        $out = [];
        foreach ($keywordIds as $id) {
            $id = (int) $id;
            $roles = [];
            if (isset($anchor[$id])) {
                $roles[] = 'anchor';
            }
            if (isset($focus[$id])) {
                $roles[] = 'focus';
            }
            $out[$id] = $roles;
        }

        return $out;
    }

    /**
     * @param  list<string>|null  $languageVariants
     * @return list<int>
     */
    private function focusKeywordIds(int $siteId, ?array $languageVariants): array
    {
        return $this->focusScopedQuery($siteId, $languageVariants)
            ->pluck('keywords.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Site focus keywords: main_article_id meta → non-deleted article on this site (+ Dictionary filters).
     *
     * @param  list<string>|null  $languageVariants
     * @return Builder<Keyword>
     */
    private function focusScopedQuery(int $siteId, ?array $languageVariants): Builder
    {
        $metaKey = KeywordMetaKey::siteMainArticleId($siteId);
        $query = KeywordResource::excludeStagingSuggestTypes(Keyword::on(self::C))
            ->whereHas(
                'metas',
                static fn (Builder $meta): Builder => $meta
                    ->where('meta_key', $metaKey)
                    ->whereNotNull('meta_value')
                    ->where('meta_value', '!=', '')
                    ->whereRaw('CAST(meta_value AS INTEGER) > 0'),
            )
            ->whereExists(static function ($sub) use ($siteId, $metaKey, $languageVariants): void {
                $sub->selectRaw('1')
                    ->from('keyword_meta as km')
                    ->join('articles as a', 'a.id', '=', DB::raw('CAST(km.meta_value AS INTEGER)'))
                    ->whereColumn('km.keyword_id', 'keywords.id')
                    ->where('km.meta_key', $metaKey)
                    ->where('a.site_id', $siteId)
                    ->whereNull('a.deleted_at')
                    ->when(
                        $languageVariants !== null && $languageVariants !== [],
                        static fn ($q) => $q->whereIn('a.language', $languageVariants),
                    );
            });

        if ($languageVariants !== null && $languageVariants !== []) {
            $query = KeywordWorkspaceLanguageScope::applyToKeywordQuery($query, $languageVariants, $siteId);
        }

        $query = KeywordResource::applyMinimumKeywordWordCount($query);

        return InternalAnchorKeywordFilter::applyExcludeLinkLikePhrases($query);
    }
}