<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Seo\Support\SeoReasonPresentation;
use Tests\TestCase;

/** The SEO score counted images whose file was gone (article 11725: 96/100 with "Image unavailable" in the editor). */
final class SeoImageCountOnlyRealImagesTest extends TestCase
{
    public function test_only_images_that_exist_are_counted(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('uploads/seo_media/co.png', str_repeat('x', 400));
        Storage::disk('public')->put('uploads/seo_media/rong.png', '');
        $img = static fn (string $src): string => '<p><img src="'.$src.'" alt="Ảnh"></p>';

        $count = static fn (string ...$src): int => SeoReasonPresentation::imageRatioMetrics('<p>Bài viết</p>'.implode('', array_map($img, $src)))['current_image_count'];

        self::assertSame(3, $count('/storage/uploads/seo_media/co.png', 'https://seo-ops.test/storage/uploads/seo_media/co.png?seo_reload=1', 'https://web.test/wp-content/uploads/a.webp'));
        self::assertSame(0, $count('/storage/uploads/seo_media/mat.png', '/storage/uploads/seo_media/rong.png', 'data:image/svg+xml,%3Csvg%3EImage%20unavailable%3C/svg%3E', '/images/placeholder-loading.svg', ''));
    }
}
