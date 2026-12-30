<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Omnichannel\Addons\Seo\Support\SeoReasonPresentation;
use Tests\TestCase;

/** The SEO score counted images whose file was gone (article 11725: 96/100 with "Image unavailable" in the editor). */
final class SeoImageCountOnlyRealImagesTest extends TestCase
{
    /** Files and the media library: WordPressImageDeliveryDatabaseLaneTest. */
    public function test_placeholders_are_not_counted_and_a_silent_library_condemns_no_image(): void
    {
        $img = static fn (string $src): string => '<p><img src="'.$src.'" alt="Ảnh"></p>';
        $count = static fn (string ...$src): int => SeoReasonPresentation::imageRatioMetrics('<p>Bài viết</p>'.implode('', array_map($img, $src)))['current_image_count'];

        self::assertSame(0, $count('data:image/svg+xml,%3Csvg%3EImage%20unavailable%3C/svg%3E', '/images/placeholder-loading.svg', 'blob:https://seo-ops.test/1', ''));
        self::assertSame(1, $count('https://web.test/wp-content/uploads/a.webp', '/images/placeholder-loading.svg'));
        self::assertSame(1, $count('/storage/uploads/seo_media/a.png', ''));
    }
}
