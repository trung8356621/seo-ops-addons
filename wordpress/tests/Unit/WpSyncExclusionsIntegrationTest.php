<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Tests\Unit;

use App\Models\Site;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ArticleRewriteEligibility;
use Omnichannel\Addons\SiteSync\Services\Orchestration\RunSiteSyncV3Orchestrator;
use Omnichannel\Addons\SiteSync\Services\V3\SiteSyncV3BulkImporter;
use Omnichannel\Addons\WordPress\Extension\WordPressPublisher;
use Omnichannel\Addons\WordPress\Http\Controllers\Api\SeoWpBridgeController;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService;
use Omnichannel\Addons\WordPress\Services\SyncDomainContentService;
use Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionReconciler;
use Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRegistry;
use Omnichannel\Addons\WordPress\Services\SyncExclusion\WordPressSyncExclusionRetentionPolicy;
use Omnichannel\Addons\WordPress\Services\WordPressInternalLinkTargetPolicy;
use Omnichannel\Addons\WordPress\Services\WordPressSyncExcludedException;
use Omnichannel\Addons\WordPress\Services\WordPressWriteReadinessGuard;
use ReflectionClass;
use Tests\TestCase;

/**
 * WP Sync Exclusions regression (sqlite): reconcile (soft-delete / preserve / restore),
 * idempotent retry, re-import without duplicates, and every gate (intake, outbound write,
 * Rewrite, SEO Audit, internal links, V3 stale sweep).
 */
