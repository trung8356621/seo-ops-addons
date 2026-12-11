<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Tests\Feature;

use App\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectIdempotencyStore;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueService;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectPublishingQueueListIndex;
use Omnichannel\Addons\ContentProjects\Support\SeoQueueContext;
use Omnichannel\Addons\Publishing\Application\Publishing\PublishFailureClassifier;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingDueItemSelector;
use Omnichannel\Addons\Publishing\Services\Publishing\PublishingProcessingMarkerClearer;
use Omnichannel\Addons\Publishing\Support\PublishingQueue\PublishIdempotencyScope;
use Omnichannel\Addons\WordPress\Services\SideEffect\ManualWordPressContext;
use Omnichannel\Addons\WordPress\Services\WordPressArticleSyncService;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\TestDatabaseGuard;
use Tests\TestCase;

/**
 * Publishing Queue auto recovery on real PostgreSQL (schema from database/pg-baseline).
 * Runs only inside the throwaway PG lane (docker/lab/scripts/pg-lane.sh, PG_LANE=1);
 * every test runs in a rolled-back transaction and WordPress is faked with Http::fake —
 * no real site, database or storage is touched.
 */
#[Group('pgsql')]
final class PublishingQueuePostgresLaneTest extends TestCase
{
    private const SEO = 'omi_seo_ai';

