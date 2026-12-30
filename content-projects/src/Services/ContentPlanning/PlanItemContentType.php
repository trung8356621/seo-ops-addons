<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Illuminate\Support\Collection;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectTaskPostTypeRecheckService;

/**
 * What a planned item is: an article or a product (next to its work type, new or rewrite).
 *
 * Product and Case Study are one group for this B2B business: a product page shows a design the workshop offers to
 * make, so that a customer orders their own. It needs no older page and no finished order behind it.
 *
 * Rewrite: a fact of the page (its synced `post_type`), never a choice; its text is the source.
 * New: proposed by the plan (mix of the Agent) and by the Idea; what the Owner sets by hand stays.
 */
final class PlanItemContentType
{
    public const ARTICLE = 'article';

    public const PRODUCT = 'product';

    public const CATEGORY = 'category';

    /** Synced page without a classification: the writing step refuses it with its own message. */
    public const UNKNOWN = 'unknown';

    /** What a new item can be. */
    public const CHOICES = [self::ARTICLE, self::PRODUCT];

    /** Proposal keys kept when an Idea is made again. */
    public const PROPOSAL_KEYS = ['content_type', 'content_type_by', 'product_info', 'product_type'];

    /** `case_study` was a type of its own for one day; an older Desktop can still send it. */
    private const ALIASES = ['case_study' => self::PRODUCT];

    private const PRODUCT_NOTE = 'Loại nội dung: Sản phẩm (Case Study). Giới thiệu như một mẫu thiết kế xưởng nhận đặt gia công. Được dùng ảnh concept AI và mẫu thiết kế tham khảo phù hợp, ghi rõ là ảnh minh họa. Không viết như dự án đã thực hiện; không nêu khách hàng, đơn hàng hoặc số liệu không có thật.';

    public function __construct(
        private readonly ContentProjectTaskPostTypeRecheckService $postTypes,
    ) {}

    /**
     * @param  iterable<SeoContentPlanItem>  $items
     * @return array<int, array{content_type: string, post_type: ?string}> item id => type
     */
    public function forItems(iterable $items): array
    {
        $items = Collection::make($items);
        $pages = $this->pages($items->filter(self::isPage(...))->map(static fn (SeoContentPlanItem $i): int => (int) $i->object_id)->all());
        $out = [];
        foreach ($items as $item) {
            $out[(int) $item->id] = self::isPage($item)
                ? ($pages[(int) $item->object_id] ?? ['content_type' => self::UNKNOWN, 'post_type' => null])
                : self::chosen($item->proposal ?? []);
        }

        return $out;
    }