final class WpSyncExclusionsIntegrationTest extends TestCase
{
    private const SITE_ID = 6;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.omi_seo_ai' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);
        DB::purge('omi_seo_ai');
        $this->createSchema();
        app(WordPressSyncExclusionRegistry::class)->flush();
    }

    // --- Reconcile ---------------------------------------------------------------------------

    public function test_apply_soft_deletes_untouched_copy_and_preserves_modified_ones(): void
    {
        $clean = $this->article(1, 'publish', body: null, wpPostId: 101);
        $edited = $this->article(2, 'publish', body: '<p>local edit</p>', wpPostId: 102);
        $aiContent = $this->article(3, 'publish', body: null, wpPostId: 103, aiAt: now());
        $inProject = $this->article(4, 'publish', body: null, wpPostId: 104);
        $this->task(900, $inProject);
        $scheduled = $this->article(5, 'scheduled', body: null, wpPostId: 105);
        $untouchedOther = $this->article(6, 'publish', body: null, wpPostId: 999);

        $result = $this->apply([101, 102, 103, 104, 105, 106]);

        self::assertTrue($result['success']);
        self::assertSame(6, $result['excluded']);
        self::assertSame(1, $result['soft_deleted_now']);
        self::assertSame(1, $result['outcomes'][WordPressSyncExclusionReconciler::OUTCOME_SOFT_DELETED]);
        self::assertSame(4, $result['outcomes'][WordPressSyncExclusionReconciler::OUTCOME_PRESERVED]);
        self::assertSame(1, $result['outcomes'][WordPressSyncExclusionReconciler::OUTCOME_NOT_IMPORTED]);

        self::assertTrue($this->trashed($clean), 'Untouched imported copy is soft-deleted.');
        self::assertSame(1, $this->metaCount($clean, WordPressSyncExclusionRegistry::META_SOFT_DELETED));
        foreach ([$edited, $aiContent, $inProject, $scheduled, $untouchedOther] as $kept) {
            self::assertFalse($this->trashed($kept), "Article {$kept} must be kept.");
        }

        $reasons = [];
        foreach ($result['preserved'] as $row) {
            $reasons[$row['article_id']] = $row['reasons'];
            self::assertNotEmpty($row['reason_labels']);
        }
        self::assertSame([WordPressSyncExclusionRetentionPolicy::REASON_LOCAL_EDITS], $reasons[$edited]);
        self::assertSame([WordPressSyncExclusionRetentionPolicy::REASON_AI_CONTENT], $reasons[$aiContent]);
        self::assertSame([WordPressSyncExclusionRetentionPolicy::REASON_PROJECT_TASK], $reasons[$inProject]);
        self::assertSame([WordPressSyncExclusionRetentionPolicy::REASON_SCHEDULED], $reasons[$scheduled]);

        self::assertSame(6, DB::connection('omi_seo_ai')->table('wordpress_sync_exclusions')->where('site_id', self::SITE_ID)->count());
        self::assertSame(6, (int) DB::connection('omi_seo_ai')->table('wordpress_sync_exclusion_sets')->where('site_id', self::SITE_ID)->value('excluded_count'));
    }

    public function test_copy_with_published_hash_matching_body_is_not_a_local_edit(): void
    {
        $id = $this->article(1, 'publish', body: '<p>same as wp</p>', wpPostId: 101);
        app(ArticleWordPressSyncFlagService::class)->rememberPublishedContentHash(
            SeoArticle::query()->findOrFail($id),
            hash('sha256', '<p>same as wp</p>'),
        );

        $this->apply([101]);

        self::assertTrue($this->trashed($id));
    }

    public function test_editor_revisions_and_ai_history_preserve_the_copy(): void
    {
        $withRevision = $this->article(1, 'publish', body: null, wpPostId: 101);
        $withAiHistory = $this->article(2, 'publish', body: null, wpPostId: 102);
        DB::connection('omi_seo_ai')->table('seo_article_revisions')->insert(['article_id' => $withRevision, 'created_at' => now()]);
        DB::connection('omi_seo_ai')->table('seo_article_ai_history_applies')->insert(['article_id' => $withAiHistory, 'created_at' => now()]);

        $result = $this->apply([101, 102]);

        self::assertFalse($this->trashed($withRevision));
        self::assertFalse($this->trashed($withAiHistory));
        self::assertSame(2, $result['outcomes'][WordPressSyncExclusionReconciler::OUTCOME_PRESERVED]);
    }

    public function test_apply_is_idempotent_for_retries(): void
    {
        $clean = $this->article(1, 'publish', body: null, wpPostId: 101);
        $this->article(2, 'publish', body: '<p>edit</p>', wpPostId: 102);

        $first = $this->apply([101, 102]);
        $second = $this->apply([101, 102]);

        self::assertSame(1, $first['soft_deleted_now']);
        self::assertSame(0, $second['soft_deleted_now'], 'Retry must not soft-delete again.');
        self::assertSame($first['outcomes'], $second['outcomes']);
        self::assertCount(1, $second['preserved']);
        self::assertTrue($this->trashed($clean));
        self::assertSame(2, DB::connection('omi_seo_ai')->table('wordpress_sync_exclusions')->count());
    }

    public function test_preserved_copy_is_soft_deleted_once_its_local_work_is_gone(): void
    {
        $id = $this->article(1, 'publish', body: null, wpPostId: 101);
        $this->task(900, $id);
        $this->apply([101]);
        self::assertFalse($this->trashed($id));

        DB::connection('omi_seo_ai')->table('seo_project_tasks')->where('id', 900)->update(['deleted_at' => now()]);
        $again = $this->apply([101]);

        self::assertTrue($this->trashed($id));
        self::assertSame(1, $again['soft_deleted_now']);
    }

    public function test_removing_exclusion_restores_same_article_and_never_restores_foreign_trash(): void
    {
        $clean = $this->article(1, 'publish', body: null, wpPostId: 101);
        $userTrashed = $this->article(2, 'publish', body: null, wpPostId: 102);
        DB::connection('omi_seo_ai')->table('articles')->where('id', $userTrashed)->update(['deleted_at' => now()]);

        $applied = $this->apply([101, 102]);
        self::assertSame(1, $applied['outcomes'][WordPressSyncExclusionReconciler::OUTCOME_ALREADY_TRASHED]);

        $released = $this->apply([]);

        self::assertSame([101, 102], $released['released_wp_ids']);
        self::assertSame(1, $released['restored']);
        self::assertFalse($this->trashed($clean), 'Exclusion soft-deleted copy is restored with the same id.');
        self::assertTrue($this->trashed($userTrashed), 'A copy trashed for another reason stays trashed.');
        self::assertSame(0, $this->metaCount($clean, WordPressSyncExclusionRegistry::META_SOFT_DELETED));
        self::assertSame(0, DB::connection('omi_seo_ai')->table('wordpress_sync_exclusions')->count());
        self::assertSame(1, DB::connection('omi_seo_ai')->table('articles')->whereIn('id', [$clean])->count());
    }

    public function test_intake_safety_net_restores_released_copy_instead_of_duplicating(): void
    {
        $clean = $this->article(1, 'publish', body: null, wpPostId: 101);
        $this->apply([101]);
        self::assertTrue($this->trashed($clean));

        // Rows dropped without a reconcile (e.g. partial state): intake must still reuse the copy.
        DB::connection('omi_seo_ai')->table('wordpress_sync_exclusions')->delete();
        app(WordPressSyncExclusionRegistry::class)->flush();

        self::assertTrue(app(WordPressSyncExclusionReconciler::class)->restoreReleasedCopy(self::SITE_ID, 101));
        self::assertFalse($this->trashed($clean));
        self::assertSame(1, DB::connection('omi_seo_ai')->table('wordpress_article_links')->where('wp_post_id', 101)->count());
        self::assertSame(1, SeoArticle::query()->where('site_id', self::SITE_ID)->whereWpPostId(101)->count());
    }

    public function test_intake_safety_net_never_restores_while_still_excluded(): void
    {
        $clean = $this->article(1, 'publish', body: null, wpPostId: 101);
        $this->apply([101]);

        self::assertFalse(app(WordPressSyncExclusionReconciler::class)->restoreReleasedCopy(self::SITE_ID, 101));
        self::assertTrue($this->trashed($clean));
    }

    public function test_taxonomy_term_with_same_numeric_id_is_never_touched(): void
    {
        $term = $this->article(1, 'publish', body: null, wpPostId: 101);
        DB::connection('omi_seo_ai')->table('article_meta')->insert([
            'article_id' => $term, 'meta_key' => 'wp_is_term', 'meta_value' => '1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $result = $this->apply([101]);

        self::assertFalse($this->trashed($term));
        self::assertSame(1, $result['outcomes'][WordPressSyncExclusionReconciler::OUTCOME_NOT_IMPORTED]);
        self::assertFalse(app(WordPressSyncExclusionRegistry::class)->isArticleExcluded(SeoArticle::query()->findOrFail($term)));
    }

    // --- Gates -------------------------------------------------------------------------------

    public function test_intake_skips_excluded_post_items_including_lifecycle(): void
    {
        $this->apply([101]);
        $site = new Site();
        $site->id = self::SITE_ID;
        $site->user_id = 1;

        $synced = app(SyncDomainContentService::class)->importItems($site, [
            ['wp_id' => 101, 'type' => 'article', 'status' => 'publish', 'title' => 'Excluded'],
            ['wp_id' => 101, 'type' => 'article', 'action' => 'restore'],
        ]);

        self::assertSame(2, $synced['skipped_sync_excluded']);
        self::assertSame(0, DB::connection('omi_seo_ai')->table('articles')->count(), 'No article created for an excluded post.');
    }

    public function test_rewrite_eligibility_blocks_excluded_post_even_when_published(): void
    {
        $excluded = $this->article(1, 'publish', body: '<p>keep</p>', wpPostId: 101, observed: 'publish');
        $other = $this->article(2, 'publish', body: null, wpPostId: 102, observed: 'publish');
        $this->apply([101]);

        $evaluation = ArticleRewriteEligibility::evaluate(SeoArticle::query()->findOrFail($excluded), true);
        self::assertFalse($evaluation['eligible']);
        self::assertSame(ArticleRewriteEligibility::REASON_WP_SYNC_EXCLUDED, $evaluation['reason']);
        self::assertNotSame('', ArticleRewriteEligibility::message($evaluation));
        self::assertFalse(ArticleRewriteEligibility::verify(SeoArticle::query()->findOrFail($excluded))['eligible']);
        self::assertTrue(ArticleRewriteEligibility::evaluate(SeoArticle::query()->findOrFail($other), true)['eligible']);

        $query = SeoArticle::query()->where('site_id', self::SITE_ID);
        ArticleRewriteEligibility::applyCandidateFilter($query);
        self::assertSame([$other], $query->pluck('id')->map(static fn ($id): int => (int) $id)->all());
    }

    public function test_not_excluded_scope_keeps_terms_and_other_sites(): void
    {
        $excluded = $this->article(1, 'publish', body: '<p>keep</p>', wpPostId: 101);
        $term = $this->article(2, 'publish', body: null, wpPostId: 101);
        DB::connection('omi_seo_ai')->table('article_meta')->insert([
            'article_id' => $term, 'meta_key' => 'wp_is_term', 'meta_value' => '1', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $otherSite = $this->article(3, 'publish', body: null, wpPostId: 101, siteId: 7);
        $this->apply([101]);

        $query = SeoArticle::query();
        WordPressSyncExclusionRegistry::scopeNotExcluded($query);
        $ids = $query->pluck('id')->map(static fn ($id): int => (int) $id)->sort()->values()->all();

        self::assertSame([$term, $otherSite], $ids);
        self::assertNotContains($excluded, $ids);
    }

    public function test_outbound_write_guard_rejects_excluded_post_without_override(): void
    {
        $excluded = $this->article(1, 'publish', body: '<p>edit</p>', wpPostId: 101);
        $this->apply([101]);
        $article = SeoArticle::query()->findOrFail($excluded);
        $guard = app(WordPressWriteReadinessGuard::class);

        foreach (['article.editor_sync', 'article.sync_seo_meta', 'wordpress.product_review.sync', 'wordpress_publisher.publish'] as $operation) {
            try {
                $guard->assertCanWriteToWordPress($article, $operation);
                self::fail("Write {$operation} must be blocked.");
            } catch (WordPressSyncExcludedException $e) {
                self::assertSame(WordPressSyncExcludedException::ERROR_CODE, $e::ERROR_CODE);
                self::assertSame($operation, $e->context['operation']);
            }
        }

        // Read-only operations (observe / find) stay allowed.
        $guard->assertCanWriteToWordPress($article, 'article.get_post');
        self::assertTrue(true);
    }

    public function test_internal_link_target_policy_drops_excluded_post(): void
    {
        $excluded = $this->article(1, 'publish', body: '<p>edit</p>', wpPostId: 101, permalink: 'https://example.com/excluded/');
        $other = $this->article(2, 'publish', body: null, wpPostId: 102, permalink: 'https://example.com/other/');
        $this->apply([101]);
        $policy = app(WordPressInternalLinkTargetPolicy::class);

        self::assertNull($policy->resolveAuthoritativePermalink(SeoArticle::query()->findOrFail($excluded)));
        self::assertFalse($policy->isEligibleLinkTarget(SeoArticle::query()->findOrFail($excluded)));
        self::assertSame('https://example.com/other/', $policy->resolveAuthoritativePermalink(SeoArticle::query()->findOrFail($other)));
    }

    public function test_every_entry_point_is_wired_to_the_exclusion_gate(): void
    {
        $src = static fn (string $class): string => (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

        $audit = $src(ArticleResource::class);
        self::assertMatchesRegularExpression(
            '/function applySeoAuditCandidateScope[\s\S]*?WordPressSyncExclusionRegistry::scopeNotExcluded\(\$query\)[\s\S]*?return static::applyExcludeSkipSeoAuditScope/',
            $audit,
            'SEO Audit candidate scope excludes excluded posts.',
        );
        self::assertStringContainsString('WordPressSyncExclusionRegistry::TABLE', $src(RunSiteSyncV3Orchestrator::class), 'V3 stale sweep skips excluded posts.');
        $importer = $src(SiteSyncV3BulkImporter::class);
        self::assertStringContainsString('skipped_sync_excluded', $importer);
        self::assertStringContainsString('restoreReleasedCopy', $importer);
        self::assertStringContainsString('WordPressSyncExcludedException', $src(WordPressPublisher::class));
        self::assertStringContainsString('function syncExclusions', $src(SeoWpBridgeController::class));
        self::assertStringContainsString(
            "'/seo-wp-bridge/sync-exclusions'",
            (string) file_get_contents(dirname(__DIR__, 2).'/routes/seo-wp-bridge.php'),
        );

        // Publish confirmation stays evidence-only and no force override was introduced.
        foreach ([WordPressSyncExclusionReconciler::class, WordPressSyncExclusionRegistry::class, WordPressWriteReadinessGuard::class] as $class) {
            self::assertStringNotContainsString('force_publish', $src($class));
        }
    }

    // --- helpers -----------------------------------------------------------------------------

    /**
     * @param  list<int>  $wpIds
     * @return array<string, mixed>
     */
    private function apply(array $wpIds): array
    {
        $site = new Site();
        $site->id = self::SITE_ID;

        return app(WordPressSyncExclusionReconciler::class)->apply($site, [
            'revision' => sha1(implode(',', $wpIds)),
            'category_ids' => [],
            'post_ids' => $wpIds,
            'exclusions' => array_map(static fn (int $id): array => ['wp_id' => $id, 'source' => 'post'], $wpIds),
        ]);
    }

    private function trashed(int $articleId): bool
    {
        return DB::connection('omi_seo_ai')->table('articles')->where('id', $articleId)->value('deleted_at') !== null;
    }

    private function metaCount(int $articleId, string $key): int
    {
        return DB::connection('omi_seo_ai')->table('article_meta')->where('article_id', $articleId)->where('meta_key', $key)->count();
    }

    private function article(
        int $id,
        string $status,
        ?string $body,
        int $wpPostId,
        ?string $observed = null,
        mixed $aiAt = null,
        ?string $permalink = null,
        int $siteId = self::SITE_ID,
    ): int {
        DB::connection('omi_seo_ai')->table('articles')->insert([
            'id' => $id,
            'site_id' => $siteId,
            'title' => 'Article '.$id,
            'status' => $status,
            'body' => $body,
            'last_ai_content_at' => $aiAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::connection('omi_seo_ai')->table('wordpress_article_links')->insert([
            'article_id' => $id,
            'site_id' => $siteId,
            'wp_post_id' => $wpPostId,
            'observed_post_status' => $observed,
            'observed_permalink' => $permalink,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function task(int $id, int $articleId): void
    {
        DB::connection('omi_seo_ai')->table('seo_project_tasks')->insert([
            'id' => $id,
            'project_id' => 1,
            'site_id' => self::SITE_ID,
            'article_id' => $articleId,
            'type' => 'rewrite',
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createSchema(): void
    {
        if (! Schema::hasTable('site_meta')) {
            Schema::create('site_meta', static function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->string('meta_key');
                $t->longText('meta_value')->nullable();
                $t->timestamps();
            });
        }
        $schema = Schema::connection('omi_seo_ai');
        $schema->create('articles', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->string('status')->nullable();
            $t->string('review_status')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->longText('blocks')->nullable();
            $t->text('excerpt')->nullable();
            $t->timestamp('last_ai_content_at')->nullable();
            $t->timestamp('published_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('article_meta', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
        });
        $schema->create('wordpress_article_links', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id')->unique();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->string('observed_post_status', 32)->nullable();
            $t->text('observed_permalink')->nullable();
            $t->timestamp('observed_modified_at')->nullable();
            $t->timestamp('observed_at')->nullable();
            $t->string('reconcile_status', 32)->nullable();
            $t->timestamp('last_synced_at')->nullable();
            $t->unsignedBigInteger('last_seen_sync_generation')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_project_tasks', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_article_revisions', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('seo_article_ai_history_applies', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->timestamp('created_at')->nullable();
        });

        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_18_090000_create_wordpress_sync_exclusions_tables.php';
        $migration->up();
    }
}
