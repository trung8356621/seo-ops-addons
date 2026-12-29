<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentObjectDataService;
use Omnichannel\Addons\ContentProjects\Services\ProductContextResolver;
use Omnichannel\Addons\Media\Services\ArticleEditorMediaAiService;
use Omnichannel\Addons\Media\Services\EditorImageTaskResolverService;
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

        // The API: the old field stays raw, the new one is the shared answer.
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
}
