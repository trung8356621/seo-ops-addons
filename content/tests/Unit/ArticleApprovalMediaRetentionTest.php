<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Omnichannel\Addons\Content\Enums\ArticleReviewActionType;
use Omnichannel\Addons\Content\Filament\Resources\ArticleResource;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleReviewService;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\SearchFoundation\Http\Middleware\SetDynamicSeoDatabase;
use ReflectionClass;
use Tests\TestCase;

/**
 * Hotfix 2026-12-02 — Approve không sở hữu media cleanup.
 * Incident: approve lần đầu xóa file + seo_media của bài chưa sync WP trong khi body vẫn
 * tham chiếu → 404. Mọi nhánh approve (performAction, re-approve, ensureApproved bulk /
 * content project, unapprove) phải giữ nguyên file, record và processing history.
 */
final class ArticleApprovalMediaRetentionTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private const ARTICLE_ID = 13858;

    private const PATH = 'uploads/seo_media/paste-173a4b0750836dd1.png';

    private const TABLES = [
        'article_product_reviews', 'seo_media_processing_histories', 'seo_media_meta', 'seo_media',
        'seo_article_reviews', 'seo_article_revisions', 'wordpress_article_links',
        'seo_project_tasks', 'seo_projects', 'articles',
    ];

    private User $owner;

    private int $mediaId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->createSchema();
        $this->resetSeoMediaMetaCache();

        $this->owner = User::query()->create([
            'name' => 'Owner', 'email' => 'owner-media@example.test', 'password' => Hash::make('x'),
            'role' => User::ROLE_OWNER, 'status' => User::STATUS_NORMAL,
        ]);

        Storage::disk('public')->put(self::PATH, $this->pngBytes());

        DB::connection(self::C)->table('articles')->insert([
            'id' => self::ARTICLE_ID, 'site_id' => 6, 'user_id' => (int) $this->owner->id,
            'title' => '[TEST] approve media', 'status' => 'draft', 'review_status' => 'pending_review',
            'body' => '<p><img src="/storage/'.self::PATH.'"></p>',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $media = SeoMedia::query()->create([
            'site_id' => 6,
            'article_id' => self::ARTICLE_ID,
            'filename' => basename(self::PATH),
            'slug' => 'paste-173a4b0750836dd1',
            'path' => self::PATH,
            'url' => '/storage/'.self::PATH,
            'source' => 'clipboard',
        ]);
        $this->mediaId = (int) $media->id;

        DB::connection(self::C)->table('seo_media_processing_histories')->insert([
            'site_id' => 6, 'source' => 'local', 'media_ref_id' => $this->mediaId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        Schema::dropIfExists('users');
        $this->resetSeoMediaMetaCache();
        parent::tearDown();
    }

    public function test_first_approve_of_unsynced_article_keeps_local_media(): void
    {
        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Approve, 'Duyệt');

        self::assertSame('approved', (string) $this->article()->review_status);
        self::assertNotNull($this->article()->reviewed_at);
        $this->assertMediaIntact();
    }

    /**
     * Reopen 2026-12-02 (#13861): UI "Duyệt có góp ý" = fetch POST review-actions
     * {action: approve, note}. Phải đi đúng route + controller, không chỉ gọi service.
     */
    public function test_duyet_co_gop_y_endpoint_keeps_local_media(): void
    {
        $response = $this
            ->withoutMiddleware(SetDynamicSeoDatabase::class)
            ->actingAs($this->owner)
            ->postJson(route('seo.articles.review-actions.store', ['article' => self::ARTICLE_ID]), [
                'action' => 'approve',
                'note' => 'DOT: Chuốt định nghĩa — duyệt có góp ý',
            ]);

        // File trước: xóa trên disk không rollback theo transaction DB (đúng kiểu mất ảnh #13861).
        $this->assertMediaIntact();
        $response->assertOk();
        self::assertSame('approved', (string) $this->article()->review_status);
        self::assertSame(
            'DOT: Chuốt định nghĩa — duyệt có góp ý',
            DB::connection(self::C)->table('seo_article_reviews')->where('action_type', 'approve')->value('note'),
        );
    }

    public function test_first_approve_of_wordpress_synced_article_keeps_local_media(): void
    {
        DB::connection(self::C)->table('wordpress_article_links')->insert([
            'article_id' => self::ARTICLE_ID, 'wp_post_id' => 1411, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Approve, 'Duyệt');

        $this->assertMediaIntact();
    }

    public function test_reapprove_keeps_local_media(): void
    {
        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Approve, 'Lần 1');
        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Approve, 'Lần 2');

        self::assertSame(2, DB::connection(self::C)->table('seo_article_reviews')->where('action_type', 'approve')->count());
        $this->assertMediaIntact();
    }

    public function test_ensure_approved_from_draft_and_when_already_approved_keeps_local_media(): void
    {
        DB::connection(self::C)->table('articles')->where('id', self::ARTICLE_ID)->update(['review_status' => 'draft']);

        $first = $this->service()->ensureApproved($this->article(), $this->owner, source: 'article_list.bulk_approve');
        self::assertFalse($first['already_approved']);
        self::assertArrayNotHasKey('deleted_media_count', $first);
        $this->assertMediaIntact();

        $second = $this->service()->ensureApproved($this->article(), $this->owner, source: 'content_project.approve');
        self::assertTrue($second['already_approved']);
        $this->assertMediaIntact();
    }

    public function test_unapprove_keeps_local_media_and_clears_reviewed_at(): void
    {
        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Approve, 'Duyệt');
        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Unapprove);

        self::assertNull($this->article()->reviewed_at);
        $this->assertMediaIntact();
    }

    public function test_approve_still_drops_only_wordpress_confirmed_product_reviews(): void
    {
        $base = [
            'article_id' => self::ARTICLE_ID, 'site_id' => 6, 'connection_id' => 1, 'author_name' => 'A',
            'content' => 'x', 'content_hash' => 'h', 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::connection(self::C)->table('article_product_reviews')->insert([
            $base + ['status' => 'reviewed', 'wp_comment_id' => 55, 'idempotency_key' => 'k1'],
            $base + ['status' => 'pending', 'wp_comment_id' => null, 'idempotency_key' => 'k2'],
        ]);

        $this->service()->performAction($this->article(), $this->owner, ArticleReviewActionType::Approve, 'Duyệt');

        self::assertSame(
            ['pending'],
            DB::connection(self::C)->table('article_product_reviews')->pluck('status')->all(),
        );
        $this->assertMediaIntact();
    }

    public function test_approve_lifecycle_no_longer_owns_media_cleanup_or_wordpress_queue(): void
    {
        $source = (string) file_get_contents((string) (new ReflectionClass(ArticleReviewService::class))->getFileName());

        self::assertStringNotContainsString('deleteLocalMediaForArticle', $source);
        self::assertStringNotContainsString('clearQueueEntry', $source);
        self::assertStringNotContainsString('ArticleWpSyncQueueService', $source);
        self::assertFalse(method_exists(ArticleResource::class, 'deleteLocalMediaForArticle'));
    }

    private function assertMediaIntact(): void
    {
        self::assertTrue(Storage::disk('public')->exists(self::PATH), 'file must survive approval');
        self::assertSame($this->pngBytes(), Storage::disk('public')->get(self::PATH));
        self::assertNotNull(SeoMedia::query()->find($this->mediaId), 'seo_media record must survive approval');
        self::assertSame(
            [(int) self::ARTICLE_ID],
            SeoMedia::normalizeArticleIds(SeoMedia::query()->find($this->mediaId)?->article_id),
        );
        self::assertSame(
            1,
            DB::connection(self::C)->table('seo_media_processing_histories')->where('media_ref_id', $this->mediaId)->count(),
        );
    }

    private function service(): ArticleReviewService
    {
        return app(ArticleReviewService::class);
    }

    private function article(): SeoArticle
    {
        return SeoArticle::query()->findOrFail(self::ARTICLE_ID);
    }

    private function pngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        );
    }

    private function resetSeoMediaMetaCache(): void
    {
        $property = (new ReflectionClass(SeoMedia::class))->getProperty('hasMetaTable');
        $property->setValue(null, null);
    }

    private function createSchema(): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('manager_id')->nullable();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->string('role')->default('staff');
            $t->string('status')->default('normal');
            $t->boolean('is_system')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });

        $schema = Schema::connection(self::C);
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            // Superset cột production: SeoArticle::articlesColumnExists() cache hasColumn theo
            // process (static) — schema thiếu cột sẽ làm hỏng test chạy sau.
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->text('excerpt')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->longText('blocks')->nullable();
            $t->string('status')->nullable();
            $t->string('review_status')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->string('wp_post_type')->nullable();
            $t->string('content_classification')->nullable();
            $t->unsignedInteger('document_version')->default(1);
            $t->json('editor_document')->nullable();
            $t->unsignedInteger('editor_document_schema_version')->nullable();
            $t->string('editor_document_hash')->nullable();
            $t->string('editor_document_status')->nullable();
            $t->timestamp('editor_document_updated_at')->nullable();
            $t->timestamp('last_manual_saved_at')->nullable();
            $t->timestamp('last_ai_content_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_article_revisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->longText('content')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_reviews', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('action_type', 32);
            $t->string('from_status', 32)->nullable();
            $t->string('to_status', 32);
            $t->unsignedBigInteger('reviewer_id');
            $t->string('reviewer_role', 64)->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
        });
        $schema->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('seo_media', function (Blueprint $t): void {
            $t->id();
            $t->string('filename')->nullable();
            $t->string('slug')->nullable();
            $t->string('path')->nullable();
            $t->string('url')->nullable();
            $t->string('source')->nullable();
            $t->string('ai_generator')->nullable();
            $t->text('alt_text')->nullable();
            $t->string('status')->nullable();
            $t->text('error_message')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_media_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('media_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
            $t->unique(['media_id', 'meta_key']);
        });
        $schema->create('seo_media_processing_histories', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('source')->nullable();
            $t->unsignedBigInteger('media_ref_id')->nullable();
            $t->timestamps();
        });
        $schema->create('article_product_reviews', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('connection_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->bigInteger('wp_comment_id')->nullable();
            $t->string('author_name', 191);
            $t->text('content');
            $t->string('status', 32)->default('draft');
            $t->string('content_hash', 64);
            $t->string('idempotency_key', 128);
            $t->timestamps();
        });
    }
}
