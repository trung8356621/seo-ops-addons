<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Support;

use Omnichannel\Addons\Media\Models\SeoMedia;

/**
 * Images a Native Agent made with a personal subscription (Desktop). They are illustrations of a design, never photos
 * of a delivered order, and stay inside SEO-OPS until the Owner has settled the commercial-use question:
 * NATIVE_AGENT_IMAGES_PUBLISH_ALLOWED=true lets the normal WordPress sync take them.
 */
final class NativeAgentImage
{
    /** Key in seo_media.prompt_variables; set on the featured image, the contact sheet and every cut-out. */
    public const KEY = 'native_agent_image';

    public const SOURCE = 'native_agent';

    public const HELD_MESSAGE = 'Ảnh AI của Native Agent chưa được Owner cho phép đăng nên chưa đẩy lên WordPress.';

    public static function publishAllowed(): bool
    {
        return (bool) config('seo-content-ai.native_agent_images.publish_allowed', false);
    }

    public static function is(SeoMedia $media): bool
    {
        $variables = $media->prompt_variables;

        return is_array($variables) && isset($variables[self::KEY]);
    }

    public static function isHeld(SeoMedia $media): bool
    {
        return ! self::publishAllowed() && self::is($media);
    }
}
