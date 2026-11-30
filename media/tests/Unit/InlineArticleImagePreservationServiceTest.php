<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Tests\Unit;

use Omnichannel\Addons\Media\Services\InlineArticleImagePreservationService;
use PHPUnit\Framework\TestCase;

final class InlineArticleImagePreservationServiceTest extends TestCase
{
    private InlineArticleImagePreservationService $service;

    protected function setUp(): void
    {
        $this->service = new InlineArticleImagePreservationService();
    }

    public function test_preserves_exact_figure_in_same_section(): void
    {
        $figure = '<figure class="wp-block-image alignwide" data-custom="yes"><img src="https://cdn.test/a.jpg" alt="Alt A" class="wp-image-101" width="900"><figcaption>Caption A</figcaption></figure>';
        $result = $this->service->restore('<h2>Section A</h2><p>Old</p>'.$figure, '<h2>Section A</h2><p>New</p>');

        self::assertStringContainsString($figure, $result['html']);
        self::assertSame(1, $result['restored']);
        self::assertSame([], $result['unmatched']);
    }

    public function test_tracks_sections_when_heading_order_changes(): void
    {
        $original = '<h2>Alpha</h2><img src="/alpha.jpg"><h2>Beta</h2><img src="/beta.jpg">';
        $result = $this->service->restore($original, '<h2>Beta</h2><p>B</p><h2>Alpha</h2><p>A</p>');

        self::assertLessThan(strpos($result['html'], '/alpha.jpg'), strpos($result['html'], '<h2>Alpha</h2>'));
        self::assertLessThan(strpos($result['html'], '/beta.jpg'), strpos($result['html'], '<h2>Beta</h2>'));
        self::assertLessThan(strpos($result['html'], '<h2>Alpha</h2>'), strpos($result['html'], '/beta.jpg'));
    }

    public function test_confident_equivalent_heading_match_restores_image(): void
    {
        $result = $this->service->restore(
            '<h2>Chọn chất liệu phù hợp</h2><img src="/fabric.jpg" alt="Vải">',
            '<h2>Cách chọn chất liệu phù hợp</h2><p>Nội dung mới</p>',
        );

        self::assertStringContainsString('/fabric.jpg', $result['html']);
        self::assertSame([], $result['unmatched']);
    }

    public function test_h3_image_matches_within_its_parent_h2(): void
    {
        $result = $this->service->restore(
            '<h2>Áo khoác</h2><h3>Chất liệu</h3><img src="/coat-fabric.jpg"><h2>Quần</h2><h3>Chất liệu</h3><p>Không có ảnh</p>',
            '<h2>Quần</h2><h3>Chất liệu</h3><p>Mới</p><h2>Áo khoác</h2><h3>Chất liệu</h3><p>Mới</p>',
        );

        $coatHeading = strpos($result['html'], '<h2>Áo khoác</h2>');
        $trousersHeading = strpos($result['html'], '<h2>Quần</h2>');
        $image = strpos($result['html'], '/coat-fabric.jpg');
        self::assertGreaterThan($coatHeading, $image);
        self::assertGreaterThan($trousersHeading, $coatHeading);
    }

    public function test_preserves_multiple_images_and_relative_order(): void
    {
        $result = $this->service->restore(
            '<h2>Gallery</h2><img src="/one.jpg"><figure><img src="/two.jpg"><figcaption>Two</figcaption></figure>',
            '<h2>Gallery</h2><p>New</p>',
        );

        self::assertSame(2, $result['restored']);
        self::assertLessThan(strpos($result['html'], '/two.jpg'), strpos($result['html'], '/one.jpg'));
    }

    public function test_deleted_section_is_unmatched_and_not_inserted_elsewhere(): void
    {
        $result = $this->service->restore(
            '<h2>Deleted topic</h2><img src="/orphan.jpg" class="wp-image-404">',
            '<h2>Unrelated destination</h2><p>New</p>',
        );

        self::assertStringNotContainsString('/orphan.jpg', $result['html']);
        self::assertSame('section_not_matched', $result['unmatched'][0]['reason']);
        self::assertSame(404, $result['unmatched'][0]['media_id']);
    }

    public function test_existing_image_is_not_duplicated_and_original_markup_wins(): void
    {
        $originalFigure = '<figure class="aligncenter"><img src="https://cdn.test/a.jpg" class="wp-image-8" alt="Original"><figcaption>Keep me</figcaption></figure>';
        $result = $this->service->restore(
            '<h2>A</h2>'.$originalFigure,
            '<h2>A</h2><p>New</p><img src="https://cdn.test/a.jpg" alt="Generated duplicate">',
        );

        self::assertSame(1, substr_count($result['html'], 'cdn.test/a.jpg'));
        self::assertStringContainsString($originalFigure, $result['html']);
        self::assertSame(1, $result['duplicate_prevented']);
    }
}
