<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\LocalMediaWorkspaceCleaner;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\ContentProjectWorkspaceCleanupContext;
use Omnichannel\Addons\Media\Models\SeoMedia;
use Omnichannel\Addons\Media\Services\SeoMediaReferenceGuard;
use ReflectionClass;
use Tests\TestCase;

/**
 * Archive Content Project là owner canonical duy nhất của việc xóa media local.
 * Chỉ xóa khi chứng minh được file không còn được tham chiếu ở bất kỳ article nào
 * (body, editor_document, article_meta/gallery, featured state). Không chứng minh được → giữ.
 */
final class LocalMediaWorkspaceCleanerReferenceGuardTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private const SCOPE_ARTICLE = 13858;

    private const OTHER_ARTICLE = 13999;

    private const TABLES = [
        'seo_media_processing_histories', 'seo_media_meta', 'seo_media', 'article_media_states',
        'article_meta', 'wordpress_article_links', 'articles',
    ];

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        $this->resetSeoMediaMetaCache();

        foreach ([self::SCOPE_ARTICLE, self::OTHER_ARTICLE] as $id) {
            DB::connection(self::C)->table('articles')->insert([
                'id' => $id, 'site_id' => 6, 'title' => 'a'.$id, 'body' => '<p>no images</p>',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        $this->resetSeoMediaMetaCache();
        parent::tearDown();
    }

    public function test_media_still_in_scope_article_body_is_kept(): void
    {
        $media = $this->localMedia('gen-in-body.jpg');
        $this->setArticle(self::SCOPE_ARTICLE, ['body' => '<img src="/storage/uploads/seo_media/gen-in-body.jpg">']);

        $context = $this->clean();

        $this->assertKept($media, $context);
    }

    public function test_media_referenced_by_article_outside_scope_is_kept(): void
    {
        $media = $this->localMedia('gen-shared.jpg');
        $this->setArticle(self::OTHER_ARTICLE, ['body' => '<img src="https://seo-ops.example/storage/uploads/seo_media/gen-shared.jpg">']);

        $context = $this->clean();

        $this->assertKept($media, $context);
    }

    public function test_media_referenced_by_escaped_editor_document_json_is_kept(): void
    {
        $media = $this->localMedia('gen-editor.jpg');
        $this->setArticle(self::SCOPE_ARTICLE, [
            'editor_document' => json_encode(['blocks' => [['src' => '/storage/uploads/seo_media/gen-editor.jpg']]]),
        ]);

        $context = $this->clean();

        $this->assertKept($media, $context);
    }

    public function test_media_referenced_by_gallery_meta_is_kept(): void
    {
        $media = $this->localMedia('gen-gallery.jpg');
        DB::connection(self::C)->table('article_meta')->insert([
            'article_id' => self::OTHER_ARTICLE, 'meta_key' => 'wp_product_gallery',
            'meta_value' => json_encode(['/storage/uploads/seo_media/gen-gallery.jpg']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $context = $this->clean();

        $this->assertKept($media, $context);
    }

    public function test_media_used_as_featured_display_url_is_kept(): void
    {
        $media = $this->localMedia('gen-featured.jpg');
        DB::connection(self::C)->table('article_media_states')->insert([
            'article_id' => self::OTHER_ARTICLE, 'media_id' => null, 'role' => 'featured',
            'display_url' => '/storage/uploads/seo_media/gen-featured.jpg',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $context = $this->clean();

        $this->assertKept($media, $context);
    }

    public function test_unreferenced_workspace_media_is_still_deleted_after_commit(): void
    {
        $media = $this->localMedia('gen-orphan.jpg');
        $kept = $this->localMedia('gen-used.jpg');
        $this->setArticle(self::SCOPE_ARTICLE, ['body' => '<img src="/storage/uploads/seo_media/gen-used.jpg">']);

        $context = $this->clean();

        self::assertNull(SeoMedia::query()->find($media->id));
        self::assertContains('uploads/seo_media/gen-orphan.jpg', $context->diskPathsToDelete());
        $this->assertKept($kept, $context);
        self::assertSame(1, $context->stats()['local_media_deleted'] ?? null);
        self::assertSame(1, $context->stats()['local_media_kept_referenced'] ?? null);
    }

    public function test_guard_fails_closed_when_file_cannot_be_identified(): void
    {
        $guard = new SeoMediaReferenceGuard;

        self::assertTrue($guard->isReferenced(''));
        self::assertFalse($guard->isReferenced('uploads/seo_media/nobody-uses-this.jpg'));
    }

    private function clean(): ContentProjectWorkspaceCleanupContext
    {
        $project = new SeoProject;
        $project->forceFill(['id' => 21]);
        $context = new ContentProjectWorkspaceCleanupContext($project, [self::SCOPE_ARTICLE], [], []);

        (new LocalMediaWorkspaceCleaner)->clean($context);

        return $context;
    }

    private function assertKept(SeoMedia $media, ContentProjectWorkspaceCleanupContext $context): void
    {
        self::assertNotNull(SeoMedia::query()->find($media->id), 'referenced media row must be kept');
        self::assertNotContains((string) $media->path, $context->diskPathsToDelete(), 'referenced file must not be queued for deletion');
    }

    private function localMedia(string $filename): SeoMedia
    {
        return SeoMedia::query()->create([
            'filename' => $filename,
            'slug' => pathinfo($filename, PATHINFO_FILENAME).'-'.$this->seq++,
            'path' => 'uploads/seo_media/'.$filename,
            'url' => '/storage/uploads/seo_media/'.$filename,
            'source' => 'local',
            'status' => 'ready',
            'article_id' => self::SCOPE_ARTICLE,
            'site_id' => 6,
        ]);
    }

    /**
     * @param  array<string, string|false>  $values
     */
    private function setArticle(int $id, array $values): void
    {
        DB::connection(self::C)->table('articles')->where('id', $id)->update($values);
    }

    private function resetSeoMediaMetaCache(): void
    {
        (new ReflectionClass(SeoMedia::class))->getProperty('hasMetaTable')->setValue(null, null);
    }

    private function createSchema(): void
    {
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
        $schema->create('article_meta', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('meta_key');
            $t->longText('meta_value')->nullable();
            $t->timestamps();
        });
        $schema->create('wordpress_article_links', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('wp_post_id')->nullable();
            $t->timestamps();
        });
        $schema->create('article_media_states', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('media_id')->nullable();
            $t->string('role')->nullable();
            $t->unsignedInteger('position')->default(0);
            $t->string('source')->nullable();
            $t->string('status')->nullable();
            $t->string('display_url')->nullable();
            $t->timestamps();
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
    }
}
