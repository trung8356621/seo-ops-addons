<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Feature;

use App\Models\Site;
use App\Models\SiteMeta;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\WordPress\Services\WordPressMediaLibraryService;
use Tests\TestCase;

final class ArticleFeaturedUrlOnlySyncWpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (Schema::hasTable('seo_database_connections')) {
            DB::table('seo_database_connections')->update(['is_active' => false]);
        }
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge('sqlite');
        DB::connection('sqlite')->getPdo();

        Config::set('database.connections.omi_seo_ai', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge('omi_seo_ai');
        DB::connection('omi_seo_ai')->getPdo();

        Storage::fake('public');
        $this->createBaseTables();
        $this->createSeoTables();
    }

    public function test_url_only_featured_existing_on_wp_resolves_attachment_and_calls_set_featured_image(): void
    {
        [$site, $article] = $this->createSiteAndArticle('https://wp-url-sync.test');
        $selectedUrl = 'https://wp-url-sync.test/wp-content/uploads/2026/12/11695-errors.webp';

        app(ArticleMediaLocalService::class)->applyFeaturedLocal($article, 0, $selectedUrl);

        $mediaPayloads = [];
        $importCalls = 0;

        Http::fake(function ($request) use (&$mediaPayloads, &$importCalls, $selectedUrl) {
            $url = (string) $request->url();
            if (str_contains($url, '/wp-json/wp/v2/media')) {
                return Http::response([
                    [
                        'id' => 777,
                        'source_url' => $selectedUrl,
                        'slug' => '11695-errors',
                        'alt_text' => 'Tone-sur-tone',
                        'mime_type' => 'image/webp',
                    ],
                ], 200, ['X-WP-Total' => '1', 'X-WP-TotalPages' => '1']);
            }
            if (str_contains($url, '/wp-json/omi-seo-ai/v1/attachments/import')) {
                $importCalls++;

                return Http::response(['success' => true, 'attachment_id' => 999, 'url' => $selectedUrl], 200);
            }
            if (str_contains($url, '/wp-json/omi-seo-ai/v1/posts/456/media')) {
                $mediaPayloads[] = $request->data();

                return Http::response([
                    'success' => true,
                    'message' => 'featured updated',
                    'featured_image_url' => $selectedUrl,
                ], 200);
            }

            return Http::response(['success' => false], 404);
        });

        $push = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh() ?? $article);

        self::assertTrue($push['attempted']);
        self::assertTrue($push['success'], (string) ($push['message'] ?? ''));
        self::assertSame(0, $importCalls);
        self::assertCount(1, $mediaPayloads);
        self::assertSame(777, (int) ($mediaPayloads[0]['featured_attachment_id'] ?? 0));

        $fresh = $article->fresh();
        self::assertSame('777', $fresh->articleMetas()->where('meta_key', ArticleMediaLocalService::META_FEATURED_ATTACHMENT_ID)->value('meta_value'));
        self::assertNull($fresh->articleMetas()->where('meta_key', ArticleMediaLocalService::META_MEDIA_PENDING_SYNC)->value('meta_value'));
    }

    public function test_url_only_featured_not_on_wp_imports_once_and_retry_does_not_duplicate_attachment(): void
    {
        [$site, $article] = $this->createSiteAndArticle('https://wp-url-import.test');
        $selectedUrl = 'https://wp-url-import.test/wp-content/uploads/2026/12/new-fashion.png';
        $importedWpUrl = 'https://wp-url-import.test/wp-content/uploads/2026/12/new-fashion-imported.png';
        $pngBinary = $this->samplePngBinary();

        app(ArticleMediaLocalService::class)->applyFeaturedLocal($article, 0, $selectedUrl);

        $importCalls = 0;
        $mediaCalls = 0;
        $mediaPayloads = [];

        Http::fake(function ($request) use (&$importCalls, &$mediaCalls, &$mediaPayloads, $selectedUrl, $importedWpUrl, $pngBinary) {
            $url = (string) $request->url();
            if (str_contains($url, '/wp-json/wp/v2/media')) {
                return Http::response([], 200, ['X-WP-Total' => '0', 'X-WP-TotalPages' => '1']);
            }
            if ($url === $selectedUrl) {
                return Http::response($pngBinary, 200, ['Content-Type' => 'image/png']);
            }
            if (str_contains($url, '/wp-json/omi-seo-ai/v1/attachments/import')) {
                $importCalls++;

                return Http::response([
                    'success' => true,
                    'attachment_id' => 888,
                    'url' => $importedWpUrl,
                ], 200);
            }
            if (str_contains($url, '/wp-json/omi-seo-ai/v1/posts/456/media')) {
                $mediaCalls++;
                $mediaPayloads[] = $request->data();
                if ($mediaCalls === 1) {
                    return Http::response(['success' => false, 'message' => 'Temporary WP 502'], 502);
                }

                return Http::response([
                    'success' => true,
                    'message' => 'featured updated',
                    'featured_image_url' => $importedWpUrl,
                ], 200);
            }

            return Http::response(['success' => false], 404);
        });

        // Attempt 1: import succeeds (attachment 888), setFeaturedImage fails -> must keep pending.
        $attempt1 = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh() ?? $article);
        self::assertTrue($attempt1['attempted']);
        self::assertFalse($attempt1['success']);
        self::assertSame(1, $importCalls, (string) ($attempt1['message'] ?? ''));
        self::assertSame('1', $article->fresh()->articleMetas()->where('meta_key', ArticleMediaLocalService::META_MEDIA_PENDING_SYNC)->value('meta_value'));
        self::assertSame('888', $article->fresh()->articleMetas()->where('meta_key', ArticleMediaLocalService::META_FEATURED_ATTACHMENT_ID)->value('meta_value'));

        // Attempt 2 (retry): must NOT import again, must reuse attachment 888 and succeed.
        $attempt2 = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh() ?? $article);
        self::assertTrue($attempt2['attempted']);
        self::assertTrue($attempt2['success'], (string) ($attempt2['message'] ?? ''));
        self::assertSame(1, $importCalls);
        self::assertCount(2, $mediaPayloads);
        self::assertSame(888, (int) ($mediaPayloads[1]['featured_attachment_id'] ?? 0));
        self::assertNull($article->fresh()->articleMetas()->where('meta_key', ArticleMediaLocalService::META_MEDIA_PENDING_SYNC)->value('meta_value'));
    }

    public function test_url_only_featured_import_failure_keeps_pending_and_returns_error(): void
    {
        [$site, $article] = $this->createSiteAndArticle('https://wp-url-fail.test');
        $brokenUrl = 'https://wp-url-fail.test/wp-content/uploads/2026/12/missing.webp';

        app(ArticleMediaLocalService::class)->applyFeaturedLocal($article, 0, $brokenUrl);

        Http::fake(function ($request) use ($brokenUrl) {
            $url = (string) $request->url();
            if (str_contains($url, '/wp-json/wp/v2/media')) {
                return Http::response([], 200, ['X-WP-Total' => '0', 'X-WP-TotalPages' => '1']);
            }
            if ($url === $brokenUrl) {
                return Http::response('Not Found', 404);
            }

            return Http::response(['success' => false], 500);
        });

        $push = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh() ?? $article);

        self::assertTrue($push['attempted']);
        self::assertFalse($push['success']);
        self::assertNotSame('', $push['message']);
        self::assertSame('1', $article->fresh()->articleMetas()->where('meta_key', ArticleMediaLocalService::META_MEDIA_PENDING_SYNC)->value('meta_value'));
    }

    public function test_explicit_clear_featured_still_calls_clear_featured_image(): void
    {
        [$site, $article] = $this->createSiteAndArticle('https://wp-url-clear.test');
        app(ArticleMediaLocalService::class)->clearFeaturedLocal($article);

        $clearCalled = 0;
        Http::fake(function ($request) use (&$clearCalled) {
            $url = (string) $request->url();
            if (str_contains($url, '/wp-json/omi-seo-ai/v1/posts/456/media') && (int) ($request->data()['featured_attachment_id'] ?? -1) === 0) {
                $clearCalled++;

                return Http::response(['success' => true, 'message' => 'cleared'], 200);
            }

            return Http::response(['success' => false], 404);
        });

        $push = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh() ?? $article);

        self::assertTrue($push['attempted']);
        self::assertTrue($push['success'], (string) ($push['message'] ?? ''));
        self::assertSame(1, $clearCalled);
    }

    public function test_url_only_featured_blocks_ssrf_private_and_loopback_urls(): void
    {
        [$site, $article] = $this->createSiteAndArticle('https://wp-url-ssrf.test');
        Http::fake();

        foreach ([
            'http://127.0.0.1/secret.png',
            'http://169.254.169.254/latest/meta-data',
            'http://localhost/admin.png',
        ] as $ssrfUrl) {
            app(ArticleMediaLocalService::class)->applyFeaturedLocal($article, 0, $ssrfUrl);
            $push = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh() ?? $article);

            self::assertTrue($push['attempted']);
            self::assertFalse($push['success']);
            self::assertStringContainsString('SSRF', (string) ($push['message'] ?? ''));
            self::assertSame('1', $article->fresh()->articleMetas()->where('meta_key', ArticleMediaLocalService::META_MEDIA_PENDING_SYNC)->value('meta_value'));
        }

        Http::assertNothingSent();
    }

    /**
     * @return array{0: Site, 1: SeoArticle}
     */
    private function createSiteAndArticle(string $baseUrl): array
    {
        $user = User::factory()->create(['role' => User::ROLE_OWNER]);
        $domain = (string) parse_url($baseUrl, PHP_URL_HOST);
        $site = Site::query()->create([
            'user_id' => $user->id,
            'domain' => $domain,
            'status' => 'active',
        ]);
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'seo_migration_token', 'meta_value' => 'write-token']);
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'seo_read_token', 'meta_value' => 'read-token']);
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'seo_platform', 'meta_value' => 'wordpress']);
        SiteMeta::query()->create(['site_id' => $site->id, 'meta_key' => 'wp_home_url', 'meta_value' => $baseUrl]);

        $article = SeoArticle::query()->create([
            'user_id' => $user->id,
            'site_id' => $site->id,
            'title' => 'URL-only Featured Article',
            'slug' => 'url-only-featured-article',
            'body' => '<p>Body</p>',
            'status' => 'draft',
            'type' => 'article',
            'wp_post_id' => 456,
        ]);

        return [$site, $article];
    }

    private function samplePngBinary(): string
    {
        $im = imagecreatetruecolor(24, 24);
        $bg = imagecolorallocate($im, 120, 140, 160);
        imagefill($im, 0, 0, $bg);
        ob_start();
        imagepng($im);
        $bin = (string) ob_get_clean();
        imagedestroy($im);

        return str_pad($bin, 320, "\0");
    }

    private function createBaseTables(): void
    {
        Schema::connection('sqlite')->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->string('role')->default('user');
            $table->string('status')->default('normal');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('sites', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('domain');
            $table->string('name')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection('sqlite')->create('site_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->index();
            $table->string('meta_key')->index();
            $table->longText('meta_value')->nullable();
            $table->timestamps();
        });
    }

    private function createSeoTables(): void
    {
        Schema::connection('omi_seo_ai')->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->longText('body')->nullable();
            $table->longText('editor_document')->nullable();
            $table->string('status')->default('draft');
            $table->string('type')->default('article');
            $table->unsignedBigInteger('wp_post_id')->nullable();
            $table->integer('document_version')->default(1);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection('omi_seo_ai')->create('article_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id')->index();
            $table->string('meta_key')->index();
            $table->longText('meta_value')->nullable();
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('article_media_states', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id')->index();
            $table->unsignedBigInteger('media_id')->nullable();
            $table->string('role')->default('featured');
            $table->unsignedInteger('position')->default(0);
            $table->string('source')->nullable();
            $table->string('status')->nullable();
            $table->string('display_url')->nullable();
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('seo_media', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable()->index();
            $table->unsignedBigInteger('article_id')->nullable()->index();
            $table->string('filename');
            $table->string('slug');
            $table->string('path');
            $table->string('url');
            $table->string('source')->default('wordpress');
            $table->unsignedBigInteger('wp_attachment_id')->nullable()->index();
            $table->timestamp('wp_synced_at')->nullable();
            $table->string('status')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('seo_media_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('media_id')->index();
            $table->string('meta_key')->index();
            $table->longText('meta_value')->nullable();
            $table->timestamps();
            $table->unique(['media_id', 'meta_key']);
        });

        Schema::connection('omi_seo_ai')->create('seo_image_optimization_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable()->index();
            $table->boolean('auto_convert_webp')->default(false);
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('seo_project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id')->nullable()->index();
            $table->unsignedBigInteger('project_id')->nullable()->index();
            $table->timestamp('archived_at')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('wordpress_article_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id')->index();
            $table->unsignedBigInteger('site_id')->nullable()->index();
            $table->unsignedBigInteger('wp_post_id')->nullable()->index();
            $table->string('wp_post_type')->nullable();
            $table->string('wp_status')->nullable();
            $table->string('wp_permalink')->nullable();
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('seo_wp_media_edited_pending', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->index();
            $table->unsignedBigInteger('wp_attachment_id')->index();
            $table->unsignedBigInteger('seo_media_id')->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('keywords', function (Blueprint $table): void {
            $table->id();
            $table->string('phrase');
            $table->string('type')->default('normal');
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('keyword_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('keyword_id')->index();
            $table->string('meta_key')->index();
            $table->longText('meta_value')->nullable();
            $table->timestamps();
        });

        Schema::connection('omi_seo_ai')->create('seo_watermark_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable()->index();
            $table->boolean('enabled')->default(false);
            $table->timestamps();
        });
    }
}
