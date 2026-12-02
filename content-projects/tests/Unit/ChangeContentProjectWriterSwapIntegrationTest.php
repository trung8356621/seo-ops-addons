<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Omnichannel\Addons\ContentProjects\Models\SeoProject;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectRun;
use Omnichannel\Addons\ContentProjects\Models\SeoProjectTask;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ActorContext;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands\ChangeContentProjectWriterCommand;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectActionCodes;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBus;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\ContentProjectCommandBusRegistrar;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ChangeContentProjectWriterService;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterCapacitySettingsService;
use Omnichannel\Addons\ContentProjects\Services\ContentProjectWriterMonthlyCapacityService;
use Omnichannel\Addons\ContentProjects\Services\WriterMonthlyCapacityGate;
use RuntimeException;
use Tests\TestCase;

/**
 * Change Writer — optional "Hoán đổi Writer giữa hai project" mode.
 */
final class ChangeContentProjectWriterSwapIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<string> */
    protected $connectionsToTransact = ['omi_seo_ai'];

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        if (! filter_var(env('SEO_TEST_USE_MYSQL', false), FILTER_VALIDATE_BOOL)) {
            $this->markTestSkipped('Set SEO_TEST_USE_MYSQL=true to run against local omi_seo_ai.');
        }

        if (! Schema::connection('omi_seo_ai')->hasTable('seo_projects')
            || ! Schema::connection('omi_seo_ai')->hasTable('seo_project_tasks')
        ) {
            $this->markTestSkipped('seo_projects tables are not available.');
        }

        $this->bindWriterMonthlyCapacity(30);
        $this->app->forgetInstance(ContentProjectCommandBus::class);
        $this->app->singleton(ContentProjectCommandBus::class, function ($app): ContentProjectCommandBus {
            $bus = new ContentProjectCommandBus(
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectIdempotencyStore::class),
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectBusinessAuditor::class),
                $app->make(\Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Support\ContentProjectOperationLogger::class),
            );
            $app->make(ContentProjectCommandBusRegistrar::class)->register($bus);

            return $bus;
        });
    }

    // ── 1. Checkbox unchecked: normal reassignment is unchanged ─────────────────

    public function test_unchecked_swap_keeps_normal_reassignment_and_leaves_other_projects_alone(): void
    {
        $project = $this->createMonthly(89101, '2026-10-01', 'Normal A');
        $other = $this->createMonthly(89102, '2026-10-01', 'Normal B');
        $this->addTask($project);

        $command = new ChangeContentProjectWriterCommand((int) $project->id, 89102);
        self::assertFalse($command->isSwap());

        $result = app(ChangeContentProjectWriterService::class)->changeWriter($project, 89102);

        self::assertTrue($result['ok'] ?? false, (string) ($result['reason'] ?? 'failed'));
        self::assertSame(89101, (int) $result['from_user_id']);
        self::assertSame(89102, (int) $result['to_user_id']);
        self::assertSame(89102, (int) $project->fresh()?->user_id);
        // Writer B keeps their own project — no implicit swap.
        self::assertSame(89102, (int) $other->fresh()?->user_id);
    }

    // ── 2. Successful swap ──────────────────────────────────────────────────────

    public function test_swap_exchanges_writers_and_preserves_project_data(): void
    {
        $a = $this->createMonthly(89201, '2026-10-01', 'Swap A');
        $b = $this->createMonthly(89202, '2026-10-01', 'Swap B');
        $taskA = $this->addTask($a, ['status' => SeoProjectTask::STATUS_COMPLETED]);
        $taskB = $this->addTask($b, ['status' => SeoProjectTask::STATUS_REVIEWING]);

        $articleA = $articleB = null;
        if (Schema::connection('omi_seo_ai')->hasTable('articles')) {
            $articleA = $this->createArticle(89201, 'Swap art A');
            $articleB = $this->createArticle(89202, 'Swap art B');
            $taskA->forceFill(['article_id' => (int) $articleA->id])->save();
            $taskB->forceFill(['article_id' => (int) $articleB->id])->save();
        }
        $countA = $a->registeredTaskCount();
        $countB = $b->registeredTaskCount();

        $result = app(ChangeContentProjectWriterService::class)
            ->swapWriters($a, (int) $b->id, 89201, 89202);

        self::assertTrue($result['ok'] ?? false, (string) ($result['reason'] ?? 'failed'));
        self::assertSame(89201, (int) $result['project_from_user_id']);
        self::assertSame(89202, (int) $result['project_to_user_id']);

        $freshA = SeoProject::query()->findOrFail((int) $a->id);
        $freshB = SeoProject::query()->findOrFail((int) $b->id);
        self::assertSame(89202, (int) $freshA->user_id);
        self::assertSame(89201, (int) $freshB->user_id);
        self::assertNull($freshA->archived_at);
        self::assertNull($freshB->archived_at);
        self::assertSame($countA, $freshA->registeredTaskCount());
        self::assertSame($countB, $freshB->registeredTaskCount());

        // Items stay in their own project with their state (no transfer / reset).
        $freshTaskA = SeoProjectTask::query()->findOrFail((int) $taskA->id);
        $freshTaskB = SeoProjectTask::query()->findOrFail((int) $taskB->id);
        self::assertSame((int) $a->id, (int) $freshTaskA->project_id);
        self::assertSame((int) $b->id, (int) $freshTaskB->project_id);
        self::assertSame(SeoProjectTask::STATUS_COMPLETED, (string) $freshTaskA->status);
        self::assertSame(SeoProjectTask::STATUS_REVIEWING, (string) $freshTaskB->status);

        // Article owner follows each project's new writer (existing sync rule).
        if ($articleA instanceof SeoArticle && $articleB instanceof SeoArticle) {
            self::assertSame(89202, (int) SeoArticle::query()->findOrFail((int) $articleA->id)->user_id);
            self::assertSame(89201, (int) SeoArticle::query()->findOrFail((int) $articleB->id)->user_id);
            self::assertSame((int) $articleA->id, (int) $freshTaskA->article_id);
            self::assertSame((int) $articleB->id, (int) $freshTaskB->article_id);
        }
    }

    public function test_swap_same_month_uses_net_capacity_delta(): void
    {
        $this->bindWriterMonthlyCapacity(5);
        $a = $this->createMonthly(89301, '2026-10-01', 'Net A');
        $b = $this->createMonthly(89302, '2026-10-01', 'Net B');
        $this->fillTasks($a, 3);
        $this->fillTasks($b, 5); // writer B is full, but gives B's 5 away while receiving A's 3

        $result = app(ChangeContentProjectWriterService::class)
            ->swapWriters($a, (int) $b->id, 89301, 89302);

        self::assertTrue($result['ok'] ?? false, (string) ($result['reason'] ?? 'failed'));
        self::assertSame(89302, (int) $a->fresh()?->user_id);
        self::assertSame(89301, (int) $b->fresh()?->user_id);
    }

    public function test_command_bus_swap_success_with_authorized_actor(): void
    {
        $a = $this->createMonthly(89401, '2026-10-01', 'Bus A');
        $b = $this->createMonthly(89402, '2026-10-01', 'Bus B');
        $command = new ChangeContentProjectWriterCommand((int) $a->id, 89402, (int) $b->id, 89401);
        self::assertTrue($command->isSwap());

        $forbidden = app(ContentProjectCommandBus::class)->dispatch($command, ActorContext::user(null, null));
        self::assertFalse($forbidden->success);
        self::assertSame(ContentProjectActionCodes::FORBIDDEN, $forbidden->code);
        self::assertSame(89401, (int) $a->fresh()?->user_id);
        self::assertSame(89402, (int) $b->fresh()?->user_id);

        $actor = User::query()->where('role', 'owner')->orderBy('id')->first()
            ?? User::query()->orderBy('id')->first();
        if (! $actor instanceof User) {
            $this->markTestSkipped('No user available for authorized swap path.');
        }
        $this->actingAs($actor);

        $ok = app(ContentProjectCommandBus::class)->dispatch($command, ActorContext::user((int) $actor->id, null));

        self::assertTrue($ok->success, $ok->message);
        self::assertSame(ContentProjectActionCodes::PROJECT_WRITERS_SWAPPED, $ok->code);
        self::assertSame((int) $b->id, (int) ($ok->metadata['swap_project_id'] ?? 0));
        self::assertSame(89402, (int) $a->fresh()?->user_id);
        self::assertSame(89401, (int) $b->fresh()?->user_id);
    }

    // ── 3. Invalid target ───────────────────────────────────────────────────────

    public function test_swap_rejects_same_project_as_target(): void
    {
        $a = $this->createMonthly(89501, '2026-10-01');

        $result = app(ChangeContentProjectWriterService::class)
            ->swapWriters($a, (int) $a->id, 89501, 89501);

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(ContentProjectActionCodes::VALIDATION_FAILED, $result['code'] ?? null);
        self::assertSame(89501, (int) $a->fresh()?->user_id);
    }

    public function test_swap_rejects_missing_archived_draft_and_running_targets(): void
    {
        $a = $this->createMonthly(89601, '2026-10-01', 'Inv A');

        $archived = $this->createMonthly(89602, '2026-10-01', 'Inv archived');
        $archived->forceFill(['archived_at' => now()])->save();

        $draft = $this->createMonthly(89602, '2026-10-01', 'Inv draft');
        $draft->forceFill(['status' => SeoProject::STATUS_DRAFT])->save();

        $running = $this->createMonthly(89602, '2026-10-01', 'Inv running');
        SeoProjectRun::query()->create([
            'project_id' => (int) $running->id,
            'user_id' => 89602,
            'mode' => SeoProjectRun::MODE_FULL,
            'status' => SeoProjectRun::STATUS_RUNNING,
            'total' => 1,
            'succeeded' => 0,
            'failed' => 0,
            'started_at' => now(),
        ]);

        $missingId = (int) SeoProject::query()->max('id') + 1000;
        $service = app(ChangeContentProjectWriterService::class);

        foreach ([$missingId, (int) $archived->id, (int) $draft->id, (int) $running->id] as $targetId) {
            $result = $service->swapWriters($a, $targetId, 89601, 89602);
            self::assertFalse($result['ok'] ?? true, 'target '.$targetId.' must be rejected');
            self::assertSame(ContentProjectActionCodes::VALIDATION_FAILED, $result['code'] ?? null);
        }

        self::assertSame(89601, (int) $a->fresh()?->user_id);
        self::assertSame(89602, (int) $archived->fresh()?->user_id);
        self::assertSame(89602, (int) $draft->fresh()?->user_id);
        self::assertSame(89602, (int) $running->fresh()?->user_id);

        // Candidate list never offers ineligible projects nor the current one.
        if (Schema::hasTable('sites')) {
            $eligible = $this->createMonthly(89602, '2026-10-01', 'Inv eligible');
            $options = $service->swapCandidateOptions($a, 89602);
            self::assertSame([(int) $eligible->id], array_keys($options));
            self::assertStringContainsString('Inv eligible', (string) $options[(int) $eligible->id]);
            self::assertSame([], $service->swapCandidateOptions($a, 89601));
        }
    }

    public function test_swap_is_month_scoped(): void
    {
        $a = $this->createMonthly(89661, '2026-10-01', 'Month A');
        $nextMonth = $this->createMonthly(89662, '2026-11-01', 'Month B Nov');
        $service = app(ChangeContentProjectWriterService::class);

        $result = $service->swapWriters($a, (int) $nextMonth->id, 89661, 89662);

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(ContentProjectActionCodes::VALIDATION_FAILED, $result['code'] ?? null);
        self::assertSame(89661, (int) $a->fresh()?->user_id);
        self::assertSame(89662, (int) $nextMonth->fresh()?->user_id);

        if (Schema::hasTable('sites')) {
            // Only the same-month project is offered (usually exactly one → UI auto-selects it).
            self::assertSame([], $service->swapCandidateOptions($a, 89662));
            $sameMonth = $this->createMonthly(89662, '2026-10-01', 'Month B Oct');
            self::assertSame([(int) $sameMonth->id], array_keys($service->swapCandidateOptions($a, 89662)));
        }
    }

    public function test_bus_swap_with_unresolvable_target_is_validation_failure(): void
    {
        $actor = User::query()->where('role', 'owner')->orderBy('id')->first()
            ?? User::query()->orderBy('id')->first();
        if (! $actor instanceof User) {
            $this->markTestSkipped('No user available for authorized swap path.');
        }
        $this->actingAs($actor);

        $a = $this->createMonthly(89651, '2026-10-01');
        $result = app(ContentProjectCommandBus::class)->dispatch(
            new ChangeContentProjectWriterCommand((int) $a->id, 89652, 0, 89651),
            ActorContext::user((int) $actor->id, null),
        );

        self::assertFalse($result->success);
        self::assertSame(ContentProjectActionCodes::VALIDATION_FAILED, $result->code);
        // A swap with an empty target must NOT degrade into a single Change Writer.
        self::assertSame(89651, (int) $a->fresh()?->user_id);
    }

    // ── 4. Concurrent assignment changes ────────────────────────────────────────

    public function test_swap_rejects_when_target_writer_changed_since_confirmation(): void
    {
        $a = $this->createMonthly(89701, '2026-10-01', 'Stale A');
        $b = $this->createMonthly(89702, '2026-10-01', 'Stale B');

        // Someone reassigned B to writer 89703 after the modal was opened (operator saw 89702).
        app(ChangeContentProjectWriterService::class)->changeWriter($b, 89703);

        $result = app(ChangeContentProjectWriterService::class)
            ->swapWriters($a, (int) $b->id, 89701, 89702);

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(ContentProjectActionCodes::CONFIRMATION_STALE, $result['code'] ?? null);
        self::assertSame(89701, (int) $a->fresh()?->user_id);
        self::assertSame(89703, (int) $b->fresh()?->user_id);
    }

    public function test_swap_rejects_when_current_project_writer_changed_since_confirmation(): void
    {
        $a = $this->createMonthly(89801, '2026-10-01', 'Stale cur A');
        $b = $this->createMonthly(89802, '2026-10-01', 'Stale cur B');

        app(ChangeContentProjectWriterService::class)->changeWriter($a, 89803);

        // Stale in-memory model still says 89801; service must use the locked live row.
        $staleA = SeoProject::query()->findOrFail((int) $a->id);
        $staleA->user_id = 89801;

        $result = app(ChangeContentProjectWriterService::class)
            ->swapWriters($staleA, (int) $b->id, 89801, 89802);

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(ContentProjectActionCodes::CONFIRMATION_STALE, $result['code'] ?? null);
        self::assertSame(89803, (int) $a->fresh()?->user_id);
        self::assertSame(89802, (int) $b->fresh()?->user_id);
    }

    // ── 5. Transaction rollback ─────────────────────────────────────────────────

    public function test_swap_rolls_back_first_reassignment_when_second_fails_business_rule(): void
    {
        $this->bindWriterMonthlyCapacity(5);
        // Same month, cap 5: writer A = A(1) + other(4) = 5. B has 3 items.
        // Step 1 (A → writer B): net 1-3 ≤ 0 → OK. Step 2 (B → writer A): 4 used + 3 > 5 → fails.
        $a = $this->createMonthly(89901, '2026-10-01', 'Rb A');
        $b = $this->createMonthly(89902, '2026-10-01', 'Rb B');
        $this->fillTasks($a, 1);
        $this->fillTasks($b, 3);
        $otherA = $this->createMonthly(89901, '2026-10-01', 'Rb A other');
        $this->fillTasks($otherA, 4);

        $articleA = null;
        if (Schema::connection('omi_seo_ai')->hasTable('articles')) {
            $articleA = $this->createArticle(89901, 'Rb art A');
            $taskA = SeoProjectTask::query()->where('project_id', (int) $a->id)->firstOrFail();
            $taskA->forceFill(['article_id' => (int) $articleA->id])->save();
        }

        $result = app(ChangeContentProjectWriterService::class)
            ->swapWriters($a, (int) $b->id, 89901, 89902);

        self::assertFalse($result['ok'] ?? true);
        self::assertSame(ContentProjectActionCodes::WRITER_CAPACITY_EXCEEDED, $result['code'] ?? null);
        self::assertSame((int) $b->id, (int) ($result['metadata']['failed_project_id'] ?? 0));

        // First side (A → writer B) was applied inside the transaction and must be rolled back.
        self::assertSame(89901, (int) $a->fresh()?->user_id);
        self::assertSame(89902, (int) $b->fresh()?->user_id);
        if ($articleA instanceof SeoArticle) {
            self::assertSame(89901, (int) SeoArticle::query()->findOrFail((int) $articleA->id)->user_id);
        }
    }

    public function test_swap_rolls_back_both_sides_on_unexpected_failure(): void
    {
        $a = $this->createMonthly(90001, '2026-10-01', 'Ex A');
        $b = $this->createMonthly(90002, '2026-10-01', 'Ex B');
        $bId = (int) $b->id;

        // Simulate a DB failure on the second reassignment (B → writer A).
        DB::connection('omi_seo_ai')->listen(function (QueryExecuted $query) use ($bId): void {
            if (str_starts_with(strtolower(ltrim($query->sql)), 'update')
                && str_contains($query->sql, 'seo_projects')
                && in_array($bId, array_map('intval', $query->bindings), true)
            ) {
                throw new RuntimeException('simulated failure on second reassignment');
            }
        });

        try {
            app(ChangeContentProjectWriterService::class)->swapWriters($a, $bId, 90001, 90002);
            self::fail('Expected simulated failure.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated failure on second reassignment', $e->getMessage());
        }

        self::assertSame(90001, (int) SeoProject::query()->whereKey((int) $a->id)->value('user_id'));
        self::assertSame(90002, (int) SeoProject::query()->whereKey($bId)->value('user_id'));
    }

    // ── helpers (mirror ChangeContentProjectWriterIntegrationTest) ──────────────

    private function bindWriterMonthlyCapacity(int $capacity): void
    {
        $capacitySettings = ContentProjectWriterCapacitySettingsService::withDefaults();
        $mem = new \ReflectionProperty($capacitySettings, 'inMemorySettings');
        $mem->setAccessible(true);
        $mem->setValue($capacitySettings, [
            ContentProjectWriterCapacitySettingsService::KEY_DEFAULT_CAPACITY => $capacity,
        ]);
        $this->app->instance(ContentProjectWriterCapacitySettingsService::class, $capacitySettings);
        $this->app->forgetInstance(ContentProjectWriterMonthlyCapacityService::class);
        $this->app->forgetInstance(WriterMonthlyCapacityGate::class);
        $this->app->forgetInstance(ChangeContentProjectWriterService::class);
        try {
            cache()->forget('content_writer_monthly_capacity_settings.v1');
        } catch (\Throwable) {
            // ignore
        }
    }

    private function createMonthly(int $userId, string $month, string $name = 'SW proj'): SeoProject
    {
        return SeoProject::query()->create([
            'name' => $name.' '.uniqid('', true),
            'user_id' => $userId,
            'site_id' => null,
            'month' => $month,
            'status' => SeoProject::STATUS_MANUAL,
            'kind' => SeoProject::KIND_MONTHLY,
            'total_tasks' => 0,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attrs
     */
    private function addTask(SeoProject $project, array $attrs = [], string $targetDate = '2026-10-01'): SeoProjectTask
    {
        $task = SeoProjectTask::query()->create(array_merge([
            'project_id' => (int) $project->id,
            'site_id' => null,
            'type' => SeoProjectTask::TYPE_CREATE,
            'source_content' => 'sw-'.(++$this->seq),
            'keyword' => 'sw-kw-'.$this->seq,
            'status' => SeoProjectTask::STATUS_PENDING,
            'target_date' => $targetDate,
        ], $attrs));
        $project->syncTotalTasksCounter();

        return $task;
    }

    private function fillTasks(SeoProject $project, int $count, string $targetDate = '2026-10-01'): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->addTask($project, [], $targetDate);
        }
    }

    private function createArticle(int $userId, string $title): SeoArticle
    {
        $slug = 'sw-'.strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $title)).'-'.(++$this->seq);

        return SeoArticle::query()->create([
            'site_id' => 99001,
            'user_id' => $userId,
            'title' => $title,
            'slug' => $slug,
            'body' => '<p>'.$title.'</p>',
            'status' => 'published',
        ]);
    }
}
