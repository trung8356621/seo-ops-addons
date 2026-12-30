<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueReadModel;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishFailureClassifier;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingLocalMediaSlugPreparer;
use Omnichannel\Addons\WordPress\Services\SideEffect\ManualWordPressContext;
use Omnichannel\Addons\WordPress\Services\WordPressArticleImagePreflight;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Article 11725 (2026-12-29): the files of its images were gone, the post went public with addresses of SEO-OPS and
 * without a featured image, and the queue said it could not be published. Here WordPress is a pretend one that keeps
 * posts and files, so a test can open the public page and every image on it.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class WordPressImageDeliveryDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const TEXT = '<p>Mở bài.</p><h2>Chọn vải</h2><p>Vải bố dày.</p>';

    /** @var array<int, array{content: string, featured: int, status: string}> */
    private array $posts = [];

    /** @var array<int, string> attachment => address */
    private array $attachments = [];

    /** @var array<string, string> address => bytes */
    private array $files = [];

    /** @var list<string> */
    private array $writes = [];

    /** @var null|\Closure(string): mixed */
    private ?\Closure $onWrite = null;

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
        Config::set('database.default', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
        foreach ([\Omnichannel\Addons\WordPress\WordPressServiceProvider::class, \Omnichannel\Addons\Agent\AgentServiceProvider::class, \Omnichannel\Addons\Publishing\PublishingServiceProvider::class, \Omnichannel\Addons\ContentProjects\ContentProjectsServiceProvider::class] as $provider) {
            $this->app->register($provider);
        }
        Config::set('app.url', 'https://seo-ops.test');
        Config::set('seo-content-ai.publishing_gate', ['mode' => 'record', 'block_sites' => '']);
        Storage::fake('public');
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(fn ($request) => $this->wordpress($request));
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

    private function wordpress(\Illuminate\Http\Client\Request $request): mixed
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $host = 'https://'.parse_url($request->url(), PHP_URL_HOST);
        if ($request->method() === 'GET') {
            if (preg_match('#/wp/v2/media/(\d+)$#', $path, $m) === 1) {
                return isset($this->attachments[(int) $m[1]]) ? Http::response(['id' => (int) $m[1], 'source_url' => $this->attachments[(int) $m[1]]]) : Http::response([], 404);
            }
            if (array_key_exists($request->url(), $this->files)) {
                return Http::response($this->files[$request->url()], 200, ['Content-Type' => 'image/jpeg']);
            }

            return Http::response('not found', 404, ['Content-Type' => 'text/html']);
        }
        $this->writes[] = $path = str_replace('/wp-json/omi-seo-ai/v1', '', $path);
        if ($this->onWrite !== null && ($answer = ($this->onWrite)($path)) !== null) {
            return $answer;
        }
        $data = $request->isMultipart() ? [] : $request->data();
        if (str_ends_with($path, '/attachments/import')) {
            $id = 900 + count($this->attachments);
            $file = collect($request->data())->first(static fn ($part): bool => is_array($part) && isset($part['filename']));
            $this->attachments[$id] = $host.'/wp-content/uploads/anh-'.$id.'.'.pathinfo((string) ($file['filename'] ?? 'x.jpg'), PATHINFO_EXTENSION);
            $this->files[$this->attachments[$id]] = (string) ($file['contents'] ?? '');

            return Http::response(['success' => true, 'attachment_id' => $id, 'url' => $this->attachments[$id]]);
        }
        if (str_ends_with($path, '/posts')) {
            $id = 601 + count($this->posts);
            $this->posts[$id] = ['content' => (string) ($data['post_content'] ?? ''), 'featured' => 0, 'status' => (string) ($data['status'] ?? 'publish')];

            return Http::response(['success' => true, 'message' => 'ok', 'wp_post_id' => $id, 'slug' => 'tui-canvas', 'permalink' => $host.'/tui-canvas.html', 'post_type' => 'post', 'status' => 'publish']);
        }
        $id = preg_match('#/(\d+)(?:/|$)#', $path, $m) === 1 ? (int) $m[1] : 0;
        if (isset($data['featured_attachment_id'], $this->posts[$id])) {
            $this->posts[$id]['featured'] = (int) $data['featured_attachment_id'];
        } elseif (isset($data['post_content'], $this->posts[$id])) {
            $this->posts[$id]['content'] = (string) $data['post_content'];
        } elseif (str_contains($path, 'find-by-article')) {
            return Http::response(['success' => false], 404);
        }

        return Http::response(['success' => true, 'message' => 'ok', 'wp_post_id' => $id, 'slug' => 'tui-canvas', 'permalink' => $host.'/tui-canvas.html', 'post_type' => 'post', 'status' => 'publish']);
    }

    /** What a visitor gets: [image addresses in the text that open, those that do not, the featured image opens]. */
    private function visit(int $postId): array
    {
        $post = $this->posts[$postId];
        preg_match_all('/<img\b[^>]*\bsrc="([^"]*)"/i', $post['content'], $m);
        $opens = fn (string $url): bool => @getimagesizefromstring($this->files[$url] ?? '') !== false;

        return [
            count(array_filter($m[1], $opens)),
            array_values(array_filter($m[1], static fn (string $u): bool => ! $opens($u))),
            $post['featured'] > 0 && $opens($this->attachments[$post['featured']] ?? ''),
        ];
    }

    private function article(int $wpPostId = 0): SeoArticle
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => uniqid('lane-').'.test', 'created_at' => now(), 'updated_at' => now()]);
        Site::query()->findOrFail($site)->metas()->create(['meta_key' => 'seo_migration_token', 'meta_value' => 'lane-token']);
        $project = SeoProject::query()->create(['site_id' => $site, 'user_id' => $user, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $site, 'type' => 'create', 'post_type' => 'post', 'status' => 'pending', 'keyword' => 'túi canvas', 'title' => 'Túi canvas in logo', 'source_content' => 'túi canvas', 'target_date' => now()->format('Y-m-d')]);
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $article = $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $task, 'post');
        $task->update(['article_id' => $article->id, 'status' => 'completed']);
        $article->update(['body' => self::TEXT, 'title' => 'Túi canvas in logo', 'slug' => 'tui-canvas']);
        if ($wpPostId > 0) {
            $article->wordpressLink()->updateOrCreate(['article_id' => $article->id], ['site_id' => $site, 'wp_post_id' => $wpPostId]);
            $this->posts[$wpPostId] = ['content' => '<p>Bản đang public.</p>', 'featured' => 0, 'status' => 'publish'];
        }
        $this->actingAs(User::query()->findOrFail($user));

        return $article->fresh();
    }

    private function jpeg(): string
    {
        $gd = imagecreatetruecolor(64, 64);
        for ($i = 0; $i < 900; $i++) {
            imagesetpixel($gd, random_int(0, 63), random_int(0, 63), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($gd, null, 95);

        return (string) ob_get_clean();
    }

    /** @param  string|null  $bytes  null = the file is not on the disk */
    private function image(SeoArticle $article, string $slug, ?string $bytes, ?string $url = null): SeoMedia
    {
        $path = 'uploads/seo_media/'.$slug.'-'.uniqid().'.jpg';
        if ($bytes !== null) {
            Storage::disk('public')->put($path, $bytes);
        }

        return SeoMedia::query()->create(['site_id' => $article->site_id, 'article_id' => $article->id, 'filename' => basename($path), 'slug' => $slug, 'alt_text' => 'Ảnh '.$slug, 'path' => $path, 'url' => $url ?? '/storage/'.$path, 'source' => 'local', 'status' => 'completed']);
    }

    private function show(SeoArticle $article, SeoMedia|string ...$images): void
    {
        $html = self::TEXT;
        foreach ($images as $image) {
            $html .= '<figure><img src="'.($image instanceof SeoMedia ? $image->url.'" data-seo-media-id="'.$image->id : $image).'" alt="Ảnh túi"></figure>';
        }
        $article->update(['body' => $html]);
    }

    private function feature(SeoArticle $article, SeoMedia $media): void
    {
        foreach ([ArticleMediaLocalService::META_FEATURED_ATTACHMENT_ID => (string) $media->id, ArticleMediaLocalService::META_FEATURED_URL => $media->publicUrl(), ArticleMediaLocalService::META_MEDIA_PENDING_SYNC => '1'] as $key => $value) {
            $article->articleMetas()->updateOrCreate(['meta_key' => $key], ['meta_value' => $value]);
        }
    }

    /** @return array<string, mixed> */
    private function send(SeoArticle $article, string $path = 'publish'): array
    {
        $id = uniqid('lane');
        $article = $article->fresh();
        $context = new ManualWordPressContext(userId: (int) auth()->id(), requestId: $id, articleId: (int) $article->id, siteId: (int) $article->site_id, reason: 'lane', correlationId: $id);
        $service = app(WordPressArticleSyncService::class);

        return $path === 'publish' ? $service->publishForArticle($article, $context) : $service->updatePublishedArticleOnly($article, $context);
    }

    /** @return iterable<string, array{0: string|null}> */
    public static function deadFiles(): iterable
    {
        yield 'file gone' => [null];
        yield 'empty file' => [''];
        yield 'not an image' => [str_repeat('khong phai anh ', 40)];
    }

    #[DataProvider('deadFiles')]
    public function test_a_new_article_with_a_dead_image_does_not_reach_wordpress(?string $bytes): void
    {
        $article = $this->article();
        $good = $this->image($article, 'tot', $this->jpeg());
        $dead = $this->image($article, 'hong', $bytes);
        $cover = $this->image($article, 'bia', $bytes);
        $this->show($article, $good, $dead);
        $this->feature($article, $cover);

        $result = $this->send($article);

        $this->assertFalse($result['success']);
        $this->assertSame(WordPressArticleImagePreflight::CODE_BROKEN, $result['error_code'] ?? $result['message']);
        $this->assertStringContainsString('1 ảnh thân lỗi (#'.$dead->id, $result['message']);
        $this->assertStringContainsString('1 ảnh đại diện lỗi (#'.$cover->id, $result['message']);
        $this->assertSame([[], [], []], [$this->writes, $this->posts, $this->attachments], 'nothing written: no post, no orphan upload');
        $this->assertFalse((new PublishFailureClassifier)->classify(null, ['code' => $result['error_code'], 'message' => $result['message']])->retryable, 'a person has to replace it');
        $this->assertStringContainsString($dead->url, (string) $article->fresh()->body, 'the article keeps its text');
    }

    public function test_the_article_editor_makes_no_post_for_a_dead_featured_image(): void
    {
        $article = $this->article();
        $this->feature($article, $this->image($article, 'bia', null));
        $context = new ManualWordPressContext(userId: (int) auth()->id(), requestId: 'lane', articleId: (int) $article->id, siteId: (int) $article->site_id, reason: 'lane', correlationId: 'lane');

        // The options the editor uses when the text itself holds no local image.
        $result = app(WordPressArticleSyncService::class)->ensureWordPressPostForArticle($article->fresh(), $context, null, ['defer_inline_media_sync' => true]);

        $this->assertSame([false, WordPressArticleImagePreflight::CODE_BROKEN, []], [$result['success'], $result['error_code'] ?? null, $this->posts]);
    }

    public function test_a_public_post_stays_as_it_is_when_an_image_is_dead(): void
    {
        $article = $this->article(501);
        $this->show($article, $this->image($article, 'hong', null));

        $result = $this->send($article, 'update');

        $this->assertSame([false, WordPressArticleImagePreflight::CODE_BROKEN], [$result['success'], $result['error_code']]);
        $this->assertStringContainsString('giữ nguyên', $result['message']);
        $this->assertSame('<p>Bản đang public.</p>', $this->posts[501]['content']);
    }

    public function test_after_the_images_are_replaced_the_same_post_gets_them_and_every_image_opens(): void
    {
        $article = $this->article(501);
        $dead = $this->image($article, 'hong', null);
        $this->show($article, $dead);
        $this->feature($article, $dead);
        $this->assertFalse($this->send($article)['success']);

        $body = [$this->image($article, 'mot', $this->jpeg()), $this->image($article, 'hai', $this->jpeg()), $this->image($article, 'ba', $this->jpeg())];
        $this->show($article, ...$body);
        $this->feature($article, $this->image($article, 'bia', $this->jpeg()));
        $result = $this->send($article);

        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([501], array_keys($this->posts), 'no second post');
        $this->assertNotContains('/posts', $this->writes);
        $this->assertSame([3, [], true], $this->visit(501));
        $this->assertStringNotContainsString('uploads/seo_media', $this->posts[501]['content']);
        $this->assertStringContainsString('3 ảnh thân và 1 ảnh đại diện', $result['message']);

        $sent = count($this->attachments);
        $this->show($article->fresh(), ...$body);
        $this->assertTrue($this->send($article, 'update')['success'], 'sending once more');
        $this->assertSame([[501], $sent], [array_keys($this->posts), count($this->attachments)], 'neither a second post nor a second upload');
        $this->assertSame([3, [], true], $this->visit(501));
    }

    public function test_a_new_article_goes_out_once_with_body_and_featured_image(): void
    {
        $article = $this->article();
        $this->show($article, $this->image($article, 'mot', $this->jpeg()));
        $this->feature($article, $this->image($article, 'bia', $this->jpeg()));

        $result = $this->send($article);

        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([601], array_keys($this->posts));
        $this->assertSame([1, [], true], $this->visit(601));
        $uploads = array_keys(array_filter($this->writes, static fn (string $w): bool => str_ends_with($w, '/attachments/import')));
        $this->assertCount(2, $uploads);
        $this->assertLessThan(array_search('/posts', $this->writes, true), max($uploads), 'images first, then the post');
    }

    public function test_when_wordpress_refuses_the_featured_image_no_post_is_made_and_the_queue_may_try_again(): void
    {
        $article = $this->article();
        $this->feature($article, $this->image($article, 'bia', $this->jpeg()));
        $this->onWrite = static fn (string $path) => str_ends_with($path, '/attachments/import') ? Http::response('down', 503) : null;

        $result = $this->send($article);

        $this->assertSame([false, WordPressArticleImagePreflight::CODE_UPLOAD_FAILED], [$result['success'], $result['error_code'] ?? $result['message']]);
        $this->assertSame([], $this->posts);
        $this->assertTrue((new PublishFailureClassifier)->classify(null, ['code' => $result['error_code'], 'message' => $result['message']])->retryable);

        $this->onWrite = null;
        $this->assertTrue($this->send($article)['success']);
        $this->assertSame([601], array_keys($this->posts));
        $this->assertTrue($this->visit(601)[2]);
    }

    public function test_one_image_under_several_addresses_is_replaced_everywhere(): void
    {
        $article = $this->article(501);
        $media = $this->image($article, 'mot', $this->jpeg());
        $this->show($article, $media, 'https://seo-ops.test'.$media->url.'?seo_reload=1797660421894', $media->url.'?seo_reload=2');

        $result = $this->send($article, 'update');

        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(3, $this->visit(501)[0], $this->posts[501]['content']);
        $this->assertCount(1, $this->attachments);
    }

    public function test_an_image_whose_source_still_exists_is_fetched_again(): void
    {
        $article = $this->article(501);
        $this->files['https://nguon.test/goc.jpg'] = $this->jpeg();
        $this->show($article, $this->image($article, 'nguon', null, 'https://nguon.test/goc.jpg'));
        $article->update(['body' => str_replace('https://nguon.test/goc.jpg', SeoMedia::query()->where('article_id', $article->id)->first()?->publicUrl() ?? '', (string) $article->fresh()->body)]);

        $result = $this->send($article, 'update');

        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([1, []], array_slice($this->visit(501), 0, 2));
    }

    public function test_an_image_already_on_wordpress_needs_no_local_file(): void
    {
        $article = $this->article(501);
        $this->attachments[950] = 'https://anh.test/wp-content/uploads/co-san.jpg';
        $this->files[$this->attachments[950]] = $this->jpeg();
        $media = $this->image($article, 'co-san', null);
        $media->update(['wp_attachment_id' => 950]);
        $this->show($article, $media->fresh());

        $result = $this->send($article, 'update');

        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString($this->attachments[950], $this->posts[501]['content']);
        $this->assertNotContains('/attachments/import', $this->writes);
    }

    /** @return iterable<string, array{0: string}> */
    public static function deadAddresses(): iterable
    {
        yield 'answers 404' => ['https://anh.test/wp-content/uploads/mat.jpg'];
        yield 'zero bytes' => ['https://anh.test/wp-content/uploads/rong.jpg'];
        yield 'placeholder of the editor' => ['data:image/svg+xml,%3Csvg%3EImage%20unavailable%3C/svg%3E'];
    }

    #[DataProvider('deadAddresses')]
    public function test_a_dead_address_in_the_text_is_not_sent(string $address): void
    {
        $this->files['https://anh.test/wp-content/uploads/rong.jpg'] = '';
        $article = $this->article(501);
        $this->show($article, $address);

        $result = $this->send($article, 'update');

        $this->assertSame([false, WordPressArticleImagePreflight::CODE_BROKEN], [$result['success'], $result['error_code'] ?? $result['message']]);
        $this->assertSame('<p>Bản đang public.</p>', $this->posts[501]['content']);
    }

    public function test_the_queue_preflight_stops_before_it_renames_an_image_that_is_gone(): void
    {
        $article = $this->article();
        $media = $this->image($article, 'pasted-image-1', null);
        $this->show($article, $media);

        $prepared = app(PublishingLocalMediaSlugPreparer::class)->prepareForPublish($article->fresh());

        $this->assertFalse($prepared['ready']);
        $this->assertStringContainsString('#'.$media->id, $prepared['message']);
        $this->assertSame($media->path, $media->fresh()->path);
    }

    public function test_the_editor_the_seo_score_and_the_preflight_count_the_same_images(): void
    {
        // Article 12189: ten images in the text, the files of six are gone.
        $article = $this->article();
        $images = [];
        foreach (range(1, 10) as $n) {
            $images[$n] = $this->image($article, 'anh'.$n, in_array($n, [1, 3, 7, 9], true) ? $this->jpeg() : null);
        }
        $this->show($article, ...array_map(static fn (SeoMedia $m): string => $m->url, array_values($images)));
        [$editor, $seo, $preflight] = $this->counts($article);

        self::assertSame([4, 6, 10], [$editor['valid_count'], $editor['invalid_count'], $editor['occurrence_count']]);
        self::assertSame(4, $seo);
        $lost = array_values(array_filter($editor['items'], static fn (array $i): bool => ! $i['exists']));
        self::assertSame([1, 3, 4, 5, 7, 9], array_column($lost, 'position'));
        self::assertSame(array_column($preflight, 'media_id'), array_column($lost, 'media_id'));
        self::assertSame([$images[2]->id, $images[4]->id, $images[5]->id, $images[6]->id, $images[8]->id, $images[10]->id], array_column($lost, 'media_id'));
        self::assertSame([], $this->writes);

        Storage::disk('public')->put($images[2]->path, $this->jpeg());
        [$editor, $seo, $preflight] = $this->counts($article);
        self::assertSame([5, 5, 5], [$editor['valid_count'], $seo, count($preflight)]);
    }

    public function test_an_image_that_is_only_gone_here_is_told_apart_from_a_lost_one(): void
    {
        $article = $this->article();
        $onWordPress = $this->image($article, 'da-len', null);
        $onWordPress->update(['wp_attachment_id' => 77]);
        $source = $this->image($article, 'co-nguon', null, 'https://nguon.test/anh.jpg');
        $local = '/storage/'.$source->path.'?seo_reload=5';
        $this->show($article, $this->image($article, 'tot', $this->jpeg()), $onWordPress, $local, $this->image($article, 'rong', ''), $this->image($article, 'mat', null),
            '/storage/uploads/seo_media/khong-co-trong-thu-vien.png', '/images/placeholder-loading.svg', 'data:image/svg+xml,%3Csvg%3E', '', 'https://web.test/wp-content/uploads/a.jpg');
        [$editor, $seo, $preflight] = $this->counts($article);

        self::assertSame(['ok', 'on_wordpress', 'refetch', 'missing', 'missing', 'missing', 'placeholder', 'placeholder', 'placeholder', 'ok'], array_column($editor['items'], 'state'));
        self::assertSame([4, 4], [$editor['valid_count'], $seo]);
        self::assertSame(77, $editor['items'][1]['wp_attachment_id']);
        self::assertCount(3, $preflight);
        self::assertCount(3, app(WordPressArticleImagePreflight::class)->inspectOutgoingHtml('<img src="/images/placeholder-loading.svg"><img src="data:image/svg+xml,x"><img src="">')['problems']);
    }

    /** @return array{0: array<string, mixed>, 1: int, 2: list<array<string, mixed>>} editor, SEO score, preflight */
    private function counts(SeoArticle $article): array
    {
        $article = $article->fresh();

        return [
            app(\Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorMediaSnapshotService::class)->build($article)['content_images'],
            \Omnichannel\Addons\Seo\Support\SeoReasonPresentation::imageRatioMetrics((string) $article->body)['current_image_count'],
            app(WordPressArticleImagePreflight::class)->missingFiles($article, (string) $article->body),
        ];
    }

    public function test_the_queue_says_that_a_failed_article_is_public(): void
    {
        $article = $this->article(501);
        $this->feature($article, $this->image($article, 'bia', $this->jpeg()));
        $this->onWrite = static fn (string $path) => str_contains($path, 'media') && ! str_contains($path, 'import') ? Http::response('down', 503) : null;
        $this->show($article);
        $this->assertSame('featured_media_sync_failed', $this->send($article)['error_code'] ?? null);

        $task = SeoProjectTask::query()->where('article_id', $article->id)->sole();
        $task->update(['publish_queue_status' => 'failed', 'last_publish_error_code' => 'featured_media_sync_failed', 'last_publish_error_message' => 'Ảnh chưa đẩy được', 'publishing_queued_at' => now()]);
        $rows = app(ContentProjectPublishingQueueReadModel::class)->forProject(SeoProject::query()->findOrFail($task->project_id));
        $row = collect($rows['rows'])->firstWhere('task_id', $task->id);

        $this->assertSame('failed', $row['publish_state'], 'the state and the retry stay as they are');
        $this->assertSame('Đã public, chưa cập nhật xong', $row['publish_state_label']);
        $this->assertStringNotContainsString('Không thể xuất bản', $row['publish_status_detail']);
    }
}
