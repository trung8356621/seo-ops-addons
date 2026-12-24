<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentPlanning;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Support\ArticleContentClassification;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectTaskPostTypeRecheckService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\RewriteSourceContext;
use Omnichannel\Addons\ContentProjects\Services\Foundation\FoundationCaseStudyDetector;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCandidatePoolService;
use Omnichannel\Addons\ContentProjects\Services\PlanV2\PlanV2AssessmentService;

/**
 * What a planned item is: article, product, category or Case Study (next to its work type, new or rewrite).
 *
 * Rewrite: a fact of the page, never a choice. `post_type` comes from the synced classification of the article, the
 * Case Study from the approved Keyword Foundation tag or the existing detector (named customer or project).
 * New: an article, unless the Owner says otherwise in the Idea. A product needs its product information; a Case Study
 * needs a page of the same website that is a product or already a Case Study, and is written from that page only.
 * The task keeps `post_type` in its own column and the rest in the origin's reason codes (no new storage).
 */
final class PlanItemContentType
{
    public const ARTICLE = 'article';

    public const PRODUCT = 'product';

    public const CASE_STUDY = 'case_study';

    public const CATEGORY = 'category';

    /** Synced page without a classification: the writing step refuses it with its own message. */
    public const UNKNOWN = 'unknown';

    /** What the Owner may choose for a new item. */
    public const CHOICES = [self::ARTICLE, self::PRODUCT, self::CASE_STUDY];

    /** Proposal keys that belong to the Owner: an Idea made again by the Agent keeps them. */
    public const PROPOSAL_KEYS = ['content_type', 'content_source', 'product_info'];

    private const MIN_PRODUCT_INFO = 30;

    private const C = 'omi_seo_ai';

    public function __construct(
        private readonly FoundationCaseStudyDetector $detector,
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
            $tagged = $this->taggedCaseStudies($ids);
            // `body` stays out: only the classification is read.
            $rows = SeoArticle::query()->whereIn('id', $ids)
                ->with(['articleMetas' => static fn ($q) => $q->whereIn('meta_key', [ArticleContentClassification::META_CONTENT_TYPE, ArticleContentClassification::META_WP_POST_TYPE, ArticleContentClassification::META_WP_IS_TERM, ArticleContentClassification::META_WP_ENTITY, 'wp_taxonomy', 'seo_focus_keyword'])])
                ->get(['id', 'site_id', 'title', 'parent_id']);
            foreach ($rows as $article) {
                $postType = $this->postTypes->resolveCanonicalForArticle($article);
                $out[(int) $article->id] = [
                    'content_type' => match (true) {
                        isset($tagged[(int) $article->id]) || $this->namesACustomer($article, $postType) => self::CASE_STUDY,
                        $postType === null => self::UNKNOWN,
                        $postType === SeoProjectTask::POST_TYPE_PRODUCT => self::PRODUCT,
                        in_array($postType, [SeoProjectTask::POST_TYPE_CATEGORY, SeoProjectTask::POST_TYPE_PRODUCT_CATEGORY], true) => self::CATEGORY,
                        default => self::ARTICLE,
                    },
                    'post_type' => $postType,
                ];
            }
        }

