<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Services\Releases\ArticleContentMeaning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArticleContentMeaningTest extends TestCase
{
    /** As written by the AI, and as the editor wrote it back after "Lưu" without typing (article 12441, 2026-12-26). */
    private const WRITTEN = '<p>Mở bài.</p><div class="seo-managed-cta" data-cta-placement="cta_001" data-cta-run="e3">[seo_ops_cta placement="cta_001"]Xem [website].[/seo_ops_cta]</div>
<ul>
<li>
<strong>Mang đồ nặng</strong> như giày.</li>
<li>Đi mưa</li></ul><table><thead><tr><th>Tiêu chí</th></tr></thead> <tbody><tr><td>Vải <a href="https://a.test/x">bố</a></td></tr></tbody></table><p class="omi-faq-placeholder" data-omi-faq="1">[omi_faq]</p><p><img src="a.jpg" alt="Túi"></p>';

    private const SAVED = '<p>Mở bài.</p><p>[seo_ops_cta placement="cta_001"]Xem [website].[/seo_ops_cta]</p><ul><li><p><strong>Mang đồ nặng </strong>như giày.</p></li><li><p>Đi mưa</p></li></ul><table style="min-width: 75px;"><tr><th colspan="1" rowspan="1"><p>Tiêu chí</p></th></tr><tr><td colspan="1" rowspan="1"><p>Vải <a href="https://a.test/x" target="_blank" rel="noopener noreferrer">bố</a></p></td></tr></table><p> </p><p class="omi-faq-placeholder">[omi_faq]</p><p><img class="x" src="b.jpg" alt="Túi"></p>';

    public function test_a_save_without_typing_says_the_same(): void
    {
        $this->assertSame($this->hash(self::WRITTEN), $this->hash(self::SAVED));
        $this->assertSame($this->hash('<p><strong><em>a</em></strong> b</p>'), $this->hash('<p><em><strong>a</strong></em> b</p>'));
    }

    #[DataProvider('edits')]
    public function test_every_real_edit_is_a_change(string $from, string $to): void
    {
        $this->assertStringContainsString($from, self::SAVED);
        $this->assertNotSame($this->hash(self::WRITTEN), $this->hash(str_replace($from, $to, self::SAVED)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function edits(): iterable
    {
        yield 'word' => ['Đi mưa', 'Đi nắng'];
        yield 'joined words' => ['Đi mưa', 'Đimưa'];
        yield 'punctuation' => ['Mở bài.', 'Mở bài!'];
        yield 'bold removed' => ['<strong>Mang đồ nặng </strong>', 'Mang đồ nặng '];
        yield 'bold moved' => ['<strong>Mang đồ nặng </strong>', 'Mang <strong>đồ nặng </strong>'];
        yield 'link target' => ['a.test/x', 'a.test/y'];
        yield 'link removed' => ['<a href="https://a.test/x" target="_blank" rel="noopener noreferrer">bố</a>', 'bố'];
        yield 'nofollow' => ['noopener noreferrer', 'noopener noreferrer nofollow'];
        yield 'paragraph to heading' => ['<p>Mở bài.</p>', '<h2>Mở bài.</h2>'];
        yield 'header cell' => ['<th colspan="1" rowspan="1"><p>Tiêu chí</p></th>', '<td colspan="1" rowspan="1"><p>Tiêu chí</p></td>'];
        yield 'merged cell' => ['<th colspan="1"', '<th colspan="2"'];
        yield 'list type' => ['<ul>', '<ol>'];
        yield 'items joined' => ['</p></li><li><p>Đi', ' Đi'];
        yield 'split paragraph' => ['<p>Đi mưa</p>', '<p>Đi</p><p>mưa</p>'];
        yield 'image description' => ['alt="Túi"', 'alt="Balo"'];
        yield 'image removed' => ['<img class="x" src="b.jpg" alt="Túi">', ''];
        yield 'image added' => ['<p>Mở bài.</p>', '<p>Mở bài.</p><p><img src="c.jpg" alt=""></p>'];
        yield 'colour' => ['Mở bài.', '<span style="color: red">Mở bài.</span>'];
        yield 'alignment' => ['<p>Mở bài.</p>', '<p style="text-align: center">Mở bài.</p>'];
        yield 'shortcode' => ['placement="cta_001"', 'placement="cta_002"'];
        yield 'cta removed' => ['<p>[seo_ops_cta placement="cta_001"]Xem [website].[/seo_ops_cta]</p>', ''];
        yield 'script' => ['Mở bài.', 'Mở bài.<script>x()</script>'];
    }

    public function test_an_image_is_known_by_its_key(): void
    {
        $this->assertNotSame(ArticleContentMeaning::hash(self::SAVED, ['media:1:aa']), ArticleContentMeaning::hash(self::SAVED, ['media:1:bb']));
    }

    private function hash(string $body): string
    {
        return ArticleContentMeaning::hash($body, ['media:1:aa', 'url:c']);
    }
}
