<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\Content\Enums\ContentType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Seo\Support\SeoAccessControl;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\Content\Support\Utf8Sanitizer;
use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;

final class PromptLoaiSanPhamOptionsService
{
    /**
     * @return array<int, string>
     */
    public function siteOptionsForUser(): array
    {
        $query = Site::query()->orderBy('domain');

        if (SeoAccessControl::shouldScopeToAccountOwner()) {
            $query->where('user_id', SeoAccessControl::accountSiteOwnerId());
        }

        return $query
            ->get()
            ->mapWithKeys(static function (Site $site): array {
                $domain = trim((string) $site->domain);

                return [(int) $site->id => $domain !== '' ? $domain : 'Site #'.$site->id];
            })
            ->all();
    }

    /**
     * Danh mục product_cat đã đồng bộ (content_type = product + wp_is_term) theo site.
     *
     * @return array<int, string> article_id => label
     */
    public function productCategoryOptionsForSite(?int $siteId): array
    {
        return array_column($this->productCategoryRowsForSite($siteId), 'label', 'id');
    }

    /**
     * The same list with the WordPress term id: that is the id an article keeps for its categories.
     *
     * @return list<array{id: int, label: string, wp_id: int}>
     */
    public function productCategoryRowsForSite(?int $siteId): array
    {
        if ($siteId === null || $siteId <= 0) {
            return [];
        }

        return $this->productCategoryQuery($siteId)
            ->with('wordpressLink')
            ->orderBy('title')
            ->get()
            ->map(static function (SeoArticle $article): array {
                $title = trim((string) ($article->title ?? ''));
                $wpId = (int) ($article->wordpressLink?->wp_post_id ?? 0);
                $label = $title !== '' ? $title : 'Danh mục #'.$article->id;
                if ($wpId > 0) {
                    $label .= ' (WP #'.$wpId.')';
                }

                return ['id' => (int) $article->id, 'label' => $label, 'wp_id' => $wpId];
            })
            ->values()
            ->all();
    }

    /**
     * The product categories the article is filed under (Publish tab / WordPress), in its own order. Read only.
     *
     * @return array<int, string> article_id of the category => label
     */
    public function productCategoriesOfArticle(SeoArticle $article): array
    {
        $article->loadMissing('articleMetas');
        $meta = static fn (string $key): string => trim((string) ($article->articleMetas->firstWhere('meta_key', $key)?->meta_value ?? ''));
        $wpIds = json_decode($meta('category_ids') ?: $meta('wp_category_ids'), true);
        $wpIds = is_array($wpIds) ? array_values(array_filter(array_map(static fn (mixed $id): int => is_scalar($id) ? (int) $id : 0, $wpIds))) : [];
        if ($wpIds === []) {
            return [];
        }
        $rows = array_filter($this->productCategoryRowsForSite((int) $article->site_id), static fn (array $row): bool => in_array($row['wp_id'], $wpIds, true));
        usort($rows, static fn (array $a, array $b): int => array_search($a['wp_id'], $wpIds, true) <=> array_search($b['wp_id'], $wpIds, true));

        return array_column($rows, 'label', 'id');
    }

    public function buildCompositeValue(int $siteId, int $categoryArticleId, string $custom): string
    {
        $parts = [];

        if ($categoryArticleId > 0) {
            $article = SeoArticle::query()->find($categoryArticleId);
            if ($article instanceof SeoArticle && (int) $article->site_id === $siteId) {
                $title = trim(Utf8Sanitizer::string((string) ($article->title ?? '')));
                if ($title !== '') {
                    $parts[] = $title;
                }
            }
        }

        if ($custom !== '') {
            $parts[] = Utf8Sanitizer::string($custom);
        }

        return Utf8Sanitizer::string(implode(' — ', $parts));
    }

    /**
     * @return array{valid: bool, message: ?string}
     */
    public function validateTestInputs(int $siteId, int $categoryArticleId, string $custom = ''): array
    {
        $custom = trim($custom);

        if ($siteId <= 0) {
            return [
                'valid' => false,
                'message' => 'Chọn tên miền trước khi chạy thử (biến loai_san_pham).',
            ];
        }

        if ($categoryArticleId <= 0) {
            if ($custom !== '') {
                return ['valid' => true, 'message' => null];
            }

            return [
                'valid' => false,
                'message' => 'Chọn danh mục product_cat hoặc điền Custom (biến loai_san_pham).',
            ];
        }

        $exists = $this->productCategoryQuery($siteId)
            ->whereKey($categoryArticleId)
            ->exists();

        if (! $exists) {
            return [
                'valid' => false,
                'message' => 'Danh mục không hợp lệ hoặc chưa đồng bộ product_cat cho tên miền này.',
            ];
        }

        return ['valid' => true, 'message' => null];
    }

    /**
     * @return Builder<SeoArticle>
     */
    private function productCategoryQuery(int $siteId): Builder
    {
        $query = SeoArticle::query()->where('site_id', $siteId);
        ArticleContentClassification::scopeContentType($query, ContentType::Product);

        return ArticleContentClassification::scopeIsTerm($query, true);
    }
}
