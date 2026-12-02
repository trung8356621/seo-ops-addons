<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleRevision;
use Omnichannel\Addons\Content\Services\ArticleEditor\ArticleEditorSessionException;
use Omnichannel\Addons\Content\Services\SeoArticleRevisionService;
use Tests\TestCase;

/**
 * Edit Article conflict resolution via Article Revisions (Article #14318 case):
 * local draft vs current server version, backups, final version check, no merge, no publish.
 */
final class ArticleEditConflictResolutionTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private const TABLES = [
        'article_editor_sessions', 'seo_article_revisions', 'article_meta',
        'wordpress_article_links', 'seo_article_profiles', 'articles',
    ];

    private const SERVER_BODY = '<h2>Balo laptop</h2><p>Bản Dot đã lưu trên máy riêng.</p>';

    private const LOCAL_BODY = '<h2>Balo laptop</h2><p>Bản user sửa trên máy khác, chưa lưu.</p>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        DB::connection(self::C)->table('articles')->insert([
            'id' => 14318, 'site_id' => 3, 'user_id' => 2, 'title' => 'Tiêu đề server', 'slug' => 'tieu-de-server',
            'body' => self::SERVER_BODY, 'status' => 'draft', 'document_version' => 11,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection(self::C)->table('wordpress_article_links')->insert([
            // WP-linked: normal saves skip local revisions — backups must still be written.
            'article_id' => 14318, 'wp_post_id' => 991, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection(self::C)->table('article_meta')->insert([
            ['article_id' => 14318, 'meta_key' => 'seo_meta_description', 'meta_value' => 'Mô tả server',
                'created_at' => now(), 'updated_at' => now()],
            ['article_id' => 14318, 'meta_key' => 'seo_focus_keyword', 'meta_value' => 'balo laptop',
                'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_choose_local_applies_local_and_keeps_server_restorable(): void
    {
        $result = $this->service()->resolveEditConflict($this->article(), 'local', 11, [
            'content' => self::LOCAL_BODY, 'title' => 'Tiêu đề local', 'saved_at' => '2026-12-02T03:00:00Z', 'base_document_version' => 10,
        ]);

        $article = $this->article();
        self::assertSame(self::LOCAL_BODY, (string) $article->body);
        self::assertSame('Tiêu đề local', (string) $article->title);
        self::assertGreaterThan(11, (int) $article->document_version, 'applied as a new document version');
        self::assertSame('Mô tả server', $this->metaDescription(), 'fields absent from the local draft keep server values');

        $backup = SeoArticleRevision::query()->findOrFail($result['server_backup_revision_id']);
        self::assertSame(self::SERVER_BODY, (string) $backup->content);
        self::assertSame(SeoArticleRevisionService::CONFLICT_SERVER_BACKUP, $backup->seo_meta['conflict_backup']);
        self::assertSame(11, $backup->seo_meta['document_version']);

        $applied = SeoArticleRevision::query()->findOrFail($result['local_revision_id']);
        self::assertArrayNotHasKey('conflict_backup', $applied->seo_meta, 'applied local is not an unapplied backup');
        self::assertSame('local_applied', $applied->seo_meta['conflict_resolution']);

        // Server version restorable through the regular revision restore.
        $this->service()->restoreRevisionToArticle($this->article(), $backup);
        self::assertSame(self::SERVER_BODY, (string) $this->article()->body);
    }

    public function test_choose_server_keeps_article_and_stores_unapplied_local_backup(): void
    {
        $result = $this->service()->resolveEditConflict($this->article(), 'server', 11, [
            'content' => self::LOCAL_BODY,
        ]);

        $article = $this->article();
        self::assertSame(self::SERVER_BODY, (string) $article->body);
        self::assertSame(11, (int) $article->document_version);
        self::assertNull($result['server_backup_revision_id']);

        $local = SeoArticleRevision::query()->findOrFail($result['local_revision_id']);
        self::assertSame(self::LOCAL_BODY, (string) $local->content);
        self::assertSame(SeoArticleRevisionService::CONFLICT_LOCAL_BACKUP, $local->seo_meta['conflict_backup']);
        self::assertSame('Tiêu đề server', (string) $local->title, 'missing local title falls back to server');

        // Local version restorable later.
        $this->service()->restoreRevisionToArticle($this->article(), $local);
        self::assertSame(self::LOCAL_BODY, (string) $this->article()->body);
    }

    public function test_server_changed_while_comparing_refuses_without_writing(): void
    {
        // Another device saved v12 after the user opened the comparison at v11.
        DB::connection(self::C)->table('articles')->where('id', 14318)->update(['body' => '<p>v12</p>', 'document_version' => 12]);

        foreach (['local', 'server'] as $choice) {
            try {
                $this->service()->resolveEditConflict($this->article(), $choice, 11, ['content' => self::LOCAL_BODY]);
                self::fail('expected document version conflict');
            } catch (ArticleEditorSessionException $exception) {
                self::assertSame(409, $exception->httpStatus);
                self::assertSame(12, $exception->context['actual_document_version']);
            }
        }

        self::assertSame('<p>v12</p>', (string) $this->article()->body);
        self::assertSame(0, SeoArticleRevision::query()->count(), 'transaction rolled back: no backup rows');
    }

    public function test_foreign_active_editor_session_blocks_resolution(): void
    {
        DB::connection(self::C)->table('article_editor_sessions')->insert([
            'id' => '0f6d3b6e-1111-4c1a-9f00-000000000001', 'article_id' => 14318, 'user_id' => 77,
            'status' => 'active', 'acquired_at' => now(), 'heartbeat_at' => now(), 'expires_at' => now()->addMinutes(4),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->expectException(ArticleEditorSessionException::class);
        try {
            $this->service()->resolveEditConflict($this->article(), 'local', 11, ['content' => self::LOCAL_BODY]);
        } finally {
            self::assertSame(self::SERVER_BODY, (string) $this->article()->body);
        }
    }

    public function test_empty_local_content_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->resolveEditConflict($this->article(), 'local', 11, ['content' => '  ']);
    }

    private function service(): SeoArticleRevisionService
    {
        return app(SeoArticleRevisionService::class);
    }

    private function article(): SeoArticle
    {
        return SeoArticle::query()->findOrFail(14318);
    }

    private function metaDescription(): string
    {
        return (string) DB::connection(self::C)->table('article_meta')
            ->where('article_id', 14318)->where('meta_key', 'seo_meta_description')->value('meta_value');
    }

    private function createSchema(): void
    {
        $schema = Schema::connection(self::C);
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
        $schema->create('articles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('title')->nullable();
            $t->string('slug')->nullable();
            $t->string('language')->nullable();
            $t->longText('body')->nullable();
            $t->string('status')->nullable();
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
        $schema->create('seo_article_profiles', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->boolean('skip_seo_score')->default(false);
            $t->decimal('seo_score', 5, 2)->nullable();
            $t->timestamps();
        });
        $schema->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $schema->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->text('meta_value')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_revisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('title')->nullable();
            $t->longText('content')->nullable();
            $t->json('seo_meta')->nullable();
            $t->timestamps();
        });
        $schema->create('article_editor_sessions', function (Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('status', 32);
            $t->uuid('client_instance_id')->nullable();
            $t->timestamp('acquired_at')->nullable();
            $t->timestamp('heartbeat_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->unsignedBigInteger('takeover_by_user_id')->nullable();
            $t->string('user_agent', 255)->nullable();
            $t->timestamps();
        });
    }
}