        return $out;
    }

    /**
     * The Owner's choice for a new item, checked. Returns the proposal keys to store, or the reason it is refused.
     *
     * @param  array<string, mixed>  $fields  content_type, content_source (page address or article id), product_info
     * @param  array<string, mixed>  $proposal  what the item has now
     * @return array{set?: array<string, mixed>, error?: string}
     */
    public function choose(SeoContentPlanItem $item, array $fields, array $proposal): array
    {
        $type = (string) ($fields['content_type'] ?? $proposal['content_type'] ?? self::ARTICLE);
        if (self::isPage($item)) {
            return $type === ($this->forItems([$item])[(int) $item->id]['content_type'] ?? null) || ! array_key_exists('content_type', $fields)
                ? ['set' => []]
                : ['error' => 'Loại nội dung của bài viết lại theo trang hiện có, không đổi được.'];
        }
        if (! in_array($type, self::CHOICES, true)) {
            return ['error' => 'Loại nội dung không hợp lệ.'];
        }
        $set = ['content_type' => $type, 'content_source' => null, 'product_info' => null];
        if ($type === self::PRODUCT) {
            $info = mb_substr(trim((string) ($fields['product_info'] ?? $proposal['product_info'] ?? '')), 0, 4000);
            if (mb_strlen($info) < self::MIN_PRODUCT_INFO) {
                return ['error' => 'Nhập thông tin sản phẩm (chất liệu, kích thước, công dụng…). Agent không tự đặt thông số.'];
            }
            $set['product_info'] = $info;
        }
        if ($type === self::CASE_STUDY) {
            $source = $this->source((int) $item->site_id, (string) ($fields['content_source'] ?? $proposal['content_source']['url'] ?? ''));
            if ($source === null) {
                return ['error' => 'Case Study cần địa chỉ một trang sản phẩm hoặc dự án đã xuất bản trên chính website này.'];
            }
            // An empty page is refused here, not later when the writer already has the task.
            if ($source['article_id'] !== (int) ($proposal['content_source']['article_id'] ?? 0)) {
                try {
                    app(RewriteSourceContext::class)->caseSource(SeoArticle::query()->find($source['article_id']));
                } catch (\RuntimeException) {
                    return ['error' => 'Trang này chưa có nội dung để làm dữ liệu gốc cho Case Study. Chọn trang khác.'];
                }
            }
            $set['content_source'] = $source;
        }

        return ['set' => $set];
    }

    /**
     * What a handed-over item adds to its task and origin.
     *
     * @return array{post_type: ?string, description: ?string, note: string, codes: list<string>}
     */
    public function handover(SeoContentPlanItem $item): array
    {
        $type = $this->forItems([$item])[(int) $item->id];
        $p = $item->proposal ?? [];
        $source = $type['content_type'] === self::CASE_STUDY && ! self::isPage($item) ? (array) ($p['content_source'] ?? []) : [];

        return [
            'post_type' => $type['post_type'],
            'description' => $type['content_type'] === self::PRODUCT && ! self::isPage($item) ? (string) $p['product_info'] : null,
            'note' => $source === [] ? '' : 'Loại nội dung: Case Study. Dữ liệu gốc: '.$source['title'].' ('.$source['url'].'). Chỉ dùng dữ kiện có trong trang này; không tự thêm khách hàng, số liệu hoặc lời nhận xét.',
            'codes' => array_merge(['content_type:'.$type['content_type']], $source === [] ? [] : ['content_source:article:'.(int) $source['article_id']]),
        ];
    }

    /**
     * Type of a Content Project task: what the writer has to produce, and the page a new Case Study is written from.
     *
     * @return array{content_type: string, post_type: ?string, source_id: ?int}
     */
    public function forTask(SeoProjectTask $task): array
    {
        if ($task->article_id && in_array(SeoProjectTask::normalizeType((string) $task->type), SeoProjectTask::typesRequiringExistingArticle(), true)) {
            return ($this->pages([(int) $task->article_id])[(int) $task->article_id] ?? ['content_type' => self::UNKNOWN, 'post_type' => null]) + ['source_id' => null];
        }
        $postType = SeoProjectTask::normalizePostType($task->post_type);
        $codes = (array) (Schema::connection(self::C)->hasTable('seo_content_project_item_origins')
            ? SeoContentProjectItemOrigin::query()->where('project_task_id', $task->id)->orderByDesc('id')->first()?->reason_codes : []);
        $source = null;
        foreach ($codes as $code) {
            if (is_string($code) && preg_match('/^content_source:article:(\d+)$/', $code, $m) === 1) {
                $source = (int) $m[1];
            }
        }

        return [
            'content_type' => match (true) {
                in_array('content_type:'.self::CASE_STUDY, $codes, true) => self::CASE_STUDY,
                $postType === SeoProjectTask::POST_TYPE_PRODUCT => self::PRODUCT,
                $postType !== SeoProjectTask::POST_TYPE_POST => self::CATEGORY,
                default => self::ARTICLE,
            },
            'post_type' => $postType,
            'source_id' => $source,
        ];
    }

    /** @param array<string, mixed> $proposal */
    private static function chosen(array $proposal): array
    {
        $type = (string) ($proposal['content_type'] ?? '');

        return match (true) {
            $type === self::PRODUCT && trim((string) ($proposal['product_info'] ?? '')) !== '' => ['content_type' => self::PRODUCT, 'post_type' => SeoProjectTask::POST_TYPE_PRODUCT],
            $type === self::CASE_STUDY && (int) ($proposal['content_source']['article_id'] ?? 0) > 0 => ['content_type' => self::CASE_STUDY, 'post_type' => SeoProjectTask::POST_TYPE_POST],
            default => ['content_type' => self::ARTICLE, 'post_type' => SeoProjectTask::POST_TYPE_POST],
        };
    }

    private static function isPage(SeoContentPlanItem $item): bool
    {
        return $item->object_type === 'article';
    }

    /** @return array{article_id: int, title: string, url: string}|null */
    private function source(int $siteId, string $address): ?array
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }
        $links = app(InternalLinkTargetService::class);
        $key = InternalLinkTargetService::urlKey($address);
        foreach (ctype_digit($address) ? $links->pages($siteId, [(int) $address]) : $links->pages($siteId) as $id => $page) {
            if (! ctype_digit($address) && InternalLinkTargetService::urlKey($page['url']) !== $key) {
                continue;
            }

            return in_array($this->pages([$id])[$id]['content_type'] ?? null, [self::PRODUCT, self::CASE_STUDY], true)
                ? ['article_id' => $id, 'title' => $page['title'], 'url' => $page['url']]
                : null;
        }

        return null;
    }

    /** The detector is over-inclusive by design: a product page alone, or a retail brand, is not a Case Study. */
    private function namesACustomer(SeoArticle $article, ?string $postType): bool
    {
        $focus = trim(explode(',', (string) $article->articleMetas->firstWhere('meta_key', 'seo_focus_keyword')?->meta_value)[0]);
        if (PlanningCandidatePoolService::customerIn($article->title.' '.$focus) !== null) {
            return true;
        }
        $hit = $this->detector->detect($focus, ['wp_post_type' => $postType === SeoProjectTask::POST_TYPE_PRODUCT ? 'product' : 'post', 'title' => (string) $article->title]);

        // A capitalised word pair alone ("Báo Giá May Balo Anh Văn", "In Logo") is a hint for discovery, not a customer.
        return $hit !== null && in_array($hit['confidence'], ['high', 'medium'], true) && ($hit['signals'] ?? []) !== ['named_entity'];
    }

    /** @param list<int> $ids @return array<int, true> */
    private function taggedCaseStudies(array $ids): array
    {
        if ($ids === [] || ! PlanV2AssessmentService::ready()) {
            return [];
        }

        return array_fill_keys(DB::connection(self::C)->table('seo_object_assessments')->where('object_type', 'article')->where('field', 'system_tags')
            ->whereNull('superseded_at')->whereIn('object_id', $ids)->where('value', 'like', '%CASE_STUDY%')->pluck('object_id')->map(static fn ($v): int => (int) $v)->all(), true);
    }
}
