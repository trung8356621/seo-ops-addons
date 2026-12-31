<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Tests\Feature;

use App\Models\Site;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoFaq;
use Omnichannel\Addons\WordPress\Services\WordPressArticleContentService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** Reading one thing from WordPress (here the featured image) must not bring an old FAQ and the old text back into SEO-OPS. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class FaqNotImportedOverLocalTextDatabaseLaneTest extends TestCase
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

    private function article(?string $body): SeoArticle
    {
        $db = DB::connection('mysql');
        $owner = (int) $db->table('users')->insertGetId(['name' => 'Chủ Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = Site::query()->findOrFail($db->table('sites')->insertGetId(['user_id' => $owner, 'domain' => uniqid('lane').'.test', 'created_at' => now(), 'updated_at' => now()]));
        $site->metas()->updateOrCreate(['meta_key' => 'seo_read_token'], ['meta_value' => 'lane-token']);
        $article = SeoArticle::query()->create(['user_id' => $owner, 'site_id' => $site->id, 'title' => 'Bài lane', 'slug' => uniqid('bai'), 'body' => $body, 'status' => 'draft']);
        $article->wordpressLink()->create(['site_id' => $site->id, 'wp_post_id' => 77]);
        Http::fake(['*' => Http::response(['success' => true, 'post' => [
            'id' => 77, 'title' => 'Bài lane', 'featured_image_url' => 'https://lane.test/a.jpg', 'post_content' => '<p>Bản cũ trên WordPress.</p>[omi_faq]',
            'faqs' => [['question' => 'Xưởng có kinh nghiệm không?', 'answer' => 'Anh A trả lời: có 10 năm.']],
        ]])]);

        return $article->fresh();
    }

    public function test_the_new_text_without_faq_stays_when_the_featured_image_is_read(): void
    {
        $article = $this->article('<p>Bản viết lại trong SEO-OPS.</p>');

        self::assertSame('https://lane.test/a.jpg', app(WordPressArticleContentService::class)->resolveFeaturedImageUrl($article));

        self::assertSame('<p>Bản viết lại trong SEO-OPS.</p>', $article->fresh()->body);
        self::assertSame(0, SeoFaq::query()->where('article_id', $article->id)->count());
    }

    public function test_an_article_whose_text_is_only_on_wordpress_still_gets_its_faq(): void
    {
        $article = $this->article(null);

        app(WordPressArticleContentService::class)->resolveFeaturedImageUrl($article);

        self::assertSame(1, SeoFaq::query()->where('article_id', $article->id)->count());
    }
}
