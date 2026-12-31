<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Api\ExternalAgent\Contracts\ExternalAgentManagerActor;
use App\Models\Site;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\Services\ArticleFaqPromptVariablesService;
use Omnichannel\Addons\AiPrompt\Services\BusinessFacts\BusinessFactVersions;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SiteDomainPromptContextService;
use Omnichannel\Addons\Content\Models\ArticleMeta;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoFaq;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseRecorder;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseSnapshot;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\NativeManagerGenerationService;
use Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** Business facts on their way through prompts, article checks and the Native Manager API. No AI, nothing reaches WordPress. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class BusinessFactsWorkflowDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const BODY = '<p>Túi canvas in logo cho doanh nghiệp.</p><h2>Về Xưởng Lane Mẫu</h2><p>Xưởng Lane Mẫu có hơn 10 năm kinh nghiệm. Xưởng nhận đặt tối thiểu 300 sản phẩm.</p><h2>Cách may</h2><p>May từng bước.</p>';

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
        (require dirname(__DIR__, 3).'/ai-prompt/database/migrations/2026_12_31_100000_create_seo_business_fact_tables.php')->up();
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

    /** @return array{0: int, 1: Site, 2: SeoProjectTask, 3: SeoArticle} */
    private function article(?int $owner = null, string $body = self::BODY): array
    {
        $db = DB::connection('mysql');
        $owner ??= (int) $db->table('users')->insertGetId(['name' => 'Chủ Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        $site = Site::query()->findOrFail($db->table('sites')->insertGetId(['user_id' => $owner, 'domain' => uniqid('lane').'.test', 'created_at' => now(), 'updated_at' => now()]));
        app(SiteDomainPromptContextService::class)->saveForSite($site, ['company_short_identity' => 'Xưởng Lane Mẫu', 'short_description' => 'Xưởng may túi hơn 10 năm kinh nghiệm.']);
        $project = SeoProject::query()->create(['site_id' => $site->id, 'user_id' => $owner, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $site->id, 'type' => 'create', 'post_type' => 'post', 'status' => 'pending', 'keyword' => 'túi canvas', 'title' => 'Túi canvas in logo', 'source_content' => 'túi canvas', 'target_date' => now()->format('Y-m-d')]);
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $article = $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $task, 'post');
        $task->update(['article_id' => $article->id, 'status' => 'completed']);
        $article->update(['body' => $body, 'title' => 'Túi canvas in logo']);
        SeoFaq::query()->create(['article_id' => $article->id, 'question' => 'Xưởng Lane Mẫu bảo hành bao lâu?', 'answer' => 'Bảo hành 24 tháng.', 'sort_order' => 1]);

        return [$owner, $site, $task->fresh(), $article->fresh()];
    }

    /** @param list<int> $sites */
    private function bind(int $owner, array $sites, array $facts = ['experience' => 'hơn 20 năm', 'moq' => '300 sản phẩm', 'warranty' => '12 tháng'], int $version = 0): array
    {
        $rows = array_map(static fn (string $k, string $v): array => ['id' => 'f_'.$k, 'kind' => $k, 'value' => $v, 'status' => 'confirmed'], array_keys($facts), $facts);

        return app(BusinessFactVersions::class)->save($owner, ['key' => $version > 0 ? 'xuong-lane-mau' : '', 'name' => 'Xưởng Lane Mẫu', 'site_ids' => $sites, 'facts' => $rows, 'expected_version' => $version], $owner, $sites);
    }

    /** @param list<int> $sites */
    private function api(int $owner, array $sites, string $action, array $input = [], string $method = 'GET'): array
    {
        return app(ContentPlanningWorkflowProvider::class)->handle('industry', $action, $method, $input, new ExternalAgentManagerActor($owner, 1, $sites, 'manager', $owner));
    }

    /** Bound prompts for the three steps and the FAQ, each printing the (wrong) website description. */
    private function prompts(int $owner): void
    {
        $ids = [];
        foreach (['article.outline.structure.generate', 'article.vocabulary.generate', 'article.content.generate', 'article.faq.generate'] as $hook) {
            $ids[$hook] = (int) SeoPrompt::query()->create(['user_id' => $owner, 'name' => $hook, 'title' => $hook, 'hook_key' => $hook, 'is_active' => true, 'markdown_content' => "# Vai trò\nBạn viết bài.\n\n# Nhiệm vụ\nWebsite: {{site_short_description}}\nĐầu vào: {{input}}"])->id;
        }
        app(SeoCreateArticleSettingsService::class)->savePromptHookBindings($ids);
    }

    public function test_the_prompts_of_a_bound_website_start_with_the_facts_and_the_others_do_not_change(): void
    {
        [$owner, $site, $task, $article] = $this->article();
        $this->prompts($owner);
        $compile = function (string $step) use ($task, $site): string {
            $svc = app()->build(ExternalAgentGenerationInputService::class);
            $base = $svc->forTask($task->fresh(), [(int) $site->id]);
            $this->assertNull($base['error'] ?? null);

            return (string) $svc->compile($step, $base['variables']);
        };
        $faq = function () use ($article): string {
            $prompt = SeoPrompt::query()->where('hook_key', 'article.faq.generate')->orderByDesc('id')->first();

            return app(PromptRunnerService::class)->compilePrompt($prompt, array_map('strval', array_filter(app(ArticleFaqPromptVariablesService::class)->buildForFaqGeneration($article->fresh()), 'is_scalar')));
        };
        $before = ['outline' => $compile('outline'), 'vocabulary' => $compile('vocabulary'), 'paid_writing' => $compile('paid_writing'), 'faq' => $faq()];
        $this->assertStringContainsString('hơn 10 năm', $before['outline']);

        $this->bind($owner, [(int) $site->id]);
        $after = ['outline' => $compile('outline'), 'vocabulary' => $compile('vocabulary'), 'paid_writing' => $compile('paid_writing'), 'faq' => $faq()];
        $this->assertSame($before['vocabulary'], $after['vocabulary'], 'a prompt that does not write about the company is not told the facts');
        foreach (['outline', 'paid_writing', 'faq'] as $step) {
            $this->assertStringStartsWith('## Approved business facts (xuong-lane-mau@1)', $after[$step]);
            $this->assertSame(1, substr_count($after[$step], 'Approved business facts'));
            $this->assertStringContainsString('- Kinh nghiệm: hơn 20 năm', $after[$step]);
            $this->assertStringEndsWith($before[$step], $after[$step], 'the prompt itself stays as it was');
        }
        $internal = app(ArticleFaqPromptVariablesService::class)->buildForInternalFaqGenerate($article->fresh());
        $this->assertStringContainsString('hơn 20 năm', $internal['business_facts']);

        $item = app(NativeManagerGenerationService::class)->item((int) $site->id, (int) $task->id);
        $this->assertSame('xuong-lane-mau@1', $item['business_facts']);
    }

    public function test_another_website_of_the_account_and_another_account_get_nothing(): void
    {
        [$owner, $site] = $this->article();
        [, $second, $task2] = $this->article($owner);
        [$stranger, $foreign] = $this->article();
        $this->bind($owner, [(int) $site->id]);
        $this->assertNull(app(NativeManagerGenerationService::class)->item((int) $second->id, (int) $task2->id)['business_facts']);
        foreach ([$second, $foreign] as $s) {
            $this->assertArrayNotHasKey('business_facts', app(SiteDomainPromptContextService::class)->promptVariablesForSite($s));
        }
        $this->assertSame([], $this->api($stranger, [(int) $foreign->id], 'facts')['body']['data']['businesses'] ?? $this->api($stranger, [(int) $foreign->id], 'facts')['body']['businesses']);
        $this->assertSame(404, $this->api($stranger, [(int) $foreign->id], 'facts-history', ['key' => 'xuong-lane-mau'])['status']);
        foreach (['facts-articles', 'facts-seen'] as $read) {
            $this->assertSame(403, $this->api($stranger, [(int) $foreign->id], $read, ['site_ids' => [(int) $site->id]])['status']);
        }
        $this->assertSame(403, $this->api($stranger, [(int) $foreign->id], 'facts-scan', ['site_ids' => [(int) $site->id]], 'POST')['status']);
        $this->assertSame(405, $this->api($owner, [(int) $site->id], 'facts-save')['status']);
    }

    public function test_the_audit_names_the_sentence_and_the_approved_value_and_blocks_nothing(): void
    {
        [$owner, $site, $task, $article] = $this->article();
        $svc = app(NativeManagerGenerationService::class);
        $facts = static fn (array $r): array => array_values(array_filter($r['problems'], static fn (array $p): bool => str_starts_with($p['key'], 'business_fact:')));
        $plain = $svc->auditRead((int) $site->id, ['task_id' => $task->id]);
        $this->assertSame([[], null], [$facts($plain), $plain['business_facts']], 'a website without a business is checked as before');

        $this->bind($owner, [(int) $site->id]);
        $svc = app()->build(NativeManagerGenerationService::class);
        $r = $svc->auditRead((int) $site->id, ['task_id' => $task->id]);
        [$body, $faq] = $facts($r);
        $this->assertSame([$plain['score'], true], [$r['score'], $r['editable']], 'no points, no gate');
        $this->assertSame(['ai', 1, 0, 'red', 'hơn 10 năm', 'hơn 20 năm', 'Xưởng Lane Mẫu có hơn 10 năm kinh nghiệm.'], [$body['fix'], $body['section'], $body['points'], $body['fact']['level'], $body['fact']['value'], $body['fact']['approved'], $body['fact']['quote']]);
        $this->assertSame(['human', null, 'red', 'faq', '24 tháng'], [$faq['fix'], $faq['section'], $faq['fact']['level'], $faq['fact']['place'], $faq['fact']['value']]);

        $state = static fn (): ?string => ArticleMeta::query()->where('article_id', $article->id)->where('meta_key', 'business_fact_state')->value('meta_value');
        $this->assertNull($state(), 'reading stores nothing');
        $s = $r['sections'][1];
        $fixed = $svc->auditApply((int) $site->id, ['task_id' => $task->id, 'request_id' => 'facts-fix-1', 'document_version' => $r['document_version'], 'provider' => 'agy', 'business_facts' => 'xuong-lane-mau@1',
            'sections' => [['index' => 1, 'hash' => $s['hash'], 'html' => str_replace('hơn 10 năm', 'hơn 20 năm', $s['html'])]]], $owner);
        $this->assertSame(['faq'], array_column(array_column($facts($fixed), 'fact'), 'place'));
        $this->assertStringStartsWith('xuong-lane-mau@1|1|0|', (string) $state());
        $this->assertSame('xuong-lane-mau@1', ArticleReleaseRecorder::latest((int) $article->id)->provenance['business_facts']);
        $this->assertSame([], ArticleReleaseRecorder::origin(['business_facts' => 'x; drop']));
    }

    public function test_a_scan_counts_without_touching_the_articles(): void
    {
        [$owner, $site, , $article] = $this->article();
        [, , , $clean] = $this->article($owner, '<p>Cách may túi canvas.</p>');
        SeoFaq::query()->where('article_id', $clean->id)->delete();
        $clean->update(['site_id' => $site->id]);
        $sites = [(int) $site->id];
        $this->bind($owner, $sites);
        $data = static fn (array $r): array => $r['body']['data'] ?? $r['body'];

        $first = $data($this->api($owner, $sites, 'facts'))['businesses'][0];
        $this->assertSame([2, 0, 0], [$first['check']['articles'], $first['check']['checked'], $first['check']['red']], 'opening the overview checks nothing');
        $this->assertSame('Chủ Lane', $first['confirmed_by_name']);

        $hash = static fn (): array => array_intersect_key(app(ArticleReleaseSnapshot::class)->of($article->fresh()), ['body_hash' => 1, 'rest_hash' => 1]) + ['at' => (string) $article->fresh()->updated_at, 'v' => $article->fresh()->document_version];
        $before = $hash();
        $scan = $data($this->api($owner, $sites, 'facts-scan', ['site_ids' => $sites], 'POST'));
        $this->assertSame(['checked' => 2, 'unread' => 0, 'red' => 1, 'yellow' => 0, 'total' => 2, 'next' => null], $scan);
        $this->assertSame($before, $hash(), 'the result is a note next to the article');

        $check = $data($this->api($owner, $sites, 'facts'))['businesses'][0]['check'];
        $this->assertSame([2, 1, 0, 0], [$check['checked'], $check['red'], $check['yellow'], $check['old']]);
        $list = $data($this->api($owner, $sites, 'facts-articles', ['site_ids' => (string) $site->id, 'level' => 'red']));
        $this->assertSame([1, (int) $article->id, ['experience', 'warranty']], [$list['total'], $list['items'][0]['article_id'], array_column($list['items'][0]['rows'], 'kind')]);
        $this->assertSame(1, $data($this->api($owner, $sites, 'facts-articles', ['kind' => 'warranty']))['total']);

        $seen = $data($this->api($owner, $sites, 'facts-seen'))['seen'];
        $this->assertSame(['hơn 10 năm', 2], [$seen['experience'][0]['value'], $seen['experience'][0]['articles']], 'the article and the website description');
        $this->assertSame(['Mô tả website', 'Xưởng may túi hơn 10 năm kinh nghiệm.'], [$seen['experience'][0]['samples'][0]['title'], $seen['experience'][0]['samples'][0]['quote']]);
        $this->assertSame('Xưởng nhận đặt tối thiểu 300 sản phẩm.', $seen['moq'][0]['samples'][0]['quote']);

        // Only the articles of one month's plan; $clean was moved here and its task belongs to another website.
        $month = now()->format('Y-m');
        $this->assertSame([1, 0], [$data($this->api($owner, $sites, 'facts-scan', ['month' => $month], 'POST'))['total'], $data($this->api($owner, $sites, 'facts-scan', ['month' => '2001-01'], 'POST'))['total']]);
        $this->assertSame([1, 0], [$data($this->api($owner, $sites, 'facts-articles', ['month' => $month]))['total'], $data($this->api($owner, $sites, 'facts-articles', ['month' => '2001-01']))['total']]);

        // New facts: the stored results are from an older version until somebody checks again.
        $this->bind($owner, $sites, ['experience' => 'hơn 10 năm'], 1);
        $this->assertSame(2, $data($this->api($owner, $sites, 'facts'))['businesses'][0]['check']['old']);
        $only = $data($this->api($owner, $sites, 'facts-scan', ['article_ids' => [$article->id]], 'POST'));
        $this->assertSame([1, 0, 1], [$only['checked'], $only['red'], $only['yellow']]);
    }

    public function test_saving_over_the_api_refuses_an_old_version_and_a_foreign_website(): void
    {
        [$owner, $site] = $this->article();
        [, $foreign] = $this->article();
        $sites = [(int) $site->id];
        $save = fn (array $in): array => $this->api($owner, $sites, 'facts-save', $in + ['name' => 'Xưởng Lane Mẫu', 'site_ids' => $sites, 'facts' => []], 'POST');
        $this->assertSame(200, $save([])['status']);
        $r = $save(['key' => 'xuong-lane-mau', 'expected_version' => 0]);
        $this->assertSame([409, 'business_facts_stale'], [$r['status'], $r['body']['error']['code']]);
        $this->assertSame(403, $save(['key' => 'xuong-lane-mau', 'expected_version' => 1, 'site_ids' => [(int) $foreign->id]])['status']);
        $r = $save(['key' => 'xuong-lane-mau', 'expected_version' => 1, 'facts' => [['kind' => 'moq', 'value' => 'ít']]]);
        $this->assertSame([422, 'business_fact_invalid'], [$r['status'], $r['body']['error']['code']]);
    }
}
