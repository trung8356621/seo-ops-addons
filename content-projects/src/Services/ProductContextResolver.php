<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services;

use Omnichannel\Addons\AiPrompt\Services\PromptLoaiSanPhamOptionsService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Enums\SeoProjectTaskEventType;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTaskEvent;
use Omnichannel\Addons\ContentProjects\Support\ProductImageInputMissing;
use Omnichannel\Addons\Seo\Services\SeoAnalyzerService;

/**
 * The one place that answers "which product is this page about": product type, brief and settled design, each with
 * where it came from. Used by the image dialog, the External Agent API and the Native images. Read only.
 *
 * Web keeps the values in the article meta; Native keeps them in the description of the task. An article is therefore
 * read in this order, value by value:
 *
 *   article meta → task named by the article's run → task of the article → earlier tasks that gave the article up when it
 *   was planned again → task whose source is the title (same website only) → items of recent runs
 *
 * Only a task that creates a product describes one. On a rewrite the same field holds the reason of the SEO Audit: it is
 * never a description of the product, for nobody.
 *
 * A description may hold a brief and, after DESIGN_MARK, the one design an Agent settled on. A brief lists choices
 * ("black, grey or navy"), so `description` is the design when there is one.
 *
 * @phpstan-type ProductContext array{product_type: string, product_type_source: ?string, brief: string, design: string, description: string, description_source: ?string}
 */
final class ProductContextResolver
{
    public const DESIGN_MARK = 'Thiết kế đã chốt:';

    public const SOURCE_META = 'article_meta';

    public const SOURCE_TASK = 'task';

    public const SOURCE_RUN_TASK = 'article_run_task';

    public const SOURCE_ARTICLE_TASK = 'article_task';

    public const SOURCE_EARLIER_TASK = 'earlier_article_task';

    public const SOURCE_TITLE_TASK = 'title_task';

    public const SOURCE_RUN_ITEM = 'run_item';

    private const RUNS = 200;

    /** @return ProductContext */
    public function forArticle(SeoArticle $article): array
    {
        $type = $description = '';
        $typeSource = $descriptionSource = null;
        foreach ($this->candidates($article) as $source => [$candidateType, $candidateDescription]) {
            if ($type === '' && $candidateType !== '') {
                [$type, $typeSource] = [$candidateType, $source];
            }
            if ($description === '' && $candidateDescription !== '') {
                [$description, $descriptionSource] = [$candidateDescription, $source];
            }
            if ($type !== '' && $description !== '') {
                break;
            }
        }

        return self::context($type, $typeSource, $description, $descriptionSource);
    }

    /**
     * What the task itself says: staff correct the product there before the Native Agent runs. A rewrite has its product
     * type, but its description comes from the page.
     *
     * @return ProductContext
     */
    public function forTask(SeoProjectTask $task): array
    {
        $type = trim((string) $task->loai_san_pham);
        if (self::describesProduct($task)) {
            return self::context($type, self::SOURCE_TASK, trim((string) $task->description), self::SOURCE_TASK);
        }
        $page = $task->article_id ? SeoArticle::query()->find((int) $task->article_id) : null;
        $context = $page instanceof SeoArticle ? $this->forArticle($page) : self::context('', null, '', null);

        return $type === '' ? $context : ['product_type' => $type, 'product_type_source' => self::SOURCE_TASK] + $context;
    }

    /**
     * What images of this product are made from, the same for the image dialog and for Native. Nothing is guessed and
     * nothing is saved: a category or a description that is missing has to come from a person.
     *
     * @param  int  $categoryId  chosen by a person; 0 = the category of the page
     * @param  string|null  $custom  typed by a person, may be empty; null = the focus keyword
     * @param  string  $description  typed by a person; '' = the stored one
     * @return array{category_id: int, product_type: string, description: string}
     */
    public function forImages(SeoArticle $article, int $categoryId = 0, ?string $custom = null, string $description = ''): array
    {
        $categories = app(PromptLoaiSanPhamOptionsService::class);
        $siteId = (int) $article->site_id;
        if ($categoryId <= 0) {
            $categoryId = (int) (array_key_first($categories->productCategoriesOfArticle($article)) ?? 0);
        }
        if ($categoryId <= 0) {
            throw ProductImageInputMissing::category();
        }
        $valid = $categories->validateTestInputs($siteId, $categoryId);
        if (! $valid['valid']) {
            throw new ProductImageInputMissing(ProductImageInputMissing::CATEGORY, (string) $valid['message']);
        }
        $description = trim($description) ?: $this->forArticle($article)['description'];
        if ($description === '') {
            throw ProductImageInputMissing::description();
        }
        $custom ??= trim((string) app(SeoAnalyzerService::class)->resolveFocusKeywordForArticle($article)) ?: trim((string) $article->title);

        return [
            'category_id' => $categoryId,
            'product_type' => $categories->buildCompositeValue($siteId, $categoryId, trim($custom)),
            'description' => $description,
        ];
    }

