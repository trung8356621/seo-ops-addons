<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Services\LanguageRepair\ArticleLanguageIssueScanService;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageIssueFeatureFlags;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairQueueService;
use Omnichannel\Addons\Content\Services\LanguageRepair\UnexpectedUnicodeScriptDetector;
use Tests\TestCase;

final class ArticleLanguageIssueQueueIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('language-repair.detection_enabled', true);
        config()->set('language-repair.shadow_mode', true);
        config()->set('language-repair.non_blocking', false);
        config()->set('language-repair.batch_threshold', 6);

        $schema = Schema::connection('omi_seo_ai');
        $schema->dropIfExists('seo_article_language_issues');
        $schema->dropIfExists('seo_article_language_repair_batches');
        $schema->create('seo_article_language_repair_batches', function (Blueprint $table): void {
            $table->id();
            $table->string('target_language');
            $table->string('routing_owner_type')->default('site');
            $table->unsignedBigInteger('routing_owner_id')->nullable();
            $table->string('security_scope')->default('default');
            $table->string('status')->default('pending');
            $table->unsignedInteger('issue_count')->default(0);
            $table->boolean('forced')->default(false);
            $table->unsignedBigInteger('prompt_result_id')->nullable();
            $table->unsignedInteger('lock_version')->default(0);
            $table->timestamps();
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

    public function test_post_persist_scan_records_blocks_idempotently_and_marks_stale(): void
    {
        $article = $this->article(14325);
        $html = '<h2>Tiêu đề sạch</h2><p>Mẫu 変 hình robot.</p><ul><li>mồ hôi浸湿 áo</li></ul>'
            .'<table><tr><td>nhưng放弃 đệm lưng</td></tr></table>';
        $scanner = $this->scanner();

        $first = $scanner->scan($article, $html, ['project_run_id' => 978, 'prompt_result_id' => 5468]);
        $second = $scanner->scan($article, $html, ['project_run_id' => 978, 'prompt_result_id' => 5468]);

        self::assertSame(3, $first['issue_count']);
        self::assertSame(3, $second['issue_count']);
        self::assertSame(3, DB::connection('omi_seo_ai')->table('seo_article_language_issues')->count());
        self::assertSame(['li', 'p', 'td'], DB::connection('omi_seo_ai')
            ->table('seo_article_language_issues')->orderBy('block_type')->pluck('block_type')->all());
        self::assertSame($html, $html, 'detection must not mutate source content');

        $scanner->scan($article, '<p>Nội dung đã thay đổi và sạch.</p>');
        self::assertSame(3, DB::connection('omi_seo_ai')
            ->table('seo_article_language_issues')->where('status', 'stale')->count());
    }

    public function test_threshold_only_marks_group_eligible_and_never_creates_or_dispatches_batch(): void
    {
        $scanner = $this->scanner();
        for ($id = 1; $id <= 6; $id++) {
            $scanner->scan($this->article($id), '<p>Bài '.$id.' có mẫu 変 hình.</p>');
        }

        $groups = (new LanguageRepairQueueService())->pendingGroups();
        self::assertCount(1, $groups);
        self::assertSame(6, $groups[0]['pending_issue_count']);
        self::assertSame(6, $groups[0]['article_count']);
        self::assertTrue($groups[0]['eligible']);
        self::assertTrue((new LanguageRepairQueueService())->isEligible(1, true));
        self::assertSame(0, DB::connection('omi_seo_ai')->table('seo_article_language_repair_batches')->count());
    }

    public function test_run_985_local_drift_persists_complete_sentences_before_non_blocking_is_enabled(): void
    {
        self::assertFalse((new LanguageIssueFeatureFlags())->nonBlockingEnabled());
        $firstSentence = 'Màu be, xám nhạt, pastel lại mở rộng視野, đặc biệt khi diện cả set monochrome sáng từ đầu đến chân.';
        $secondSentence = 'Áp dụng mẹo mix đồ cho nam giới gầy: áo có cấu trúc + quần ישר + phụ kiện tối giản sẽ cân đối toàn bộ hình thể.';
        $result = $this->scanner()->scan(
            $this->article(4257),
            '<p>'.$firstSentence.'</p><p>'.$secondSentence.'</p>',
            ['project_run_id' => 985, 'prompt_result_id' => 5539],
        );

        self::assertSame(2, $result['issue_count']);
        $issues = DB::connection('omi_seo_ai')->table('seo_article_language_issues')->orderBy('id')->get();
        self::assertSame([$firstSentence, $secondSentence], $issues->pluck('source_text')->all());
        self::assertSame([985, 985], $issues->pluck('generation_run_id')->all());
        self::assertSame([5539, 5539], $issues->pluck('prompt_result_id')->all());
    }

    private function scanner(): ArticleLanguageIssueScanService
    {
        return new ArticleLanguageIssueScanService(
            new UnexpectedUnicodeScriptDetector(),
            new LanguageIssueFeatureFlags(),
        );
    }

    private function article(int $id): SeoArticle
    {
        $article = new SeoArticle();
        $article->setRawAttributes([
            'id' => $id,
            'site_id' => 4,
            'title' => 'Bài kiểm thử',
            'language' => 'vi',
        ]);
        $article->exists = true;

        return $article;
    }
}
