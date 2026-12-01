<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Agent\Automation\Migration\AutomationMigrationFlags;
use Omnichannel\Addons\Agent\Automation\Migration\ProjectArticleContentCallerBridge;
use Omnichannel\Addons\Agent\Automation\Migration\ProjectArticleSeoMetaCallerBridge;
use Omnichannel\Addons\Agent\Automation\Runtime\ActionRunner;
use Omnichannel\Addons\Agent\Automation\Support\ArticleContentConflictGuard;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleEditorPersistService;
use Omnichannel\Addons\Content\Services\ArticleMarkdownToHtmlService;
use Omnichannel\Addons\Content\Support\MarkdownOutlineParser;
use Omnichannel\Addons\SearchFoundation\Support\MarkdownSemanticKeywordsParser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * Regression: Run #1017 / Task #110510 / Article #3088 — "Article body hash mismatch after publish".
 *
 * Rewrite restores original WordPress inline images (`<img ... />`) into the regenerated HTML
 * AFTER the first canonicalize. The expected hash was computed on that non-canonical HTML,
 * while the writer stores canonicalizeBodyForPersist() output (`<img ...>`), so the verified
 * body write always failed when an original image was matched. Create (no original images)
 * was unaffected. Hash verification itself must stay strict.
 */
final class RewriteImagePreservationPersistHashTest extends TestCase
{
    private string $connection = 'omi_seo_ai';

    private const WP_ORIGINAL_BODY = <<<'HTML'
Quy trình <strong>đặt balo theo yêu cầu</strong> thường khá giống nhau.

[caption id="attachment_1107" align="aligncenter" width="600"]<img class="wp-image-1107" src="https://congtybalo.com/wp-content/uploads/2016/10/dat-balo-theo-yeu-cau.jpg" alt="Đặt balo theo yêu cầu" width="600" height="509" /> Nhận đặt balo theo yêu cầu.[/caption]
<h2>Quy trình đặt may balo theo yêu cầu</h2>
Quy trình cũ.

[caption id="attachment_8593" align="aligncenter" width="800"]<img class="wp-image-8593 size-full" src="https://congtybalo.com/wp-content/uploads/nhan-dat-balo-theo-yeu-cau.jpg" alt="Nhận đặt balo theo yêu cầu" width="800" height="500" /> Ảnh quy trình.[/caption]
<h2>Kết luận</h2>
Kết luận cũ.
HTML;