    /**
     * Type of published pages.
     *
     * @param  list<int>  $articleIds
     * @return array<int, array{content_type: string, post_type: ?string}>
     */
    public function pages(array $articleIds): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($articleIds)), 500) as $ids) {
            // `body` stays out: only the classification is read.
            $rows = SeoArticle::query()->whereIn('id', $ids)
                ->with(['articleMetas' => static fn ($q) => $q->whereIn('meta_key', [ArticleContentClassification::META_CONTENT_TYPE, ArticleContentClassification::META_WP_POST_TYPE, ArticleContentClassification::META_WP_IS_TERM, ArticleContentClassification::META_WP_ENTITY, 'wp_taxonomy'])])
                ->get(['id', 'site_id', 'title', 'parent_id']);
            foreach ($rows as $article) {
                $postType = $this->postTypes->resolveCanonicalForArticle($article);
                $out[(int) $article->id] = ['content_type' => $postType === null ? self::UNKNOWN : self::ofPostType($postType), 'post_type' => $postType];
            }
        }

        return $out;
    }

    /**
     * The Owner's choice for a new item. Returns the proposal keys to store, or the reason it is refused.
     *
     * @param  array<string, mixed>  $fields  content_type, product_info, product_type (optional)
     * @param  array<string, mixed>  $proposal  what the item has now
     * @return array{set?: array<string, mixed>, error?: string}
     */
    public function choose(SeoContentPlanItem $item, array $fields, array $proposal): array
    {
        if (self::isPage($item)) {
            return self::type($fields['content_type'] ?? null) === ($this->forItems([$item])[(int) $item->id]['content_type'] ?? null) || ! array_key_exists('content_type', $fields)
                ? ['set' => []]
                : ['error' => 'Loại nội dung của bài viết lại theo trang hiện có, không đổi được.'];
        }
        $type = self::type($fields['content_type'] ?? $proposal['content_type'] ?? self::ARTICLE);
        if ($type === null) {
            return ['error' => 'Loại nội dung không hợp lệ.'];
        }
        $info = mb_substr(trim((string) ($fields['product_info'] ?? $proposal['product_info'] ?? '')), 0, 4000);
        $productType = self::productType($fields['product_type'] ?? $proposal['product_type'] ?? null);

        return ['set' => [
            'content_type' => $type, 'content_type_by' => 'owner',
            'product_info' => $type === self::PRODUCT && $info !== '' ? $info : null,
            'product_type' => $type === self::PRODUCT ? $productType : null,
        ]];
    }

    /**
     * Type the Agent gives a new item with its Idea. It never replaces the Owner's choice.
     *
     * @param  array<string, mixed>  $idea
     * @return array<string, string>
     */
    public static function fromIdea(SeoContentPlanItem $item, array $idea): array
    {
        $type = self::type($idea['content_type'] ?? null);

        if ($type === null || self::isPage($item) || ($item->proposal['content_type_by'] ?? null) === 'owner') {
            return [];
        }
        $productType = $type === self::PRODUCT ? self::productType($idea['product_type'] ?? null) : null;

        return ['content_type' => $type, 'content_type_by' => 'agent'] + ($productType !== null ? ['product_type' => $productType] : []);
    }

    /**
     * What a handed-over item adds to its task and origin.
     *
     * @return array{post_type: ?string, description: ?string, product_type: ?string, note: string, codes: list<string>}
     */
    public function handover(SeoContentPlanItem $item): array
    {
        $type = $this->forItems([$item])[(int) $item->id];
        $p = $item->proposal ?? [];
        $newProduct = $type['content_type'] === self::PRODUCT && ! self::isPage($item);

        return [
            'post_type' => $type['post_type'],
            // Of a product task, `description` describes the product (writing input and gallery images).
            'description' => $newProduct ? (trim((string) ($p['product_info'] ?? '')) ?: trim((string) ($p['description'] ?? '')) ?: null) : null,
            // Only what the plan says: a missing product type is left for a person, never guessed from the keyword.
            'product_type' => $newProduct ? self::productType($p['product_type'] ?? null) : null,
            'note' => $newProduct ? self::PRODUCT_NOTE : '',
            'codes' => ['content_type:'.$type['content_type']],
        ];
    }

    /**
     * Type of a Content Project task: what the writer has to produce.
     *
     * @return array{content_type: string, post_type: ?string}
     */
    public function forTask(SeoProjectTask $task): array
    {
        return $this->forTasks([$task])[(int) $task->id];
    }

    /**
     * @param  iterable<object>  $tasks  models or rows with id, article_id, type and post_type
     * @return array<int, array{content_type: string, post_type: ?string}> task id => type
     */
    public function forTasks(iterable $tasks): array
    {
        $tasks = Collection::make($tasks);
        $rewrites = static fn (object $t): bool => $t->article_id && in_array(SeoProjectTask::normalizeType((string) $t->type), SeoProjectTask::typesRequiringExistingArticle(), true);
        $pages = $this->pages($tasks->filter($rewrites)->map(static fn (object $t): int => (int) $t->article_id)->values()->all());
        $out = [];
        foreach ($tasks as $task) {
            $postType = SeoProjectTask::normalizePostType($task->post_type);
            $out[(int) $task->id] = $rewrites($task)
                ? ($pages[(int) $task->article_id] ?? ['content_type' => self::UNKNOWN, 'post_type' => null])
                : ['content_type' => self::ofPostType($postType), 'post_type' => $postType];
        }

        return $out;
    }

    private static function ofPostType(string $postType): string
    {
        return match ($postType) {
            SeoProjectTask::POST_TYPE_PRODUCT => self::PRODUCT,
            SeoProjectTask::POST_TYPE_CATEGORY, SeoProjectTask::POST_TYPE_PRODUCT_CATEGORY => self::CATEGORY,
            default => self::ARTICLE,
        };
    }

    /** @param array<string, mixed> $proposal */
    private static function chosen(array $proposal): array
    {
        return self::type($proposal['content_type'] ?? null) === self::PRODUCT
            ? ['content_type' => self::PRODUCT, 'post_type' => SeoProjectTask::POST_TYPE_PRODUCT]
            : ['content_type' => self::ARTICLE, 'post_type' => SeoProjectTask::POST_TYPE_POST];
    }

    private static function type(mixed $value): ?string
    {
        $type = is_string($value) ? (self::ALIASES[$value] ?? $value) : null;

        return in_array($type, self::CHOICES, true) ? $type : null;
    }

    private static function productType(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 500) : null;
    }

    private static function isPage(SeoContentPlanItem $item): bool
    {
        return $item->object_type === 'article';
    }
}
