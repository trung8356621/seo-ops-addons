<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRevision;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\ArticleMediaLocalService;
use Omnichannel\Addons\Media\Support\NativeAgentImage;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** Checks, small corrections and images of an article by a Native Agent, on real engines. Nothing reaches WordPress. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class NativeArticleAuditDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const CTA = '<div class="seo-managed-cta" data-cta-placement="cta_001">[seo_ops_cta placement="cta_001"]Nhắn [zalo].[/seo_ops_cta]</div>';

    private const BODY = '<p>Mở bài không có cụm chính.</p>'."\n"
        .'<h2>So sánh các loại vải</h2>'."\n".'<p>Vải bố dày, <a href="https://lane-a.test/vai">xem thêm</a>.</p>'.self::CTA."\n"
        .'<h2>Cách may</h2>'."\n".'<p>May từng bước.</p><h3>Cắt</h3><p>Cắt vải.</p><h3>Ráp</h3><p>Ráp thân.</p>'."\n"
        .'<h2>Bảo quản</h2>'."\n".'<ul><li><p>Phơi khô.</p></li></ul><p>Cất nơi thoáng.</p>'."\n"
        .'<h2>Kết luận</h2>'."\n".'<p>Tóm lại.</p>';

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

    /** @return array{0: int, 1: SeoProjectTask, 2: SeoArticle} */
    private function article(string $domain = 'lane-a.test', string $type = 'create', string $body = self::BODY): array
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => $domain, 'created_at' => now(), 'updated_at' => now()]);
        $project = SeoProject::query()->create(['site_id' => $site, 'user_id' => $user, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $site, 'type' => $type, 'post_type' => 'post', 'status' => 'pending', 'keyword' => 'túi canvas', 'title' => 'Túi canvas in logo', 'source_content' => 'túi canvas', 'target_date' => now()->format('Y-m-d')]);
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $article = $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $task, 'post');
        $task->update(['article_id' => $article->id, 'status' => 'completed']);
        $article->update(['body' => $body, 'title' => 'Túi canvas in logo']);
        $article->articleMetas()->updateOrCreate(['meta_key' => 'seo_focus_keyword'], ['meta_value' => 'túi canvas']);

        return [$site, $task->fresh(), $article->fresh()];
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

    private function picture(int $shade): string
    {
        $im = imagecreatetruecolor(1024, 576);
        imagefill($im, 0, 0, imagecolorallocate($im, $shade, 120, 90));
        ob_start();
        imagejpeg($im);

        return base64_encode((string) ob_get_clean());
    }

    public function test_reading_names_the_section_and_who_can_solve_it_and_changes_nothing(): void
    {
        [$site, $task, $article] = $this->article();
        $svc = app(NativeManagerGenerationService::class);
        $r = $svc->auditRead($site, ['task_id' => $task->id]);
        $fix = array_column($r['problems'], 'fix', 'key');
        $this->assertSame(['ai', 'ai', 'ai', 'ai', 'image', 'human', 'human'], array_map(static fn (string $k): ?string => $fix[$k] ?? null, ['keyword_missing_in_intro', 'keyword_missing_in_meta', 'faq_missing', 'featured_snippet_missing', 'image_ratio_missing', 'wiki_trust_missing', 'content_length_low']));
        $this->assertSame([0, 1], [array_column($r['problems'], 'section', 'key')['keyword_missing_in_intro'], array_column($r['problems'], 'section', 'key')['featured_snippet_missing']]);
        $this->assertSame(['intro', 'body', 'body', 'body', 'closing'], array_column($r['sections'], 'kind'));
        $this->assertTrue($r['editable']);
        $this->assertSame(self::BODY, $article->fresh()->body);
        $this->assertSame(self::BODY, implode('', array_column($r['sections'], 'html')));
        $this->assertStringContainsString('outside', $this->refused(fn () => $svc->auditRead($site + 999, ['task_id' => $task->id])));
    }

    public function test_only_the_given_parts_change_and_the_old_text_is_kept(): void
    {
        [$site, $task, $article] = $this->article();
        $svc = app(NativeManagerGenerationService::class);
        $r = $svc->auditRead($site, ['task_id' => $task->id]);
        $s = $r['sections'];
        $send = fn (array $more): array => $svc->auditApply($site, $more + ['task_id' => $task->id, 'request_id' => 'audit-test-1', 'document_version' => $r['document_version']], 1);
        $row = static fn (int $i, string $html): array => ['sections' => [['index' => $i, 'hash' => $s[$i]['hash'], 'html' => $html]]];

        $keep = str_replace('Vải bố dày', 'Vải bố dày và cứng', trim($s[1]['html']));
        foreach ([
            'chưa đóng' => $keep.'<p>hở', 'liên kết đang có' => str_replace('<a href="https://lane-a.test/vai">xem thêm</a>', 'xem thêm', $keep),
            'liên kết mới' => $keep.'<p><a href="https://evil.test">x</a></p>', 'CTA' => str_replace(self::CTA, '', $keep),
            'H2' => str_replace('So sánh', 'Đối chiếu', $keep), 'không được phép' => $keep.'<script>1</script>', 'shortcode' => $keep.'<p>[phone]</p>',
        ] as $why => $html) {
            $this->assertStringContainsString($why, $this->refused(fn () => $send($row(1, $html))));
        }
        $this->assertStringStartsWith('AUDIT_STALE', $this->refused(fn () => $send(['sections' => [['index' => 1, 'hash' => 'khac', 'html' => $keep]]])));
        $this->assertStringStartsWith('AUDIT_STALE', $this->refused(fn () => $send(['document_version' => 99] + $row(1, $keep))));
        $this->assertSame(self::BODY, $article->fresh()->body);

        $table = $keep.'<table><tbody><tr><td>Vải bố</td><td>dày</td></tr><tr><td>Canvas</td><td>mềm hơn</td></tr></tbody></table>';
        $ok = $send(['sections' => [$row(0, '<p>Túi canvas là lựa chọn quen thuộc.</p>')['sections'][0], $row(1, $table)['sections'][0]],
            'meta_description' => 'Túi canvas in logo cho doanh nghiệp: chọn loại vải, cách may và cách bảo quản túi bền lâu.',
            'faqs' => [['question' => 'Túi canvas giặt được không?', 'answer' => 'Có, giặt tay nhẹ.'], ['question' => 'Nên in hay thêu?', 'answer' => 'Tùy logo.']]]);
        $this->assertSame(['section:0', 'section:1', 'faq:2', 'meta_description'], $ok['applied']);
        $this->assertGreaterThan($ok['score_before'], $ok['score']);
        foreach (['keyword_missing_in_intro', 'keyword_missing_in_meta', 'faq_missing', 'featured_snippet_missing'] as $gone) {
            $this->assertNotContains($gone, array_column($ok['problems'], 'key'));
        }
        $body = (string) $article->fresh()->body;
        foreach ([2, 3, 4] as $i) {
            $this->assertStringContainsString($s[$i]['html'], $body, 'untouched sections stay byte for byte');
        }
        $this->assertMatchesRegularExpression('#thoáng\.</p>\s*<h2>Câu hỏi thường gặp</h2>\s*<p class="omi-faq-placeholder"[^>]*>\[omi_faq\]</p>\s*<h2>Kết luận#u', $body);
        $this->assertSame(self::BODY, SeoArticleRevision::query()->where('article_id', $article->id)->orderBy('id')->first()->content);
        $this->assertTrue($send(['sections' => [], 'document_version' => 0])['replayed'], 'the same request changes nothing twice');
        $again = ['request_id' => 'audit-test-2', 'document_version' => $ok['document_version']];
        $this->assertStringStartsWith('FAQ_EXISTS', $this->refused(fn () => $send($again + ['faqs' => [['question' => 'A?', 'answer' => 'b'], ['question' => 'C?', 'answer' => 'd']]])));
        // A correction that costs points is taken back as a whole.
        $worse = ['sections' => [['index' => 0, 'hash' => $ok['sections'][0]['hash'], 'html' => '<p>Mở bài khác.</p>']]];
        $this->assertStringStartsWith('AUDIT_NO_GAIN', $this->refused(fn () => $send($again + $worse)));
        $this->assertSame($body, $article->fresh()->body);

        DB::connection(self::SEO)->table('articles')->where('id', $article->id)->update(['review_status' => 'approved']);
        $this->assertFalse($svc->auditRead($site, ['task_id' => $task->id])['editable']);
        $this->assertStringStartsWith('AUDIT_LOCKED', $this->refused(fn () => $send(['request_id' => 'audit-test-3'] + $worse)));
    }

    public function test_the_meta_description_of_a_live_page_is_not_touched(): void
    {
        [$site, $task] = $this->article(type: 'rewrite');
        $svc = app(NativeManagerGenerationService::class);
        $r = $svc->auditRead($site, ['task_id' => $task->id]);
        $this->assertSame('human', array_column($r['problems'], 'fix', 'key')['keyword_missing_in_meta']);
        $this->assertStringStartsWith('META_PROTECTED', $this->refused(fn () => $svc->auditApply($site, ['task_id' => $task->id, 'request_id' => 'audit-meta-1', 'document_version' => $r['document_version'], 'meta_description' => str_repeat('Túi canvas in logo. ', 5)], 1)));
    }

    public function test_pictures_go_into_their_sections_and_stay_out_of_wordpress(): void
    {
        [$site, $task, $article] = $this->article();
        $svc = app(NativeManagerGenerationService::class);
        $in = ['task_id' => $task->id];
        $r = $svc->articleImages('read', $site, $in, 1);
        $this->assertSame([3, true, []], [$r['max_sections'], $r['thumbnail_open'], $r['images']]);
        $this->assertStringContainsString('- Cắt: Cắt vải.', $r['sections'][2]['text']);
        $id = array_column($r['sections'], 'id', 'heading');
        $image = static fn (string $slot, ?string $section): array => ['slot' => $slot, 'section' => $section, 'prompt' => str_repeat('Cảnh xưởng may với túi canvas. ', 5), 'alt' => 'Túi "canvas" trên bàn'];
        $plan = fn (array $images): array => $svc->articleImages('plan', $site, $in + ['concept' => ['scene' => 'xưởng may', 'tone' => 'ấm'], 'images' => $images], 1);
        $this->assertStringContainsString('không nhận ảnh', $this->refused(fn () => $plan([$image('s1', $id['Kết luận'])])));
        $this->assertStringContainsString('không nhận ảnh', $this->refused(fn () => $plan([$image('s1', $id['Cách may']), $image('s2', $id['Cách may'])])));
        $this->assertSame('planned', $plan([$image('thumbnail', null), $image('s1', $id['Cách may']), $image('s2', $id['Bảo quản'])])['summary']['state']);

        $put = fn (string $slot, string $req, int $shade = 10): array => $svc->articleImages('submit', $site, $in + ['slot' => $slot, 'request_id' => $req, 'image_base64' => $this->picture($shade), 'provider' => 'gemini-web', 'check_ok' => true, 'check' => 'chữ đúng'], 1);
        $this->assertStringStartsWith('IMAGE_NOT_PLANNED', $this->refused(fn () => $put('s3', 'pic-s3-0001')));
        $put('thumbnail', 'pic-th-0001');
        $put('s1', 'pic-s1-0001');
        $done = $put('s2', 'pic-s2-0001');
        $this->assertSame(['review', 3, 3], [$done['summary']['state'], $done['summary']['placed'], $done['summary']['open']]);
        $this->assertTrue($put('s2', 'pic-s2-0001')['replayed']);
        $this->assertSame(960, getimagesizefromstring((string) base64_decode($svc->articleImages('preview', $site, $in + ['slot' => 's1'], 1)['base64']))[0]);
        $body = (string) $article->fresh()->body;
        $this->assertMatchesRegularExpression('#May từng bước\.</p>\s*<figure class="wp-block-image aligncenter"><img src="/storage/uploads/[^"]+" alt="Túi &quot;canvas&quot; trên bàn" /></figure><h3>Cắt#u', $body);
        $this->assertMatchesRegularExpression('#<p>Phơi khô\.</p></li></ul><p>Cất nơi thoáng\.</p>\s*<figure#u', $body, 'not inside the list');
        $this->assertSame(2, substr_count($body, '<img'));
        $this->assertNotContains('image_ratio_missing', array_column($svc->auditRead($site, $in)['problems'], 'key'));
        $this->assertSame('review', $svc->queue($site, null)['items'][0]['article_images']['state']);

        // The copy for WordPress carries the text and none of the pictures.
        $this->assertSame(2, SeoMedia::query()->whereIn('id', array_column(array_slice($done['images'], 1), 'media_id'))->get()->filter(NativeAgentImage::isHeld(...))->count());
        $this->assertStringNotContainsString('<img', NativeAgentImage::withoutHeld($body));
        $this->assertSame(preg_replace('/\s+/', '', self::BODY), preg_replace('/\s+/', '', NativeAgentImage::withoutHeld($body)));
        $this->assertStringContainsString('NativeAgentImage::withoutHeld($postContent)', (string) file_get_contents((string) (new \ReflectionClass(WordPressArticleSyncService::class))->getFileName()));
        $push = app(ArticleMediaLocalService::class)->pushPendingMediaToWordPress($article->fresh());
        $this->assertSame([false, NativeAgentImage::HELD_MESSAGE], [$push['attempted'], $push['message']]);

        // Redo replaces, drop takes out, accept closes.
        $svc->articleImages('decide', $site, $in + ['slot' => 's1', 'decision' => 'redo', 'comment' => 'bớt chữ'], 1);
        $this->assertSame('bớt chữ', $svc->articleImages('read', $site, $in, 1)['images'][1]['comment']);
        $new = $put('s1', 'pic-s1-0002', 200);
        $this->assertArrayNotHasKey('comment', $new['images'][1]);
        $this->assertSame(2, substr_count((string) $article->fresh()->body, '<img'));
        foreach (['thumbnail', 's1'] as $slot) {
            $svc->articleImages('decide', $site, $in + ['slot' => $slot, 'decision' => 'accept'], 1);
        }
        $this->assertSame('done', $svc->articleImages('decide', $site, $in + ['slot' => 's2', 'decision' => 'drop'], 1)['summary']['state']);
        $this->assertSame(1, substr_count((string) $article->fresh()->body, '<img'));
        $svc->articleImages('decide', $site, $in + ['slot' => 'thumbnail', 'decision' => 'drop'], 1);
        $meta = $article->fresh()->articleMetas()->pluck('meta_value', 'meta_key')->all();
        $this->assertArrayNotHasKey(ArticleMediaLocalService::META_FEATURED_URL, $meta);
        $this->assertArrayNotHasKey(ArticleMediaLocalService::META_FEATURED_CLEAR_PENDING, $meta);

        // The next article of this website learns what was used; a featured image of a person stays.
        $this->assertSame([], $svc->articleImages('read', $site, $in, 1)['recent_concepts']);
        app(ArticleMediaLocalService::class)->applyFeaturedLocal($article->fresh(), 77, 'https://lane-a.test/own.jpg');
        $this->assertFalse($svc->articleImages('read', $site, $in, 1)['thumbnail_open']);
        $this->assertStringStartsWith('THUMBNAIL_EXISTS', $this->refused(fn () => $plan([$image('thumbnail', null)])));
        Http::assertNothingSent();
    }
}
