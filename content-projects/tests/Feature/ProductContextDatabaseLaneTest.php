<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentObjectDataService;
use Omnichannel\Addons\ContentProjects\Services\ProductContextResolver;
use Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskUniqueWriter;
use Omnichannel\Addons\ContentProjects\Support\ProductImageInputMissing;
use Omnichannel\Addons\Media\Services\ArticleEditorMediaAiService;
use Omnichannel\Addons\Media\Services\EditorImageTaskResolverService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** One product, one answer: the image dialog, the API and Native read the same product type, brief and design. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class ProductContextDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const DESIGN = 'Balo dáng hộp bo góc bằng vải canvas màu be, nắp simili nâu.';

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
        // Not reached here; its own dependencies need the whole addon registered.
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

    private function site(string $domain): SeoProject
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => $domain, 'created_at' => now(), 'updated_at' => now()]);

        return SeoProject::query()->create(['site_id' => $site, 'user_id' => $user, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
    }

    /** @param array<string, mixed> $more */
    private function task(SeoProject $project, array $more = []): SeoProjectTask
    {
        return SeoProjectTask::query()->create($more + ['project_id' => $project->id, 'site_id' => $project->site_id, 'type' => 'create', 'post_type' => 'product', 'status' => 'pending', 'keyword' => 'balo canvas', 'title' => 'Balo canvas', 'source_content' => 'balo canvas', 'target_date' => now()->format('Y-m-d')])->fresh();
    }

    private function article(SeoProject $project, string $title = 'Balo canvas in logo'): SeoArticle
    {
        return SeoArticle::query()->create(['site_id' => $project->site_id, 'user_id' => $project->user_id, 'title' => $title, 'slug' => uniqid('b'), 'body' => '<p>x</p>', 'status' => 'draft', 'language' => 'vi']);
    }

    private function meta(SeoArticle $article, string $key, string $value): void
    {
        DB::connection(self::SEO)->table('article_meta')->insert(['article_id' => $article->id, 'meta_key' => $key, 'meta_value' => $value]);
    }

    /** @return array<string, mixed> */
    private function of(SeoArticle $article): array
    {
        return app(ProductContextResolver::class)->forArticle($article->fresh());
    }

    public function test_a_native_product_shows_its_settled_design_in_the_dialog_and_nothing_is_written(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $task = $this->task($project, ['article_id' => $article->id, 'loai_san_pham' => 'Balo', 'description' => "Màu gợi ý: đen, xám.\n\nThiết kế đã chốt: ".self::DESIGN]);
        $before = [$article->fresh()->getAttributes(), $task->getAttributes(), DB::connection(self::SEO)->table('article_meta')->where('article_id', $article->id)->count()];

        $this->assertSame(['product_type' => 'Balo', 'product_type_source' => 'article_task', 'brief' => 'Màu gợi ý: đen, xám.', 'design' => self::DESIGN, 'description' => self::DESIGN, 'description_source' => 'article_task'], $this->of($article));

        // What the dialog sends to its prompt when the staff member typed nothing.
        $brief = new \ReflectionMethod(ArticleEditorMediaAiService::class, 'buildProductGalleryBriefVariables');
        $this->assertSame(self::DESIGN, $brief->invoke(app(ArticleEditorMediaAiService::class), $article->fresh(), '')['gallery_description']);
        $this->assertSame('Tự gõ', $brief->invoke(app(ArticleEditorMediaAiService::class), $article->fresh(), 'Tự gõ')['gallery_description'], 'staff text still wins');

        // The API: for a new product the old field stays raw, the new one is the shared answer.
        $idea = (new \ReflectionMethod(ExternalAgentObjectDataService::class, 'buildJsonIdea'))->invoke(app(ExternalAgentObjectDataService::class), $task);
        $this->assertSame($task->description, $idea['gallery_description']);
        $this->assertSame([self::DESIGN, 'Balo'], [$idea['product']['description'], $idea['product']['product_type']]);

        $this->assertSame($before, [$article->fresh()->getAttributes(), $task->fresh()->getAttributes(), DB::connection(self::SEO)->table('article_meta')->where('article_id', $article->id)->count()]);
    }

    public function test_the_editor_fills_the_dialog_from_the_same_answer(): void
    {
        $page = (string) file_get_contents((new \ReflectionClass(\Omnichannel\Addons\Content\Filament\Resources\ArticleResource\Pages\EditArticle::class))->getFileName());
        $this->assertStringContainsString('ProductContextResolver::class)->forArticle($this->record)', $page);
        $this->assertStringContainsString("'gallery_description' => \$productContext['description'] ?? ''", $page);
        $this->assertStringNotContainsString("get('gallery_description'", $page);
    }

    public function test_article_meta_wins_value_by_value_then_the_task_of_the_run(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $run = $this->task($project, ['loai_san_pham' => 'Loại của run', 'description' => 'Mô tả của run']);
        $this->task($project, ['article_id' => $article->id, 'loai_san_pham' => 'Loại khác', 'description' => 'Mô tả khác']);
        $this->meta($article, 'content_project_run', json_encode(['task_id' => $run->id]));
        $this->assertSame(['Loại của run', 'article_run_task', 'Mô tả của run', 'article_run_task'], array_values(array_diff_key($this->of($article), ['brief' => 1, 'design' => 1])));
        $this->meta($article, 'gallery_description', 'Mô tả Web');
        $this->assertSame(['Loại của run', 'article_run_task', 'Mô tả Web', 'article_meta'], array_values(array_diff_key($this->of($article), ['brief' => 1, 'design' => 1])));
    }

    public function test_the_same_title_on_another_website_is_never_taken(): void
    {
        $here = $this->site('lane-a.test');
        $article = $this->article($here, 'Balo laptop in logo');
        $this->task($this->site('lane-b.test'), ['source_content' => 'Balo laptop in logo', 'loai_san_pham' => 'Của site khác', 'description' => 'Của site khác']);
        $this->assertSame(['', null, ''], [$this->of($article)['product_type'], $this->of($article)['product_type_source'], $this->of($article)['description']]);
        $this->task($here, ['source_content' => 'Balo laptop in logo', 'loai_san_pham' => 'Balo', 'description' => 'Đúng site']);
        $this->assertSame(['Balo', 'title_task', 'Đúng site'], [$this->of($article)['product_type'], $this->of($article)['product_type_source'], $this->of($article)['description']]);
    }

    public function test_a_rewrite_or_a_post_does_not_describe_a_product_and_old_runs_are_the_last_resort(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $this->task($project, ['article_id' => $article->id, 'post_type' => 'post', 'description' => 'Mô tả bài viết']);
        $this->assertSame(['', null], [$this->of($article)['description'], $this->of($article)['description_source']]);
        SeoProjectRun::query()->create(['project_id' => $project->id, 'user_id' => $project->user_id, 'status' => 'completed', 'items' => [['article_id' => $article->id, 'loai_san_pham' => 'Túi', 'gallery_description' => 'Từ lượt chạy cũ']]]);
        $this->assertSame(['Túi', 'run_item', 'Từ lượt chạy cũ'], [$this->of($article)['product_type'], $this->of($article)['product_type_source'], $this->of($article)['description']]);
    }

    /** A product category of the website, as the category sync stores it. */
    private function category(SeoProject $project, string $title, int $termId): SeoArticle
    {
        $term = $this->article($project, $title);
        $this->meta($term, 'wp_is_term', '1');
        $this->meta($term, 'content_type', 'product');
        $term->wordpressLink()->create(['article_id' => $term->id, 'site_id' => $project->site_id, 'wp_post_id' => $termId]);

        return $term->fresh();
    }

    private function missing(callable $do): string
    {
        try {
            $do();
        } catch (ProductImageInputMissing $e) {
            return $e->reason;
        }
        $this->fail('nothing was missing');
    }

    public function test_the_reason_of_an_audit_is_never_a_description_of_the_product(): void
    {
        $reason = 'Bài mất 60% click, thiếu FAQ. Viết lại phần mở đầu.';
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $rewrite = $this->task($project, ['article_id' => $article->id, 'type' => 'rewrite', 'loai_san_pham' => 'Balo', 'description' => $reason, 'rewrite_notes' => $reason]);
        SeoProjectRun::query()->create(['project_id' => $project->id, 'user_id' => $project->user_id, 'status' => 'completed', 'items' => [['article_id' => $article->id, 'type' => 'rewrite', 'gallery_description' => $reason]]]);
        $of = fn (): array => [app(ProductContextResolver::class)->forTask($rewrite)['description'], $this->of($article)['description']];
        $idea = fn (): array => (new \ReflectionMethod(ExternalAgentObjectDataService::class, 'buildJsonIdea'))->invoke(app(ExternalAgentObjectDataService::class), $rewrite);

        $this->assertSame(['', ''], $of());
        $this->assertSame('Balo', app(ProductContextResolver::class)->forTask($rewrite)['product_type']);
        $this->assertSame([null, ''], [$idea()['gallery_description'], $idea()['product']['description']]);
        $this->assertStringNotContainsString('mất 60%', json_encode($idea()['product'], JSON_UNESCAPED_UNICODE));

    }

    public function test_a_rewrite_finds_the_design_in_the_item_that_created_the_product(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project, 'Tên bài khác với kế hoạch');
        $created = $this->task($project, ['article_id' => $article->id, 'loai_san_pham' => 'Cặp', 'status' => 'completed', 'description' => "Màu gợi ý: đen.\n\nThiết kế đã chốt: ".self::DESIGN]);
        $created->forceFill(['archived_at' => now()])->save();
        // The way every rewrite is planned: the ended item lets go of the article.
        $rewrite = app(SeoProjectTaskUniqueWriter::class)->createOrReturnExisting(['project_id' => $project->id, 'site_id' => $project->site_id, 'type' => 'rewrite', 'post_type' => 'product', 'status' => 'pending', 'source_content' => $article->title, 'target_date' => now()->format('Y-m-d'), 'article_id' => $article->id, 'description' => 'Bài mất 60% click']);
        $this->assertNull($created->fresh()->article_id);
        $context = $this->of($article);
        $this->assertSame([self::DESIGN, 'earlier_article_task', 'Cặp'], [$context['description'], $context['description_source'], $context['product_type']]);
        $this->assertSame(self::DESIGN, app(ProductContextResolver::class)->forTask($rewrite->fresh())['description']);

        // The item went on to write another article: what it says now is about that one.
        $created->fresh()->update(['article_id' => $this->article($project)->id]);
        $this->assertSame('', $this->of($article)['description']);
    }

    public function test_images_take_the_category_and_the_design_of_the_page_and_ask_for_what_is_missing(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $bags = $this->category($project, 'Balo', 501);
        $totes = $this->category($project, 'Túi tote', 502);
        $foreign = $this->category($this->site('lane-b.test'), 'Của site khác', 502);
        $for = fn (int $category = 0, ?string $custom = null, string $description = ''): array => app(ProductContextResolver::class)->forImages($article->fresh(), $category, $custom, $description);

        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $for()));
        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $for(0, 'balo', 'Balo da nâu')), 'typed words do not replace the category');
        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $for($foreign->id, null, 'Balo da nâu')));
        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $for($bags->id, null, 'Balo da nâu')), 'a category of the website that is not saved on the article');

        $this->meta($article, 'category_ids', '[501]');
        $this->assertSame('IMAGE_DESCRIPTION_REQUIRED', $this->missing(fn () => $for()));
        $this->assertSame('Balo — Balo canvas in logo', $for($bags->id, null, 'Balo da nâu')['product_type'], 'no focus keyword: the title');
        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $for($totes->id, null, 'Balo da nâu')), 'the article is filed under another one');

        DB::connection(self::SEO)->table('article_meta')->where('article_id', $article->id)->update(['meta_value' => '[999,502]']);
        $this->assertSame(['category_id' => $totes->id, 'product_type' => 'Túi tote — túi của tôi', 'description' => 'Balo da nâu'], $for(0, 'túi của tôi', ' Balo da nâu '));
        $this->assertSame('Túi tote', $for(0, '', 'x')['product_type'], 'an emptied field stays empty');
        $this->task($project, ['article_id' => $article->id, 'description' => 'Thiết kế đã chốt: '.self::DESIGN]);
        $this->assertSame(self::DESIGN, $for()['description']);
        $this->meta($article, 'seo_focus_keyword', 'balo canvas nam');
        $this->assertSame('Túi tote — balo canvas nam', $for()['product_type']);
    }

    public function test_asking_for_images_changes_nothing_on_an_approved_article(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $this->category($project, 'Balo', 501);
        $this->meta($article, 'category_ids', '["501"]');
        $task = $this->task($project, ['article_id' => $article->id, 'description' => 'Thiết kế đã chốt: '.self::DESIGN]);
        DB::connection(self::SEO)->table('articles')->where('id', $article->id)->update(['review_status' => 'approved', 'reviewed_at' => '2026-12-20 08:00:00', 'updated_at' => '2026-12-20 08:00:00']);
        $snapshot = fn (): array => [
            (array) DB::connection(self::SEO)->table('articles')->find($article->id), $task->fresh()->getAttributes(),
            DB::connection(self::SEO)->table('article_meta')->where('article_id', $article->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            app(\Omnichannel\Addons\Content\Services\Releases\ArticleReleaseSnapshot::class)->of($article->fresh()),
        ];
        $before = $snapshot();
        $used = app(ProductContextResolver::class)->forImages($article->fresh(), 0, 'balo khác', 'Mô tả người dùng gõ');
        $this->assertSame(['Balo — balo khác', 'Mô tả người dùng gõ'], [$used['product_type'], $used['description']]);
        $this->missing(fn () => app(ProductContextResolver::class)->forImages($this->article($project)));
        $this->assertEquals($before, $snapshot());
    }

    public function test_the_web_prompt_uses_the_category_and_what_the_user_typed_not_the_stored_type(): void
    {
        $project = $this->site('lane-a.test');
        $article = $this->article($project);
        $category = $this->category($project, 'Balo', 501);
        $this->meta($article, 'loai_san_pham', 'Loại đã lưu');
        $this->meta($article, 'gallery_description', 'Mô tả đã lưu');
        $service = app(ArticleEditorMediaAiService::class);
        $build = new \ReflectionMethod($service, 'buildVariables');
        $of = fn (string $custom, string $description): array => array_intersect_key($build->invoke($service, $article->fresh(), '', '', $description, $category->id, $custom, true, 'product-gallery'), ['loai_san_pham' => 1, 'gallery_description' => 1]);
        $this->assertEquals(['loai_san_pham' => 'Balo — tự gõ', 'gallery_description' => 'Mô tả tự gõ'], $of('tự gõ', 'Mô tả tự gõ'));
        $this->assertEquals(['loai_san_pham' => 'Balo', 'gallery_description' => 'Mô tả đã lưu'], $of('', ''));

        // The server asks for what is missing before anything else happens, also when an old page sends the request.
        $prompt = SeoPrompt::query()->create(['user_id' => 1, 'title' => 'Gallery', 'status' => 'draft', 'tools' => 'image', 'hook_key' => 'product.gallery.generate', 'hook_version' => '0.1.0', 'is_active' => true, 'markdown_content' => '{{gallery_description}}', 'settings' => [], 'variables' => []]);
        app(SeoCreateArticleSettingsService::class)->savePromptHookBindings(['product.gallery.generate' => $prompt->id]);
        $bare = $this->article($project);
        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $service->generateImage($bare, '', '', 'Mô tả', '', 'product-gallery', 0, 'balo')));
        $this->assertSame('IMAGE_CATEGORY_REQUIRED', $this->missing(fn () => $service->generateImage($bare, '', '', 'Mô tả', '', 'product-gallery', $category->id, 'balo')));
        $this->meta($bare, 'category_ids', '[501]');
        $this->assertSame('IMAGE_DESCRIPTION_REQUIRED', $this->missing(fn () => $service->generateImage($bare->fresh(), '', '', '', '', 'product-gallery', $category->id, 'balo')));
    }
}
