<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditorHistoryService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoMediaArticleSlugFixAllService;
use Omnichannel\Addons\Media\Services\SeoMediaArticleSlugFixService;
use Omnichannel\Addons\Media\Services\SeoMediaStorageService;
use Omnichannel\Addons\Media\Services\SeoMediaUrlReplacementService;
use Omnichannel\Addons\WordPress\Services\WordPressAttachmentRenameService;
use PHPUnit\Framework\TestCase;

final class SeoMediaArticleSlugFixAllServiceTest extends TestCase
{
    private SeoMediaArticleSlugFixAllService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->makeService();
    }

    public function test_keyword_slug_base_normalizes_vietnamese(): void
    {
        self::assertSame('tui-xach-nam', $this->service->keywordToImageSlugBase('Túi xách nam'));
    }

    public function test_image_slug_from_keyword_appends_index(): void
    {
        self::assertSame('tui-xach-nam-1', $this->service->imageSlugFromKeyword('Túi xách nam', 1));
        self::assertSame('tui-xach-nam-2', $this->service->imageSlugFromKeyword('Túi xách nam', 2));
    }

    public function test_article_without_images_skips_fix_all(): void
    {
        $article = new SeoArticle(['body' => '<p>Không có ảnh</p>']);

        $result = $this->service->fixAllForArticle($article);

        self::assertTrue($result['skipped']);
        self::assertSame(0, $result['applied']);
    }

    public function test_article_has_local_images_detects_img_tag(): void
    {
        $article = new SeoArticle([
            'body' => '<p><img src="/storage/seo-media/site-1/test.jpg" data-seo-media-id="9" /></p>',
        ]);

        self::assertTrue($this->service->articleHasLocalImages($article));
    }

    public function test_sequential_image_slugs_stay_unique_for_same_keyword(): void
    {
        $slugs = [
            $this->service->imageSlugFromKeyword('Test keyword', 1),
            $this->service->imageSlugFromKeyword('Test keyword', 2),
            $this->service->imageSlugFromKeyword('Test keyword', 3),
        ];

        self::assertSame(['test-keyword-1', 'test-keyword-2', 'test-keyword-3'], $slugs);
        self::assertCount(3, array_unique($slugs));
    }

    public function test_rerun_slug_fix_skips_already_normalized_slugs(): void
    {
        $article = new SeoArticle([
            'body' => '<img src="/storage/seo-media/site-1/test-keyword-1.jpg" data-seo-media-id="1" />',
        ]);
        $article->setRelation('articleMetas', collect([
            new ArticleMeta([
                'meta_key' => 'seo_focus_keyword',
                'meta_value' => 'Test keyword',
            ]),
        ]));

        $result = $this->service->fixAllForArticle($article);

        self::assertTrue($result['success']);
        self::assertSame(0, $result['applied']);
        self::assertStringContainsString('đã chuẩn', mb_strtolower($result['message']));
    }

    public function test_fix_pending_media_for_publish_requires_keyword(): void
    {
        $article = new SeoArticle(['body' => '<p>x</p>', 'title' => '']);
        $article->setRelation('articleMetas', collect());

        $result = $this->service->fixPendingMediaForPublish($article, [976]);

        self::assertFalse($result['success']);
        self::assertSame([976], $result['failed_ids']);
        self::assertStringContainsString('từ khóa', mb_strtolower($result['message']));
    }

    public function test_fix_pending_media_empty_pending_skips(): void
    {
        $article = new SeoArticle(['body' => '<p>x</p>', 'title' => 'Boho']);

        $result = $this->service->fixPendingMediaForPublish($article, []);

        self::assertTrue($result['skipped']);
        self::assertTrue($result['success']);
        self::assertSame(0, $result['applied']);
    }

    public function test_keyword_strategy_preserves_legacy_slugs_across_h2s(): void
    {
        $article = new SeoArticle([
            'body' => implode('', [
                '<h2>Phần một: Tổng quan</h2>',
                '<p><img src="/storage/uploads/seo_media/a.jpg" data-seo-media-id="11" alt="Ảnh tổng quan" /></p>',
                '<h2>Phần hai: Chi tiết</h2>',
                '<p><img src="/storage/uploads/seo_media/b.jpg" data-seo-media-id="12" alt="Ảnh chi tiết" /></p>',
            ]),
        ]);
        $article->setRelation('articleMetas', collect([
            new ArticleMeta([
                'meta_key' => 'seo_focus_keyword',
                'meta_value' => 'Túi xách nam',
            ]),
        ]));

        $planned = $this->service->planFixAllItems($article, ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_KEYWORD);
        $items = $planned['items'];

        self::assertCount(2, $items);
        self::assertSame('tui-xach-nam-1', $items[0]['new_slug']);
        self::assertSame(11, $items[0]['seo_media_id']);
        self::assertSame('tui-xach-nam-2', $items[1]['new_slug']);
        self::assertSame(12, $items[1]['seo_media_id']);
    }

    public function test_h2_strategy_uses_nearest_preceding_h2_with_alt_caption_uniqueness_and_fallback(): void
    {
        $article = new SeoArticle([
            'body' => implode('', [
                '<p><img src="/storage/uploads/seo_media/intro.jpg" data-seo-media-id="21" /></p>',
                '<h2>Chọn chất liệu da bò</h2>',
                '<p><img src="/storage/uploads/seo_media/mat1.jpg" data-seo-media-id="22" alt="Da bò nguyên tấm" /></p>',
                '<figure><img src="/storage/uploads/seo_media/mat2.jpg" data-seo-media-id="23" /><figcaption>Kiểm tra đường may</figcaption></figure>',
                '<p><img src="/storage/uploads/seo_media/mat3.jpg" data-seo-media-id="24" /></p>',
                '<p><img src="/storage/uploads/seo_media/mat4.jpg" data-seo-media-id="25" /></p>',
                '<h2>Bảo quản túi đúng cách</h2>',
                '<p><img src="/storage/uploads/seo_media/care1.jpg" data-seo-media-id="26" /></p>',
            ]),
        ]);
        $article->setRelation('articleMetas', collect([
            new ArticleMeta([
                'meta_key' => 'seo_focus_keyword',
                'meta_value' => 'Túi xách nam',
            ]),
        ]));

        $planned = $this->service->planFixAllItems($article, ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_H2);
        $items = $planned['items'];

        self::assertCount(6, $items);
        // Image before first H2 falls back to Keyword-based.
        self::assertSame('tui-xach-nam-1', $items[0]['new_slug']);
        // H2 + Alt
        self::assertSame('chon-chat-lieu-da-bo-da-bo-nguyen-tam', $items[1]['new_slug']);
        // H2 + Caption
        self::assertSame('chon-chat-lieu-da-bo-kiem-tra-duong-may', $items[2]['new_slug']);
        // Two plain images under same H2 stay unique (-2 suffix on collision)
        self::assertSame('chon-chat-lieu-da-bo', $items[3]['new_slug']);
        self::assertSame('chon-chat-lieu-da-bo-2', $items[4]['new_slug']);
        // Next H2
        self::assertSame('bao-quan-tui-dung-cach', $items[5]['new_slug']);

        // Media IDs preserved verbatim
        self::assertSame([21, 22, 23, 24, 25, 26], array_column($items, 'seo_media_id'));
        self::assertCount(6, array_unique(array_column($items, 'new_slug')));
    }

    public function test_h2_strategy_never_appends_article_title_and_caps_at_80_chars_on_word_boundary(): void
    {
        $title = 'Các công nghệ in lên túi vải không dệt phổ biến hiện nay';
        $article = new SeoArticle([
            'title' => $title,
            'body' => implode('', [
                '<h2>Tổng quan về vải không dệt và nhu cầu in ấn</h2>',
                '<p><img src="/storage/uploads/seo_media/a.png" data-seo-media-id="31" alt="Các công nghệ in lên túi vải không dệt phổ biến hiện nay - Công nghệ in túi vải" /></p>',
                '<h2>Hướng dẫn chi tiết cách lựa chọn công nghệ in lụa và in chuyển nhiệt lên túi vải không dệt bền đẹp</h2>',
                '<p><img src="/storage/uploads/seo_media/b.png" data-seo-media-id="32" /></p>',
                '<p><img src="/storage/uploads/seo_media/c.png" data-seo-media-id="33" alt="Các công nghệ in lên túi vải không dệt phổ biến hiện nay" /></p>',
            ]),
        ]);
        $article->setRelation('articleMetas', collect([
            new ArticleMeta([
                'meta_key' => 'seo_focus_keyword',
                'meta_value' => 'in túi vải không dệt',
            ]),
        ]));

        $planned = $this->service->planFixAllItems($article, ArticleEditorHistoryService::IMAGE_SLUG_STRATEGY_H2);
        $items = $planned['items'];

        self::assertCount(3, $items);
        self::assertSame('tong-quan-ve-vai-khong-det-va-nhu-cau-in-an', $items[0]['new_slug']);
        self::assertSame('huong-dan-chi-tiet-cach-lua-chon-cong-nghe-in-lua-va-in-chuyen-nhiet-len-tui-vai', $items[1]['new_slug']);
        self::assertSame('huong-dan-chi-tiet-cach-lua-chon-cong-nghe-in-lua-va-in-chuyen-nhiet-len-tui-2', $items[2]['new_slug']);
        foreach ($items as $item) {
            self::assertLessThanOrEqual(80, strlen($item['new_slug']));
        }
        self::assertSame([31, 32, 33], array_column($items, 'seo_media_id'));
        self::assertCount(3, array_unique(array_column($items, 'new_slug')));
    }

    public function test_editor_history_service_normalizes_image_slug_strategy_with_keyword_default(): void
    {
        $history = new ArticleEditorHistoryService();
        self::assertSame('keyword', ArticleEditorHistoryService::DEFAULT_IMAGE_SLUG_STRATEGY);
        self::assertSame('keyword', $history->normalizeImageSlugStrategy(null));
        self::assertSame('keyword', $history->normalizeImageSlugStrategy('invalid'));
        self::assertSame('keyword', $history->normalizeImageSlugStrategy('keyword'));
        self::assertSame('h2', $history->normalizeImageSlugStrategy('H2'));
        self::assertSame('h2', $history->normalizeImageSlugStrategy('h2'));
    }

    private function makeService(): SeoMediaArticleSlugFixAllService
    {
        $urlReplacement = new SeoMediaUrlReplacementService();
        $slugFix = new SeoMediaArticleSlugFixService(
            $this->createMock(SeoMediaStorageService::class),
            $urlReplacement,
            new WordPressAttachmentRenameService(),
        );

        return new SeoMediaArticleSlugFixAllService($slugFix, $urlReplacement);
    }
}