    private const AI_MARKDOWN = <<<'MD'
Nhu cầu đặt may balo theo yêu cầu tăng mạnh từ doanh nghiệp, trường học và các thương hiệu bán lẻ muốn có sản phẩm riêng mang dấu ấn của mình.

## Quy trình đặt may balo theo yêu cầu

Khách hàng gửi mẫu tham khảo, số lượng và yêu cầu in logo. Xưởng tư vấn chất liệu, làm mẫu thử, duyệt mẫu rồi mới sản xuất hàng loạt và kiểm tra chất lượng trước khi giao.

## Kết luận

Chuẩn bị đầy đủ thông tin kỹ thuật giúp báo giá chính xác và rút ngắn thời gian sản xuất.
MD;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        foreach (['seo_project_tasks', 'article_faqs', 'article_meta', 'wordpress_article_links', 'articles'] as $table) {
            Schema::connection($this->connection)->dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_rewrite_restored_wp_image_expected_hash_equals_writer_body(): void
    {
        $article = $this->makeArticle(93088, self::WP_ORIGINAL_BODY);
        $prepared = $this->publisher()->prepareArticleContent($article, self::AI_MARKDOWN, false);

        self::assertNotSame([], $prepared['image_preservation']['matched'] ?? [], 'fixture must restore an original image');
        self::assertStringContainsString('wp-content/uploads/2016/10/dat-balo-theo-yeu-cau.jpg', $prepared['html']);

        $writerBody = app(ArticleEditorPersistService::class)->canonicalizeBodyForPersist($prepared['html']);
        self::assertSame(trim($writerBody), trim($prepared['html']));
        self::assertSame($this->hash($writerBody), $prepared['content_hash']);
    }

    public function test_rewrite_publish_with_restored_image_passes_strict_hash_gate(): void
    {
        $article = $this->makeArticle(93089, self::WP_ORIGINAL_BODY);

        $result = $this->publishThroughCanonicalWriter($article, self::AI_MARKDOWN);

        self::assertTrue($result['success'], (string) ($result['message'] ?? ''));
        $persisted = (string) ($article->fresh()?->body ?? '');
        self::assertSame($result['expected_content_hash'], $this->hash($persisted));
        self::assertStringContainsString('wp-content/uploads/2016/10/dat-balo-theo-yeu-cau.jpg', $persisted);
        self::assertStringContainsString('Quy trình đặt may balo theo yêu cầu', $persisted);
    }

    public function test_rewrite_second_publish_over_persisted_body_is_stable(): void
    {
        $article = $this->makeArticle(93090, self::WP_ORIGINAL_BODY);
        $first = $this->publishThroughCanonicalWriter($article, self::AI_MARKDOWN);
        self::assertTrue($first['success'], (string) ($first['message'] ?? ''));

        $second = $this->publishThroughCanonicalWriter($article->fresh() ?? $article, self::AI_MARKDOWN);
        self::assertTrue($second['success'], (string) ($second['message'] ?? ''));
        self::assertSame($first['persisted_content_hash'], $second['persisted_content_hash']);
    }

    public function test_create_without_original_images_still_passes(): void
    {
        $article = $this->makeArticle(93091, '');
        $result = $this->publishThroughCanonicalWriter($article, self::AI_MARKDOWN);

        self::assertTrue($result['success'], (string) ($result['message'] ?? ''));
        self::assertSame($result['expected_content_hash'], $this->hash((string) ($article->fresh()?->body ?? '')));
    }

    public function test_hash_gate_still_rejects_a_writer_that_changes_content(): void
    {
        $article = $this->makeArticle(93092, self::WP_ORIGINAL_BODY);
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(function (array $input) use ($article): array {
            $article->forceFill(['body' => $input['content'].'<p>tampered</p>'])->save();

            return ['article_id' => (int) $article->id];
        });

        $result = $publisher->publishArticle($article->fresh() ?? $article, self::AI_MARKDOWN, []);

        self::assertFalse($result['success']);
        self::assertSame('Article body hash mismatch after publish.', $result['message']);
    }

    /** @return array<string, mixed> */
    private function publishThroughCanonicalWriter(SeoArticle $article, string $markdown): array
    {
        $publisher = $this->publisher();
        // Same body representation as UpdateArticleContentAction → writeArticleRow().
        $publisher->interceptBodyWriteForTests(function (array $input) use ($article): array {
            $canonical = trim(app(ArticleEditorPersistService::class)->canonicalizeBodyForPersist((string) $input['content']));
            $article->forceFill(['body' => $canonical, 'title' => (string) ($input['title'] ?? $article->title)])->save();

            return ['article_id' => (int) $article->id];
        });

        return $publisher->publishArticle($article, $markdown, []);
    }

    private function hash(string $body): string
    {
        return app(ArticleContentConflictGuard::class)->contentHash($body);
    }

    private function publisher(): PromptTestPublishService
    {
        return new PromptTestPublishService(
            app(MarkdownOutlineParser::class),
            app(MarkdownSemanticKeywordsParser::class),
            app(ArticleMarkdownToHtmlService::class),
            (new ReflectionClass(ProjectArticleContentCallerBridge::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(ProjectArticleSeoMetaCallerBridge::class))->newInstanceWithoutConstructor(),
            (new ReflectionClass(ActionRunner::class))->newInstanceWithoutConstructor(),
            new AutomationMigrationFlags,
            new ArticleContentConflictGuard,
        );
    }

    private function createSchema(): void
    {
        foreach (['article_faqs', 'article_meta', 'wordpress_article_links', 'articles', 'seo_project_tasks'] as $table) {
            Schema::connection($this->connection)->dropIfExists($table);
        }

        Schema::connection($this->connection)->create('seo_project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id')->nullable();
            $table->string('type', 32)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection($this->connection)->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->longText('body')->nullable();
            $table->string('status')->nullable();
            $table->string('wp_post_type')->nullable();
            $table->string('content_classification')->nullable();
            $table->unsignedInteger('document_version')->default(1);
            $table->json('editor_document')->nullable();
            $table->unsignedInteger('editor_document_schema_version')->nullable();
            $table->string('editor_document_hash')->nullable();
            $table->string('editor_document_status')->nullable();
            $table->timestamp('editor_document_updated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection($this->connection)->create('wordpress_article_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id');
            $table->unsignedBigInteger('wp_post_id')->nullable();
            $table->timestamps();
        });

        Schema::connection($this->connection)->create('article_meta', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id');
            $table->string('meta_key');
            $table->text('meta_value')->nullable();
            $table->timestamps();
        });

        Schema::connection($this->connection)->create('article_faqs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id');
            $table->string('question')->nullable();
            $table->text('answer')->nullable();
            $table->timestamps();
        });
    }

    private function makeArticle(int $id, string $body): SeoArticle
    {
        $article = new SeoArticle;
        $article->setConnection($this->connection);
        $article->forceFill([
            'id' => $id,
            'site_id' => null,
            'title' => 'Rewrite hash '.$id,
            'body' => $body,
            'status' => 'draft',
        ]);
        $article->save();

        return $article->fresh() ?? $article;
    }
}
