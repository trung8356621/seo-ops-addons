<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaAutomationService;
use Omnichannel\Addons\Content\Services\CtaAutomation\CtaBlockRenderer;
use Omnichannel\Addons\Content\Services\LanguageRepair\ArticleLanguageIssueScanService;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regression: Article #14425 (Run 1010). The Writing publish scan recorded p[2]… before the generated
 * CTA terminal inserted `<div class="seo-managed-cta"><p>…</p></div>` after the intro, so every
 * stored locator pointed one paragraph early and content_fingerprint no longer matched the body.
 */
final class LanguageIssueRescanAfterCtaTest extends TestCase
{
    private const CONNECTION = 'omi_seo_ai';

    private const WRITING_BODY = '<p>Người đọc đang tìm cách kết hợp outfit retro túi vải thủ công.</p>'
        .'<h2>Đặc điểm thẩm mỹ</h2>'
        .'<p>Đường may اليد (hand‑stitched) hiện rõ nét, tạo điểm nhấn thủ công.</p>'
        .'<p>Độ bền cao nhờ đường may khâu kép, viền補 강 (reinforced) giúp túi chịu tải.</p>'
        .'<p>Phối cùng blazer tweed tạo sự đối比 hài hòa.</p>';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('language-repair.detection_enabled', true);
        config()->set('language-repair.shadow_mode', true);
        config()->set('language-repair.non_blocking', true);
        $this->createSchema();
    }

    protected function tearDown(): void
    {
        foreach (['seo_article_language_issues', 'wordpress_article_links', 'articles'] as $table) {
            Schema::connection(self::CONNECTION)->dropIfExists($table);
        }
        parent::tearDown();
    }

    public function test_cta_insertion_shift_is_corrected_by_rescanning_the_persisted_body(): void
    {
        $article = $this->persistArticle(14425, self::WRITING_BODY);
        $this->scanner()->scan($article, self::WRITING_BODY, ['project_run_id' => 1010]);
        self::assertSame(['p[2]', 'p[3]', 'p[4]'], $this->pendingLocators(14425));

        $this->persistCtaLikeTheTerminal($article);
        $this->invokeCtaRefresh($article);

        $persistedBody = (string) DB::connection(self::CONNECTION)->table('articles')->where('id', 14425)->value('body');
        self::assertStringContainsString('seo-managed-cta', $persistedBody);
        self::assertSame(['p[3]', 'p[4]', 'p[5]'], $this->pendingLocators(14425), 'locators follow the CTA <p> shift');

        $pending = $this->issues(14425, 'pending');
        self::assertSame(
            [hash('sha256', $persistedBody)],
            array_values(array_unique($pending->pluck('content_fingerprint')->all())),
            'pending fingerprints describe the persisted body',
        );
        self::assertSame([1010, 1010, 1010], $pending->pluck('generation_run_id')->map(fn ($v) => (int) $v)->all());
        self::assertSame(
            [['اليد'], ['補', '강'], ['比']],
            $pending->pluck('foreign_tokens')->map(fn ($v) => json_decode((string) $v, true))->all(),
            'every previously detected token is still represented',
        );
        self::assertSame(3, $this->issues(14425, 'stale')->count(), 'pre-CTA rows are retired, not duplicated');
    }

    public function test_repeated_rescans_are_idempotent(): void
    {
        $article = $this->persistArticle(14427, self::WRITING_BODY);
        $this->persistCtaLikeTheTerminal($article);
        $service = app(ArticleLanguageIssueScanService::class);

        $first = $service->rescanPersistedBody($article, ['source' => 'manual_rescan']);
        $ids = $this->issues(14427, 'pending')->pluck('id')->all();
        $second = $service->rescanPersistedBody($article, ['source' => 'manual_rescan']);

        self::assertSame(3, $first['issue_count']);
        self::assertSame($first['content_fingerprint'], $second['content_fingerprint']);
        self::assertSame($ids, $this->issues(14427, 'pending')->pluck('id')->all());
        self::assertSame(3, DB::connection(self::CONNECTION)->table('seo_article_language_issues')->count());
    }

    public function test_rescan_respects_disabled_detection_flag(): void
    {
        config()->set('language-repair.detection_enabled', false);
        $article = $this->persistArticle(14428, self::WRITING_BODY);

        $result = app(ArticleLanguageIssueScanService::class)->rescanPersistedBody($article);

        self::assertFalse($result['scanned']);
        self::assertSame(0, DB::connection(self::CONNECTION)->table('seo_article_language_issues')->count());
    }

    public function test_cta_step_survives_a_failing_language_scan(): void
    {
        $article = $this->persistArticle(14429, self::WRITING_BODY);
        Schema::connection(self::CONNECTION)->dropIfExists('seo_article_language_issues');
        Log::spy();

        $this->invokeCtaRefresh($article);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => $message === 'writing.language_issue.rescan_after_cta_failed')
            ->once();
    }

    public function test_generated_cta_refreshes_issues_only_after_the_body_write(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/CtaAutomation/CtaAutomationService.php');
        $method = substr($source, (int) strpos($source, 'private function attachGeneratedClaimed'));
        $save = strpos($method, '$article->save();');
        $refresh = strpos($method, '$this->refreshLanguageIssuesAfterCta(');

        self::assertNotFalse($save);
        self::assertNotFalse($refresh);
        self::assertGreaterThan($save, $refresh);
    }

    private function persistCtaLikeTheTerminal(SeoArticle $article): void
    {
        $renderer = new CtaBlockRenderer();
        $block = $renderer->blockHtml(
            'cta_001',
            'section_1',
            'product_discovery',
            'website',
            'generated',
            'Khám phá bộ sưu tập túi vải handmade tại [website].',
            'soft',
        );
        // Editor-normalized managed CTA blocks carry their text in a paragraph (as parsed for #14425),
        // which is what shifts the following <p> ordinals.
        $block = (string) preg_replace('/^(<div\b[^>]*>)(.*)(<\/div>)$/s', '$1<p>$2</p>$3', $block);
        $applied = $renderer->apply((string) $article->body, [
            ['id' => 'insert_cta_001', 'kind' => 'insert', 'section_id' => 'section_1', 'placement_id' => 'cta_001', 'html' => $block],
        ]);
        self::assertTrue($applied['ok']);
        self::assertStringContainsString('<p>[seo_ops_cta', (string) $applied['html']);

        $article->body = (string) $applied['html'];
        $article->save();
    }

    private function invokeCtaRefresh(SeoArticle $article): void
    {
        $method = new ReflectionMethod(CtaAutomationService::class, 'refreshLanguageIssuesAfterCta');
        $method->setAccessible(true);
        $method->invoke(app(CtaAutomationService::class), $article, 'cta-run-test');
    }

    private function scanner(): ArticleLanguageIssueScanService
    {
        return app(ArticleLanguageIssueScanService::class);
    }

    /** @return list<string> */
    private function pendingLocators(int $articleId): array
    {
        return $this->issues($articleId, 'pending')->pluck('block_locator')->all();
    }

    private function issues(int $articleId, string $status): \Illuminate\Support\Collection
    {
        return DB::connection(self::CONNECTION)->table('seo_article_language_issues')
            ->where('article_id', $articleId)
            ->where('status', $status)
            ->orderBy('id')
            ->get();
    }

    private function persistArticle(int $id, string $body): SeoArticle
    {
        DB::connection(self::CONNECTION)->table('articles')->insert([
            'id' => $id,
            'site_id' => 5,
            'title' => 'Cách phối đồ phong cách vintage với túi vải thủ công',
            'language' => 'vi',
            'body' => $body,
            'status' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return SeoArticle::query()->findOrFail($id);
    }

    private function createSchema(): void
    {
        $schema = Schema::connection(self::CONNECTION);
        $schema->dropIfExists('seo_article_language_issues');
        $schema->dropIfExists('wordpress_article_links');
        $schema->dropIfExists('articles');
        $schema->create('wordpress_article_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id');
            $table->unsignedBigInteger('wp_post_id')->nullable();
            $table->timestamps();
        });
        $schema->create('articles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('title')->nullable();
            $table->string('slug')->nullable();
            $table->string('language')->nullable();
            $table->longText('body')->nullable();
            $table->string('status')->nullable();
            $table->unsignedInteger('document_version')->default(1);
            $table->json('editor_document')->nullable();
            $table->string('editor_document_hash')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('seo_article_language_issues', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('article_id');
            $table->unsignedBigInteger('site_id')->nullable();
            $table->string('target_language');
            $table->string('routing_owner_type')->default('site');
            $table->unsignedBigInteger('routing_owner_id')->nullable();
            $table->string('security_scope')->default('default');
            $table->string('block_type');
            $table->string('block_locator');
            $table->text('source_text');
            $table->json('detected_scripts');
            $table->json('foreign_tokens');
            $table->string('confidence')->default('high');
            $table->char('content_fingerprint', 64);
            $table->char('issue_fingerprint', 64)->unique();
            $table->uuid('last_scan_uuid');
            $table->unsignedBigInteger('generation_run_id')->nullable();
            $table->unsignedBigInteger('prompt_result_id')->nullable();
            $table->unsignedBigInteger('repair_batch_id')->nullable();
            $table->string('status')->default('pending');
            $table->text('repair_output')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamp('last_detected_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }
}
