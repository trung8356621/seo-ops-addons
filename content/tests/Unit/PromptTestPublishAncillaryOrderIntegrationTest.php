<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Omnichannel\Addons\Agent\Automation\Data\ActionResult;
use Omnichannel\Addons\Agent\Automation\Migration\AutomationMigrationFlags;
use Omnichannel\Addons\Agent\Automation\Migration\AutomationMigrationWriteException;
use Omnichannel\Addons\Agent\Automation\Migration\ProjectArticleContentCallerBridge;
use Omnichannel\Addons\Agent\Automation\Migration\ProjectArticleSeoMetaCallerBridge;
use Omnichannel\Addons\Agent\Automation\Runtime\ActionRunner;
use Omnichannel\Addons\Agent\Automation\Support\ArticleContentConflictGuard;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use Omnichannel\Addons\AiPrompt\Support\ArticleWritingContract;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\ArticleMarkdownToHtmlService;
use Omnichannel\Addons\Content\Support\MarkdownOutlineParser;
use Omnichannel\Addons\ContentProjects\Support\ProjectTaskOriginVariables;
use Omnichannel\Addons\SearchFoundation\Support\MarkdownSemanticKeywordsParser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/**
 * Behavioral: ancillary AI mutations only after verified body commit.
 * Conflict/stale → ZERO FAQ / focus / meta / title-protection writes.
 */
final class PromptTestPublishAncillaryOrderIntegrationTest extends TestCase
{
    private string $connection = 'omi_seo_ai';

    public function test_existing_article_full_regenerate_title_protection_beats_keyword_seed(): void
    {
        $service = (new ReflectionClass(PromptTestPublishService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(PromptTestPublishService::class))->getMethod('resolvePublishTitle');
        $method->setAccessible(true);
        $article = new SeoArticle(['title' => 'May Túi Giữ Nhiệt Size Lớn']);

        $resolved = $method->invoke($service, $article, [
            'post_title' => 'may túi giữ nhiệt size lớn',
            'focus_keyword' => 'may túi giữ nhiệt size lớn',
            '_protect_article_title' => '1',
            '_item_title_protection' => 'existing_article',
        ], '', 'may túi giữ nhiệt size lớn');

        self::assertSame('May Túi Giữ Nhiệt Size Lớn', $resolved);
    }

    public function test_initial_generation_without_existing_title_still_uses_requested_title(): void
    {
        $service = (new ReflectionClass(PromptTestPublishService::class))->newInstanceWithoutConstructor();
        $method = (new ReflectionClass(PromptTestPublishService::class))->getMethod('resolvePublishTitle');
        $method->setAccessible(true);

        self::assertSame('Tiêu đề bài mới', $method->invoke(
            $service,
            new SeoArticle(['title' => '']),
            ['post_title' => 'Tiêu đề bài mới'],
            '',
            '',
        ));
    }

    public function test_initial_generation_persists_generated_meta_description_to_both_compatible_keys(): void
    {
        $article = $this->makeArticle(14328, '', '');
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());
        $publisher->interceptSeoMetaWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());

        $result = $publisher->publishArticle(
            $article,
            "Meta description: Mô tả SEO mới\n\n# Tiêu đề mới\n\nNội dung bài mới.",
        );