    protected function setUp(): void
    {
        if (getenv('PG_LANE') !== '1') {
            $this->markTestSkipped('PostgreSQL lane disabled (set PG_LANE=1 inside the lane container).');
        }
        parent::setUp();

        $base = [
            'driver' => 'pgsql',
            'host' => (string) getenv('PG_LANE_HOST'),
            'port' => (int) (getenv('PG_LANE_PORT') ?: 5432),
            'username' => (string) getenv('PG_LANE_USER'),
            'password' => (string) getenv('PG_LANE_PASSWORD'),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'disable',
        ];
        Config::set('database.connections.mysql', $base + ['database' => (string) getenv('PG_LANE_CORE_DB')]);
        Config::set('database.connections.'.self::SEO, $base + ['database' => (string) getenv('PG_LANE_SEO_DB')]);
        Config::set('database.core_connection', 'mysql');
        DB::purge('mysql');
        DB::purge(self::SEO);
        TestDatabaseGuard::make()->assertConfiguredConnectionsAreTestSafe(['mysql', self::SEO]);

        DB::connection('mysql')->beginTransaction();
        DB::connection(self::SEO)->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('PG_LANE') === '1') {
            DB::connection(self::SEO)->rollBack();
            DB::connection('mysql')->rollBack();
        }
        parent::tearDown();
    }

    // --- fixtures ------------------------------------------------------------------------

    private function site(string $domain): int
    {
        $userId = (int) DB::connection('mysql')->table('users')->insertGetId([
            'name' => 'pq lane',
            'email' => 'pq-lane-'.uniqid().'@example.test',
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $siteId = (int) DB::connection('mysql')->table('sites')->insertGetId([
            'user_id' => $userId,
            'domain' => $domain,
            'ssl' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('mysql')->table('site_meta')->insert([
            'site_id' => $siteId,
            'meta_key' => 'seo_migration_token',
            'meta_value' => 'lane-fake-write-token',
        ]);

        return $siteId;
    }

    private function project(int $siteId, array $attrs = []): int
    {
        return (int) DB::connection(self::SEO)->table('seo_projects')->insertGetId(array_merge([
            'name' => 'pq lane project',
            'month' => now()->startOfMonth()->toDateString(),
            'site_id' => $siteId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));
    }

    private function article(int $siteId, string $title = 'Máy hộp phát quà tặng giá tốt'): int
    {
        return (int) DB::connection(self::SEO)->table('articles')->insertGetId([
            'site_id' => $siteId,
            'title' => $title,
            'body' => '<p>'.str_repeat('Nội dung bài viết dài. ', 400).'</p>',
            'status' => 'published',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function task(int $projectId, int $siteId, int $articleId, array $attrs = []): SeoProjectTask
    {
        $id = (int) DB::connection(self::SEO)->table('seo_project_tasks')->insertGetId(array_merge([
            'project_id' => $projectId,
            'site_id' => $siteId,
            'article_id' => $articleId,
            'type' => 'create',
            'status' => 'completed',
            'source_content' => 'pq lane',
            'target_date' => now()->toDateString(),
            'publish_queue_status' => 'processing',
            'publishing_queued_at' => now()->subDay(),
            'scheduled_publish_at' => now()->subDay(),
            'publish_attempt_token' => 'TOKEN-CURRENT',
            'publish_operation_key' => 'content-project-item:'.$articleId.':article:'.$articleId.':publish:lane',
            'publisher_started_at' => now()->subMinute(),
            'publish_lease_expires_at' => now()->addMinutes(4),
            'publish_attempt_count' => 1,
            'dispatch_count' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attrs));

        return SeoProjectTask::query()->findOrFail($id);
    }

    private function queue(): ContentProjectPublishingQueueService
    {
        return app(ContentProjectPublishingQueueService::class);
    }

    private function row(int $id): object
    {
        return DB::connection(self::SEO)->table('seo_project_tasks')->where('id', $id)->first();
    }

    // --- auto retry ----------------------------------------------------------------------

    public function test_transient_failure_after_four_attempts_keeps_retrying_and_is_picked_up_again(): void
    {
        $siteId = $this->site('pq-lane-a.test');
        $projectId = $this->project($siteId);
        $task = $this->task($projectId, $siteId, $this->article($siteId), ['publish_attempt_count' => 6]);

        // Worker reports WordPress 502 on attempt 6 → retrying, +120 min (lockForUpdate on PG).
        self::assertSame('retry_wait', $this->queue()->recordPublisherFailure((int) $task->id, 'WORDPRESS_SYNC_FAILED', 'WordPress trả lỗi HTTP 502 — Bad Gateway', 'TOKEN-CURRENT'));
        $row = $this->row((int) $task->id);
        self::assertSame('retrying', $row->publish_queue_status);
        self::assertSame(502, (int) $row->last_publish_http_status);
        self::assertEqualsWithDelta(120, now()->diffInMinutes($row->next_publish_retry_at), 1);

        // Scheduler restart: the due retry is found from the DB alone…
        DB::connection(self::SEO)->table('seo_project_tasks')->where('id', $task->id)->update(['next_publish_retry_at' => now()->subMinute()]);
        $due = (new PublishingDueItemSelector)->dueTasks();
        self::assertContains((int) $task->id, $due->pluck('id')->map(static fn ($v): int => (int) $v)->all());

        // …and claimed although attempts > 4 (the old cap returned ATTEMPTS_EXHAUSTED here).
        $claim = $this->queue()->claimForDispatch(SeoProjectTask::query()->findOrFail($task->id));
        self::assertTrue($claim->isClaimed(), $claim->code.' '.$claim->message);
    }

    public function test_classification_by_cause_on_postgres(): void
    {
        $siteId = $this->site('pq-lane-b.test');
        $projectId = $this->project($siteId);

        $bodyLost = $this->task($projectId, $siteId, $this->article($siteId));
        self::assertSame('retry_wait', $this->queue()->recordPublisherFailure((int) $bodyLost->id, 'WORDPRESS_SYNC_FAILED', 'WordPress trả lỗi HTTP 422 — Post title is required.', 'TOKEN-CURRENT'));
        self::assertSame(PublishFailureClassifier::CODE_REQUEST_BODY_LOST, $this->row((int) $bodyLost->id)->last_publish_error_code);

        $forbidden = $this->task($projectId, $siteId, $this->article($siteId));
        self::assertSame('failed', $this->queue()->recordPublisherFailure((int) $forbidden->id, 'WORDPRESS_SYNC_FAILED', 'WordPress trả lỗi HTTP 403 — forbidden', 'TOKEN-CURRENT'));

        $archivedProject = $this->project($siteId, ['archived_at' => now()]);
        $archived = $this->task($archivedProject, $siteId, $this->article($siteId));
        self::assertSame('failed', $this->queue()->recordPublisherFailure((int) $archived->id, 'WORDPRESS_SYNC_FAILED', 'WordPress trả lỗi HTTP 503', 'TOKEN-CURRENT'));
        self::assertSame('PUBLISH_NOT_ELIGIBLE', $this->row((int) $archived->id)->last_publish_error_code);
    }

    // --- idempotency ---------------------------------------------------------------------

    public function test_canonical_tenant_release_touches_only_this_operation(): void
    {
        $itemSite = $this->site('pq-lane-item.test');
        $projectSite = $this->site('pq-lane-project.test');
        $projectId = $this->project($projectSite);
        $task = $this->task($projectId, $itemSite, $this->article($itemSite), ['publish_queue_status' => 'retrying']);
        $other = $this->task($projectId, $itemSite, $this->article($itemSite), ['publish_queue_status' => 'retrying']);

        // Acquire and release meet: handler and bus actor use the item site.
        self::assertSame('site:'.$itemSite.':queue', PublishIdempotencyScope::handlerTenant($task));
        self::assertSame('site:'.$itemSite.':actor:queue', PublishIdempotencyScope::actorTenant($task));
        self::assertSame('site:'.$projectSite.':queue', PublishIdempotencyScope::legacyHandlerTenant($task));

        $action = 'content_project.process_scheduled_publish';
        $op = (string) $task->publish_operation_key;
        $otherOp = (string) $other->publish_operation_key;
        $insert = static function (string $tenant, string $key, string $act) {
            DB::connection(self::SEO)->table('seo_content_project_idempotency_keys')->insert([
                'tenant_key' => $tenant,
                'action' => $act,
                'idempotency_key' => $key,
                'status' => 'succeeded',
                'expires_at' => now()->addDay(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        };
        $insert('site:'.$itemSite.':queue', $op.':attempt:1', $action);            // canonical
        $insert('site:'.$projectSite.':queue', $op.':attempt:2', $action);         // legacy row (pre-fix)
        $insert('site:'.$itemSite.':queue', $otherOp.':attempt:1', $action);       // other item
        $insert('site:'.$projectSite.':queue', $otherOp.':attempt:1', $action);    // other item, legacy tenant
        $insert('site:'.$itemSite.':queue', $op.':attempt:1', 'content_project.other_action'); // other action
        // "_" must not act as a LIKE wildcard: a key that differs only where the op key has "_".
        $underscoreOp = 'content-project-item:9:article:9:publish_x';
        $insert('site:'.$itemSite.':queue', 'content-project-item:9:article:9:publishXx:attempt:1', $action);

        app(PublishingProcessingMarkerClearer::class)->applySideEffects($task, 'idempotency_release');
        app(ContentProjectIdempotencyStore::class)->releasePublishOperation('site:'.$itemSite.':queue', $action, $underscoreOp);

        $left = DB::connection(self::SEO)->table('seo_content_project_idempotency_keys')
            ->orderBy('id')->get(['tenant_key', 'action', 'idempotency_key'])
            ->map(static fn ($r): string => $r->tenant_key.'|'.$r->action.'|'.$r->idempotency_key)->all();

        self::assertNotContains('site:'.$itemSite.':queue|'.$action.'|'.$op.':attempt:1', $left);
        self::assertNotContains('site:'.$projectSite.':queue|'.$action.'|'.$op.':attempt:2', $left);
        self::assertContains('site:'.$itemSite.':queue|'.$action.'|'.$otherOp.':attempt:1', $left);
        self::assertContains('site:'.$projectSite.':queue|'.$action.'|'.$otherOp.':attempt:1', $left);
        self::assertContains('site:'.$itemSite.':queue|content_project.other_action|'.$op.':attempt:1', $left);
        self::assertContains('site:'.$itemSite.':queue|'.$action.'|content-project-item:9:article:9:publishXx:attempt:1', $left);
    }

    // --- WordPress created the post, the response was lost ----------------------------------

    public function test_wordpress_created_post_but_response_lost_is_recovered_without_duplicate(): void
    {
        $siteId = $this->site('pq-lane-wp.test');
        $projectId = $this->project($siteId);
        $articleId = $this->article($siteId);
        $task = $this->task($projectId, $siteId, $articleId);

        // Stateful fake WordPress bridge: POST /posts stores the post (Operation_Store-like, keyed by
        // operation_id) and then drops the connection on the first call; find-by-article serves
        // the stored post.
        // The lab egress fence stays on; only this reserved .test host is allowed, and Http::fake
        // answers every request, so nothing leaves the container.
        Config::set('seo-ops-lab.egress.allow_hosts', array_merge((array) config('seo-ops-lab.egress.allow_hosts', []), ['pq-lane-wp.test']));
        $posts = [];
        $createCalls = 0;
        Http::fake(function (Request $request) use (&$posts, &$createCalls) {
            $url = $request->url();
            if ($request->method() === 'POST' && str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/omi-seo-ai/v1/posts')) {
                $createCalls++;
                $op = (string) ($request->data()['operation_id'] ?? '');
                if (! isset($posts[$op])) {
                    $posts[$op] = ['wp_post_id' => 7001, 'article_id' => (int) ($request->data()['teamvia_article_id'] ?? 0)];
                }
                if ($createCalls === 1) {
                    throw new ConnectionException('cURL error 28: Operation timed out after 60001 milliseconds');
                }

                return Http::response(['success' => true, 'replayed' => true, 'wp_post_id' => $posts[$op]['wp_post_id']], 200);
            }
            if ($request->method() === 'GET' && str_contains($url, '/omi-seo-ai/v1/posts/find-by-article')) {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
                foreach ($posts as $op => $post) {
                    if ($op === ($q['sync_key'] ?? '') || $post['article_id'] === (int) ($q['article_id'] ?? 0)) {
                        return Http::response(['found' => true, 'wp_post_id' => $post['wp_post_id'], 'permalink' => 'https://pq-lane-wp.test/p-7001/', 'slug' => 'p-7001'], 200);
                    }
                }

                return Http::response(['found' => false], 200);
            }

            return Http::response(['success' => false, 'message' => 'unexpected '.$request->method().' '.$url], 500);
        });

        $sync = app(WordPressArticleSyncService::class);
        $ctx = new ManualWordPressContext(1, 'pq-lane-req', $articleId, $siteId, 'pq lane recovery test', 'pq-lane-corr');

        // Attempt 1: WordPress creates the post, the client sees a timeout.
        $first = SeoQueueContext::runWpSyncFromQueue(fn () => $sync->createForArticle(SeoArticle::query()->findOrFail($articleId), $ctx));
        self::assertFalse($first['success']);
        self::assertSame(1, $createCalls, 'first attempt result: '.json_encode($first, JSON_UNESCAPED_UNICODE));
        self::assertCount(1, $posts);

        // The worker writes the failure back: transient → automatic retry, not the user's job.
        self::assertSame('retry_wait', $this->queue()->recordPublisherFailure((int) $task->id, 'WORDPRESS_SYNC_EXCEPTION', (string) $first['message'], 'TOKEN-CURRENT'));

        // Attempt 2 (the automatic retry): the post is found and linked — no second create.
        $second = SeoQueueContext::runWpSyncFromQueue(fn () => $sync->createForArticle(SeoArticle::query()->findOrFail($articleId), $ctx));
        self::assertTrue($second['success'], (string) ($second['message'] ?? ''));
        self::assertSame(7001, (int) $second['wp_post_id']);
        self::assertSame(1, $createCalls, 'recovery must not create a second WordPress post');
        self::assertCount(1, $posts);
        self::assertSame(7001, (int) (SeoArticle::query()->findOrFail($articleId)->wordpressLink?->wp_post_id ?? 0));
    }

    // --- Content Project columns ---------------------------------------------------------

    public function test_published_and_queue_counts_on_postgres(): void
    {
        $siteId = $this->site('pq-lane-count.test');
        $partial = $this->project($siteId);
        $full = $this->project($siteId);

        $this->task($partial, $siteId, $this->article($siteId), ['publish_queue_status' => 'published', 'publish_published_at' => now()]);
        $this->task($partial, $siteId, $this->article($siteId), ['publish_queue_status' => 'retrying']);
        $this->task($partial, $siteId, $this->article($siteId), ['publish_queue_status' => 'waiting']);
        // (One article on two items cannot happen on PostgreSQL: seo_project_tasks_article_id_unique.)
        $this->task($full, $siteId, $this->article($siteId), ['publish_queue_status' => 'published', 'publish_published_at' => now()]);
        $this->task($full, $siteId, $this->article($siteId), ['publish_queue_status' => 'published', 'publish_published_at' => now()]);

        $split = ContentProjectPublishingQueueListIndex::splitCountsByProject([$partial, $full]);

        self::assertSame(['queue' => 2, 'published' => 1], ['queue' => (int) ($split[$partial]['queue'] ?? -1), 'published' => (int) ($split[$partial]['published'] ?? -1)]);
        self::assertSame(['queue' => 0, 'published' => 2], ['queue' => (int) ($split[$full]['queue'] ?? 0), 'published' => (int) ($split[$full]['published'] ?? -1)]);
    }

    private function link(int $articleId, int $siteId, int $wpPostId, ?string $observed): void
    {
        DB::connection(self::SEO)->table('wordpress_article_links')->insert([
            'article_id' => $articleId,
            'site_id' => $siteId,
            'wp_post_id' => $wpPostId,
            'observed_post_status' => $observed,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_published_column_counts_direct_and_queue_publishes_once_on_postgres(): void
    {
        $siteId = $this->site('pq-lane-mixed.test');
        DB::connection('mysql')->table('site_meta')->insert([
            'site_id' => $siteId,
            'meta_key' => 'seo_read_token',
            'meta_value' => 'lane-fake-read-token',
        ]);
        $projectId = $this->project($siteId);
        $working = ['publishing_queued_at' => null, 'publish_queue_status' => 'published', 'publisher_started_at' => null, 'publish_lease_expires_at' => null];

        // Published through the Publishing Queue (stamp while queued, no observed status yet).
        $this->task($projectId, $siteId, $viaQueue = $this->article($siteId), ['publish_queue_status' => 'published', 'publish_published_at' => now()]);
        // Published directly / rewrite updated in place: never queued, observed live on WordPress.
        $directTask = $this->task($projectId, $siteId, $direct = $this->article($siteId), $working);
        $this->link($direct, $siteId, 8101, 'publish');
        // Legacy leftover status with a WordPress link but no evidence: not published (yet).
        $legacy = $this->task($projectId, $siteId, $legacyArticle = $this->article($siteId), $working);
        $this->link($legacyArticle, $siteId, 8102, null);
        // Observed as draft on WordPress: not published.
        $draftTask = $this->task($projectId, $siteId, $draft = $this->article($siteId), $working);
        $this->link($draft, $siteId, 8103, 'draft');
        // Still in the queue lifecycle.
        $this->task($projectId, $siteId, $this->article($siteId), ['publish_queue_status' => 'retrying']);

        $split = ContentProjectPublishingQueueListIndex::splitCountsByProject([$projectId])[$projectId];
        self::assertSame(['queue' => 1, 'published' => 2], $split);
        self::assertSame([$direct => true], ContentProjectPublishingQueueListIndex::observedPublishedArticleIds([$viaQueue, $direct, $legacyArticle, $draft]));

        // A confirmed publish records the observed WordPress status (read-only observe call),
        // so the article keeps counting after it leaves the queue — Publishing Queue data untouched.
        Config::set('seo-ops-lab.egress.allow_hosts', array_merge((array) config('seo-ops-lab.egress.allow_hosts', []), ['pq-lane-mixed.test']));
        Config::set('seo-ops.publishing.observe_after_publish', true);
        $observeCalls = 0;
        Http::fake(function (Request $request) use (&$observeCalls) {
            if ($request->method() === 'GET' && preg_match('#/omi-seo-ai/v1/posts/(\d+)/observe$#', (string) parse_url($request->url(), PHP_URL_PATH), $m) === 1) {
                $observeCalls++;

                return match ((int) $m[1]) {
                    // WordPress down for this post: the latest evidence must be kept.
                    8103 => Http::response(['message' => 'upstream error'], 502),
                    // Post not found right after publish: never record "missing" from this probe.
                    8101 => Http::response(['found' => false], 404),
                    default => Http::response(['found' => true, 'post' => ['wp_post_id' => (int) $m[1], 'status' => 'publish', 'permalink' => 'https://pq-lane-mixed.test/p-'.$m[1].'/']], 200),
                };
            }

            return Http::response(['success' => false, 'message' => 'unexpected '.$request->method().' '.$request->url()], 500);
        });
        // The lane wraps each test in a transaction; this manager runs after-commit work right away.
        DB::connection(self::SEO)->setTransactionManager(new \Illuminate\Foundation\Testing\DatabaseTransactionsManager([self::SEO]));
        $queueBefore = (array) $this->row((int) $legacy->id);

        $this->queue()->markPublished($legacy);

        self::assertSame(1, $observeCalls);
        self::assertSame('publish', DB::connection(self::SEO)->table('wordpress_article_links')->where('article_id', $legacyArticle)->value('observed_post_status'));
        self::assertNull($this->row((int) $legacy->id)->publishing_queued_at, 'never handed to the queue by statistics');
        self::assertSame($queueBefore['publish_attempt_count'], $this->row((int) $legacy->id)->publish_attempt_count);
        self::assertSame(['queue' => 1, 'published' => 3], ContentProjectPublishingQueueListIndex::splitCountsByProject([$projectId])[$projectId]);

        // Observe failures never fail the publish and keep the latest evidence.
        $this->queue()->markPublished($draftTask);
        $this->queue()->markPublished($directTask);
        self::assertSame(3, $observeCalls);
        self::assertSame('draft', DB::connection(self::SEO)->table('wordpress_article_links')->where('article_id', $draft)->value('observed_post_status'));
        self::assertSame('publish', DB::connection(self::SEO)->table('wordpress_article_links')->where('article_id', $direct)->value('observed_post_status'));
        self::assertSame(8101, (int) DB::connection(self::SEO)->table('wordpress_article_links')->where('article_id', $direct)->value('wp_post_id'));
        self::assertSame('published', $this->row((int) $draftTask->id)->publish_queue_status);
        self::assertSame(['queue' => 1, 'published' => 3], ContentProjectPublishingQueueListIndex::splitCountsByProject([$projectId])[$projectId]);
    }
}
