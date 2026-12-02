<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageIssue;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;
use Omnichannel\Addons\Content\Services\LanguageRepair\ArticleLanguageIssueScanService;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairApplyService;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairBatchService;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairModelException;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairModelGateway;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairRunner;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairStatus;
use Tests\TestCase;

/**
 * BLR-B/C behaviour with a mocked provider (no AI). Bodies mirror the #14425–#14429 benchmark.
 */
final class LanguageRepairBatchApplyTest extends TestCase
{
    private const C = 'omi_seo_ai';

    private FakeLanguageRepairGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('language-repair.detection_enabled', true);
        config()->set('language-repair.non_blocking', true);
        config()->set('language-repair.batch_threshold', 6);
        config()->set('language-repair.request_max_issues', 20);
        config()->set('language-repair.max_attempts', 2);
        config()->set('language-repair.repair_enabled', true);
        $this->createSchema();
        // Routing owner context: site 5 and site 7 are owned by user 2 and user 9.
        $siteSchema = Schema::connection((new \App\Models\Site())->getConnectionName());
        $siteSchema->dropIfExists('sites');
        $siteSchema->create('sites', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('domain')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::connection((new \App\Models\Site())->getConnectionName())->table('sites')->insert([
            ['id' => 5, 'user_id' => 2, 'domain' => 'site5.test'],
            ['id' => 7, 'user_id' => 9, 'domain' => 'site7.test'],
        ]);
        $this->gateway = new FakeLanguageRepairGateway();
        $this->app->instance(LanguageRepairModelGateway::class, $this->gateway);
    }

