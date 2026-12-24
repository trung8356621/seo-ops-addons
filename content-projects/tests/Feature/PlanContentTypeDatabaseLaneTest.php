<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanPublisher;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\RewriteSourceContext;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * What a planned item is (article, product, Case Study) on real engines (PostgreSQL = production, MySQL = local): read
 * from the synced page for a rewrite, chosen with its data for a new item, and kept through both hand-over paths into
 * the writing input. Lane databases are *_test (TestDatabaseGuard); every row is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PlanContentTypeDatabaseLaneTest extends TestCase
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
        $this->assertSame($pg ? 'pgsql' : 'mysql', DB::connection(self::SEO)->getDriverName());
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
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

    private function site(string $domain): int
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        return (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => $domain, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function page(int $site, string $title, ?string $wpType, string $body = '', string $status = 'publish'): int
    {
        $db = DB::connection(self::SEO);
        $id = (int) $db->table('articles')->insertGetId(['site_id' => $site, 'title' => $title, 'status' => $status, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['wp_permalink' => 'https://lane-a.test/p'.$id.'.html', 'seo_focus_keyword' => mb_strtolower($title)] + ($wpType !== null ? ['wp_post_type' => $wpType, 'wp_is_term' => str_ends_with($wpType, '_cat') ? '1' : '0'] : []) as $k => $v) {
            $db->table('article_meta')->insert(['article_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
        }

        return $id;
    }

    public function test_a_capitalised_keyword_is_not_a_customer(): void
    {
        $a = $this->site('lane-a.test');
        $ids = [$this->page($a, 'Báo Giá May Balo Anh Văn', 'post'), $this->page($a, 'May Balo Quảng Cáo In Logo', 'post'), $this->page($a, 'Balo quà tặng Mead Johnson', 'post')];
        foreach ([$ids[0] => 'Báo Giá May Balo Anh Văn', $ids[1] => 'May Balo Quảng Cáo In Logo'] as $id => $focus) {
            DB::connection(self::SEO)->table('article_meta')->where(['article_id' => $id, 'meta_key' => 'seo_focus_keyword'])->update(['meta_value' => $focus]);
        }
        $this->assertSame(['article', 'article', 'case_study'], array_column(app(PlanItemContentType::class)->pages($ids), 'content_type'));
    }

    public function test_type_is_read_chosen_with_data_and_kept_to_the_writer(): void
    {
        $a = $this->site('lane-a.test');
        $facts = '<p>'.str_repeat('Đơn hàng 500 balo vải canvas in logo hai màu, giao trong 20 ngày. ', 4).'</p>';
        $post = $this->page($a, 'Cách giặt vải canvas', 'post');
        $product = $this->page($a, 'Balo laptop chống nước', 'product');
        $case = $this->page($a, 'Balo trường tiểu học Trần Quang Khải', 'product', $facts);
        $blank = $this->page($a, 'Trang chưa rõ loại', null);
        $term = $this->page($a, 'Danh mục balo', 'product_cat');
        $plan = SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_'.uniqid(), 'site_id' => $a, 'status' => SeoContentPlan::STATUS_IDEAS, 'source' => 'planning_v2', 'title' => 'Lane', 'plan_group' => 'new',
            'requested_count' => 3, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => 1, 'owner_user_id' => 1, 'meta' => []]);
        foreach ([$post, $product, $case, $blank, $term] as $id) {
            $this->item($plan, $a, 'article', $id);
        }
        foreach ([81, 82, 83] as $id) {
            $this->item($plan, $a, 'keyword', $id);
        }
        $svc = app(ContentPlanService::class);
        $types = static fn (): array => array_column($svc->present($plan->fresh())['items'], 'content_type', 'ref');
        $this->assertSame(['article:'.$post => 'article', 'article:'.$product => 'product', 'article:'.$case => 'case_study', 'article:'.$blank => 'unknown', 'article:'.$term => 'category',
            'keyword:81' => 'article', 'keyword:82' => 'article', 'keyword:83' => 'article'], $types());

        // A type needs its data; the type of an existing page is a fact.
        $edit = static fn (string $ref, array $f): array => $svc->editItem($plan->fresh(), $ref, $f, $a);
        $this->assertSame(422, $edit('keyword:81', ['content_type' => 'product'])['status']);
        $this->assertSame(422, $edit('keyword:82', ['content_type' => 'case_study'])['status'], 'no Case Study without a source');
        $this->assertSame(422, $edit('keyword:82', ['content_type' => 'case_study', 'content_source' => 'https://lane-a.test/p'.$post.'.html'])['status'], 'an article is not a project');
        $this->assertSame(422, $edit('keyword:82', ['content_type' => 'case_study', 'content_source' => 'https://elsewhere.test/x'])['status']);
        $this->assertSame(422, $edit('keyword:82', ['content_type' => 'case_study', 'content_source' => 'https://lane-a.test/p'.$product.'.html'])['status'], 'a page without text has no facts');
        $this->assertSame(422, $edit('article:'.$post, ['content_type' => 'product'])['status']);
        $this->assertSame(200, $edit('article:'.$post, ['title' => 'Giặt vải canvas'])['status']);
        $info = 'Vải canvas 12oz, 38x40cm, quai dài 60cm, in lụa một màu.';
        $this->assertSame(200, $edit('keyword:81', ['content_type' => 'product', 'product_info' => $info])['status']);
        $this->assertSame(200, $edit('keyword:82', ['title' => 'Đơn balo', 'description' => 'Kể lại đơn hàng', 'content_type' => 'case_study', 'content_source' => 'http://www.lane-a.test/p'.$case.'.html/'])['status']);
        $svc->saveIdeas($plan->fresh(), [['ref' => 'keyword:82', 'title' => 'Đơn balo (2)', 'description' => 'Kể lại đơn hàng', 'content_type' => 'article']], true, [], $a);
        $this->assertSame(['product', 'case_study', 'article'], [$types()['keyword:81'], $types()['keyword:82'], $types()['keyword:83']], 'an Idea made again keeps the type');
        $this->assertSame($types(), array_column(app(PlanningContentService::class)->detail(1, $plan->plan_ref, [$a])['items'], 'content_type', 'ref'), 'both plan screens say the same');

        // Both hand-over paths.
        $project = SeoProject::query()->create(['site_id' => $a, 'user_id' => 1, 'name' => 'Lane', 'status' => 'draft', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $staff = (int) DB::connection('mysql')->table('sites')->where('id', $a)->value('user_id');
        $monthly = (new \ReflectionMethod(PlanningExecutionService::class, 'openExecutionProject'))->invoke(app(PlanningExecutionService::class), $staff, now()->format('Y-m'), 2, 1);
        $stage = new \ReflectionMethod(ContentPlanPublisher::class, 'stage');
        $assign = new \ReflectionMethod(PlanningExecutionService::class, 'assignItem');
        $tasks = [];
        foreach (['article:'.$post, 'article:'.$product, 'keyword:81', 'keyword:82', 'keyword:83'] as $n => $ref) {
            $item = $plan->items()->get()->first(static fn (SeoContentPlanItem $i): bool => $i->ref() === $ref);
            $n % 2 === 0
                ? $stage->invoke(app(ContentPlanPublisher::class), $plan->fresh(), $project, $item, 1)
                : $assign->invoke(app(PlanningExecutionService::class), $plan->fresh(), $monthly, ['item_id' => $item->id], now()->format('Y-m'), 1, 'h');
            $tasks[$ref] = SeoProjectTask::query()->findOrFail($item->fresh()->task_id);
        }
        $this->assertSame(['post', 'product', 'product', 'post', 'post'], array_map(static fn (SeoProjectTask $t): string => SeoProjectTask::normalizePostType($t->post_type), array_values($tasks)));
        $this->assertSame([now()->startOfMonth()->format('Y-m-d')], array_values(array_unique(array_map(static fn (SeoProjectTask $t): string => (string) \Illuminate\Support\Carbon::parse($t->target_date)->format('Y-m-d'), $tasks))));
        $this->assertNotContains(null, array_map(static fn (SeoProjectTask $t): mixed => $t->getAttributes()['post_type'], $tasks));
        $this->assertSame($info, $tasks['keyword:81']->description);
        $this->assertStringContainsString('không tự thêm khách hàng', $tasks['keyword:82']->secondary_description);
        $this->assertStringContainsString('Kể lại đơn hàng', $tasks['keyword:82']->secondary_description);
        $ct = app(PlanItemContentType::class);
        $this->assertSame(['article', 'product', 'product', 'case_study', 'article'], array_map(static fn (SeoProjectTask $t): string => $ct->forTask($t)['content_type'], array_values($tasks)));
        $this->assertSame($case, $ct->forTask($tasks['keyword:82'])['source_id']);
        $this->assertContains('content_type:case_study', SeoContentProjectItemOrigin::query()->where('project_task_id', $tasks['keyword:82']->id)->firstOrFail()->reason_codes);

        // The Case Study is written from its page, or not at all.
        $source = app(RewriteSourceContext::class)->caseSource(SeoArticle::query()->find($case));
        $this->assertStringContainsString('500 balo vải canvas', $source['content']);
        foreach ([null, SeoArticle::query()->find($product)] as $none) {
            try {
                app(RewriteSourceContext::class)->caseSource($none);
                $this->fail('a Case Study without facts must stop');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('CASE_STUDY_SOURCE_MISSING', $e->getMessage());
            }
        }

        $this->assertNull($svc->linkNeeds([$plan->fresh()], $a)['body']['need'], 'no link map: not known, never zero');
        $this->linkTo($product, $post);
        $need = $svc->linkNeeds([$plan->fresh()], $a);
        $this->assertSame([200, 'ok', 5, 4, 0], [$need['status'], $need['body']['status'], $need['body']['need']['pages'], $need['body']['need']['without_links'], $need['body']['need']['waiting']]);
        $this->assertNotContains(0, array_column($need['body']['targets'], 'fits'));
    }

    private function linkTo(int $target, int $source): void
    {
        DB::connection(self::SEO)->table('seo_link_maps')->insert(['source_article_id' => $source, 'target_article_id' => $target, 'anchor_text' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function item(SeoContentPlan $plan, int $site, string $type, int $id): void
    {
        SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'site_id' => $site, 'kind' => $type === 'article' ? 'rewrite' : 'new', 'object_type' => $type, 'object_id' => $id,
            'reservation_key' => SeoContentPlanItem::reservationKey($site, $type, $id), 'state' => SeoContentPlanItem::STATE_IDEA, 'original' => ['phrase' => 'balo vải canvas '.$id], 'proposal' => ['title' => 'Bài '.$id, 'primary_keyword' => 'balo vải canvas '.$id]]);
    }
}