    /** Only a task that creates a product describes one; elsewhere the same field means something else. */
    public static function describesProduct(SeoProjectTask $task): bool
    {
        return SeoProjectTask::isNewArticleType($task->type)
            && SeoProjectTask::normalizePostType($task->post_type) === SeoProjectTask::POST_TYPE_PRODUCT;
    }

    /** The settled design in a description, '' when there is none. */
    public static function design(?string $description): string
    {
        return trim(explode(self::DESIGN_MARK, (string) $description, 2)[1] ?? '');
    }

    /** The description without the settled design. */
    public static function brief(?string $description): string
    {
        return trim(explode(self::DESIGN_MARK, (string) $description, 2)[0]);
    }

    /** @return ProductContext */
    private static function context(string $type, ?string $typeSource, string $description, ?string $descriptionSource): array
    {
        $brief = self::brief($description);
        $design = self::design($description);

        return [
            'product_type' => $type,
            'product_type_source' => $type !== '' ? $typeSource : null,
            'brief' => $brief,
            'design' => $design,
            'description' => $design !== '' ? $design : $brief,
            'description_source' => $brief !== '' || $design !== '' ? $descriptionSource : null,
        ];
    }

    /**
     * Lazily, so a page whose meta is complete costs no query.
     *
     * @return \Generator<string, array{0: string, 1: string}> source => [product type, description]
     */
    private function candidates(SeoArticle $article): \Generator
    {
        $article->loadMissing('articleMetas');
        $meta = static fn (string $key): string => trim((string) ($article->articleMetas->firstWhere('meta_key', $key)?->meta_value ?? ''));
        yield self::SOURCE_META => [$meta('loai_san_pham'), $meta('gallery_description')];

        $run = json_decode($meta('content_project_run'), true);
        $taskId = is_array($run) ? (int) ($run['task_id'] ?? 0) : 0;
        if ($taskId > 0) {
            yield self::SOURCE_RUN_TASK => self::ofNewProduct(SeoProjectTask::query()->find($taskId));
        }

        $articleId = (int) $article->id;
        if ($articleId <= 0) {
            return;
        }
        yield self::SOURCE_ARTICLE_TASK => self::ofNewProduct(SeoProjectTask::query()->where('article_id', $articleId)->latest('id')->first());

        // An article has one task: the one that created the product lets go of it when a rewrite is planned.
        $earlier = SeoProjectTaskEvent::query()->where('event', SeoProjectTaskEventType::TaskUpdated->value)
            ->where('payload->reason', SeoProjectTaskUniqueWriter::RELEASE_REASON)->where('payload->article_id', $articleId)->pluck('task_id')->all();
        if ($earlier !== []) {
            yield self::SOURCE_EARLIER_TASK => self::ofNewProduct(SeoProjectTask::query()->whereKey($earlier)->whereNull('article_id')->latest('id')->get()
                ->first(self::describesProduct(...)));
        }

        $title = trim((string) $article->title);
        $siteId = (int) $article->site_id;
        if ($title !== '') {
            // Two websites may plan the same title: never take the product of another website.
            yield self::SOURCE_TITLE_TASK => self::ofNewProduct(SeoProjectTask::query()->where('source_content', $title)
                ->whereNotIn('type', [SeoProjectTask::TYPE_REWRITE, SeoProjectTask::TYPE_IMPROVE])
                ->when($siteId > 0, static fn ($q) => $q->where(static fn ($w) => $w->where('site_id', $siteId)->orWhereNull('site_id')))
                ->latest('id')->first());
        }

        $type = $description = '';
        foreach (SeoProjectRun::query()->latest('id')->limit(self::RUNS)->get(['items']) as $row) {
            foreach (is_array($row->items) ? $row->items : [] as $item) {
                if (is_array($item) && (int) ($item['article_id'] ?? 0) === $articleId && SeoProjectTask::isNewArticleType($item['type'] ?? null)) {
                    $type = $type ?: trim((string) ($item['loai_san_pham'] ?? ''));
                    $description = $description ?: trim((string) ($item['gallery_description'] ?? ''));
                }
            }
        }
        yield self::SOURCE_RUN_ITEM => [$type, $description];
    }

    /** @return array{0: string, 1: string} */
    private static function ofNewProduct(?SeoProjectTask $task): array
    {
        return $task instanceof SeoProjectTask && self::describesProduct($task)
            ? [trim((string) $task->loai_san_pham), trim((string) $task->description)]
            : ['', ''];
    }
}
