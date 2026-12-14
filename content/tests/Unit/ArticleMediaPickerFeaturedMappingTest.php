<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Content\Support\ArticleFeaturedImageResolver;
use Omnichannel\Addons\Media\Models\SeoMedia;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\ProjectRoot;

final class ArticleMediaPickerFeaturedMappingTest extends TestCase
{
    public function test_article_picker_sources_never_emit_synthetic_positional_ids(): void
    {
        $js = (string) file_get_contents(
            ProjectRoot::addonsPath().'/media/resources/js/utils/articleImagesUtils.js',
        );
        $php = (string) file_get_contents(
            ProjectRoot::addonsPath().'/media/src/Services/ArticlePostImagesService.php',
        );
        $editArticle = (string) file_get_contents(
            ProjectRoot::addonsPath().'/content/src/Filament/Resources/ArticleResource/Pages/EditArticle.php',
        );

        self::assertStringNotContainsString('wpId > 0 ? wpId : seoId > 0 ? seoId : index + 1', $js);
        self::assertStringContainsString('wpId > 0 ? wpId : seoId > 0 ? seoId : 0', $js);
        self::assertStringNotContainsString('$index + 1', $php);
        self::assertStringNotContainsString('count($merged) + 1', $editArticle);
    }

    public function test_featured_resolver_rejects_unrelated_seo_media_on_numeric_id_collision(): void
    {
        $resolver = new ArticleFeaturedImageResolver();
        $method = new ReflectionMethod(ArticleFeaturedImageResolver::class, 'isCompatibleSeoMedia');
        $method->setAccessible(true);

        $unrelated = new SeoMedia([
            'path' => 'uploads/seo_media/tui-vai-sieu-thi-fadoda-5.jpg',
            'url' => '/storage/uploads/seo_media/tui-vai-sieu-thi-fadoda-5.jpg',
        ]);

        self::assertFalse($method->invoke(
            $resolver,
            $unrelated,
            6,
            'https://baloquatang.net/wp-content/uploads/2026/12/11695-errors.webp',
        ));

        $matchingStem = new SeoMedia([
            'path' => 'uploads/seo_media/11695-errors.jpg',
            'url' => '/storage/uploads/seo_media/11695-errors.jpg',
        ]);

        self::assertTrue($method->invoke(
            $resolver,
            $matchingStem,
            6,
            'https://baloquatang.net/wp-content/uploads/2026/12/11695-errors.webp',
        ));

        $matchingLocal = new SeoMedia([
            'path' => 'uploads/seo_media/tui-vai-sieu-thi-fadoda-5.jpg',
            'url' => '/storage/uploads/seo_media/tui-vai-sieu-thi-fadoda-5.jpg',
        ]);

        self::assertTrue($method->invoke(
            $resolver,
            $matchingLocal,
            6,
            '/storage/uploads/seo_media/tui-vai-sieu-thi-fadoda-5.jpg',
        ));
    }

    public function test_mutation_and_local_service_allow_remote_http_featured_without_numeric_id(): void
    {
        $mutation = (string) file_get_contents(
            ProjectRoot::addonsPath().'/content/src/Services/ArticleEditor/ArticleEditorMediaMutationService.php',
        );
        $local = (string) file_get_contents(
            ProjectRoot::addonsPath().'/media/src/Services/ArticleMediaLocalService.php',
        );

        self::assertStringContainsString('isValidRemoteImageUrl', $mutation);
        self::assertStringContainsString('delete()', $local);
        self::assertStringContainsString('META_FEATURED_ATTACHMENT_ID', $local);
    }
}
