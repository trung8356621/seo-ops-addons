<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Media\Services\ArticleEditorSupplementalImagesService;
use Omnichannel\Addons\Media\Services\InlineArticleImagePreservationService;
use Omnichannel\Addons\Media\Services\RewriteUnmatchedImageRetentionService;
use Tests\TestCase;

/**
 * E2E Run #58: Rewrite dropped original inline images (#3115 1/7, #3121 2/5, #3196 forecast 0/21)
 * because headings were extended/renamed and unmatched images only reached laravel.log.
 */
final class RewriteInlineImagePreservationBehaviorTest extends TestCase
{
    private InlineArticleImagePreservationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new InlineArticleImagePreservationService;
        $seo = Schema::connection('omi_seo_ai');
        foreach (['articles', 'article_meta', 'wordpress_article_links'] as $t) {
            $seo->dropIfExists($t);
        }
        $seo->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $seo->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('title')->nullable();
            $t->longText('body')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
        });
    }

    public function test_entity_heading_extended_with_description_matches_by_containment(): void
    {
        $original = '<h2>Điểm danh các địa điểm</h2><h3>Sportee</h3><img src="https://x.com/u/Balo-da-nha-Sportee.jpg" alt="Sportee"><h3>Balotot.com</h3><img src="https://x.com/u/Balo-quai-cheo.jpg">';
        $generated = '<h2>Nhóm cửa hàng thể thao</h2><h3>Balotot.com - Đa dạng thương hiệu balo</h3><p>B</p><h3>Sportee - Điểm đến cho balo thể thao và du lịch</h3><p>S</p>';

        $result = $this->service->restore($original, $generated);

        self::assertSame([], $result['unmatched']);
        self::assertSame(['containment', 'containment'], array_column($result['matched'], 'method'));
        $html = $result['html'];
        self::assertGreaterThan(strpos($html, 'Sportee - Điểm đến'), strpos($html, 'Balo-da-nha-Sportee.jpg'));
        self::assertGreaterThan(strpos($html, 'Balotot.com - Đa dạng'), strpos($html, 'Balo-quai-cheo.jpg'));
        self::assertLessThan(strpos($html, 'Sportee - Điểm đến'), strpos($html, 'Balo-quai-cheo.jpg'), 'Each image stays in its own section.');
    }

    public function test_two_containment_candidates_are_ambiguous_and_never_placed(): void
    {
        $original = '<h3>Balo Vans</h3><img src="https://x.com/u/vans.jpg">';
        $generated = '<h2>A</h2><h3>Balo Vans - Điểm đến thời trang đường phố</h3><p>a</p><h3>Balo Vans / Tina / Vipi shop và các địa chỉ khác</h3><p>b</p>';

        $result = $this->service->restore($original, $generated);

        self::assertStringNotContainsString('vans.jpg', $result['html']);
        self::assertSame('ambiguous_heading', $result['unmatched'][0]['reason']);
        self::assertCount(2, $result['unmatched'][0]['candidates']);
    }

    public function test_generic_short_heading_never_matches_by_substring(): void
    {
        $original = '<h3>Bước 1</h3><img src="https://x.com/u/step.jpg"><h2>Lưu ý</h2><img src="https://x.com/u/note.jpg">';
        $generated = '<h2>Lưu ý khi chọn balo đi học</h2><p>x</p><h3>Bước 1: Chọn tải trọng</h3><p>y</p>';

        $result = $this->service->restore($original, $generated);

        self::assertStringNotContainsString('step.jpg', $result['html']);
        self::assertStringNotContainsString('note.jpg', $result['html']);
        self::assertSame(['section_not_matched', 'section_not_matched'], array_column($result['unmatched'], 'reason'));
    }

    public function test_renamed_heading_stays_unmatched_and_keeps_metadata(): void
    {
        $figure = '<figure class="wp-block-image"><img src="https://x.com/u/paste-7dc9.webp" alt="Đeo balo sai" title="T"><figcaption>Cột sống</figcaption></figure>';
        $original = '<h2>Tại sao đeo balo sai cách lại gây hại cho cơ thể?</h2>'.$figure.'<h2>Kết luận</h2><img src="https://x.com/u/banner.webp" class="wp-image-22684">';
        $generated = '<h2>Tác hại của thói quen đeo balo sai cách</h2><p>a</p><h2>Kết luận</h2><p>b</p>';

        $result = $this->service->restore($original, $generated);

        self::assertStringNotContainsString('paste-7dc9.webp', $result['html']);
        self::assertStringContainsString('banner.webp', $result['html']);
        self::assertSame('exact', $result['matched'][0]['method']);
        $u = $result['unmatched'][0];
        self::assertSame(['section_not_matched', 'Đeo balo sai', 'T', 'Cột sống', 'Tại sao đeo balo sai cách lại gây hại cho cơ thể?'], [$u['reason'], $u['alt'], $u['title'], $u['caption'], $u['heading']]);
        self::assertSame($figure, $u['html']);
    }

    public function test_intro_image_without_heading_is_restored_into_new_intro(): void
    {
        $original = '<p>Mở bài</p><img src="https://x.com/u/intro.jpg"><h2>A</h2><p>a</p>';
        $generated = '<p>Mở bài mới</p><h2>Khác hẳn</h2><p>x</p>';

        $result = $this->service->restore($original, $generated);

        self::assertSame([], $result['unmatched']);
        self::assertSame('intro', $result['matched'][0]['method']);
        self::assertLessThan(strpos($result['html'], '<h2>Khác hẳn</h2>'), strpos($result['html'], 'intro.jpg'));
        self::assertGreaterThan(strpos($result['html'], 'Mở bài mới'), strpos($result['html'], 'intro.jpg'));
    }

    public function test_unmatched_images_are_retained_offered_in_editor_and_idempotent_across_runs(): void
    {
        DB::connection('omi_seo_ai')->table('articles')->insert(['id' => 3115, 'site_id' => 3, 'title' => 'T', 'body' => '']);
        $article = SeoArticle::query()->findOrFail(3115);
        $retention = app(RewriteUnmatchedImageRetentionService::class);

        $original = '<h2>Tại sao đeo balo sai cách?</h2><img src="https://x.com/u/a.webp" alt="A"><img src="https://x.com/u/b.webp"><h2>Kết luận</h2><img src="https://x.com/u/c.webp">';
        $run1 = $this->service->restore($original, '<h2>Tác hại khi đeo sai</h2><p>x</p><h2>Kết luận</h2><p>y</p>');
        $article->forceFill(['body' => $run1['html']])->save();
        self::assertSame(['retained' => 2, 'added' => 2, 'released' => 0], $retention->retain($article, $run1['unmatched'], $run1['html']));

        // Editor library (Images tab / media picker) offers exactly the 2 retained originals, with alt + source heading.
        $rows = app(ArticleEditorSupplementalImagesService::class)->forArticle($article->fresh(), '', []);
        self::assertSame(['https://x.com/u/a.webp', 'https://x.com/u/b.webp'], array_column($rows, 'src'));
        self::assertSame(['rewrite_unmatched', 'rewrite_unmatched'], array_column($rows, 'origin'));
        self::assertSame('A', $rows[0]['alt']);
        self::assertStringContainsString('Tại sao đeo balo sai cách?', $rows[0]['origin_label']);

        // Repeated Rewrite: the new "original" is the rewritten body; nothing is lost, nothing duplicated.
        $run2 = $this->service->restore($run1['html'], '<h2>Tác hại</h2><p>z</p><h2>Kết luận</h2><p>w</p>');
        self::assertSame(1, substr_count($run2['html'], 'c.webp'), 'No duplicate insertion.');
        self::assertSame(['retained' => 2, 'added' => 0, 'released' => 0], $retention->retain($article, $run2['unmatched'], $run2['html']));
        self::assertCount(2, $retention->entries($article));

        // Manual insertion of one retained image → it leaves the library on the next run / read.
        $manual = $run2['html'].'<p><img src="https://x.com/u/a.webp" alt="A"></p>';
        $article->forceFill(['body' => $manual])->save();
        self::assertCount(1, $retention->availableFor($article->fresh()));
        self::assertSame(['retained' => 1, 'added' => 0, 'released' => 1], $retention->retain($article, [], $manual));
        self::assertSame(['https://x.com/u/b.webp'], array_column($retention->entries($article), 'src'));
    }

    public function test_preview_reports_matched_ambiguous_and_unmatched_against_outline_headings(): void
    {
        $original = '<h3>Sportee</h3><img src="/s.jpg"><h3>Balo Vans</h3><img src="/v.jpg"><h3>Cửa hàng Momo</h3><img src="/m.jpg">';
        $outline = [
            ['level' => 2, 'heading' => 'Nhóm thể thao'],
            ['level' => 3, 'heading' => 'Sportee - Điểm đến cho balo thể thao'],
            ['level' => 3, 'heading' => 'Momo - Địa chỉ quen thuộc'],
            ['level' => 3, 'heading' => 'Balo Vans - Đường phố'],
            ['level' => 3, 'heading' => 'Balo Vans / Tina / Vipi shop'],
        ];

        $decisions = $this->service->previewDecisions($original, $outline);

        self::assertSame(['matched', 'ambiguous', 'unmatched'], array_column($decisions, 'decision'));
    }
}