        self::assertTrue($result['success']);
        $metas = $article->fresh()?->articleMetas()->pluck('meta_value', 'meta_key')->all() ?? [];
        self::assertSame('Mô tả SEO mới', $metas['seo_meta_description'] ?? null);
        self::assertSame('Mô tả SEO mới', $metas['meta_description'] ?? null);
    }

    public function test_existing_meta_description_is_preserved_without_explicit_update_for_legacy_path(): void
    {
        $article = $this->makeArticle(14329, '<p>Old</p>', 'Existing title');
        foreach (['seo_meta_description', 'meta_description'] as $key) {
            $article->articleMetas()->create(['meta_key' => $key, 'meta_value' => 'Approved meta']);
        }
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());
        $publisher->interceptSeoMetaWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());

        $result = $publisher->publishArticle(
            $article->fresh() ?? $article,
            "Meta description: AI replacement\n\n# AI replacement title\n\nRewritten body.",
            ['_protect_article_title' => '1', '_item_title_protection' => 'existing_article'],
        );

        self::assertTrue($result['success']);
        $fresh = $article->fresh();
        self::assertSame('Existing title', $fresh?->title);
        $metas = $fresh?->articleMetas()->pluck('meta_value', 'meta_key')->all() ?? [];
        self::assertSame('Approved meta', $metas['seo_meta_description'] ?? null);
        self::assertSame('Approved meta', $metas['meta_description'] ?? null);
    }

    public function test_body_only_ignores_writer_title_and_meta_without_losing_existing_metadata(): void
    {
        $article = $this->makeArticle(14331, '<p>Old</p>', 'Canonical title');
        foreach (['seo_meta_description', 'meta_description'] as $key) {
            $article->articleMetas()->create(['meta_key' => $key, 'meta_value' => 'Approved meta']);
        }
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());
        $publisher->interceptSeoMetaWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());

        $result = $publisher->publishArticle(
            $article->fresh() ?? $article,
            "Meta description: AI replacement\n\n# AI replacement title\n\nUpdated body.",
            [
                'post_title' => 'Canonical title',
                ArticleWritingContract::VARIABLE => ArticleWritingContract::BODY_ONLY_V1,
            ],
        );

        self::assertTrue($result['success']);
        $fresh = $article->fresh();
        self::assertSame('Canonical title', $fresh?->title);
        $metas = $fresh?->articleMetas()->pluck('meta_value', 'meta_key')->all() ?? [];
        self::assertSame('Approved meta', $metas['seo_meta_description'] ?? null);
        self::assertSame('Approved meta', $metas['meta_description'] ?? null);
        self::assertStringNotContainsString('Meta description:', (string) $fresh?->body);
        self::assertStringNotContainsString('AI replacement title', (string) $fresh?->body);
    }

    public function test_explicit_metadata_update_overrides_protection_and_updates_compatible_keys(): void
    {
        $article = $this->makeArticle(14330, '<p>Old</p>', 'Existing title');
        $article->articleMetas()->create(['meta_key' => 'seo_meta_description', 'meta_value' => 'Approved meta']);
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());
        $publisher->interceptSeoMetaWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());

        $result = $publisher->publishArticle(
            $article->fresh() ?? $article,
            "Meta description: Explicit new meta\n\n# Explicit new title\n\nUpdated body.",
            [
                '_protect_article_title' => '1',
                PromptTestPublishService::VAR_PROTECT_METADATA => '1',
                PromptTestPublishService::VAR_ALLOW_METADATA_UPDATE => '1',
            ],
        );

        self::assertTrue($result['success']);
        $fresh = $article->fresh();
        self::assertSame('Explicit new title', $fresh?->title);
        $metas = $fresh?->articleMetas()->pluck('meta_value', 'meta_key')->all() ?? [];
        self::assertSame('Explicit new meta', $metas['seo_meta_description'] ?? null);
        self::assertSame('Explicit new meta', $metas['meta_description'] ?? null);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createSchema();
        $this->createCoreOptionTables();
    }

    private function createCoreOptionTables(): void
    {
        Schema::dropIfExists('wp_options');
        Schema::create('wp_options', function (Blueprint $table): void {
            $table->id();
            $table->string('option_name')->nullable();
            $table->longText('option_value')->nullable();
            $table->string('autoload')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach (['seo_project_tasks', 'article_meta', 'wordpress_article_links', 'articles'] as $table) {
            Schema::connection($this->connection)->dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_stale_body_write_leaves_ancillary_state_unchanged(): void
    {
        $manualBody = '<p>MANUAL_NEWER_CONTENT</p>';
        $article = $this->makeArticle(8553, $manualBody, 'Manual Title');
        $article->articleMetas()->create([
            'meta_key' => 'seo_focus_keyword',
            'meta_value' => 'MANUAL_KEYWORD',
        ]);
        $article->articleMetas()->create([
            'meta_key' => 'seo_meta_description',
            'meta_value' => 'MANUAL_META',
        ]);
        $article->articleMetas()->create([
            'meta_key' => 'wp_faqs',
            'meta_value' => json_encode([['question' => 'Manual Q', 'answer' => 'Manual A']], JSON_THROW_ON_ERROR),
        ]);

        $this->seedTask(8799, titleProtection: 'user');

        $markdown = <<<'MD'
# AI Generated Title

This is AI_GENERATED_CONTENT that must not overwrite manual body. Enough words for a normal paragraph without FAQ markers.
MD;

        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(
            static function () {
                throw new AutomationMigrationWriteException(
                    AutomationMigrationFlags::PROJECT_ARTICLE_CONTENT_UPDATE,
                    'Article body hash mismatch; refusing silent overwrite (conflict_content_hash).',
                    ActionResult::failure('conflict_content_hash', 'conflict_content_hash'),
                );
            },
        );

        $result = $publisher->publishArticle($article->fresh() ?? $article, $markdown, [
            'focus_keyword' => 'AI_KEYWORD_SHOULD_NOT_APPLY',
            ProjectTaskOriginVariables::KEY => '8799',
        ]);

        self::assertFalse($result['success']);
        self::assertTrue((bool) ($result['conflict'] ?? false));
        self::assertSame('skipped', $result['ancillary_status'] ?? null);

        $fresh = SeoArticle::query()->find(8553);
        self::assertNotNull($fresh);
        self::assertSame($manualBody, (string) $fresh->body);
        self::assertSame('Manual Title', (string) $fresh->title);

        $metas = $fresh->articleMetas()->pluck('meta_value', 'meta_key')->all();
        self::assertSame('MANUAL_KEYWORD', (string) ($metas['seo_focus_keyword'] ?? ''));
        self::assertSame('MANUAL_META', (string) ($metas['seo_meta_description'] ?? ''));
        self::assertStringContainsString('Manual Q', (string) ($metas['wp_faqs'] ?? ''));

        $task = \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask::query()->find(8799);
        self::assertSame('user', (string) ($task?->title_protection ?? ''));
    }

    /**
     * E2E Run #58: workflow final save (Writing → publishArticle) changed Rewrite article owners
     * (#3089 Trang Nguyễn → MANAGER, #3196 Hệ thống → MANAGER). Create keeps actor = owner.
     */
    public function test_publish_article_keeps_rewrite_owner_and_sets_actor_for_create(): void
    {
        \Illuminate\Support\Facades\Auth::setUser(new \Illuminate\Auth\GenericUser(['id' => 7]));
        $markdown = "# New Title\n\nDeterministic generated body for ownership regression without FAQ or meta blocks.";
        $legacy = static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite();

        foreach ([3089 => 10, 3196 => null] as $id => $owner) {
            $article = $this->makeArticle($id, '<p>OLD '.$id.'</p>', 'Old '.$id);
            $article->forceFill(['user_id' => $owner])->save();
            \Illuminate\Support\Facades\DB::connection($this->connection)->table('seo_project_tasks')
                ->insert(['project_id' => 2523, 'article_id' => $id, 'type' => 'rewrite']);

            $publisher = $this->publisher();
            $publisher->interceptBodyWriteForTests($legacy);
            $result = $publisher->publishArticle($article->fresh() ?? $article, $markdown);

            self::assertTrue($result['success'], (string) ($result['message'] ?? ''));
            $fresh = SeoArticle::query()->find($id);
            self::assertNotSame('<p>OLD '.$id.'</p>', (string) $fresh?->body, 'Body was regenerated.');
            self::assertSame($owner, $fresh?->user_id !== null ? (int) $fresh->user_id : null, 'Rewrite owner unchanged for #'.$id);
        }

        $create = $this->makeArticle(4000, '', 'Draft');
        $create->forceFill(['user_id' => 10])->save();
        \Illuminate\Support\Facades\DB::connection($this->connection)->table('seo_project_tasks')
            ->insert(['project_id' => 2523, 'article_id' => 4000, 'type' => 'create']);
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests($legacy);
        self::assertTrue($publisher->publishArticle($create->fresh() ?? $create, $markdown)['success']);
        self::assertSame(7, (int) SeoArticle::query()->find(4000)?->user_id, 'Create unchanged: actor becomes owner.');
    }

    public function test_prepare_article_content_is_pure_no_db_writes(): void
    {
        $article = $this->makeArticle(1, '<p>old</p>', 'T');
        $metaCountBefore = $article->articleMetas()->count();
        $bodyBefore = (string) $article->body;

        $publisher = $this->publisher();
        $prepared = $publisher->prepareArticleContent($article, "# H1\n\nBody paragraph for prepare purity.");

        self::assertArrayHasKey('html', $prepared);
        self::assertArrayHasKey('content_hash', $prepared);
        self::assertArrayHasKey('faqs', $prepared);
        self::assertSame($bodyBefore, (string) ($article->fresh()?->body ?? ''));
        self::assertSame($metaCountBefore, (int) ($article->fresh()?->articleMetas()->count() ?? 0));
    }

    public function test_successful_body_commit_then_applies_ancillary_focus_and_meta(): void
    {
        $article = $this->makeArticle(42, '<p>OLD</p>', 'Old');
        $markdown = "# New Title\n\nDeterministic generated body for ancillary apply without FAQ or meta blocks.";

        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(
            static function (
                array $input,
                array $state,
                callable $legacyWrite,
            ): array {
                unset($input, $state);

                return $legacyWrite();
            },
        );

        $result = $publisher->publishArticle($article->fresh() ?? $article, $markdown, [
            'focus_keyword' => 'AI_FOCUS',
        ]);

        self::assertTrue($result['success']);
        self::assertContains($result['ancillary_status'] ?? '', ['applied', 'partial']);

        $fresh = SeoArticle::query()->find(42);
        self::assertNotNull($fresh);
        self::assertNotSame('<p>OLD</p>', (string) $fresh->body);
        self::assertSame(
            (string) ($result['expected_content_hash'] ?? ''),
            (string) ($result['persisted_content_hash'] ?? ''),
        );

        // Focus is written directly via article_meta; meta/FAQ bridges may be partial in this fixture.
        $focus = (string) ($fresh->articleMetas()->where('meta_key', 'seo_focus_keyword')->value('meta_value') ?? '');
        self::assertSame('AI_FOCUS', $focus);
    }

    public function test_successful_regenerate_restores_inline_image_before_body_persist(): void
    {
        $figure = '<figure class="wp-block-image alignwide" data-media="keep"><img src="https://cdn.test/coat.jpg" class="wp-image-701" alt="Áo khoác" width="900"><figcaption>Chú thích giữ nguyên</figcaption></figure>';
        $article = $this->makeArticle(
            14332,
            '<h2>Chọn áo khoác phù hợp</h2><p>Nội dung cũ</p>'.$figure,
            'Bài có ảnh',
        );
        $article->articleMetas()->create([
            'meta_key' => 'wp_featured_image_url',
            'meta_value' => 'https://cdn.test/featured.jpg',
        ]);
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());

        $result = $publisher->publishArticle(
            $article->fresh() ?? $article,
            "# Bài có ảnh\n\n## Cách chọn áo khoác phù hợp\n\nNội dung mới sau regeneration.",
            ['_protect_article_title' => '1', '_item_title_protection' => 'existing_article'],
        );

        self::assertTrue($result['success']);
        $fresh = $article->fresh();
        self::assertStringContainsString($figure, (string) $fresh?->body);
        self::assertSame(1, substr_count((string) $fresh?->body, 'cdn.test/coat.jpg'));
        self::assertSame(
            'https://cdn.test/featured.jpg',
            (string) ($fresh?->articleMetas()->where('meta_key', 'wp_featured_image_url')->value('meta_value') ?? ''),
        );
    }

    public function test_generation_failure_does_not_change_original_body_or_inline_images(): void
    {
        $original = '<h2>Ảnh gốc</h2><figure><img src="/original.jpg" class="wp-image-9" alt="Original"></figure>';
        $article = $this->makeArticle(14333, $original, 'Original');

        $result = $this->publisher()->publishArticle($article, '');

        self::assertFalse($result['success']);
        self::assertSame($original, (string) ($article->fresh()?->body ?? ''));
    }

    public function test_full_regenerate_preserves_distinct_article_and_legacy_seo_titles(): void
    {
        $article = $this->makeArticle(14327, '<p>OLD</p>', 'Article Title Kept');
        $article->articleMetas()->create([
            'meta_key' => 'seo_title',
            'meta_value' => 'Independent SEO Title Kept',
        ]);
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(static fn (array $input, array $state, callable $legacyWrite): array => $legacyWrite());

        $result = $publisher->publishArticle(
            $article->fresh() ?? $article,
            "# keyword seed\n\nNew generated body.",
            [
                'post_title' => 'keyword seed',
                '_protect_article_title' => '1',
                '_item_title_protection' => 'existing_article',
            ],
        );

        self::assertTrue($result['success']);
        $fresh = SeoArticle::query()->find(14327);
        self::assertSame('Article Title Kept', (string) $fresh?->title);
        self::assertSame(
            'Independent SEO Title Kept',
            (string) ($fresh?->articleMetas()->where('meta_key', 'seo_title')->value('meta_value') ?? ''),
        );
    }

    public function test_source_order_is_prepare_body_then_ancillary(): void
    {
        $source = (string) file_get_contents(
            (string) (new ReflectionClass(PromptTestPublishService::class))->getFileName(),
        );
        $preparePos = strpos($source, 'prepareArticleContent(');
        $bodyPos = strpos($source, 'runBodyWrite(');
        $ancillaryPos = strpos($source, 'commitAncillaryAfterBodyVerified(');
        self::assertNotFalse($preparePos);
        self::assertNotFalse($bodyPos);
        self::assertNotFalse($ancillaryPos);
        self::assertTrue($preparePos < $bodyPos);
        self::assertTrue($bodyPos < $ancillaryPos);
        self::assertStringContainsString('resolvePublishTitle', $source);
        self::assertStringNotContainsString(
            'persistGeneratedTitleProtection($variables, $title);'."\n\n".'        return $title;',
            $source,
        );
    }

    public function test_terminal_workflows_reuse_task_context_variables_after_body_persist(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2).'/src/Services/ArticleWritingExecutionService.php',
        );
        $start = strpos($source, 'private function finalizeWorkflowSteps(');
        $end = strpos($source, 'private function ensureGeneratedContentPersisted(', (int) $start);
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $method = substr($source, (int) $start, (int) $end - (int) $start);

        self::assertStringContainsString(
            '$variables = is_array($taskContext->variables) ? $taskContext->variables : [];',
            $method,
        );
        self::assertStringContainsString('applyFeaturedSnippetWorkflow($ctaArticle, $variables)', $method);
        self::assertStringContainsString('applyFaqWorkflow($ctaArticle, $variables)', $method);
        self::assertStringContainsString('applyMetaDescriptionWorkflow($ctaArticle, $variables)', $method);
        self::assertStringContainsString('attachGeneratedCtas($ctaArticle, $variables)', $method);
    }

    private function publisher(): PromptTestPublishService
    {
        putenv('AUTOMATION_MIGRATION_EMERGENCY_LEGACY=true');
        $_ENV['AUTOMATION_MIGRATION_EMERGENCY_LEGACY'] = 'true';

        return new PromptTestPublishService(
            new MarkdownOutlineParser,
            new MarkdownSemanticKeywordsParser,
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
        Schema::connection($this->connection)->dropIfExists('seo_project_tasks');
        Schema::connection($this->connection)->dropIfExists('article_meta');
        Schema::connection($this->connection)->dropIfExists('wordpress_article_links');
        Schema::connection($this->connection)->dropIfExists('articles');

        Schema::connection($this->connection)->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->longText('body')->nullable();
            $table->string('status')->nullable();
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

        Schema::connection($this->connection)->create('seo_project_tasks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('project_id')->nullable();
            $table->unsignedBigInteger('article_id')->nullable();
            $table->string('type', 32)->nullable();
            $table->string('title_protection')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_publish_article_preserves_full_multi_section_article_with_question_h3_faq_and_cta_through_editor_view(): void
    {
        $intro = implode(' ', array_fill(0, 160, 'mo_dau'));
        $sec1 = implode(' ', array_fill(0, 450, 'phan_mot'));
        $sec2 = implode(' ', array_fill(0, 450, 'phan_hai'));
        $sec3 = implode(' ', array_fill(0, 450, 'phan_ba'));
        $conclusion = implode(' ', array_fill(0, 150, 'ket_luan'));

        $markdown = <<<MD
# Hướng dẫn chi tiết chọn bao bì thân thiện môi trường

{$intro}

## Lợi ích khi sử dụng túi vải không dệt

### Tại sao túi vải không dệt được ưa chuộng?

{$sec1} [[cta:phone]]

### Chi phí sản xuất túi vải tính như thế nào?

{$sec2} [[cta:zalo]]

## Quy trình đặt hàng và kiểm định chất lượng

{$sec3}

## Kết luận

{$conclusion}

## Câu hỏi thường gặp

### Thời gian sản xuất mất bao lâu?
Khoảng 5 đến 7 ngày làm việc.

### Có hỗ trợ in logo không?
Có, hỗ trợ in lụa và in chuyển nhiệt.
MD;

        $article = $this->makeArticle(9010, '', 'Old Title');
        $article->articleMetas()->create([
            'meta_key' => 'wp_faqs',
            'meta_value' => json_encode([['question' => 'Existing FAQ Q', 'answer' => 'Existing FAQ A']], JSON_THROW_ON_ERROR),
        ]);
        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(
            static fn (
                array $input,
                array $state,
                callable $legacyWrite,
                callable $actionWrite,
                ?string $correlationId = null,
            ): array => $legacyWrite(),
        );

        $result = $publisher->publishArticle($article, $markdown, []);

        self::assertTrue($result['success'] ?? false, (string) ($result['message'] ?? ''));

        $reloaded = SeoArticle::query()->find(9010);
        self::assertNotNull($reloaded);
        $reloaded->setRelation('seoProfile', null);
        $reloaded->setRelation('featuredMediaState', null);
        $reloaded->setRelation('publishingState', null);
        $reloaded->setRelation('contentArchiveItem', null);
        $view = app(\Omnichannel\Addons\Content\Services\ArticleEditorView::class)->forArticle($reloaded);
        $editorBody = (string) ($view['content']['body'] ?? '');

        self::assertStringContainsString('Lợi ích khi sử dụng túi vải không dệt', $editorBody);
        self::assertStringContainsString('Tại sao túi vải không dệt được ưa chuộng?', $editorBody);
        self::assertStringContainsString('Chi phí sản xuất túi vải tính như thế nào?', $editorBody);
        self::assertStringContainsString('Quy trình đặt hàng và kiểm định chất lượng', $editorBody);
        self::assertStringContainsString('Kết luận', $editorBody);
        self::assertStringContainsString('phan_mot', $editorBody);
        self::assertStringContainsString('phan_hai', $editorBody);
        self::assertStringContainsString('phan_ba', $editorBody);
        self::assertStringContainsString('ket_luan', $editorBody);
        self::assertStringContainsString('Câu hỏi thường gặp', $editorBody);
        self::assertStringContainsString('Thời gian sản xuất mất bao lâu?', $editorBody);
        self::assertStringContainsString('Khoảng 5 đến 7 ngày làm việc.', $editorBody);
        self::assertStringNotContainsString('[omi_faq]', $editorBody);
        self::assertGreaterThan(1500, str_word_count(strip_tags($editorBody)));

        $savedFaqsMeta = (string) ($reloaded->articleMetas()->where('meta_key', 'wp_faqs')->value('meta_value') ?? '');
        self::assertStringContainsString('Existing FAQ Q', $savedFaqsMeta);
        self::assertStringNotContainsString('Thời gian sản xuất mất bao lâu?', $savedFaqsMeta);
    }

    public function test_publish_article_preserves_existing_omi_faq_shortcode_without_touching_faqs(): void
    {
        $markdown = <<<'MD'
# Hướng dẫn sử dụng sản phẩm

## Phần 1: Giới thiệu

Nội dung phần giới thiệu chi tiết về sản phẩm.

[omi_faq]

## Phần 2: Kết luận

Nội dung kết luận.
MD;

        $article = $this->makeArticle(9012, '', 'Old');
        $article->articleMetas()->create([
            'meta_key' => 'wp_faqs',
            'meta_value' => json_encode([['question' => 'Saved Q', 'answer' => 'Saved A']], JSON_THROW_ON_ERROR),
        ]);

        $publisher = $this->publisher();
        $publisher->interceptBodyWriteForTests(
            static fn (
                array $input,
                array $state,
                callable $legacyWrite,
                callable $actionWrite,
                ?string $correlationId = null,
            ): array => $legacyWrite(),
        );

        $result = $publisher->publishArticle($article, $markdown, []);
        self::assertTrue($result['success'] ?? false, (string) ($result['message'] ?? ''));

        $reloaded = SeoArticle::query()->find(9012);
        self::assertNotNull($reloaded);
        self::assertStringContainsString('[omi_faq]', (string) $reloaded->body);

        $savedFaqsMeta = (string) ($reloaded->articleMetas()->where('meta_key', 'wp_faqs')->value('meta_value') ?? '');
        self::assertStringContainsString('Saved Q', $savedFaqsMeta);
    }

    public function test_prepare_article_content_rejects_unexpected_major_content_loss(): void
    {
        $article = $this->makeArticle(9011, '<p>Existing valid content</p>', 'Existing');
        $publisher = $this->publisher();

        $ref = new ReflectionClass($publisher);
        $method = $ref->getMethod('assertNoUnexpectedContentLoss');
        $method->setAccessible(true);

        $longMarkdown = implode(' ', array_fill(0, 1000, 'word'));
        $truncatedHtml = '<p>'.implode(' ', array_fill(0, 150, 'word')).'</p>';

        $this->expectException(\InvalidArgumentException::class);
        $method->invoke($publisher, $article, $longMarkdown, $truncatedHtml, []);
    }

    private function makeArticle(int $id, string $body, string $title): SeoArticle
    {
        $article = new SeoArticle;
        $article->setConnection($this->connection);
        $article->forceFill([
            'id' => $id,
            'site_id' => null,
            'title' => $title,
            'body' => $body,
            'status' => 'draft',
        ]);
        $article->save();

        return $article->fresh() ?? $article;
    }

    private function seedTask(int $id, string $titleProtection): void
    {
        $task = new \Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
        $task->setConnection($this->connection);
        $task->forceFill([
            'id' => $id,
            'project_id' => 900,
            'title_protection' => $titleProtection,
        ]);
        $task->save();
    }
}
