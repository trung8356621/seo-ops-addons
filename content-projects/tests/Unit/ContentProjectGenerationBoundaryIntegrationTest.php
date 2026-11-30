<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Addons\SeoContentAi\Tests\Compat\UsesSeoDatabase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectRewriteKeywordCanonicalizer;
use Omnichannel\Addons\ContentProjects\Support\TaskTestContext;
use Omnichannel\Addons\Seo\Services\SeoKeywordSettingsService;
use Omnichannel\Addons\WordPress\Services\ArticleWordPressSyncFlagService;
use Tests\TestCase;

final class ContentProjectGenerationBoundaryIntegrationTest extends TestCase
{
    use DatabaseTransactions;
    use UsesSeoDatabase;

    protected $connectionsToTransact = ['omi_seo_ai'];

    protected function setUp(): void
    {
        parent::setUp();

        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('articles')) {
            $schema->create('articles', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('title')->nullable();
                $table->longText('body')->nullable();
                $table->string('status')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        if (! $schema->hasTable('article_meta')) {
            $schema->create('article_meta', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('article_id');
                $table->string('meta_key');
                $table->text('meta_value')->nullable();
                $table->timestamps();
            });
        }
        if (! $schema->hasTable('wordpress_article_links')) {
            $schema->create('wordpress_article_links', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('article_id')->unique();
                $table->unsignedBigInteger('site_id')->nullable();
                $table->unsignedBigInteger('wp_post_id')->nullable();
                $table->string('sync_status', 32)->default('idle');
                $table->unsignedBigInteger('sync_job_id')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamp('external_modified_at')->nullable();
                $table->timestamps();
            });
        }
        if (! $schema->hasTable('keywords')) {
            $schema->create('keywords', function (Blueprint $table): void {
                $table->id();
                $table->string('phrase');
                $table->string('type')->default('normal');
                $table->string('source')->nullable();
                $table->boolean('source_locked')->default(false);
                $table->timestamps();
            });
        }
        if (! $schema->hasTable('keyword_meta')) {
            $schema->create('keyword_meta', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('keyword_id');
                $table->string('meta_key');
                $table->text('meta_value')->nullable();
                $table->timestamps();
                $table->unique(['keyword_id', 'meta_key']);
            });
        }
        if (! $schema->hasTable('seo_link_maps')) {
            $schema->create('seo_link_maps', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('keyword_id')->nullable();
                $table->unsignedBigInteger('source_article_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function test_rewrite_canonicalization_is_local_only_and_survives_writing_failure(): void
    {
        $this->requireSeoDatabaseConnection();
        Queue::fake();
        Http::fake();
        $this->instance(SeoKeywordSettingsService::class, SeoKeywordSettingsService::withDefaults());

        $article = SeoArticle::query()->create([
            'site_id' => 2,
            'user_id' => 1,
            'title' => 'Existing internal draft',
            'body' => '<p>Existing body</p>',
            'status' => 'draft',
        ]);
        $article->articleMetas()->create([
            'meta_key' => 'seo_focus_keyword',
            'meta_value' => 'stale wordpress keyword',
        ]);

        $task = new SeoProjectTask([
            'type' => SeoProjectTask::TYPE_REWRITE,
            'keyword' => 'content project authority',
            'site_id' => 2,
            'article_id' => (int) $article->id,
        ]);
        $context = new TaskTestContext(
            article: $article->fresh(['articleMetas']),
            isNewArticle: false,
            matchedBy: 'article_id',
            variables: [],
            summary: 'rewrite',
            siteId: 2,
            projectTaskType: SeoProjectTask::TYPE_REWRITE,
        );

        $resolved = app(ContentProjectRewriteKeywordCanonicalizer::class)->canonicalize($task, $context);

        self::assertSame('content project authority', $resolved->variables['focus_keyword'] ?? null);
        self::assertSame('content project authority', $resolved->variables['keyword'] ?? null);
        self::assertSame(
            'content project authority',
            (string) $article->articleMetas()->where('meta_key', 'seo_focus_keyword')->value('meta_value'),
        );

        $flags = app(ArticleWordPressSyncFlagService::class);
        self::assertTrue($flags->hasLocalEditPending($article->fresh(['articleMetas'])));
        self::assertTrue($flags->shouldBlockWordPressImport($article->fresh(['articleMetas'])));

        // Simulate Writing ending in failure: canonicalization itself must not clear protection.
        self::assertTrue($flags->hasLocalEditPending($article->fresh(['articleMetas'])));
        Http::assertNothingSent();
    }

    public function test_create_canonicalization_is_a_noop_without_wordpress(): void
    {
        Http::fake();

        $task = new SeoProjectTask([
            'type' => SeoProjectTask::TYPE_CREATE,
            'keyword' => 'new article keyword',
        ]);
        $context = new TaskTestContext(
            article: null,
            isNewArticle: true,
            matchedBy: null,
            variables: ['focus_keyword' => 'new article keyword'],
            summary: 'create',
            projectTaskType: SeoProjectTask::TYPE_CREATE,
        );

        $resolved = app(ContentProjectRewriteKeywordCanonicalizer::class)->canonicalize($task, $context);

        self::assertSame($context, $resolved);
        Http::assertNothingSent();
    }
}
