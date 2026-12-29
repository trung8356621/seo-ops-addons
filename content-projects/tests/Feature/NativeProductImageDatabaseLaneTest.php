<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorMediaSnapshotService;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Media\Support\NativeAgentImage;
use Omnichannel\Addons\WordPress\Services\WordPressLocalMediaSyncService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Design and images of a product page made by a Native Agent, on real engines (PostgreSQL = production, MySQL =
 * local): existing prompts, existing cutter, images of people kept, nothing sent to WordPress or an image API.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class NativeProductImageDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const CONCEPT = 'Balo dáng hộp bo góc bằng vải canvas màu be, nắp và đáy phối simili nâu, một ngăn trước khóa kéo, lưng lưới đen có đệm, lót xám.';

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

    /** @return array{0: int, 1: SeoProjectTask} website and task */
    private function task(string $postType = 'product', string $type = 'create', ?string $description = null, string $domain = 'lane-a.test'): array
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => $domain, 'created_at' => now(), 'updated_at' => now()]);
        $project = SeoProject::query()->create(['site_id' => $site, 'user_id' => $user, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $site, 'type' => $type, 'post_type' => $postType, 'status' => 'pending', 'keyword' => 'balo canvas', 'title' => 'Balo canvas in logo', 'source_content' => 'balo canvas', 'target_date' => now()->format('Y-m-d'), 'description' => $description]);

        return [$site, $task->fresh()];
    }

    private function article(SeoProjectTask $task): SeoArticle
    {
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $article = $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $task, 'product');
        $task->update(['article_id' => $article->id]);

        return $article->fresh();
    }

    /** Files the article under a product category of its website. */
    private function category(SeoArticle $article): void
    {
        $term = SeoArticle::query()->create(['site_id' => $article->site_id, 'user_id' => $article->user_id, 'title' => 'Balo', 'slug' => uniqid('c'), 'body' => '', 'status' => 'publish', 'language' => 'vi']);
        $term->wordpressLink()->create(['article_id' => $term->id, 'site_id' => $article->site_id, 'wp_post_id' => 501]);
        DB::connection(self::SEO)->table('article_meta')->insert([
            ['article_id' => $term->id, 'meta_key' => 'wp_is_term', 'meta_value' => '1'], ['article_id' => $term->id, 'meta_key' => 'content_type', 'meta_value' => 'product'],
            ['article_id' => $article->id, 'meta_key' => 'category_ids', 'meta_value' => '[501]'],
        ]);
    }

    private function prompts(): void
    {
        $row = static fn (string $hook, string $text, array $settings): SeoPrompt => SeoPrompt::query()->create(['user_id' => 1, 'title' => $hook, 'status' => 'draft', 'tools' => 'image', 'hook_key' => $hook, 'hook_version' => '0.1.0', 'is_active' => true, 'markdown_content' => $text, 'settings' => $settings, 'variables' => []]);
        $row('product.gallery.parent.generate', 'OWNER PARENT {{product_title}} | {{gallery_description}}', []);
        $row('product.gallery.parent.generate', 'DEFAULT PARENT {{ product_title }}', ['is_system_default' => true]);
        $row('product.gallery.generate', 'SHEET 3×3 {{loai_san_pham}} | {{gallery_description}}', ['post_processing' => ['split_enabled' => true, 'split_rows' => 3, 'split_columns' => 3, 'resize_enabled' => true, 'resize_width' => 800]]);
    }

    private function image(int $size, bool $grid): string
    {
        $im = imagecreatetruecolor($size, $size);
        imagefill($im, 0, 0, imagecolorallocate($im, 225, 225, 225));
        for ($i = 0; $i < 9; $i++) {
            $c = (int) ($size / 3);
            imagefilledellipse($im, ($i % 3) * $c + intdiv($c, 2), intdiv($i, 3) * $c + intdiv($c, 2), 150 + $i * 8, 200, imagecolorallocate($im, 40 + $i * 20, 90, 200 - $i * 15));
        }
        if ($grid) {
            foreach ([1, 2] as $n) {
                $p = (int) round($n * $size / 3);
                imagefilledrectangle($im, $p - 14, 0, $p + 14, $size, imagecolorallocate($im, 255, 255, 255));
                imagefilledrectangle($im, 0, $p - 14, $size, $p + 14, imagecolorallocate($im, 255, 255, 255));
            }
        } else {
            imagefilledrectangle($im, 0, 0, $size, $size, imagecolorallocate($im, 5, 5, 5));
        }
        ob_start();
        imagejpeg($im, null, 92);

        return base64_encode((string) ob_get_clean());
    }

    private function refused(callable $do): string
    {
        try {
            $do();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        $this->fail('not refused');
    }

    public function test_the_design_is_saved_once_and_only_for_a_new_product(): void
    {
        $svc = app(NativeManagerGenerationService::class);
        [$site, $task] = $this->task();
        $item = $svc->item($site, $task->id);
        $this->assertSame([null, true], [$item['description'], $item['needs_concept']]);
        $this->assertStringContainsString('80 đến 1800', $this->refused(fn () => $svc->conceptSave($site, ['task_id' => $task->id, 'concept' => 'ngắn'])));
        $this->assertSame(['concept' => self::CONCEPT, 'saved' => true], $svc->conceptSave($site, ['task_id' => $task->id, 'concept' => "  <b>".self::CONCEPT."</b>\n"]));
        $this->assertSame(['concept' => self::CONCEPT, 'saved' => false], $svc->conceptSave($site, ['task_id' => $task->id, 'concept' => str_repeat('Một mẫu khác. ', 12)]), 'the first design stays');
        $this->assertFalse($svc->item($site, $task->id)['needs_concept']);

        // The brief of the plan stays; the design is settled below it, where staff can change it.
        [$third, $planned] = $this->task(description: 'Màu gợi ý: đen, xám hoặc navy.', domain: 'lane-c.test');
        $this->assertTrue($svc->item($third, $planned->id)['needs_concept']);
        $svc->conceptSave($third, ['task_id' => $planned->id, 'concept' => self::CONCEPT]);
        $item = $svc->item($third, $planned->id);
        $this->assertSame(['Màu gợi ý: đen, xám hoặc navy.', self::CONCEPT, false], [$item['description'], $item['concept'], $item['needs_concept']]);
        $this->assertSame("Màu gợi ý: đen, xám hoặc navy.\n\nThiết kế đã chốt: ".self::CONCEPT, $planned->fresh()->description);

        [$other, $post] = $this->task('post', domain: 'lane-b.test');
        $this->assertFalse($svc->item($other, $post->id)['needs_concept']);
        $this->refused(fn () => $svc->conceptSave($other, ['task_id' => $post->id, 'concept' => self::CONCEPT]));
        $this->assertStringContainsString('outside', $this->refused(fn () => $svc->conceptSave($other, ['task_id' => $task->id, 'concept' => self::CONCEPT])));
    }

    public function test_one_featured_image_and_nine_cut_outs_become_the_draft_album(): void
    {
        $this->prompts();
        $svc = app(NativeManagerGenerationService::class);
        [$site, $task] = $this->task(description: "Màu gợi ý: đen, xám.\n\nThiết kế đã chốt: ".self::CONCEPT);
        $in = fn (string $kind, array $more = []): array => $svc->imageInput($site, ['task_id' => $task->id, 'kind' => $kind] + $more);
        $put = fn (string $kind, string $id, string $image, array $more = []): array => $svc->imageSubmit($site, ['task_id' => $task->id, 'kind' => $kind, 'request_id' => $id, 'image_base64' => $image, 'provider' => 'google-antigravity', 'model' => 'm'] + $more, 1);
        $this->assertStringStartsWith('ARTICLE_REQUIRED', $this->refused(fn () => $in('featured')));
        $article = $this->article($task);
        $album = fn (): array => app(ArticleMediaLocalService::class)->resolveProductAlbum($article->fresh());
        $state = fn (): string => $svc->queue($site, null)['items'][0]['images']['state'];
        $this->assertSame('none', $state());
        $this->assertStringStartsWith('FEATURED_REQUIRED', $this->refused(fn () => $in('sheet')));

        $this->assertStringStartsWith('IMAGE_CATEGORY_REQUIRED', $this->refused(fn () => $in('featured')));
        $this->category($article);
        $f = $in('featured');
        $this->assertStringContainsString('OWNER PARENT', $f['prompt']);
        $this->assertNull($f['reference']);
        $this->assertStringContainsString(self::CONCEPT, $f['prompt']);
        $this->assertStringNotContainsString('Màu gợi ý', $f['prompt'], 'images follow the settled design, not the choices');
        $photo = $this->image(1024, true);
        $this->assertSame('featured_only', $put('featured', 'img-1-featured', $photo)['images']['state']);
        $this->assertTrue($put('featured', 'img-1-featured', $photo)['replayed']);
        $this->assertTrue($in('featured')['done'], 'finished images are not asked for again');
        $this->assertCount(1, $album());

        $s = $in('sheet');
        $this->assertStringContainsString('SHEET 3×3 Balo — balo canvas | '.self::CONCEPT, $s['prompt']);
        $this->assertSame($photo, $s['reference']['base64'], 'the untouched featured image is the reference');
        $this->assertStringContainsString('vuông', $this->refused(fn () => $put('sheet', 'img-1-sheet-x', base64_encode($this->wide()))));

        // A sheet the cutter refuses costs nothing that was there.
        $bad = $put('sheet', 'img-1-sheet-a', $this->image(1024, false));
        $this->assertSame('sheet_rejected', $bad['images']['state']);
        $this->assertNotSame('', $bad['images']['reason']);
        $this->assertCount(1, $album());

        $good = $put('sheet', 'img-1-sheet-b', $this->image(1024, true));
        $this->assertSame(['ready', 10], [$good['images']['state'], $good['images']['count']]);
        $this->assertSame('ready', $state());
        $items = $album();
        $media = array_map(static fn (array $i): SeoMedia => SeoMedia::query()->findOrFail($i['id']), $items);
        $this->assertSame([true], array_values(array_unique(array_map(NativeAgentImage::is(...), $media))));
        $this->assertStringEndsWith('mặt trước', (string) $media[1]->alt_text);
        $this->assertStringStartsWith('Ảnh minh họa thiết kế', (string) $media[0]->alt_text);
        $size = getimagesizefromstring((string) Storage::disk('public')->get($media[1]->path));
        $this->assertSame([800, 800], [$size[0], $size[1]]);

        // What the Web editor shows staff: every image marked, and why it is not on the website.
        $shown = app(ArticleEditorMediaSnapshotService::class)->build($article->fresh())['gallery']['items'];
        $this->assertCount(10, $shown);
        $this->assertSame([[true, true]], array_values(array_unique(array_map(static fn (array $i): array => [$i['ai_illustration'], $i['publish_held']], $shown), SORT_REGULAR)));

        // Held: neither the album nor a single image leaves SEO-OPS until the Owner allows it.
        $push = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh());
        $this->assertSame([false, true, NativeAgentImage::HELD_MESSAGE], [$push['attempted'], $push['success'], $push['message']]);
        $one = app(WordPressLocalMediaSyncService::class)->syncAttachmentRef($article->fresh(), (int) $media[2]->id);
        $this->assertFalse($one['success']);
        $this->assertStringContainsString(NativeAgentImage::HELD_MESSAGE, $one['message']);
        Http::assertNothingSent();

        // Staff put an own photo first and dropped a cut-out; a new set replaces only the images of the Agent.
        $own = SeoMedia::query()->create(['site_id' => $site, 'article_id' => [$article->id], 'filename' => 'own.jpg', 'slug' => 'own', 'path' => 'uploads/seo_media/own.jpg', 'url' => '/storage/uploads/seo_media/own.jpg', 'source' => 'clipboard', 'status' => 'completed']);
        app(ArticleMediaLocalService::class)->saveProductAlbumLocal($article->fresh(), array_merge([['id' => $own->id, 'url' => $own->publicUrl()]], array_slice($items, 0, 9)));
        $this->assertSame('featured_only', $put('featured', 'img-2-featured', $photo)['images']['state']);
        $this->assertSame($own->id, $album()[0]['id']);
        $this->assertCount(2, $album());
        $this->assertSame(11, $put('sheet', 'img-2-sheet', $this->image(1023, true))['images']['count']);
        $this->assertSame($own->id, $album()[0]['id']);

        DB::connection(self::SEO)->table('articles')->where('id', $article->id)->update(['review_status' => 'approved']);
        $this->assertStringStartsWith('ARTICLE_APPROVED', $this->refused(fn () => $in('featured', ['redo' => 1])));
    }

    public function test_a_rewritten_product_keeps_its_photos_unless_the_manager_asks(): void
    {
        $this->prompts();
        $svc = app(NativeManagerGenerationService::class);
        [$site, $task] = $this->task(type: 'rewrite', description: 'Bài mất 60% click, cần viết lại phần mở đầu.');
        $article = $this->article($task);
        $this->category($article);
        $article->update(['body' => '<p>Balo canvas màu be có đáy simili nâu.</p>']);
        $item = $svc->item($site, $task->id);
        $this->assertSame([null, null, false], [$item['description'], $item['concept'], $item['needs_concept']], 'the reason of the audit is not a brief');
        app(ArticleMediaLocalService::class)->saveProductAlbumLocal($article->fresh(), [['id' => 501, 'url' => 'https://lane-a.test/a.jpg'], ['id' => 502, 'url' => 'https://lane-a.test/b.jpg']]);
        $this->assertSame('own', $svc->queue($site, null, [$task->id])['items'][0]['images']['state']);
        $this->assertStringStartsWith('IMAGES_ALREADY_EXIST', $this->refused(fn () => $svc->imageInput($site, ['task_id' => $task->id, 'kind' => 'featured'])));

        Http::fake(['https://lane-a.test/a.jpg' => Http::response((string) base64_decode($this->image(1024, true)), 200)]);
        $ask = fn (array $more = []): array => $svc->imageInput($site, ['task_id' => $task->id, 'kind' => 'featured', 'for_existing_images' => 1] + $more);
        $this->assertStringStartsWith('IMAGE_DESCRIPTION_REQUIRED', $this->refused(fn () => $ask()), 'neither the audit nor the text of the page is a design');
        $before = [$task->fresh()->getAttributes(), DB::connection(self::SEO)->table('article_meta')->where('article_id', $article->id)->count()];
        $f = $ask(['description' => ' <b>Balo canvas be, nắp da nâu</b> ']);
        $this->assertSame('image/jpeg', $f['reference']['mime'], 'the real photo shows the design');
        $this->assertStringContainsString('| Balo canvas be, nắp da nâu', $f['prompt']);
        $this->assertStringNotContainsString('60%', $f['prompt']);
        $this->assertSame($before, [$task->fresh()->getAttributes(), DB::connection(self::SEO)->table('article_meta')->where('article_id', $article->id)->count()], 'what the Manager typed is not saved');

        DB::connection(self::SEO)->table('article_meta')->insert(['article_id' => $article->id, 'meta_key' => 'gallery_description', 'meta_value' => self::CONCEPT]);
        $this->assertStringContainsString(self::CONCEPT, $ask()['prompt'], 'the page has a design: nothing to type');
        $send = fn (string $kind, string $id): array => $svc->imageSubmit($site, ['task_id' => $task->id, 'kind' => $kind, 'request_id' => $id, 'image_base64' => $this->image(1024, true), 'for_existing_images' => true], 1);
        $send('featured', 'img-9-featured');
        $r = $send('sheet', 'img-9-sheet');
        $this->assertSame(12, $r['images']['count']);
        $album = app(ArticleMediaLocalService::class)->resolveProductAlbum($article->fresh());
        $this->assertSame(['https://lane-a.test/a.jpg', 'https://lane-a.test/b.jpg'], array_column(array_slice($album, 0, 2), 'url'));
    }

    private function wide(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(1024, 768));

        return (string) ob_get_clean();
    }
}