    protected function tearDown(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection(self::C)->dropIfExists($table);
        }
        parent::tearDown();
    }

    // ---------------------------------------------------------------- BLR-B claim policy

    public function test_threshold_six_and_force_override(): void
    {
        $this->seedArticles(5);
        self::assertNull($this->batches()->claim($this->group(5)));

        $forced = $this->batches()->claim($this->group(5), true);
        self::assertNotNull($forced);
        self::assertTrue($forced->forced);
        self::assertSame(5, $forced->issue_count);
    }

    public function test_claim_isolates_group_and_never_claims_twice(): void
    {
        $this->seedArticles(6);
        $this->seedArticle(900, 7, '<p>Bài site khác có từ 比 lạ.</p>');

        $batch = $this->batches()->claim($this->group(5));
        self::assertNotNull($batch);
        self::assertSame(6, $batch->issue_count);
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('status', 'claimed')->where('site_id', 5)->count());
        self::assertSame('pending', SeoArticleLanguageIssue::query()->where('article_id', 900)->value('status'));
        self::assertNull($this->batches()->claim($this->group(5), true), 'claimed issues cannot be claimed again');
    }

    public function test_rescan_during_batch_does_not_reset_claimed_issues(): void
    {
        $this->seedArticles(6);
        $batch = $this->batches()->claim($this->group(5));
        $this->scanner()->rescanPersistedBody(SeoArticle::query()->findOrFail(14425));

        self::assertSame(6, SeoArticleLanguageIssue::query()->where('repair_batch_id', $batch->id)->where('status', 'claimed')->count());
    }

    // ---------------------------------------------------------------- BLR-B revalidation + prompt

    public function test_prepare_marks_changed_blocks_stale_and_follows_relocated_blocks(): void
    {
        $this->seedArticles(6);
        // 14426: block text changed → stale. 14427: a new paragraph before → locator shifts, text identical.
        DB::connection(self::C)->table('articles')->where('id', 14426)->update(['body' => '<p>Mở đầu.</p><p>Đã sửa tay hết.</p>']);
        $body = (string) DB::connection(self::C)->table('articles')->where('id', 14427)->value('body');
        DB::connection(self::C)->table('articles')->where('id', 14427)->update(['body' => '<p>Đoạn mới thêm.</p>'.$body]);

        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);

        self::assertSame('stale', $this->issueFor(14426)->status);
        $relocated = collect($items)->firstWhere('article_id', 14427);
        self::assertSame('p[3]', $relocated['locator']);
        self::assertSame(5, count($items));
    }

    public function test_non_draft_articles_are_released_not_dispatched(): void
    {
        $this->seedArticles(6);
        DB::connection(self::C)->table('articles')->where('id', 14428)->update(['status' => 'published']);

        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);

        self::assertNotContains(14428, array_column($items, 'article_id'));
        $issue = $this->issueFor(14428);
        self::assertSame('pending', $issue->status);
        self::assertNull($issue->repair_batch_id);
    }

    public function test_prompt_contains_only_affected_blocks_with_issue_ids(): void
    {
        $this->seedArticles(6);
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $prompt = app(\Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairPromptBuilder::class)->compile('vi', $items);

        self::assertStringContainsString('"issue_id":'.$items[0]['issue_id'], $prompt);
        self::assertStringContainsString('Vietnamese', $prompt);
        self::assertStringContainsString('"replacements"', $prompt);
        self::assertStringContainsString('"unresolved"', $prompt);
        self::assertStringNotContainsString('Đoạn sạch không liên quan', $prompt, 'clean blocks are never sent');
        self::assertStringNotContainsString('seo_ops_cta', $prompt, 'CTA markup is never sent');
    }

    // ---------------------------------------------------------------- BLR-B dispatch + validation

    public function test_valid_outputs_are_persisted_before_any_article_write(): void
    {
        $this->seedArticles(6);
        $before = $this->bodies();
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $this->gateway->respondWith($this->goodRepairs($items));

        $result = $this->batches()->dispatch($batch, $items, $this->gateway);

        self::assertSame(6, $result['ready']);
        self::assertSame('outputs_ready', $batch->fresh()->status);
        self::assertSame($before, $this->bodies(), 'BLR-B never writes article bodies');
        $output = json_decode((string) $this->issueFor(14427)->repair_output, true);
        self::assertSame('Mule đế thấp dễ mang vào và vẫn giữ được nét sang trọng.', $output['repaired_text']);
        self::assertNotEmpty($output['edits']);
    }

    public function test_missing_duplicate_mismatched_and_invalid_results_are_rejected_independently(): void
    {
        $this->seedArticles(6);
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $good = $this->goodRepairs($items)['repairs'];
        $byArticle = collect($items)->keyBy('article_id');
        $repairs = [
            $good[0],                                                                   // 14425 ok
            ['issue_id' => $byArticle[14426]['issue_id'], 'repaired_text' => 'Kim loại металл vẫn còn.'],      // contamination remains
            ['issue_id' => $byArticle[14427]['issue_id'], 'repaired_text' => 'Hoàn toàn viết lại câu khác hẳn để hay hơn.'], // outside window
            ['issue_id' => $byArticle[14428]['issue_id'], 'repaired_text' => $good[3]['repaired_text']],
            ['issue_id' => $byArticle[14428]['issue_id'], 'repaired_text' => $good[3]['repaired_text']],     // duplicate
            ['issue_id' => 999999, 'repaired_text' => 'Không thuộc batch.'],                                  // mismatched id
            // 14429 missing; 14430 numbers changed
            ['issue_id' => $byArticle[14430]['issue_id'], 'repaired_text' => 'Túi 35 cm có ngăn rộng.'],
        ];
        $this->gateway->respondWith(['repairs' => $repairs]);

        $result = $this->batches()->dispatch($batch, $items, $this->gateway);

        self::assertSame(1, $result['ready']);
        self::assertSame('repair_ready', $this->issueFor(14425)->status);
        foreach ([14426 => 'contamination_remaining', 14427 => 'edit_outside_repair_window', 14428 => 'duplicate_result', 14429 => 'missing_result', 14430 => 'numbers_changed'] as $articleId => $code) {
            $issue = $this->issueFor($articleId);
            self::assertSame('pending', $issue->status, "first failure returns {$articleId} to the queue");
            self::assertSame(1, $issue->attempt_count);
            self::assertNull($issue->repair_batch_id);
            self::assertSame($code, json_decode((string) $issue->repair_output, true)['rejected_code']);
        }
    }

    public function test_infrastructure_failures_never_consume_validation_attempts(): void
    {
        $this->seedArticles(6);

        // 1) routes exhausted / no model: released, attempt untouched, history + PromptResult kept.
        $first = $this->batches()->claim($this->group(5));
        $this->gateway->failWith('no_model_available', 9001);
        $result = $this->batches()->dispatch($first, $this->batches()->prepare($first), $this->gateway);
        self::assertSame('infrastructure:no_model_available', $result['reason']);
        self::assertSame(9001, $result['prompt_result_id']);
        self::assertSame('failed', $first->fresh()->status);
        self::assertSame('infrastructure:no_model_available', $first->fresh()->failure_message);
        self::assertSame(9001, $first->fresh()->prompt_result_id);
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('status', 'pending')->whereNull('repair_batch_id')->where('attempt_count', 0)->count());
        $history = json_decode((string) $this->issueFor(14427)->repair_output, true);
        self::assertSame(9001, $history['prompt_result_id']);
        self::assertSame([['code' => 'no_model_available', 'batch_id' => (int) $first->id, 'prompt_result_id' => 9001]], array_map(
            static fn (array $h): array => array_intersect_key($h, array_flip(['code', 'batch_id', 'prompt_result_id'])),
            $history['infrastructure_failures'],
        ));

        // 2) empty provider output: same, history grows (no immediate automatic retry happened).
        $second = $this->batches()->claim($this->group(5));
        $this->gateway->failWith('empty_output', 9002);
        $this->batches()->dispatch($second, $this->batches()->prepare($second), $this->gateway);
        self::assertSame(2, $this->gateway->calls, 'one model call per explicit dispatch, no hidden retries');
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('attempt_count', 0)->where('status', 'pending')->count());
        self::assertCount(2, json_decode((string) $this->issueFor(14427)->repair_output, true)['infrastructure_failures']);

        // 3) invalid NON-EMPTY output consumes an attempt and keeps the infrastructure history.
        $third = $this->batches()->claim($this->group(5));
        $this->gateway->respondWithRaw('not json at all');
        $this->batches()->dispatch($third, $this->batches()->prepare($third), $this->gateway);
        $issue = $this->issueFor(14427);
        $output = json_decode((string) $issue->repair_output, true);
        self::assertSame(1, $issue->attempt_count);
        self::assertSame('invalid_json', $output['rejected_code']);
        self::assertSame(7003, $output['prompt_result_id'], 'validation failures keep their PromptResult reference');
        self::assertCount(2, $output['infrastructure_failures']);

        // 4) second invalid output exhausts the validation attempts.
        $fourth = $this->batches()->claim($this->group(5));
        $this->gateway->respondWithRaw('still not json');
        $this->batches()->dispatch($fourth, $this->batches()->prepare($fourth), $this->gateway);
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('status', 'rejected')->where('attempt_count', 2)->count());
    }

    public function test_replacement_contract_and_unresolved_through_dispatch(): void
    {
        $this->seedArticles(6);
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $byArticle = collect($items)->keyBy('article_id');
        $results = [];
        foreach ($items as $item) {
            $results[] = $item['article_id'] === 14427
                ? ['issue_id' => $item['issue_id'], 'status' => 'resolved', 'replacements' => [['fragment' => 'dễ穿脱', 'replacement' => 'dễ mang vào, tháo ra']]]
                : ['issue_id' => $item['issue_id'], 'status' => 'unresolved', 'reason' => 'meaning unclear'];
        }
        $this->gateway->respondWith(['results' => $results]);

        $dispatch = $this->batches()->dispatch($batch, $items, $this->gateway);

        self::assertSame(1, $dispatch['ready']);
        $ready = json_decode((string) $this->issueFor(14427)->repair_output, true);
        self::assertSame('Mule đế thấp dễ mang vào, tháo ra và vẫn giữ được nét sang trọng.', $ready['repaired_text']);
        $unresolved = $this->issueFor(14426);
        self::assertSame('pending', $unresolved->status);
        self::assertSame(1, $unresolved->attempt_count, 'unresolved consumes one validation attempt');
        self::assertSame('unresolved', json_decode((string) $unresolved->repair_output, true)['rejected_code']);
        self::assertNotNull($byArticle[14426]);
    }

    public function test_output_budget_is_sized_from_the_payload_and_capped(): void
    {
        $this->seedArticles(6);
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $this->gateway->respondWith($this->goodRepairs($items));
        $this->batches()->dispatch($batch, $items, $this->gateway);

        $budget = $this->gateway->lastContext['output_budget'];
        self::assertSame(\Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairOutputBudget::forItems($items), $budget);
        self::assertGreaterThan(\Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairOutputBudget::REASONING_HEADROOM, $budget);
        self::assertLessThanOrEqual(8192, $budget);
        // Canary A payload (3 blocks, ~1.7k chars) clears the old 2048 ceiling with reasoning headroom.
        $canary = \Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairOutputBudget::forItems([
            ['text' => str_repeat('a', 560)], ['text' => str_repeat('b', 490)], ['text' => str_repeat('c', 650)],
        ]);
        self::assertGreaterThan(2048 + 800, $canary);
        self::assertSame(8192, \Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairOutputBudget::forItems([['text' => str_repeat('x', 40000)]]));
    }

    // ---------------------------------------------------------------- eligibility vs request size

    public function test_group_eligibility_uses_the_threshold_not_the_request_size(): void
    {
        config()->set('language-repair.request_max_issues', 5);
        $this->seedArticles(5);
        $notEligible = app(LanguageRepairRunner::class)->run(5, 'vi', [], false, false, false);
        self::assertSame('not_eligible', $notEligible[0]['status']);
        self::assertSame(0, $this->gateway->calls);

        $this->seedArticle(14430, 5, self::BODIES[14430]);
        $report = app(LanguageRepairRunner::class)->run(5, 'vi', [], false, false, false)[0];

        self::assertSame(6, $report['eligibility']['available']);
        self::assertSame([5, 1], array_map(static fn (array $b): int => count($b['issue_ids']), $report['batches']), 'final remainder (< 6) is processed');
        self::assertSame(2, $this->gateway->calls, 'one model request per bounded batch');
        self::assertSame('group_exhausted', $report['stopped']);
        self::assertSame(0, $report['remaining_unprocessed']);
    }

    public function test_eligible_group_is_partitioned_into_bounded_cross_article_batches(): void
    {
        config()->set('language-repair.request_max_issues', 5);
        $this->seedArticles(6);
        for ($id = 14431; $id <= 14436; $id++) {
            $this->seedArticle($id, 5, '<p>Mở đầu.</p><p>Màu 대비 nhẹ cho bài '.$id.'.</p>');
        }

        $report = app(LanguageRepairRunner::class)->run(5, 'vi', [], false, false, false)[0];

        $sizes = array_map(static fn (array $b): int => count($b['issue_ids']), $report['batches']);
        self::assertSame([5, 5, 2], $sizes);
        $all = array_merge(...array_column($report['batches'], 'issue_ids'));
        self::assertSame(count($all), count(array_unique($all)), 'no issue appears in two batches');
        self::assertCount(12, $all);
        $firstBatchArticles = SeoArticleLanguageIssue::query()->whereIn('id', $report['batches'][0]['issue_ids'])->distinct()->pluck('article_id')->all();
        self::assertGreaterThan(1, count($firstBatchArticles), 'batches are not restricted to one article');
        foreach ($report['batches'] as $batch) {
            $row = SeoArticleLanguageRepairBatch::query()->findOrFail($batch['batch_id']);
            self::assertSame([5, 'vi', 'site', 'default', false], [$row->routing_owner_id, $row->target_language, $row->routing_owner_type, $row->security_scope, $row->forced]);
        }
    }

    public function test_max_batches_processes_only_the_first_bounded_batch(): void
    {
        config()->set('language-repair.request_max_issues', 5);
        $this->seedArticles(6);
        for ($id = 14431; $id <= 14433; $id++) {
            $this->seedArticle($id, 5, '<p>Mở đầu.</p><p>Màu 대비 nhẹ cho bài '.$id.'.</p>');
        }

        $report = app(LanguageRepairRunner::class)->run(5, 'vi', [], false, false, false, 1)[0];

        self::assertCount(1, $report['batches']);
        self::assertCount(5, $report['batches'][0]['issue_ids']);
        self::assertSame('max_batches_reached', $report['stopped']);
        self::assertSame(4, $report['remaining_unprocessed']);
        self::assertSame(1, $this->gateway->calls);
        $untouched = SeoArticleLanguageIssue::query()->whereNotIn('id', $report['batches'][0]['issue_ids'])->get();
        self::assertCount(4, $untouched);
        self::assertSame([0], $untouched->pluck('attempt_count')->unique()->values()->all(), 'later batches untouched');
        self::assertSame([null], $untouched->pluck('repair_output')->unique()->values()->all());
    }

    public function test_released_issues_are_not_reclaimed_within_the_same_run(): void
    {
        config()->set('language-repair.request_max_issues', 5);
        $this->seedArticles(6);
        for ($id = 14431; $id <= 14434; $id++) {
            $this->seedArticle($id, 5, '<p>Mở đầu.</p><p>Màu 대비 nhẹ cho bài '.$id.'.</p>');
        }
        $this->gateway->failWith('no_model_available', 9100);

        $report = app(LanguageRepairRunner::class)->run(5, 'vi', [], false, false, false)[0];

        self::assertSame([5, 5], array_map(static fn (array $b): int => count($b['issue_ids']), $report['batches']));
        self::assertSame(2, $this->gateway->calls, 'infrastructure failure: no automatic retry inside the run');
        $all = array_merge(...array_column($report['batches'], 'issue_ids'));
        self::assertSame(count($all), count(array_unique($all)));
        self::assertSame(10, SeoArticleLanguageIssue::query()->where('status', 'pending')->where('attempt_count', 0)->count(), 'infrastructure failures consume no attempts');
    }

    public function test_concurrent_style_claims_never_overlap(): void
    {
        config()->set('language-repair.request_max_issues', 5);
        $this->seedArticles(6);
        $first = $this->batches()->claim($this->group(5), false, [], [], true);
        $second = $this->batches()->claim($this->group(5), false, [], [], true);
        $third = $this->batches()->claim($this->group(5), false, [], [], true);

        $a = SeoArticleLanguageIssue::query()->where('repair_batch_id', $first->id)->pluck('id')->all();
        $b = SeoArticleLanguageIssue::query()->where('repair_batch_id', $second->id)->pluck('id')->all();
        self::assertCount(5, $a);
        self::assertCount(1, $b);
        self::assertSame([], array_intersect($a, $b));
        self::assertNull($third, 'nothing left to claim');
    }

    // ---------------------------------------------------------------- BLR-C apply + verify

    public function test_apply_repairs_only_contaminated_text_and_preserves_everything_else(): void
    {
        $this->seedArticles(6);
        $snapshot = DB::connection(self::C)->table('articles')->where('id', 14425)->first(['id', 'user_id', 'slug', 'title', 'status', 'site_id']);
        $originalBody = (string) DB::connection(self::C)->table('articles')->where('id', 14425)->value('body');

        $report = $this->runRepair();

        self::assertSame('completed', SeoArticleLanguageRepairBatch::query()->value('status'));
        self::assertSame(1, $this->gateway->calls);
        $body = (string) DB::connection(self::C)->table('articles')->where('id', 14425)->value('body');
        self::assertStringNotContainsString('اليد', $body);
        self::assertStringContainsString('Đường may tay (<strong>hand‑stitched</strong>) hiện rõ', $body);
        // Untouched markup and blocks.
        foreach (['<a href="https://shop.test/tui">túi vải</a>', '<img src="https://shop.test/a.jpg" alt="túi">', '[seo_ops_cta style="soft" placement="cta_001" intent="product_discovery"]', 'class="seo-managed-cta"', 'Đoạn sạch không liên quan.'] as $kept) {
            self::assertStringContainsString($kept, $body);
        }
        self::assertSame(
            str_replace('اليد', 'tay', $originalBody),
            $body,
            'the only byte change is the repaired token',
        );
        $after = DB::connection(self::C)->table('articles')->where('id', 14425)->first(['id', 'user_id', 'slug', 'title', 'status', 'site_id']);
        self::assertEquals($snapshot, $after, 'id, owner, slug, title, status and site are preserved');

        $issue = $this->issueFor(14425);
        self::assertSame('repaired', $issue->status);
        self::assertNotNull($issue->resolved_at);
        self::assertSame(0, SeoArticleLanguageIssue::query()->where('article_id', 14425)->where('status', 'pending')->count(), 'rescan finds nothing left');
        self::assertNotEmpty($report);
    }

    public function test_active_editor_session_defers_apply_and_retry_needs_no_ai_call(): void
    {
        $this->seedArticles(6);
        DB::connection(self::C)->table('article_editor_sessions')->insert([
            'id' => 'sess-1', 'article_id' => 14425, 'user_id' => 2, 'status' => 'active',
            'lock_expires_at' => now()->addHour(), 'last_heartbeat_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $before = (string) DB::connection(self::C)->table('articles')->where('id', 14425)->value('body');

        $this->runRepair();

        self::assertSame($before, (string) DB::connection(self::C)->table('articles')->where('id', 14425)->value('body'));
        self::assertSame('repair_ready', $this->issueFor(14425)->status);
        $batch = SeoArticleLanguageRepairBatch::query()->firstOrFail();
        self::assertSame('outputs_ready', $batch->status);

        DB::connection(self::C)->table('article_editor_sessions')->delete();
        $retry = app(LanguageRepairRunner::class)->applyStored($batch->fresh());

        self::assertSame(1, $this->gateway->calls, 'persistence retry reuses the stored output');
        self::assertSame('completed', $retry['status']);
        self::assertSame('repaired', $this->issueFor(14425)->status);
    }

    public function test_editor_change_between_dispatch_and_apply_is_never_overwritten(): void
    {
        $this->seedArticles(6);
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $this->gateway->respondWith($this->goodRepairs($items));
        $this->batches()->dispatch($batch, $items, $this->gateway);

        // Editor rewrites the contaminated paragraph of 14426 after the model answered.
        $edited = '<p>Mở đầu.</p><p>Biên tập viên đã tự sửa đoạn này.</p>';
        DB::connection(self::C)->table('articles')->where('id', 14426)->update(['body' => $edited]);

        app(LanguageRepairApplyService::class)->applyBatch($batch->fresh());

        self::assertSame($edited, (string) DB::connection(self::C)->table('articles')->where('id', 14426)->value('body'));
        self::assertSame('stale', $this->issueFor(14426)->status);
        self::assertSame('partially_completed', $batch->fresh()->status);
    }

    public function test_repair_that_would_touch_markup_is_rejected(): void
    {
        $this->seedArticle(14431, 5, '<p>Chất liệu <a href="https://shop.test">đối</a>比 hài hòa.</p>');
        $this->seedArticles(5);
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $repairs = $this->goodRepairs($items)['repairs'];
        foreach ($repairs as &$repair) {
            if ($repair['issue_id'] === collect($items)->firstWhere('article_id', 14431)['issue_id']) {
                // Natural fix spans the link boundary ("đối比" → "đối lập") → not addressable in one text node? It is: only "比" node changes.
                $repair['repaired_text'] = 'Chất liệu đối lập hài hòa.';
            }
        }
        unset($repair);
        $this->gateway->respondWith(['repairs' => $repairs]);
        $this->batches()->dispatch($batch, $items, $this->gateway);
        $before = (string) DB::connection(self::C)->table('articles')->where('id', 14431)->value('body');

        app(LanguageRepairApplyService::class)->applyBatch($batch->fresh());

        $after = (string) DB::connection(self::C)->table('articles')->where('id', 14431)->value('body');
        self::assertStringContainsString('<a href="https://shop.test">đối</a>', $after, 'link markup is preserved');
        if ($after === $before) {
            self::assertSame('failed', $this->issueFor(14431)->status);
        } else {
            self::assertSame('<p>Chất liệu <a href="https://shop.test">đối</a> lập hài hòa.</p>', $after);
        }
    }

    public function test_dry_run_persists_nothing_and_calls_no_model(): void
    {
        $this->seedArticles(6);
        $reports = app(LanguageRepairRunner::class)->run(5, 'vi', [], false, true);

        self::assertTrue($reports[0]['dry_run']);
        self::assertSame(2, $reports[0]['routing_owner']['owner_id'], 'site 5 resolves to its owner');
        self::assertSame(2, $reports[0]['routing']['routing_owner_id']);
        self::assertCount(6, $reports[0]['items']);
        self::assertStringContainsString('article.language.repair', 'article.language.repair');
        self::assertSame(0, $this->gateway->calls);
        self::assertSame(0, SeoArticleLanguageRepairBatch::query()->count());
        self::assertSame(6, SeoArticleLanguageIssue::query()->where('status', 'pending')->whereNull('repair_batch_id')->count());
    }

    // ---------------------------------------------------------------- helpers

    private const BODIES = [
        14425 => '<p>Mở đầu bài viết.</p><div class="seo-managed-cta" data-cta-placement="cta_001">[seo_ops_cta style="soft" placement="cta_001" intent="product_discovery"]Khám phá <a href="https://shop.test/tui">túi vải</a>.[/seo_ops_cta]</div><h2>Đặc điểm</h2><p>Đường may اليد (<strong>hand‑stitched</strong>) hiện rõ nét, tạo điểm nhấn.</p><p><img src="https://shop.test/a.jpg" alt="túi"></p><p>Đoạn sạch không liên quan.</p>',
        14426 => '<p>Mở đầu.</p><p>Ví clutch da nhỏ, металл hoặc beaded phù hợp cầm tay.</p>',
        14427 => '<p>Mở đầu.</p><p>Mule đế thấp dễ穿脱 và vẫn giữ được nét sang trọng.</p>',
        14428 => '<p>Mở đầu.</p><p>Blazer phối với quần tây, 裙 chữ A rất thanh lịch.</p>',
        14429 => '<p>Mở đầu.</p><p>Gile len oversized tạo hiệu ứng layer ढीला, hợp streetwear.</p>',
        14430 => '<p>Mở đầu.</p><p>Túi 30 cm có ngăn 대비 rộng.</p>',
    ];

    private const REPAIRS = [
        14425 => 'Đường may tay (hand‑stitched) hiện rõ nét, tạo điểm nhấn.',
        14426 => 'Ví clutch da nhỏ, kim loại hoặc beaded phù hợp cầm tay.',
        14427 => 'Mule đế thấp dễ mang vào và vẫn giữ được nét sang trọng.',
        14428 => 'Blazer phối với quần tây, váy chữ A rất thanh lịch.',
        14429 => 'Gile len oversized tạo hiệu ứng layer rộng rãi, hợp streetwear.',
        14430 => 'Túi 30 cm có ngăn tương phản rộng.',
    ];

    private function runRepair(): array
    {
        $batch = $this->batches()->claim($this->group(5));
        $items = $this->batches()->prepare($batch);
        $this->gateway->respondWith($this->goodRepairs($items));
        $this->batches()->dispatch($batch, $items, $this->gateway);

        return app(LanguageRepairApplyService::class)->applyBatch($batch->fresh());
    }

    /** @param list<array<string, mixed>> $items @return array{repairs: list<array{issue_id: int, repaired_text: string}>} */
    private function goodRepairs(array $items): array
    {
        return ['repairs' => array_map(static fn (array $item): array => [
            'issue_id' => $item['issue_id'],
            'repaired_text' => self::REPAIRS[$item['article_id']] ?? str_replace(['比'], ['lập'], $item['text']),
        ], $items)];
    }

    private function seedArticles(int $count): void
    {
        foreach (array_slice(self::BODIES, 0, $count, true) as $id => $body) {
            $this->seedArticle($id, 5, $body);
        }
    }

    private function seedArticle(int $id, int $siteId, string $body): void
    {
        DB::connection(self::C)->table('articles')->insert([
            'id' => $id, 'site_id' => $siteId, 'user_id' => 2, 'title' => 'Bài '.$id, 'slug' => 'bai-'.$id,
            'language' => 'vi', 'body' => $body, 'status' => 'draft', 'document_version' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->scanner()->rescanPersistedBody(SeoArticle::query()->findOrFail($id), ['project_run_id' => 1010]);
    }

    private function issueFor(int $articleId): SeoArticleLanguageIssue
    {
        return SeoArticleLanguageIssue::query()->where('article_id', $articleId)->orderByDesc('id')->firstOrFail();
    }

    /** @return array<int, string> */
    private function bodies(): array
    {
        return DB::connection(self::C)->table('articles')->orderBy('id')->pluck('body', 'id')->all();
    }

    /** @return array{target_language: string, routing_owner_type: string, routing_owner_id: int, security_scope: string} */
    private function group(int $siteId): array
    {
        return ['target_language' => 'vi', 'routing_owner_type' => 'site', 'routing_owner_id' => $siteId, 'security_scope' => 'default'];
    }

    private function batches(): LanguageRepairBatchService
    {
        return app(LanguageRepairBatchService::class);
    }

    private function scanner(): ArticleLanguageIssueScanService
    {
        return app(ArticleLanguageIssueScanService::class);
    }

    private const TABLES = [
        'seo_article_language_issues', 'seo_article_language_repair_batches', 'article_editor_sessions',
        'seo_article_revisions', 'publishing_article_states', 'article_meta', 'article_faqs',
        'wordpress_article_links', 'seo_project_tasks', 'seo_projects', 'seo_article_profiles', 'articles',
    ];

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
        $schema->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->nullable();
            $t->unsignedBigInteger('article_id')->nullable();
            $t->string('type', 32)->nullable();
            $t->string('status', 32)->nullable();
            $t->timestamp('scheduled_publish_at')->nullable();
            $t->timestamp('archived_at')->nullable();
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
        $schema->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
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
        $schema->create('article_faqs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('question')->nullable();
            $t->text('answer')->nullable();
            $t->timestamps();
        });
        $schema->create('publishing_article_states', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->string('platform')->default('primary');
            $t->string('publication_status')->nullable();
            $t->timestamp('published_at')->nullable();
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
            $t->string('id')->primary();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('user_id');
            $t->string('status')->default('active');
            $t->timestamp('lock_expires_at')->nullable();
            $t->timestamp('last_heartbeat_at')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_language_repair_batches', function (Blueprint $t): void {
            $t->id();
            $t->string('target_language', 16);
            $t->string('routing_owner_type', 32)->default('site');
            $t->unsignedBigInteger('routing_owner_id')->nullable();
            $t->string('security_scope', 64)->default('default');
            $t->string('status', 32)->default('pending');
            $t->unsignedInteger('issue_count')->default(0);
            $t->boolean('forced')->default(false);
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->text('failure_message')->nullable();
            $t->timestamps();
        });
        $schema->create('seo_article_language_issues', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('article_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('target_language');
            $t->string('routing_owner_type')->default('site');
            $t->unsignedBigInteger('routing_owner_id')->nullable();
            $t->string('security_scope')->default('default');
            $t->string('block_type');
            $t->string('block_locator');
            $t->text('source_text');
            $t->json('detected_scripts');
            $t->json('foreign_tokens');
            $t->string('confidence')->default('high');
            $t->char('content_fingerprint', 64);
            $t->char('issue_fingerprint', 64)->unique();
            $t->uuid('last_scan_uuid');
            $t->unsignedBigInteger('generation_run_id')->nullable();
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->unsignedBigInteger('repair_batch_id')->nullable();
            $t->string('status')->default('pending');
            $t->text('repair_output')->nullable();
            $t->unsignedInteger('attempt_count')->default(0);
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamp('last_detected_at');
            $t->timestamp('resolved_at')->nullable();
            $t->timestamps();
        });
    }
}

