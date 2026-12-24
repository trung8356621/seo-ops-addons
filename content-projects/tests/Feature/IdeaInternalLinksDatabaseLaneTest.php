<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlan;
use Omnichannel\Addons\ContentProjects\Models\SeoContentPlanItem;
use Omnichannel\Addons\ContentProjects\Models\SeoInternalLinkRequirement;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanService;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\InternalLinkTargetService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectTaskCanonicalInputBuilder;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Internal links of Content Ideas on real engines (PostgreSQL = production, MySQL = local): pages are suggested by need
 * and relatedness, the Agent only names a page, the address comes from SEO-OPS, and the links follow the Idea into the
 * writing input. Lane databases are *_test (TestDatabaseGuard); every row is rolled back.
 */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class IdeaInternalLinksDatabaseLaneTest extends TestCase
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

    private function page(int $site, string $title, string $keyword, string $url, string $status = 'publish'): int
    {
        $db = DB::connection(self::SEO);
        $id = (int) $db->table('articles')->insertGetId(['site_id' => $site, 'title' => $title, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['wp_permalink' => $url, 'seo_focus_keyword' => $keyword] as $k => $v) {
            $db->table('article_meta')->insert(['article_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
        }

        return $id;
    }

    private function linkTo(int $target, int $source): void
    {
        DB::connection(self::SEO)->table('seo_link_maps')->insert(['source_article_id' => $source, 'target_article_id' => $target, 'anchor_text' => 'x', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_links_are_suggested_checked_and_carried_into_the_writing_input(): void
    {
        [$a, $b] = [$this->site('www.lane-a.test'), $this->site('lane-b.test')];
        $old = $this->page($a, 'Cách giặt vải canvas', 'giặt vải canvas', 'https://lane-a.test/giat-vai-canvas.html');
        $canvas = $this->page($a, 'Vải canvas may túi là gì', 'vải canvas may túi', 'https://lane-a.test/vai-canvas.html');
        $tote = $this->page($a, 'Kích thước túi tote canvas', 'kích thước túi tote canvas', 'https://www.lane-a.test/kich-thuoc-tote/');
        $rich = $this->page($a, 'Túi vải canvas in logo', 'túi vải canvas in logo', 'https://lane-a.test/in-logo.html');
        $this->page($a, 'Áo mưa trẻ em', 'áo mưa trẻ em', 'https://lane-a.test/ao-mua.html');
        $draft = $this->page($a, 'Túi canvas nháp', 'túi canvas nháp', 'https://lane-a.test/?p=9', 'draft');
        $wrongHost = $this->page($a, 'Túi canvas cũ', 'túi canvas cũ', 'https://old-host.test/tui-canvas.html');
        $foreign = $this->page($b, 'Túi canvas website B', 'túi canvas website b', 'https://lane-b.test/tui-canvas.html');
        foreach ([$canvas, $tote, $old] as $src) {
            $this->linkTo($rich, $src);
        }
        $this->linkTo($tote, $old); // the article to rewrite already links to this page
        SeoInternalLinkRequirement::query()->create(['site_id' => $a, 'target_article_id' => $tote, 'target_url' => 'https://www.lane-a.test/kich-thuoc-tote/', 'status' => SeoInternalLinkRequirement::STATUS_WAITING,
            'active_key' => SeoInternalLinkRequirement::activeKey($a, $tote), 'batch_ref' => 'pool-1', 'created_by' => 1]); // one link already, but asked for in the Link Pool
        $plan = SeoContentPlan::query()->create(['plan_ref' => 'cp_lane_'.uniqid(), 'site_id' => $b, 'status' => SeoContentPlan::STATUS_CANDIDATES, 'source' => 'planning_v2', 'title' => 'Lane', 'plan_group' => 'new',
            'requested_count' => 3, 'rewrite_percent' => 0, 'article_scope' => SeoContentPlan::SCOPE_OUTSIDE, 'created_by' => 1, 'meta' => []]);
        foreach ([[$a, 'keyword', 81, ['phrase' => 'may túi vải canvas']], [$a, 'keyword', 82, ['phrase' => 'túi tote canvas']], [$a, 'article', $old, ['title' => 'Cách giặt vải canvas']]] as [$site, $type, $id, $original]) {
            SeoContentPlanItem::query()->create(['plan_id' => $plan->id, 'site_id' => $site, 'kind' => $type === 'article' ? 'rewrite' : 'new', 'object_type' => $type, 'object_id' => $id,
                'reservation_key' => SeoContentPlanItem::reservationKey($site, $type, $id), 'state' => SeoContentPlanItem::STATE_CANDIDATE, 'original' => $original]);
        }
        $svc = app(ContentPlanService::class);
        $item = static fn (int $id): SeoContentPlanItem => SeoContentPlanItem::query()->where('plan_id', $plan->id)->where('object_id', $id)->firstOrFail();
        $req = static fn (int $id): ?SeoInternalLinkRequirement => SeoInternalLinkRequirement::query()->where('site_id', $a)->where('target_article_id', $id)->whereNotNull('active_key')->first();

        $s = $svc->linkTargets($plan, $a, ['keyword:81', 'keyword:82', 'article:'.$old], 6)['body'];
        $this->assertSame('ok', $s['status']);
        $this->assertContains($canvas, $s['items']['keyword:81']);
        $this->assertContains($tote, $s['items']['keyword:82'], 'www and non-www are the same website');
        $this->assertNotContains($old, $s['items']['article:'.$old], 'never itself');
        $this->assertNotContains($tote, $s['items']['article:'.$old], 'already linked from that article');
        $all = array_column($s['targets'], 'article_id');
        foreach ([$rich, $draft, $wrongHost, $foreign] as $never) {
            $this->assertNotContains($never, $all);
        }

        // The Agent names pages; a made-up, foreign, repeated or already promised page is refused, the Idea is kept.
        $r = $svc->saveIdeas($plan, [
            ['ref' => 'keyword:81', 'title' => 'May túi vải canvas', 'internal_links' => [['article_id' => $canvas, 'anchor' => 'chọn vải canvas may túi'], ['article_id' => $canvas, 'anchor' => 'x'], ['article_id' => $foreign, 'anchor' => 'x'], ['article_id' => 999999999, 'anchor' => 'x'], ['article_id' => $tote, 'anchor' => 'May túi vải CANVAS']]],
            ['ref' => 'keyword:82', 'title' => 'Túi tote canvas', 'internal_links' => [['article_id' => $canvas, 'anchor' => 'vải canvas']]],
            ['ref' => 'article:'.$old, 'title' => 'Giặt vải canvas', 'internal_links' => [['article_id' => $old, 'anchor' => 'giặt']]],
        ], false, [], $a, 7);
        $this->assertSame([200, 3], [$r['status'], $r['body']['updated']]);
        $this->assertSame(['duplicate_target_url', 'target_not_available', 'target_not_available', 'target_used_by_another_idea', 'self_link'], array_column($r['body']['link_rejects'], 'reason'));
        $links = $item(81)->embed_links;
        $this->assertSame([['https://lane-a.test/vai-canvas.html', 'chọn vải canvas may túi'], ['https://www.lane-a.test/kich-thuoc-tote/', 'kích thước túi tote canvas']], array_map(static fn (array $l): array => [$l['target_url'], $l['anchor']], $links), 'an anchor equal to the own keyword is replaced');
        $this->assertSame([], $item(82)->embed_links ?? []);
        $this->assertSame((int) $item(81)->id, $req($canvas)->matched_plan_item_id);

        $this->assertContains($canvas, $svc->linkTargets($plan->fresh(), $a, ['keyword:81'], 6)['body']['items']['keyword:81'], 'an Idea made again can keep its page');
        $this->assertNotContains($canvas, $svc->linkTargets($plan->fresh(), $a, ['keyword:82'], 6)['body']['items']['keyword:82'], 'promised to another Idea');

        // Regeneration without a word on links keeps them; excluding gives the pages back.
        $svc->saveIdeas($plan->fresh(), [['ref' => 'keyword:81', 'title' => 'May túi vải canvas (2)']], true, [], $a);
        $this->assertCount(2, $item(81)->embed_links);
        $svc->setExcluded($plan->fresh(), ['keyword:81'], true, $a);
        $this->assertNull($item(81)->embed_links);
        $this->assertNull($req($canvas), 'a requirement made for the Idea does not stay behind in the pool');
        $this->assertSame([SeoInternalLinkRequirement::STATUS_WAITING, null], [$req($tote)->status, $req($tote)->matched_plan_item_id], 'a pool requirement waits again');

        // The Owner's list replaces the Agent's; a page used by another Idea is allowed for the Owner.
        $set = $svc->setLinks($plan->fresh(), $a, 'keyword:82', [['article_id' => $canvas, 'anchor' => 'https://evil.test'], ['article_id' => $rich, 'anchor' => 'in logo lên túi']], 7);
        $this->assertSame([200, []], [$set['status'], $set['body']['rejected']]);
        $this->assertSame(['vải canvas may túi', 'in logo lên túi'], array_column($item(82)->embed_links, 'anchor'));
        $svc->setLinks($plan->fresh(), $a, 'article:'.$old, [['article_id' => $canvas, 'anchor' => 'vải canvas']], 7);
        $this->assertSame([null, 'https://lane-a.test/vai-canvas.html'], [$item($old)->embed_links[0]['requirement_id'], $item($old)->embed_links[0]['target_url']]);
        $this->assertSame(404, $svc->setLinks($plan->fresh(), $b, 'keyword:82', [], 7)['status'], 'an item of another website');

        // Writing: a page that was unpublished or moved since then never reaches the writer with its old address.
        DB::connection(self::SEO)->table('articles')->where('id', $rich)->update(['status' => 'draft']);
        DB::connection(self::SEO)->table('article_meta')->where('article_id', $canvas)->where('meta_key', 'wp_permalink')->update(['meta_value' => 'https://lane-a.test/vai-canvas-moi.html']);
        $now = app(InternalLinkTargetService::class)->current($a, $item(82)->embed_links);
        $this->assertSame(['https://lane-a.test/vai-canvas-moi.html'], array_column($now, 'target_url'));
        foreach ([SeoProjectTask::TYPE_CREATE => null, SeoProjectTask::TYPE_REWRITE => $old] as $type => $articleId) {
            $task = (new SeoProjectTask)->forceFill(['site_id' => $a, 'type' => $type, 'article_id' => $articleId, 'keyword' => 'túi tote canvas', 'title' => 'T', 'source_content' => 'T', 'embed_links' => $item(82)->embed_links]);
            $input = ContentProjectTaskCanonicalInputBuilder::stamp(['focus_keyword' => 'túi tote canvas', 'post_title' => 'T'], $type, $task)['input'];
            $this->assertStringContainsString('- https://lane-a.test/vai-canvas-moi.html — anchor gợi ý: vải canvas may túi', $input, $type);
            $this->assertStringNotContainsString('in-logo.html', $input);
        }
    }
}
