<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Media\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Media\Exceptions\ImageApiOffException;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleEditorMediaAiService;
use Omnichannel\Addons\Media\Services\EditorImageTaskResolverService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** The gallery prompt is unset on purpose (paid Image API off): the dialog must open with a message, and nothing may call the API. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class GalleryPromptPreviewDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1' && getenv('MYSQL_LANE') !== '1') {
            $this->markTestSkipped('Database lane disabled (PG_LANE=1 or MYSQL_LANE=1).');
        }
        parent::setUp();
        $pg = getenv('PG_LANE') === '1';
        $env = static fn (string $k, string $d = ''): string => (string) (getenv(($pg ? 'PG_LANE_' : 'MYSQL_LANE_').$k) ?: $d);
        $base = $pg
            ? ['driver' => 'pgsql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '5432'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8', 'prefix' => '', 'search_path' => 'public', 'sslmode' => 'prefer']
            : ['driver' => 'mysql', 'host' => $env('HOST'), 'port' => (int) $env('PORT', '3306'), 'username' => $env('USER'), 'password' => $env('PASSWORD'), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        Config::set('database.connections.mysql', $base + ['database' => $env('CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => $env('SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
        Storage::fake('public');
        Http::preventStrayRequests();
        Http::fake();
        Queue::fake();
        // Not reached on these paths; its own dependencies need the whole addon registered.
        $this->app->instance(EditorImageTaskResolverService::class, (new \ReflectionClass(EditorImageTaskResolverService::class))->newInstanceWithoutConstructor());
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1' || getenv('MYSQL_LANE') === '1') {
            foreach ([self::SEO, 'mysql'] as $c) {
                while (DB::connection($c)->transactionLevel() > 0) {
                    DB::connection($c)->rollBack();
                }
            }
        }
        parent::tearDown();
    }

    private function article(): SeoArticle
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => 'lane-a.test', 'created_at' => now(), 'updated_at' => now()]);

        return SeoArticle::query()->create(['site_id' => $site, 'user_id' => $user, 'title' => 'Túi', 'slug' => 'tui', 'body' => '<p>Túi</p>', 'status' => 'draft', 'language' => 'vi']);
    }

    public function test_preview_without_a_gallery_prompt_answers_instead_of_failing(): void
    {
        $out = app(ArticleEditorMediaAiService::class)->previewRenderedImagePrompt($this->article(), 'Balo xanh', 'product-gallery');

        $this->assertSame('', $out['rendered']);
        $this->assertSame(0, $out['prompt_id']);
        $this->assertStringContainsString('Image API đang tắt', $out['error']);
        $this->assertStringNotContainsString('Hãy chọn Prompt', $out['error']);
        $this->assertArrayHasKey('split_enabled', $out['post_processing']);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_no_image_dialog_tells_staff_to_set_a_prompt(): void
    {
        $service = app(ArticleEditorMediaAiService::class);
        $article = $this->article();
        foreach (['editor', 'typography', ''] as $target) {
            $out = $service->previewRenderedImagePrompt($article, 'Balo xanh', $target);
            $this->assertStringContainsString('Image API đang tắt', $out['error'], $target);
            $this->assertStringNotContainsString('Settings', $out['error'], $target);
            try {
                $service->generateImage($article, '', '', 'Balo xanh', '', $target);
                $this->fail('not refused');
            } catch (ImageApiOffException $e) {
                $this->assertStringContainsString('Image API đang tắt', $e->getMessage(), $target);
            }
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_generating_without_a_gallery_prompt_is_still_refused(): void
    {
        $article = $this->article();
        $media = SeoMedia::query()->count();
        try {
            app(ArticleEditorMediaAiService::class)->generateImage($article, '', '', 'Balo xanh', '', 'product-gallery');
            $this->fail('not refused');
        } catch (ImageApiOffException $e) {
            $this->assertStringContainsString('Native Manager', $e->getMessage());
        }
        $this->assertSame($media, SeoMedia::query()->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