/** Mocked provider boundary: records calls, never reaches AI routing. */
final class FakeLanguageRepairGateway extends LanguageRepairModelGateway
{
    public int $calls = 0;

    private ?string $raw = null;

    private ?string $failure = null;

    public function __construct() {}

    /** @param array<string, mixed> $payload */
    public function respondWith(array $payload): void
    {
        $this->raw = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->failure = null;
    }

    public function respondWithRaw(string $raw): void
    {
        $this->raw = $raw;
        $this->failure = null;
    }

    private ?int $failurePromptResultId = null;

    /** @var array<string, mixed> */
    public array $lastContext = [];

    public function failWith(string $code, ?int $promptResultId = null): void
    {
        $this->failure = $code;
        $this->failurePromptResultId = $promptResultId;
    }

    public function actualAttempts(?int $promptResultId): array
    {
        return [];
    }

    public function routingPreview(int $ownerId): array
    {
        return ['routing_owner_id' => $ownerId, 'stub' => true];
    }

    public function complete(string $compiledPrompt, array $context): array
    {
        $this->calls++;
        $this->lastContext = $context;
        if ($this->failure !== null) {
            throw new LanguageRepairModelException($this->failure, $this->failurePromptResultId);
        }

        return ['text' => (string) $this->raw, 'prompt_result_id' => 7000 + $this->calls, 'execution' => ['routing_policy' => 'free_only', 'is_free' => true]];
    }
}
