<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookExecutionInput;
use Omnichannel\Addons\ContentProjects\Models\SeoContentProjectPlannerRun;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentPlannerRunOutcome;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionPlannerService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningDiscoveryPromptExecutor;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\PlanningPromptTransport;
use Tests\TestCase;

/**
 * Run #52/#53 regression: AI output valid, Draft write fails.
 * - AI called once (no second attempt for a write failure);
 * - failure_stage = persistence, never provider_exhausted;
 * - exception + PromptResult ids kept in execution history;
 * - Retry replays the stored output with 0 AI calls.
 *
 * seo_project_tasks deliberately lacks `source_content` so the INSERT throws QueryException.
 */
final class NewContentPlannerPersistenceFailureRegressionTest extends TestCase
{
    private const PROJECT_ID = 7001;

    private const SITE_ID = 7002;

    protected function setUp(): void
    {
        parent::setUp();

        $seo = Schema::connection('omi_seo_ai');
        foreach (['seo_content_project_planner_runs', 'seo_projects', 'seo_project_tasks', 'seo_content_project_suggestion_decisions'] as $table) {
            $seo->dropIfExists($table);
        }
        $seo->create('seo_content_project_planner_runs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('source_type', 64);
            $t->unsignedInteger('requested_quantity')->default(0);
            $t->text('configuration_snapshot')->nullable();
            $t->text('result_summary')->nullable();
            $t->unsignedBigInteger('prompt_result_id')->nullable();
            $t->string('execution_ref', 191)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
        $seo->create('seo_projects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('site_id')->nullable();
            $t->string('name')->nullable();
            $t->string('status', 32)->nullable();
            $t->date('month')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        // No source_content / post_type / … → persistCreateItems INSERT fails (persistence stage).
        $seo->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('type', 32)->nullable();
            $t->string('keyword', 500)->nullable();
            $t->string('title', 500)->nullable();
            $t->string('status', 32)->nullable();
            $t->date('target_date')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        $seo->create('seo_content_project_suggestion_decisions', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('source_type', 64)->nullable();
            $t->string('source_key', 191)->nullable();
            $t->string('decision', 32)->nullable();
            $t->text('meta')->nullable();
            $t->timestamps();
        });

        $core = Schema::connection(config('database.core_connection'));
        $core->dropIfExists('sites');
        $core->create('sites', function (Blueprint $t): void {
            $t->id();
            $t->string('domain')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::connection(config('database.core_connection'))->table('sites')->insert([
            'id' => self::SITE_ID,
            'domain' => 'example.test',
        ]);
        DB::connection('omi_seo_ai')->table('seo_projects')->insert([
            'id' => self::PROJECT_ID,
            'user_id' => 1,
            'site_id' => self::SITE_ID,
            'name' => 'Draft',
            'status' => 'draft',
            'month' => '2026-12-01',
        ]);
    }

    public function test_valid_ai_output_with_failed_write_calls_ai_once_and_replays_with_zero_ai_calls(): void
    {
        $transport = new class implements PlanningPromptTransport
        {
            public int $calls = 0;

            public function run(string $hookKey, string $version, array $legacyVariables, PromptHookExecutionInput $envelope): array
            {
                $this->calls++;

                return [
                    'value' => json_encode([
                        ['keyword' => 'balo du lich nhe', 'suggested_title' => 'Balo du lịch nhẹ cho chuyến đi ngắn', 'description' => 'Brief A.', 'suggestion_reason' => 'gap', 'source_signal' => 'keyword_gap'],
                        ['keyword' => 'balo chong nuoc', 'suggested_title' => 'Chọn balo chống nước đi mưa', 'description' => 'Brief B.', 'suggestion_reason' => 'gap', 'source_signal' => 'keyword_gap'],
                        ['keyword' => 'balo hoc sinh', 'suggested_title' => 'Balo học sinh chống gù', 'description' => 'Brief C.', 'suggestion_reason' => 'gap', 'source_signal' => 'keyword_gap'],
                    ], JSON_UNESCAPED_UNICODE),
                    'prompt_result_id' => 101,
                ];
            }
        };

        // Provider stack is never reached (executor injected with a mock transport).
        $unused = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $planner = new NewContentSuggestionPlannerService(
            $unused(\Omnichannel\Addons\AiPrompt\PromptHooks\Runtime\PromptHookCallerBridge::class),
            $unused(\Omnichannel\Addons\AiPrompt\Services\PromptRunnerService::class),
            $unused(\Omnichannel\Addons\Seo\Services\SeoCreateArticleSettingsService::class),
            app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionContextBuilder::class),
            new \Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionParser,
            app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent\NewContentSuggestionDedupFilter::class),
            app(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemAllocator::class),
            new \Omnichannel\Addons\ContentProjects\Services\ContentProject\Planner\ContentProjectPlannerRunService,
            $unused(\Omnichannel\Addons\WordPress\Services\SitePrimaryLanguageService::class),
            new PlanningDiscoveryPromptExecutor($transport),
        );

        $run = SeoContentProjectPlannerRun::query()->create([
            'project_id' => self::PROJECT_ID,
            'site_id' => self::SITE_ID,
            'source_type' => SeoContentProjectPlannerRun::SOURCE_AI_NEW_CONTENT,
            'requested_quantity' => 3,
            'configuration_snapshot' => [
                'site_id' => self::SITE_ID,
                'primary_language' => 'vi',
                'quantity' => 3,
                'post_type' => 'post',
                'content_type' => 'post',
                'direction' => 'automatic',
                'use_keyword_intelligence' => false,
                'use_site_context' => false,
                'use_mcp_context' => false,
                'note_items' => [],
            ],
            'result_summary' => ['kind' => 'executed', 'status' => 'queued'],
        ]);

        $first = $planner->executeQueuedRun((int) $run->getKey(), 1);

        self::assertSame(1, $transport->calls, 'AI must be called once — a write failure is not retried through AI.');
        self::assertSame(SeoContentProjectPlannerRun::STATUS_FAILED, $first['status']);
        self::assertSame(NewContentSuggestionPlannerService::STAGE_PERSISTENCE, $first['failure_stage']);
        self::assertSame(NewContentPlannerRunOutcome::STOP_PERSISTENCE_FAILED, $first['stop_reason']);
        self::assertSame('persistence_failed', $first['error_code']);
        self::assertNotSame('', (string) $first['exception_class']);
        self::assertCount(3, $first['pending_persistence']['candidates']);
        self::assertSame([101], $first['pending_persistence']['prompt_result_ids']);

        $trace = $first['_batch_trace'];
        $last = $trace[count($trace) - 1];
        self::assertTrue($last['failed']);
        self::assertFalse($last['provider_exhausted'], 'Persistence failure must never be labelled provider_exhausted.');
        self::assertSame('persistence', $last['failure_stage']);
        self::assertSame([101], $last['prompt_result_ids']);

        $chunk = $first['chunk_ledger']['chunks']['kd-round-1'];
        self::assertSame('failed', $chunk['status']);
        self::assertSame('persistence', $chunk['meta']['failure_stage']);
        self::assertSame([101], $chunk['meta']['prompt_result_ids']);

        // Stored on the run (execution history) — survives failRun().
        $stored = SeoContentProjectPlannerRun::query()->findOrFail((int) $run->getKey())->result_summary;
        self::assertSame('persistence', $stored['failure_stage']);
        self::assertCount(3, $stored['pending_persistence']['candidates']);

        // Retry (IdeaManager keeps result_summary, only flips status) → replay stored output, 0 AI calls.
        $fresh = SeoContentProjectPlannerRun::query()->findOrFail((int) $run->getKey());
        $summary = $fresh->result_summary;
        $summary['status'] = SeoContentProjectPlannerRun::STATUS_QUEUED;
        $fresh->result_summary = $summary;
        $fresh->save();

        $second = $planner->executeQueuedRun((int) $run->getKey(), 1);

        self::assertSame(1, $transport->calls, 'Retry of a persistence failure must reuse stored output (0 AI calls).');
        self::assertSame(NewContentSuggestionPlannerService::STAGE_PERSISTENCE, $second['failure_stage']);
        self::assertSame(1, $second['pending_persistence']['replay_attempts']);
        self::assertCount(3, $second['pending_persistence']['candidates']);
    }

}
