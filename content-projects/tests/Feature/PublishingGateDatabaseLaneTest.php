<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Feature;

use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Enums\BusinessEventName;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Models\AutomationExecution;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Models\AutomationRule;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Models\AutomationRuleVersionNode;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Seed\AutomationDefaultRulesSeeder;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Services\AutomationExecutionService;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Services\AutomationRuleMatcher;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Services\AutomationVersionService;
use Omnichannel\Addons\Agent\Automation\BusinessHook\Services\BusinessEventDispatcher;
use Omnichannel\Addons\Agent\Automation\Exceptions\AutomationException;
use Omnichannel\Addons\Commerce\Models\ArticleProductReview;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Omnichannel\Addons\Content\Services\Releases\ArticleReleaseState;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\PublishProjectItemsNowCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ScheduleProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\UnscheduleProjectItemsCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBusRegistrar;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentResultWriteService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishDueItemService;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingQueueRemoteReconcileService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;
use Omnichannel\Addons\WordPress\Models\SeoArticlePublishConfirmation;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGate;
use Omnichannel\Addons\WordPress\Services\SideEffect\ManualWordPressContext;
use Omnichannel\Addons\WordPress\Services\SideEffect\WordPressGateway;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use Omnichannel\Addons\WordPress\Services\WordPressManualSyncService;
use Omnichannel\Addons\WordPress\Services\WordPressMediaLibraryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ProjectRoot;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/** The publishing gate on real engines, in front of a pretend WordPress that counts every write. */
#[Group('pgsql')]
#[Group('mysql-lane')]
final class PublishingGateDatabaseLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    private const BODY = '<p>Mở bài.</p><h2>Chọn vải</h2><p>Vải bố dày.</p><h2>Kết luận</h2><p>Tóm lại.</p>';

    /** @var list<string> every write WordPress received: method and path */
    private array $writes = [];

    /** @var null|\Closure(string): mixed what WordPress does with a write, when not the usual */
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
        if (! Schema::connection(self::SEO)->hasTable('seo_publish_gate_decisions')) {
            (require dirname(__DIR__, 3).'/wordpress/database/migrations/2026_12_27_110000_create_publishing_gate_tables.php')->up();
        }
        DB::connection(self::SEO)->beginTransaction();
        DB::connection('mysql')->beginTransaction();
        foreach ([\Omnichannel\Addons\WordPress\WordPressServiceProvider::class, \Omnichannel\Addons\Agent\AgentServiceProvider::class, \Omnichannel\Addons\Publishing\PublishingServiceProvider::class, \Omnichannel\Addons\ContentProjects\ContentProjectsServiceProvider::class] as $provider) {
            $this->app->register($provider);
        }
        Config::set('seo-content-ai.publishing_gate', ['mode' => 'block', 'block_sites' => '']);
        Storage::fake('public');
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'GET') {
                if (str_contains($path, '/wp-content/uploads/')) {
                    return Http::response('GIF89a'.pack('vv', 1, 1).str_repeat("\0", 20), 200, ['Content-Type' => 'image/gif']);
                }

                return str_contains($path, '/wp/v2/media/')
                    ? Http::response(['id' => 77, 'source_url' => 'https://'.parse_url($request->url(), PHP_URL_HOST).'/wp-content/uploads/anh-77.jpg'])
                    : Http::response([], 404);
            }
            $this->writes[] = $request->method().' '.str_replace('/wp-json/omi-seo-ai/v1', '', $path);
            if ($this->onWrite !== null && ($answer = ($this->onWrite)($path)) !== null) {
                return $answer;
            }

            return Http::response(['success' => true, 'message' => 'ok', 'wp_post_id' => 501, 'post_id' => 501, 'id' => 501, 'attachment_id' => 900 + count($this->writes), 'url' => 'https://'.parse_url($request->url(), PHP_URL_HOST).'/wp-content/uploads/moi-'.count($this->writes).'.jpg', 'slug' => 'tui-canvas', 'post_type' => 'post', 'status' => 'publish']);
        });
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

    /** @return array{0: SeoArticle, 1: User, 2: SeoProjectTask} */
    private function article(int $wpPostId = 501, string $body = self::BODY, string $type = 'post'): array
    {
        $db = DB::connection('mysql');
        $user = (int) $db->table('users')->insertGetId(['name' => 'Lane', 'email' => uniqid('lane').'@example.test', 'password' => 'x', 'role' => 'owner', 'created_at' => now(), 'updated_at' => now()]);
        $site = (int) $db->table('sites')->insertGetId(['user_id' => $user, 'domain' => uniqid('lane-').'.test', 'created_at' => now(), 'updated_at' => now()]);
        Site::query()->findOrFail($site)->metas()->create(['meta_key' => 'seo_migration_token', 'meta_value' => 'lane-token']);
        $project = SeoProject::query()->create(['site_id' => $site, 'user_id' => $user, 'name' => 'Lane', 'status' => 'pending', 'month' => now()->startOfMonth()->format('Y-m-d')]);
        $task = SeoProjectTask::query()->create(['project_id' => $project->id, 'site_id' => $site, 'type' => 'create', 'post_type' => $type, 'status' => 'pending', 'keyword' => 'túi canvas', 'title' => 'Túi canvas in logo', 'source_content' => 'túi canvas', 'target_date' => now()->format('Y-m-d')]);
        $write = new \ReflectionMethod(ExternalAgentResultWriteService::class, 'createArticleForTask');
        $article = $write->invoke((new \ReflectionClass(ExternalAgentResultWriteService::class))->newInstanceWithoutConstructor(), $task, $type);
        $task->update(['article_id' => $article->id, 'status' => 'completed']);
        $article->update(['body' => $body, 'title' => 'Túi canvas in logo', 'slug' => 'tui-canvas']);
        if ($wpPostId > 0) {
            $article->wordpressLink()->updateOrCreate(['article_id' => $article->id], ['site_id' => $site, 'wp_post_id' => $wpPostId]);
        }
        $person = User::query()->findOrFail($user);
        $this->actingAs($person);

        return [$article->fresh(), $person, $task->fresh()];
    }

    private function bus(): ContentProjectCommandBus
    {
        $bus = app(ContentProjectCommandBus::class);
        app(ContentProjectCommandBusRegistrar::class)->register($bus);
        $this->app->instance(ContentProjectCommandBus::class, $bus);

        return $bus;
    }

    private function approve(SeoArticle $article, User $user): void
    {
        app(ArticleReviewService::class)->performAction($article->fresh(), $user, ArticleReviewActionType::Approve);
    }

    private function confirm(SeoArticle $article, User $user): ?array
    {
        return app(PublishingGate::class)->click($article->fresh(), $user, 'article_editor');
    }

    private function approval(SeoArticle $article): string
    {
        return app(ArticleReleaseState::class)->of($article->fresh())['approval'];
    }

    private function person(SeoArticle $article, User $user): ManualWordPressContext
    {
        $id = uniqid('lane');

        return new ManualWordPressContext(userId: (int) $user->id, requestId: $id, articleId: (int) $article->id, siteId: (int) $article->site_id, reason: 'lane', correlationId: $id);
    }

    /** @return array<string, mixed> */
    private function send(SeoArticle $article, User $user, string $path = 'sync', mixed ...$more): array
    {
        $service = app(WordPressArticleSyncService::class);
        $article = $article->fresh();
        $context = $this->person($article, $user);

        return match ($path) {
            'sync' => $service->syncForArticle($article, $context, ...$more),
            'publish' => $service->publishForArticle($article, $context, ...$more),
            'update' => $service->updatePublishedArticleOnly($article, $context, ...$more),
            'slug' => $service->syncSlugForArticle($article, $context, (string) $article->slug),
            'seo' => $service->syncSeoMetaForArticle($article, $context, ['seo_title' => '', 'meta_description' => 'Mô tả khác', 'focus_keyword' => 'túi canvas']),
            'scheduled' => $service->publishScheduledArticle($article, $context),
        };
    }

    /** @return list<string> */
    private function reasons(SeoArticle $article): array
    {
        return DB::connection(self::SEO)->table('seo_publish_gate_decisions')->where('article_id', $article->id)->where('allowed', false)->orderBy('id')->pluck('reason')->all();
    }

    private function image(SeoArticle $article, ?int $attachment = null): SeoMedia
    {
        $path = 'uploads/seo_media/'.uniqid('anh').'.jpg';
        $gd = imagecreatetruecolor(64, 64);
        for ($i = 0; $i < 900; $i++) {
            imagesetpixel($gd, random_int(0, 63), random_int(0, 63), random_int(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($gd, null, 95);
        Storage::disk('public')->put($path, (string) ob_get_clean());

        return SeoMedia::query()->create(['site_id' => $article->site_id, 'article_id' => $article->id, 'filename' => 'anh-tui-canvas.jpg', 'slug' => 'anh-tui-canvas', 'alt_text' => 'Ảnh túi canvas', 'path' => $path, 'url' => '/storage/'.$path, 'source' => 'local', 'wp_attachment_id' => $attachment, 'status' => 'completed']);
    }

    /** @return iterable<string, array{0: string, 1: int}> */
    public static function ways(): iterable
    {
        yield 'sync' => ['sync', 501];
        yield 'publish an existing post' => ['publish', 501];
        yield 'publish a new post' => ['publish', 0];
        yield 'update the published post' => ['update', 501];
        yield 'address only' => ['slug', 501];
        yield 'seo fields only' => ['seo', 501];
        yield 'scheduled status' => ['scheduled', 501];
    }

    #[DataProvider('ways')]
    public function test_an_unapproved_article_leaves_nothing_on_wordpress_whatever_the_way(string $way, int $post): void
    {
        [$article, $user] = $this->article($post);
        $media = $this->image($article);
        $article->update(['body' => self::BODY.'<p><img src="'.$media->url.'" data-seo-media-id="'.$media->id.'" alt="Ảnh"></p>'] + ($way === 'scheduled' ? ['status' => 'scheduled'] : []));

        $article->publishingState()->updateOrCreate(['article_id' => $article->id], ['published_at' => now()->subMinute()]);
        $result = $this->send($article, $user, $way);
        $this->assertSame([false, 'publish_gate_not_approved'], [$result['success'], $result['error_code'] ?? $result['message']]);
        $this->approve($article, $user);
        $result = $this->send($article, $user, $way);
        $this->assertSame([false, 'publish_gate_not_confirmed'], [$result['success'], $result['error_code'] ?? $result['message']]);
        $this->assertSame([], $this->writes, 'not one request, images included');
        $this->assertSame(['not_approved', 'not_confirmed'], $this->reasons($article));
    }

    public function test_an_approved_and_confirmed_article_goes_out_once_with_its_images(): void
    {
        [$article, $user] = $this->article();
        $media = $this->image($article);
        $article->update(['body' => self::BODY.'<p><img src="'.$media->url.'" data-seo-media-id="'.$media->id.'" alt="Ảnh"></p>']);
        $this->approve($article, $user);
        $this->assertNull($this->confirm($article, $user));

        $result = $this->send($article, $user, 'update');
        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE).json_encode($this->reasons($article)));
        $this->assertContains('POST /attachments/import', $this->writes);
        $this->assertCount(1, array_filter($this->writes, static fn (string $w): bool => str_contains($w, 'editor')), implode(', ', $this->writes));
        $this->assertNotNull(SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->sole()->used_at);
        $this->assertSame('valid', $this->approval($article), 'sending does not end the approval');
        $this->assertSame([], $this->reasons($article));

        $before = count($this->writes);
        $this->assertSame('publish_gate_not_confirmed', $this->send($article, $user, 'update')['error_code'], 'one confirmation, one sending');
        $this->assertCount($before, $this->writes);
    }

    public function test_a_new_post_keeps_its_approval_when_wordpress_changes_the_address(): void
    {
        [$article, $user] = $this->article(0);
        $this->approve($article, $user);
        $this->confirm($article, $user);
        $this->onWrite = static fn (string $path) => str_ends_with($path, '/posts') ? Http::response(['success' => true, 'message' => 'ok', 'wp_post_id' => 501, 'post_id' => 501, 'slug' => 'tui-canvas-2', 'post_type' => 'post', 'status' => 'publish']) : null;
        $result = $this->send($article, $user, 'publish');
        $this->assertTrue($result['success'], json_encode($result, JSON_UNESCAPED_UNICODE).json_encode($this->reasons($article)));
        $this->assertSame('valid', $this->approval($article));
        $this->assertCount(1, array_filter($this->writes, static fn (string $w): bool => str_ends_with($w, '/posts')));
    }

    public function test_a_failed_sending_may_be_repeated_with_the_same_confirmation_and_makes_no_second_post(): void
    {
        [$article, $user] = $this->article(0);
        $this->approve($article, $user);
        $this->confirm($article, $user);
        $this->onWrite = static fn (string $path) => str_ends_with($path, '/posts') ? null : Http::response('down', 503);
        $this->assertFalse($this->send($article, $user, 'publish')['success']);
        $open = SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->sole();
        $this->assertSame([null, null], [$open->used_at, $open->delivery]);
        $this->onWrite = null;
        $again = $this->send($article, $user, 'publish');
        $this->assertTrue($again['success'], json_encode($again, JSON_UNESCAPED_UNICODE).json_encode($this->reasons($article)));
        $this->assertCount(1, array_filter($this->writes, static fn (string $w): bool => str_ends_with($w, '/posts')), 'one post on WordPress');
    }

    public function test_any_change_after_the_confirmation_stops_the_sending(): void
    {
        [$article, $user] = $this->article();
        $media = $this->image($article);
        $article->update(['body' => self::BODY.'<p><img src="'.$media->url.'" data-seo-media-id="'.$media->id.'" alt="Ảnh"></p>']);
        $changes = [
            'text' => fn () => $article->fresh()->update(['body' => str_replace('Vải bố dày.', 'Vải mỏng.', (string) $article->fresh()->body)]),
            'title' => fn () => $article->fresh()->update(['title' => 'Tên khác']),
            'meta description' => fn () => $article->articleMetas()->updateOrCreate(['meta_key' => 'seo_meta_description'], ['meta_value' => 'Mô tả mới']),
            'image file' => fn () => Storage::disk('public')->put((string) $media->path, Storage::disk('public')->get((string) $media->path).'x'),
        ];
        foreach ($changes as $what => $change) {
            $this->approve($article, $user);
            $this->confirm($article, $user);
            $change();
            $this->assertSame('publish_gate_approval_expired', $this->send($article, $user, 'update')['error_code'] ?? null, $what);
        }
        $this->assertSame([], $this->writes);
    }

    public function test_seo_fields_that_differ_from_the_approved_version_are_refused(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->confirm($article, $user);
        $this->assertSame('publish_gate_payload_differs', $this->send($article, $user, 'seo')['error_code']);
        $this->assertSame([], $this->writes);
    }

    public function test_an_article_changed_while_it_is_being_sent_sends_nothing_more_and_keeps_the_new_text(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->confirm($article, $user);
        $this->onWrite = static function (string $path) use ($article): null {
            SeoArticle::query()->whereKey($article->id)->update(['body' => '<p>Vừa sửa xong.</p>']);

            return null;
        };
        $result = $this->send($article, $user, 'update');
        $this->assertSame('publish_gate_changed_while_sending', $result['error_code'] ?? json_encode($result));
        $this->assertCount(1, $this->writes);
        $this->assertSame('<p>Vừa sửa xong.</p>', (string) $article->fresh()->body);
        $this->assertSame('expired', $this->approval($article));
    }

    public function test_two_clicks_at_once_send_the_article_once(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->confirm($article, $user);
        $second = null;
        $this->onWrite = function (string $path) use ($article, $user, &$second): null {
            if ($second === null) {
                $second = [];
                $this->confirm($article, $user); // the second click, while the first is on its way
                $gate = new PublishingGate(app(ArticleReleaseState::class), app(\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishConfirmations::class), app(\Omnichannel\Addons\WordPress\Services\PublishingGate\ApprovedArticleImages::class), app(\Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry::class));
                $second = $gate->deliver($article->fresh(), $this->person($article, $user), 'article.sync', static fn (): array => ['success' => true]);
            }

            return null;
        };
        $this->assertTrue($this->send($article, $user, 'update')['success']);
        $this->assertSame('publish_gate_already_sending', $second['error_code']);
        $this->assertSame(1, SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->count());
    }

    public function test_archived_articles_stay_where_they_are(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->confirm($article, $user);
        app(ArticleReviewService::class)->performAction($article->fresh(), $user, ArticleReviewActionType::Archive);
        $this->assertSame('publish_gate_archived', $this->send($article, $user)['error_code']);
        $this->assertSame('publish_gate_archived', $this->confirm($article, $user)['error_code']);
        $this->assertNotNull(SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->sole()->cancelled_at);
        app(ArticleReviewService::class)->performAction($article->fresh(), $user, ArticleReviewActionType::Reopen);
        $this->approve($article, $user);
        $this->assertSame('publish_gate_not_confirmed', $this->send($article, $user)['error_code'], 'an old confirmation does not come back to life');
        $this->assertSame([], $this->writes);
    }

    public function test_a_post_excluded_from_syncing_is_not_written_even_when_approved_and_confirmed(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->confirm($article, $user);
        $db = DB::connection('omi_seo_ai');
        if (! $db->getSchemaBuilder()->hasTable('wordpress_sync_exclusions')) {
            (require ProjectRoot::addonsPath().'/wordpress/database/migrations/2026_12_18_090000_create_wordpress_sync_exclusions_tables.php')->up();
        }
        $row = array_intersect_key(['site_id' => $article->site_id, 'wp_post_id' => 501, 'post_type' => 'post', 'reason' => 'lane', 'created_at' => now(), 'updated_at' => now()], array_flip($db->getSchemaBuilder()->getColumnListing('wordpress_sync_exclusions')));
        $db->table('wordpress_sync_exclusions')->insert($row);
        app(\Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry::class)->flush();
        app()->forgetScopedInstances();
        $this->assertSame('publish_gate_excluded', $this->send($article, $user)['error_code'] ?? null, json_encode([$row, app(\Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry::class)->excludedWpPostIds((int) $article->site_id), $db->table('wordpress_sync_exclusions')->get()]));
        $this->assertSame([], $this->writes);
    }

    public function test_only_a_planner_or_manager_in_person_confirms(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $gate = app(PublishingGate::class);
        $this->assertSame('actor_not_allowed', $gate->click($article, $user, 'native_manager.quick_fix_link')['gate']);
        $staff = (int) DB::connection('mysql')->table('users')->insertGetId(['name' => 'CM', 'email' => uniqid('cm').'@example.test', 'password' => 'x', 'role' => 'staff', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($staff = User::query()->findOrFail($staff));
        $this->assertSame('actor_not_allowed', $gate->click($article, $staff, 'article_editor')['gate']);
        $this->assertSame(0, SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->count());
    }

    public function test_approve_and_send_is_two_records_from_one_click(): void
    {
        [$article, $user] = $this->article();
        $this->assertSame(['ready' => false, 'can_approve_and_send' => true], array_intersect_key(app(PublishingGate::class)->look($article), ['ready' => 1, 'can_approve_and_send' => 1]));
        $this->assertNull(app(PublishingGate::class)->click($article, $user, 'article_editor', approve: true));
        $this->assertSame('valid', $this->approval($article));
        $this->assertTrue($this->send($article, $user, 'update')['success']);
    }

    public function test_not_knowing_means_no_in_block_and_changes_nothing_in_record(): void
    {
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->confirm($article, $user);
        Config::set('seo-content-ai.article_releases.record', false);
        $off = $this->send($article, $user);
        $this->assertSame('publish_gate_gate_unavailable', $off['error_code'] ?? json_encode($off));
        $this->assertSame([], $this->writes);
        Config::set('seo-content-ai.publishing_gate.mode', 'record');
        $this->assertTrue($this->send($article, $user, 'update')['success']);
        $this->assertNotSame([], $this->writes);
    }

    public function test_record_mode_refuses_nothing_and_writes_down_what_it_would_have_refused(): void
    {
        [$article, $user] = $this->article();
        Config::set('seo-content-ai.publishing_gate.mode', 'record');
        $this->assertNull($this->confirm($article, $user));
        $this->assertTrue($this->send($article, $user, 'update')['success']);
        $this->assertNotSame([], $this->writes);
        $this->assertContains('not_approved', $this->reasons($article));
        $this->assertSame(['record'], DB::connection(self::SEO)->table('seo_publish_gate_decisions')->where('article_id', $article->id)->distinct()->pluck('mode')->all());
    }

    public function test_one_website_can_block_while_the_others_only_record(): void
    {
        [$here, $user] = $this->article();
        Config::set('seo-content-ai.publishing_gate', ['mode' => 'record', 'block_sites' => '999999, '.$here->site_id]);
        $this->assertSame('publish_gate_not_approved', $this->send($here, $user, 'update')['error_code']);
        $this->assertSame([], $this->writes);
        [$there, $other] = $this->article();
        $this->assertTrue($this->send($there, $other, 'update')['success']);
    }

    public function test_a_planned_article_that_was_edited_is_not_sent_not_retried_and_its_planner_hears_once(): void
    {
        [$article, $user, $task] = $this->article(0);
        $bus = $this->bus();
        $plan = new ScheduleProjectItemsCommand(projectRef: (int) $task->project_id, itemRefs: [(int) $task->id], scheduledAt: \Illuminate\Support\Carbon::now()->addHour());
        $refused = $bus->dispatch($plan, ActorContext::user((int) $user->id, (int) $article->site_id));
        $this->assertFalse($refused->success);
        $this->assertStringContainsString('chưa được duyệt', $refused->message);
        $this->approve($article, $user);
        $agent = $bus->dispatch($plan, ActorContext::agent((int) $user->id, (int) $article->site_id));
        $this->assertFalse($agent->success, 'an agent plans nothing on a blocking website');
        $ok = $bus->dispatch($plan, ActorContext::user((int) $user->id, (int) $article->site_id));
        $this->assertTrue($ok->success, $ok->message);
        $this->assertNotNull(SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->sole()->scheduled_at);
        $this->assertSame('publish_gate_schedule_not_due', $this->send($article, $user, 'publish')['error_code'], 'not before its time');

        $article->fresh()->update(['title' => 'Đã sửa sau khi hẹn']);
        $this->travel(2)->hours();
        $due = app(PublishDueItemService::class);
        $due->execute((int) $task->id, PublishDueItemService::TRIGGER_SCHEDULER);
        $row = $task->fresh();
        $this->assertSame('failed', (string) $row->publish_queue_status);
        $this->assertNull($row->next_publish_retry_at);
        $this->assertSame([], $this->writes);
        $this->assertSame('approval_expired', SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->sole()->cancel_reason);
        Queue::assertPushed(\Illuminate\Notifications\SendQueuedNotifications::class, 1);
    }

    public function test_publish_now_confirms_and_taking_an_article_off_the_plan_takes_its_confirmation_back(): void
    {
        [$article, $user, $task] = $this->article(0);
        $this->approve($article, $user);
        $bus = $this->bus();
        $me = ActorContext::user((int) $user->id, (int) $article->site_id);
        $bus->dispatch(new ScheduleProjectItemsCommand(projectRef: (int) $task->project_id, itemRefs: [(int) $task->id], scheduledAt: \Illuminate\Support\Carbon::now()->addHour()), $me);
        $bus->dispatch(new UnscheduleProjectItemsCommand(projectRef: (int) $task->project_id, itemRefs: [(int) $task->id]), $me);
        $this->assertSame('unschedule', SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->sole()->cancel_reason);
        $now = $bus->dispatch(new PublishProjectItemsNowCommand(projectRef: (int) $task->project_id, itemRefs: [(int) $task->id]), $me);
        $this->assertTrue($now->success, $now->message);
        $this->assertSame(1, SeoArticlePublishConfirmation::query()->open()->where('article_id', $article->id)->whereNull('scheduled_at')->count());
    }

    public function test_a_dry_run_writes_nothing_anywhere(): void
    {
        foreach (['block', 'record', 'off'] as $mode) {
            Config::set('seo-content-ai.publishing_gate.mode', $mode);
            [$article, , $task] = $this->article();
            $media = $this->image($article);
            $article->update(['body' => self::BODY.'<p><img src="'.$media->url.'" data-seo-media-id="'.$media->id.'" alt="Ảnh"></p>']);
            $before = [$article->fresh()->getAttributes(), $media->fresh()->getAttributes(), DB::connection(self::SEO)->table('seo_article_releases')->count(), DB::connection(self::SEO)->table('seo_publish_gate_decisions')->count()];
            $result = app(PublishingQueueRemoteReconcileService::class)->resyncContent((int) $task->id, true);
            $this->assertTrue($result['ok'], (string) $result['message']);
            $this->assertSame($before, [$article->fresh()->getAttributes(), $media->fresh()->getAttributes(), DB::connection(self::SEO)->table('seo_article_releases')->count(), DB::connection(self::SEO)->table('seo_publish_gate_decisions')->count()], $mode);
        }
        $this->assertSame([], $this->writes);

        $gate = app(PublishingGate::class);
        try {
            $gate->withoutWriting(fn () => app(WordPressGateway::class)->write('media.import', Site::query()->findOrFail((int) $article->site_id), 'https://x.test/wp-json/omi-seo-ai/v1/attachments/import', 't', 5));
            $this->fail('A write got through a dry run.');
        } catch (\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException $e) {
            $this->assertSame('dry_run', $e->reason);
        }
        $this->assertSame([], $this->writes);
    }

    public function test_library_work_goes_on_except_on_images_of_approved_articles(): void
    {
        [$article, $user] = $this->article();
        $media = $this->image($article, 77);
        $article->update(['body' => self::BODY.'<p><img src="'.$media->url.'" data-seo-media-id="'.$media->id.'" alt="Ảnh"></p>']);
        $this->approve($article, $user);
        $site = Site::query()->findOrFail((int) $article->site_id);
        $write = fn (int $id) => app(WordPressGateway::class)->write('media.replace', $site, 'https://'.$site->domain.'/wp-json/omi-seo-ai/v1/attachments/'.$id.'/replace-binary', 't', 5, attachments: [$id => null]);
        $write(12345);
        $this->assertCount(1, $this->writes, 'an image nobody approved is ordinary library work');
        try {
            $write(77);
            $this->fail('The image of an approved article was changed around the gate.');
        } catch (\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException $e) {
            $this->assertSame('image_in_approved_article', $e->reason);
            $this->assertStringContainsString('Túi canvas in logo', $e->getMessage());
        }
        $this->assertCount(1, $this->writes);
        auth()->logout();
        $this->expectException(\Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException::class);
        $write(12345);
    }

    private function automation(): void
    {
        $events = app(\Omnichannel\Addons\Agent\Automation\BusinessHook\Registry\BusinessEventRegistry::class);
        (new \Omnichannel\Addons\Agent\Automation\BusinessHook\Registry\BusinessEventBootstrap)->register($events);
        $this->app->instance($events::class, $events);
        $actions = app(\Omnichannel\Addons\Agent\Automation\BusinessHook\Registry\AutomationActionRegistry::class);
        (new \Omnichannel\Addons\Agent\Automation\BusinessHook\Registry\AutomationActionBootstrap)->register($actions);
        $this->app->instance($actions::class, $actions);
    }

    public function test_the_article_completed_rule_stays_detached_however_often_the_seeder_runs(): void
    {
        $this->automation();
        foreach ([1, 2] as $_) {
            app(AutomationDefaultRulesSeeder::class)->seed();
            $rule = AutomationRule::query()->where('code', 'sync-article-to-wordpress')->withCount('actions')->firstOrFail();
            $this->assertSame([false, 0, null], [(bool) $rule->is_enabled, (int) $rule->actions_count, $rule->published_version_id]);
        }
        $this->assertSame(0, AutomationRule::query()->where('event_name', BusinessEventName::ArticleCompleted->value)->where('is_enabled', true)->count());
        $this->assertTrue((bool) AutomationRule::query()->where('code', 'dispatch-publish-request')->value('is_enabled'));
    }

    /** As production had it until 2026-12-29: the sample rule, off, its draft and its published version both sending the article. */
    public function test_the_sample_graph_loses_its_sync_step_from_the_draft_and_from_the_published_version(): void
    {
        $this->automation();
        AutomationRule::query()->where('code', 'article-complete-pipeline-graph')->delete();
        $rule = AutomationRule::query()->create(['code' => 'article-complete-pipeline-graph', 'name' => 'sample', 'classification' => 'sample', 'event_name' => 'article.completed', 'is_enabled' => false, 'priority' => 150, 'stop_on_failure' => true, 'run_mode' => 'queued', 'workflow_mode' => 'graph', 'trigger_type' => 'event', 'version' => 1]);
        $nodes = [['node_key' => 'trigger', 'node_type' => 'trigger'], ['node_key' => 'wp_sync', 'node_type' => 'action', 'action_code' => 'wordpress.article.sync'], ['node_key' => 'end', 'node_type' => 'end']];
        $versions = app(AutomationVersionService::class);
        $versions->saveDraft($rule, $nodes, [['from_node_key' => 'trigger', 'to_node_key' => 'wp_sync', 'branch' => 'always'], ['from_node_key' => 'wp_sync', 'to_node_key' => 'end', 'branch' => 'success']]);
        $old = $rule->fresh()->draft_version_id;
        foreach ($nodes as $node) {
            AutomationRuleVersionNode::query()->create($node + ['automation_rule_version_id' => $old, 'is_enabled' => true]);
        }
        $rule->forceFill(['published_version_id' => $old])->save();
        $this->assertTrue($versions->sendsCompletedArticles($rule->fresh()));

        foreach ([1, 2] as $_) {
            app(AutomationDefaultRulesSeeder::class)->seed();
            $now = $rule->fresh();
            $this->assertSame([false, null, false], [(bool) $now->is_enabled, $now->published_version_id, $versions->sendsCompletedArticles($now)]);
            $this->assertGreaterThan(3, $now->nodes()->count());
        }
        $this->assertSame([], $versions->validateDraft($now)['errors']);
        // Publishing it again publishes the harmless graph.
        $new = $versions->publish($now);
        $this->assertNotContains('wordpress.article.sync', $new->nodes->pluck('action_code')->all());
    }

    public function test_a_fresh_seed_holds_no_sync_step_for_finished_articles_and_keeps_the_publish_request(): void
    {
        $this->automation();
        AutomationRule::query()->get()->each(static fn (AutomationRule $r) => $r->delete());
        app(AutomationDefaultRulesSeeder::class)->seed();
        $completed = AutomationRule::query()->where('event_name', 'article.completed')->get();
        $this->assertCount(2, $completed);
        foreach ($completed as $rule) {
            $this->assertFalse(app(AutomationVersionService::class)->sendsCompletedArticles($rule));
            $this->assertFalse(AutomationRuleVersionNode::query()->where('automation_rule_version_id', (int) $rule->published_version_id)->where('action_code', 'wordpress.article.sync')->exists());
        }
        $request = AutomationRule::query()->where('code', 'dispatch-publish-request')->firstOrFail();
        $this->assertTrue((bool) $request->is_enabled);
        $this->assertSame(['wordpress.article.sync'], $request->actions()->pluck('action_code')->all());
        $this->assertTrue(AutomationRuleVersionNode::query()->where('automation_rule_version_id', $request->published_version_id)->where('action_code', 'wordpress.article.sync')->exists());
    }

    /** Someone makes such a rule by hand. The article is approved and confirmed, so the gate alone would let it out. */
    public function test_a_finished_article_is_never_sent_by_any_rule_while_a_publish_request_still_is(): void
    {
        $this->automation();
        [$article, $user] = $this->article();
        $this->approve($article, $user);
        $this->assertNull($this->confirm($article, $user));
        AutomationRule::query()->update(['is_enabled' => false]);
        $rule = AutomationRule::query()->create(['code' => 'lane-hand-made', 'name' => 'x', 'classification' => 'business', 'event_name' => 'article.completed', 'is_enabled' => true, 'priority' => 1, 'stop_on_failure' => true, 'run_mode' => 'sync', 'workflow_mode' => 'linear', 'trigger_type' => 'event', 'version' => 1]);
        $rule->actions()->create(['action_code' => 'wordpress.article.sync', 'position' => 0, 'is_enabled' => true, 'input_mapping' => ['article_id' => '{{ payload.article_id }}'], 'settings' => ['mode' => 'publish']]);
        $versions = app(AutomationVersionService::class);
        try {
            $versions->publish($rule);
            $this->fail('A rule that sends finished articles was published.');
        } catch (AutomationException $e) {
            $this->assertStringContainsString(AutomationVersionService::COMPLETED_SENDS, $e->getMessage());
        }
        $run = function (string $event) use ($rule, $article): AutomationExecution {
            // The rule as it could still be found: enabled, with a version, whatever way it got there.
            $version = DB::connection('mysql')->table('automation_rule_versions')->insertGetId(['automation_rule_id' => $rule->id, 'version' => random_int(10, 99999), 'status' => 'published', 'workflow_mode' => 'linear', 'trigger_type' => 'event', 'event_name' => $event, 'created_at' => now(), 'updated_at' => now()]);
            $rule->forceFill(['event_name' => $event, 'is_enabled' => true, 'published_version_id' => $version])->save();
            $sent = app(BusinessEventDispatcher::class)->dispatch($event, $article->fresh(), ['article_id' => (int) $article->id, 'site_id' => (int) $article->site_id], ['origin' => 'lane']);
            $this->assertContains($rule->id, app(AutomationRuleMatcher::class)->match($sent)->modelKeys());
            // The dispatcher does these two after the commit, and the lane never commits.
            $runs = app(AutomationExecutionService::class);

            return $runs->run((int) $runs->createPendingExecution($sent, $rule->fresh())->id);
        };
        $this->assertSame(AutomationVersionService::COMPLETED_SENDS, $run('article.completed')->error_message);
        $this->assertSame([], $this->writes);
        $this->assertNull(SeoArticlePublishConfirmation::query()->where('article_id', $article->id)->value('used_at'));

        // After a send the action reloads the connection from the machine's own settings: away from the lane's database. It allows this to fail.
        $this->app->bind(SeoDatabaseConnectionService::class, static fn () => throw new \RuntimeException('Lane: the connection stays.'));
        $done = $run('article.publish_requested');
        $this->assertSame((string) getenv(getenv('PG_LANE') === '1' ? 'PG_LANE_SEO_DB' : 'MYSQL_LANE_SEO_DB'), DB::connection(self::SEO)->getDatabaseName());
        $this->assertSame('completed', $done->status, (string) $done->error_message);
        $this->assertCount(1, $this->writes);
    }

    /** One bad rule must not keep the seeder from repairing the others. */
    public function test_the_seeder_switches_off_an_enabled_rule_that_sends_finished_articles(): void
    {
        $this->automation();
        $rule = AutomationRule::query()->create(['code' => 'lane-hand-made', 'name' => 'x', 'classification' => 'business', 'event_name' => 'article.completed', 'is_enabled' => true, 'priority' => 1, 'stop_on_failure' => true, 'run_mode' => 'queued', 'workflow_mode' => 'linear', 'trigger_type' => 'event', 'version' => 1]);
        $rule->actions()->create(['action_code' => 'wordpress.article.sync', 'position' => 0, 'is_enabled' => true]);
        app(AutomationDefaultRulesSeeder::class)->seed();
        $this->assertSame([false, null], [(bool) $rule->fresh()->is_enabled, $rule->fresh()->published_version_id]);
    }

    public function test_sending_a_product_makes_no_reviews(): void
    {
        [$article, $user] = $this->article(501, self::BODY, 'product');
        $this->approve($article, $user);
        $this->confirm($article, $user);
        app(\Omnichannel\Addons\WordPress\Services\ArticleWordPressBusinessSequence::class)->runCreate($article->fresh());
        $this->assertSame(0, ArticleProductReview::query()->where('article_id', $article->id)->count());
    }
}
