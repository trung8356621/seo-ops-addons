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

    /** The article as it may leave SEO-OPS: held images are taken out of the copy, the article itself keeps them. */
    public static function withoutHeld(string $html): string
    {
        if (self::publishAllowed() || preg_match_all('#/storage/(uploads/seo_media/[^"\'\s>?]+)#i', $html, $m) < 1) {
            return $html;
        }
        foreach (self::heldAt($m[1]) as $media) {
            $html = self::removeImage($html, $media->publicUrl());
        }

        return $html;
    }

    /** How many images {@see withoutHeld()} would take out. */
    public static function heldCount(string $html): int
    {
        return self::publishAllowed() || preg_match_all('#/storage/(uploads/seo_media/[^"\'\s>?]+)#i', $html, $m) < 1 ? 0 : count(self::heldAt($m[1]));
    }

    /**
     * @param  list<string>  $paths  as they stand in the text
     * @return list<SeoMedia>
     */
    private static function heldAt(array $paths): array
    {
        $paths = array_values(array_unique(array_merge($paths, array_map(static fn (string $p): string => rawurldecode(html_entity_decode($p, ENT_QUOTES | ENT_HTML5, 'UTF-8')), $paths))));

        return SeoMedia::query()->whereIn('path', $paths)->get()->filter(self::isHeld(...))->values()->all();
    }

    /** Takes one image out of the text together with the figure, or the paragraph that holds nothing else. */
    public static function removeImage(string $html, string $url): string
    {
        $img = '<img\b[^>]*\bsrc\s*=\s*["\'][^"\']*'.preg_quote($url, '#').'(?:\?[^"\']*)?["\'][^>]*>';
        foreach (['#<figure\b[^>]*>(?:(?!</?figure\b)[\s\S])*?'.$img.'(?:(?!</?figure\b)[\s\S])*?</figure\s*>\s*#iu', '#<p\b[^>]*>\s*'.$img.'\s*</p\s*>\s*#iu', '#'.$img.'#iu'] as $pattern) {
            $html = preg_replace($pattern, '', $html) ?? $html;
        }

        return $html;
    }
}
