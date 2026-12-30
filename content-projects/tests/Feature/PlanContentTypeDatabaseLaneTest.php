<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectItemOrigin;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanPublisher;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\PlanItemContentType;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService;
use Omnichannel\Addons\ContentProjects\Services\Foundation\GrowthScopeService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningContentService;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningExecutionService;
use Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * What a planned item is (article or product) on real engines (PostgreSQL = production, MySQL = local): read from the
 * synced page for a rewrite, proposed by the Agent or set by the Owner for a new item, and kept through both hand-over
 * paths into the writing input. Lane databases are *_test (TestDatabaseGuard); every row is rolled back.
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

    public function test_a_product_page_can_be_rewritten_although_its_keyword_is_a_case_study(): void
    {
        $a = $this->site('lane-a.test');
        $db = DB::connection(self::SEO);
        $product = $this->page($a, 'Balo laptop chống nước', 'product');
        $quarantined = $this->page($a, 'Balo giá rẻ', 'post');
        foreach ([[$product, 'balo laptop chống nước'], [$quarantined, 'balo giá rẻ']] as [$id, $phrase]) {
            $kw = (int) $db->table('keywords')->insertGetId(['phrase' => $phrase.' '.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
            $db->table('keyword_meta')->insert(['keyword_id' => $kw, 'meta_key' => KeywordMetaKey::siteMainArticleId($a), 'meta_value' => (string) $id]);
            $id === $product
                ? $db->table('seo_object_assessments')->insert(['site_id' => $a, 'object_type' => 'keyword', 'object_id' => $kw, 'field' => 'system_tags', 'value' => '["CASE_STUDY"]', 'source' => 'native_manager_plan', 'created_at' => now(), 'updated_at' => now()])
                : $db->table('seo_content_quarantines')->insert(['site_id' => $a, 'object_type' => 'keyword', 'object_id' => $kw, 'reason' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        }
        $scope = app(GrowthScopeService::class);
        $this->assertCount(1, $scope->caseStudyKeywordIds($a));
        $this->assertSame([$quarantined], $scope->excludedArticleIds($a));
    }

    public function test_type_is_read_proposed_or_chosen_and_kept_to_the_writer(): void
    {
        $a = $this->site('lane-a.test');
        $post = $this->page($a, 'Cách giặt vải canvas', 'post');
        $product = $this->page($a, 'Balo laptop chống nước', 'product');
        $case = $this->page($a, 'Balo trường tiểu học Trần Quang Khải', 'product');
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
        $this->assertSame(['article:'.$post => 'article', 'article:'.$product => 'product', 'article:'.$case => 'product', 'article:'.$blank => 'unknown', 'article:'.$term => 'category',
            'keyword:81' => 'article', 'keyword:82' => 'article', 'keyword:83' => 'article'], $types());

        // A new product needs no older page and no data; the type of an existing page is a fact.
        $edit = static fn (string $ref, array $f): array => $svc->editItem($plan->fresh(), $ref, $f, $a);
        $this->assertSame(422, $edit('keyword:81', ['content_type' => 'page'])['status']);
        $this->assertSame(422, $edit('article:'.$post, ['content_type' => 'product'])['status']);
        $this->assertSame(200, $edit('article:'.$post, ['title' => 'Giặt vải canvas'])['status']);
        $info = 'Vải canvas 12oz, 38x40cm, quai dài 60cm, in lụa một màu.';
        $this->assertSame(200, $edit('keyword:81', ['content_type' => 'product', 'product_info' => $info, 'product_type' => ' Túi canvas '])['status']);
        $idea = static fn (string $ref, string $type): array => ['ref' => $ref, 'title' => 'Mẫu '.$ref, 'description' => 'Balo canvas in hoa cúc, quai da', 'content_type' => $type];
        $svc->saveIdeas($plan->fresh(), [$idea('keyword:82', 'product'), $idea('keyword:83', 'nonsense'), $idea('keyword:81', 'article'), $idea('article:'.$post, 'product')], true, [], $a);
        $this->assertSame(['product', 'product', 'article', 'article'], [$types()['keyword:81'], $types()['keyword:82'], $types()['keyword:83'], $types()['article:'.$post]], 'the Agent proposes; the Owner and the page stand');
        $this->assertSame(200, $edit('keyword:82', ['content_type' => 'case_study'])['status'], 'an older Desktop');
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
        $this->assertSame(['post', 'product', 'product', 'product', 'post'], array_map(static fn (SeoProjectTask $t): string => SeoProjectTask::normalizePostType($t->post_type), array_values($tasks)));
        $this->assertSame([now()->startOfMonth()->format('Y-m-d')], array_values(array_unique(array_map(static fn (SeoProjectTask $t): string => (string) \Illuminate\Support\Carbon::parse($t->target_date)->format('Y-m-d'), $tasks))));
        $this->assertNotContains(null, array_map(static fn (SeoProjectTask $t): mixed => $t->getAttributes()['post_type'], $tasks));
        $this->assertSame($info, $tasks['keyword:81']->description);
        $this->assertSame('Balo canvas in hoa cúc, quai da', $tasks['keyword:82']->description, 'without product data the design idea describes it');
        $this->assertSame(['Túi canvas', null, null], [$tasks['keyword:81']->loai_san_pham, $tasks['keyword:82']->loai_san_pham, $tasks['article:'.$product]->loai_san_pham], 'only what the plan says, on both paths');
        $this->assertStringContainsString('ảnh concept AI', $tasks['keyword:82']->secondary_description);
        $this->assertStringContainsString('không nêu khách hàng', $tasks['keyword:82']->secondary_description);
        $this->assertStringNotContainsString('Sản phẩm (Case Study)', (string) $tasks['article:'.$product]->secondary_description);
        $ct = app(PlanItemContentType::class);
        $this->assertSame(['article', 'product', 'product', 'product', 'article'], array_map(static fn (SeoProjectTask $t): string => $ct->forTask($t)['content_type'], array_values($tasks)));
        $this->assertContains('content_type:product', SeoContentProjectItemOrigin::query()->where('project_task_id', $tasks['keyword:82']->id)->firstOrFail()->reason_codes);

        $this->assertNull($svc->linkNeeds([$plan->fresh()], $a)['body']['need'], 'no link map: not known, never zero');
        $this->linkTo($product, $post);
        $need = $svc->linkNeeds([$plan->fresh()], $a);
        $this->assertSame([200, 'ok', 5, 4, 0], [$need['status'], $need['body']['status'], $need['body']['need']['pages'], $need['body']['need']['without_links'], $need['body']['need']['waiting']]);
        $this->assertNotContains(0, array_column($need['body']['targets'], 'fits'));
    }

    public function test_the_web_form_keeps_what_a_rewrite_row_holds(): void
    {
        $a = $this->site('lane-a.test');
        $page = $this->page($a, 'Balo laptop chống nước', 'product');
        $project = SeoProject::query()->create(['site_id' => $a, 'user_id' => 1, 'name' => 'Lane', 'status' => 'draft', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = static fn (array $f): SeoProjectTask => SeoProjectTask::query()->create($f + ['project_id' => $project->id, 'site_id' => $a, 'status' => 'pending', 'target_date' => now()->startOfMonth()->format('Y-m-d'), 'rewrite_mode' => 'content', 'source_key' => uniqid()]);
        $rewrite = $task(['type' => 'rewrite', 'article_id' => $page, 'post_type' => 'product', 'source_content' => 'Balo laptop chống nước', 'keyword' => 'balo laptop', 'description' => 'Tiêu đề quá dài', 'loai_san_pham' => 'Balo laptop', 'secondary_description' => 'Brief cũ']);
        $product = $task(['type' => 'create', 'post_type' => 'product', 'source_content' => 'túi canvas hoa cúc', 'keyword' => 'túi canvas hoa cúc', 'description' => 'Túi canvas in hoa', 'loai_san_pham' => 'Túi canvas']);
        $sync = app(\Omnichannel\Addons\ContentProjects\Services\SeoProjectTaskSyncService::class, ['normalizer' => new class(app(\Omnichannel\Addons\ContentProjects\Support\ProjectTaskSourceKeyGenerator::class), $a) extends \Omnichannel\Addons\ContentProjects\Support\SeoProjectTaskSyncDataNormalizer
        {
            public function __construct($keys, private readonly int $site)
            {
                parent::__construct($keys);
            }

            protected function allowedSiteIds(): array
            {
                return [$this->site];
            }
        }]);
        $rows = array_column($sync->tasksDataFromProject($project), null, 'id');
        $this->assertNull($rows[$rewrite->id]['loai_san_pham'], 'the form does not show it');
        $rows[$rewrite->id]['secondary_description'] = 'Brief mới';
        $sync->sync($project, array_values($rows));
        $fresh = $rewrite->fresh();
        $this->assertSame(['Brief mới', 'Balo laptop', 'Tiêu đề quá dài'], [$fresh->secondary_description, $fresh->loai_san_pham, $fresh->description]);

        // A new product is edited in the form; a row that is no longer a product keeps neither value.
        $rows[$product->id]['loai_san_pham'] = 'Túi tote';
        $rows[$product->id]['description'] = '';
        $sync->sync($project, array_values($rows));
        $this->assertSame(['Túi tote', null], [$product->fresh()->loai_san_pham, $product->fresh()->description]);
        $rows[$product->id]['post_type'] = 'post';
        $sync->sync($project, array_values($rows));
        $this->assertNull($product->fresh()->loai_san_pham);
        $this->assertSame('Balo laptop', $rewrite->fresh()->loai_san_pham);
    }

    public function test_a_new_product_page_starts_with_its_product_type_and_description(): void
    {
        $a = $this->site('lane-a.test');
        $project = SeoProject::query()->create(['site_id' => $a, 'user_id' => 1, 'name' => 'Lane', 'status' => 'draft', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = static fn (array $f): SeoProjectTask => SeoProjectTask::query()->create($f + ['project_id' => $project->id, 'site_id' => $a, 'status' => 'pending', 'type' => 'create', 'post_type' => 'product', 'target_date' => now()->startOfMonth()->format('Y-m-d'), 'rewrite_mode' => 'keyword', 'source_key' => uniqid(), 'keyword' => 'túi '.uniqid(), 'source_content' => 'túi']);
        $service = (new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor();
        $create = new \ReflectionMethod($service, 'createArticleForTask');
        $meta = static fn (int $id): array => array_intersect_key(DB::connection(self::SEO)->table('article_meta')->where('article_id', $id)->pluck('meta_value', 'meta_key')->all(), ['loai_san_pham' => 1, 'gallery_description' => 1]);
        $design = 'Túi canvas màu kem, quai da nâu, in hoa cúc một màu ở mặt trước, khóa kéo đồng, lót vải trơn cùng tông.';
        $settled = $task(['loai_san_pham' => 'Túi canvas', 'description' => "Kem, xám hoặc xanh\n\nThiết kế đã chốt: ".$design]);
        $this->assertSame([], $meta((int) $create->invoke($service, $settled, 'product')->id), 'off by default');
        Config::set('seo-content-ai.native_product_meta', true);
        $this->assertEquals(['loai_san_pham' => 'Túi canvas', 'gallery_description' => $design], $meta((int) $create->invoke($service, $settled, 'product')->id));
        $this->assertSame([], $meta((int) $create->invoke($service, $task(['post_type' => 'post', 'description' => 'x', 'loai_san_pham' => 'y']), 'post')->id));

        // The design settled later reaches a page nobody has approved, with a release; never an approved one.
        $images = app(\Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeProductImageService::class);
        foreach (['none' => $design, 'approved' => 'Kem hoặc xám'] as $review => $expected) {
            $late = $task(['description' => 'Kem hoặc xám']);
            $article = $create->invoke($service, $late, 'product');
            $article->forceFill(['review_status' => $review, 'body' => '<p>x</p>'])->save();
            $late->forceFill(['article_id' => $article->id])->save();
            $images->saveConcept($late, $design);
            $this->assertSame($expected, $meta((int) $article->id)['gallery_description'], $review);
            $this->assertSame($review === 'none' ? 1 : 0, DB::connection(self::SEO)->table('seo_article_releases')->where('article_id', $article->id)->where('kind', 'system_edit')->count());
        }
    }

    public function test_topic_tags_skill_links_and_staff_reach_the_writer_on_both_hand_over_paths(): void
    {
        $a = $this->site('lane-a.test');
        $db = DB::connection(self::SEO);
        $month = now()->format('Y-m');
        $staff = (int) DB::connection('mysql')->table('sites')->where('id', $a)->value('user_id');
        $target = $this->page($a, 'Balo canvas', 'post');
        $post = $this->page($a, 'Cách giặt vải canvas', 'post');
        $product = $this->page($a, 'Balo laptop chống nước', 'product');
        $topic = (int) $db->table('seo_topics')->insertGetId(['site_id' => $a, 'name' => 'Vải canvas', 'created_at' => now(), 'updated_at' => now()]);
        $ownTag = (int) $db->table('seo_topic_tags')->insertGetId(['site_id' => $a, 'name' => 'Ưu tiên', 'slug' => 'uu-tien', 'created_at' => now()]);
        $db->table('seo_topic_tag_assignments')->insert(['topic_id' => $topic, 'tag_id' => $ownTag, 'created_at' => now()]);
        $tag = (int) $db->table('seo_range_tags')->insertGetId(['industry_context_key' => 'lane', 'account_owner_id' => $staff, 'label' => 'Chất liệu: vải', 'label_key' => uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        $keywords = [];
        // The page of a rewrite is known by its focus keyword, or by the keyword that names it as its main page.
        foreach (['k1' => 'giá túi canvas', 'k2' => 'mẫu túi canvas', 'post' => 'cách giặt vải canvas', 'product' => 'balo chống nước cho laptop'] as $key => $phrase) {
            $phrase .= $key === 'post' ? ' '.uniqid() : ' '.uniqid('', true);
            $kw = $keywords[$key] = (int) $db->table('keywords')->insertGetId(['phrase' => $phrase, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('seo_topic_keywords')->insert(['site_id' => $a, 'topic_id' => $topic, 'keyword_id' => $kw, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('seo_keyword_range_tags')->insert(['site_id' => $a, 'keyword_id' => $kw, 'tag_id' => $tag, 'created_at' => now(), 'updated_at' => now()]);
            $db->table('seo_object_assessments')->insert(['site_id' => $a, 'object_type' => 'keyword', 'object_id' => $kw, 'field' => 'skill_mapping', 'value' => '{"classification":"matched","skill_node_id":"vat-lieu"}', 'source' => 'native_manager_plan', 'created_at' => now(), 'updated_at' => now()]);
            if ($key === 'post') {
                $db->table('article_meta')->where('article_id', $post)->where('meta_key', 'seo_focus_keyword')->update(['meta_value' => mb_strtoupper($phrase).', khác']);
            } elseif ($key === 'product') {
                $db->table('keyword_meta')->insert(['keyword_id' => $kw, 'meta_key' => KeywordMetaKey::siteMainArticleId($a), 'meta_value' => (string) $product]);
            }
        }
        $plan = SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_'.uniqid(), 'site_id' => $a, 'status' => SeoContentPlan::STATUS_IDEAS, 'source' => 'planning_v2', 'title' => 'Lane', 'plan_group' => 'new',
            'requested_count' => 4, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => 1, 'owner_user_id' => 1, 'meta' => ['publish' => ['month' => $month]]]);
        $refs = ['keyword:'.$keywords['k1'], 'keyword:'.$keywords['k2'], 'article:'.$post, 'article:'.$product];
        foreach ($refs as $n => $ref) {
            [$type, $id] = explode(':', $ref);
            $this->item($plan, $a, $type, (int) $id);
            $item = $plan->items()->get()->first(static fn (SeoContentPlanItem $i): bool => $i->ref() === $ref);
            $item->forceFill(['proposal' => ['primary_keyword' => $n === 2 ? '' : 'từ khóa '.$n, 'reason' => 'Đang tụt hạng', 'treatment' => $n === 3 ? 'full_rewrite' : 'rewrite', 'content_type' => $n === 1 ? 'product' : 'article'] + $item->proposal,
                'original' => [], 'embed_links' => [['target_article_id' => $target, 'target_url' => 'https://lane-a.test/p'.$target.'.html', 'anchor' => 'balo canvas']]])->save();
        }
        $draft = SeoProject::query()->create(['site_id' => $a, 'user_id' => $staff, 'name' => 'Lane', 'status' => 'pending', 'month' => $month.'-01']);
        $execution = app(PlanningExecutionService::class);
        $monthly = (new \ReflectionMethod($execution, 'openExecutionProject'))->invoke($execution, $staff, $month, 2, 1);
        $tasks = [];
        foreach ($refs as $n => $ref) {
            $item = $plan->items()->get()->first(static fn (SeoContentPlanItem $i): bool => $i->ref() === $ref);
            $n % 3 === 0
                ? (new \ReflectionMethod(ContentPlanPublisher::class, 'stage'))->invoke(app(ContentPlanPublisher::class), $plan->fresh(), $draft, $item, 1)
                : (new \ReflectionMethod($execution, 'assignItem'))->invoke($execution, $plan->fresh(), $monthly, ['item_id' => $item->id], $month, 1, 'h');
            $tasks[] = SeoProjectTask::query()->findOrFail($item->fresh()->task_id);
        }

        $svc = app(NativeManagerGenerationService::class);
        $queue = array_column($svc->queue($a, $month)['items'], null, 'task_id');
        $this->assertCount(4, $queue);
        foreach ($tasks as $n => $task) {
            $row = $queue[$task->id];
            $this->assertSame(['Vải canvas', ['Chất liệu: vải', 'Ưu tiên'], 'vat-lieu', 1, ['id' => $staff, 'name' => 'Lane'], $month], [$row['topic'], $row['tags'], $row['skill'], $row['links'], $row['staff'], $row['month']], $refs[$n]);
            $this->assertSame([['create', 'article', 'post'], ['create', 'product', 'product'], ['rewrite', 'article', 'post'], ['rewrite', 'product', 'product']][$n], [$row['type'], $row['content_type'], $row['post_type']]);
            $this->assertSame($n < 2 ? null : 'Đang tụt hạng', $task->rewrite_notes);
            $attribution = $db->table('seo_content_project_task_planning_attributions')->where('project_task_id', $task->id)->first();
            $this->assertSame(['topic:'.$topic, $month, array_values($keywords)[$n]], [$attribution->cluster_ref, $attribution->planning_month, (int) $attribution->source_keyword_id]);
        }
        // An Idea without a keyword keeps the focus keyword of the page, not the new title.
        $focus = (string) $db->table('article_meta')->where('article_id', $post)->where('meta_key', 'seo_focus_keyword')->value('meta_value');
        $this->assertSame($focus, $tasks[2]->keyword);
        $this->assertStringStartsWith('Viết lại toàn bộ', (string) $tasks[3]->secondary_description);

        // The article written for an item belongs to the staff member of its Content Project.
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $this->assertSame($staff, (int) $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $tasks[1]->fresh(), 'product')->fresh()->user_id);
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
