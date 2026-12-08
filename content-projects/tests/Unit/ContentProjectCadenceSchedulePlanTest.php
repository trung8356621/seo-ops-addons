<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\Content\Support\SystemDateTime;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectAutoScheduleService;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Publishing\PublishingCadencePolicy;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\PublishingSchedulePlan;
use Tests\TestCase;

/**
 * Cadence plan reads other scheduled articles of the same site (in-memory sqlite only).
 * Never touches WordPress or a real database.
 */
final class ContentProjectCadenceSchedulePlanTest extends TestCase
{
    private const TZ = 'Asia/Ho_Chi_Minh';

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) DB::connection('omi_seo_ai')->getDatabaseName();
        if (DB::connection('omi_seo_ai')->getDriverName() !== 'sqlite' || $db !== ':memory:') {
            $this->markTestSkipped('Requires in-memory sqlite for omi_seo_ai.');
        }

        SystemDateTime::useConfig(['timezone' => self::TZ, 'preset' => 'vi']);
        // UTC instance: Carbon adopts test-now tz when parsing DB values (app tz = UTC).
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:30:00', self::TZ)->utc());

        Schema::connection('omi_seo_ai')->dropIfExists('seo_project_tasks');
        Schema::connection('omi_seo_ai')->create('seo_project_tasks', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('project_id')->default(1);
            $t->unsignedBigInteger('site_id')->nullable();
            $t->timestamp('scheduled_publish_at')->nullable();
            $t->string('publish_queue_status')->nullable();
            $t->timestamp('publish_published_at')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->softDeletes();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SystemDateTime::useConfig(null);
        parent::tearDown();
    }

    private function task(int $siteId, ?string $localAt = null, ?string $status = 'none', ?string $publishedAt = null): int
    {
        return (int) DB::connection('omi_seo_ai')->table('seo_project_tasks')->insertGetId([
            'site_id' => $siteId,
            'scheduled_publish_at' => $localAt ? Carbon::parse($localAt, self::TZ)->utc()->format('Y-m-d H:i:s') : null,
            'publish_queue_status' => $status,
            'publish_published_at' => $publishedAt,
        ]);
    }

    private function plan(string $mode, array $ids): PublishingSchedulePlan
    {
        $service = (new \ReflectionClass(ContentProjectAutoScheduleService::class))->newInstanceWithoutConstructor();
        \Closure::bind(function (): void {
            $this->cadencePolicy = new PublishingCadencePolicy;
        }, $service, ContentProjectAutoScheduleService::class)();

        $m = new \ReflectionMethod(ContentProjectAutoScheduleService::class, 'buildCadencePlan');

        return $m->invoke($service, $mode, $ids, [], self::TZ);
    }

    /** @return array<int, string> */
    private function localMap(PublishingSchedulePlan $plan): array
    {
        return array_map(
            static fn (string $iso): string => Carbon::parse($iso)->timezone(self::TZ)->format('Y-m-d H:i'),
            $plan->itemScheduleMap,
        );
    }

    public function test_urgent_avoids_same_site_slots_and_ignores_other_sites_and_finished_items(): void
    {
        $this->task(7, '2026-12-08 14:36');                         // same site, pending → blocks
        $this->task(8, '2026-12-08 14:41');                         // other site → ignored
        $this->task(7, '2026-12-08 14:46', 'published', '2026-12-08 07:46:00'); // published → ignored
        $this->task(7, '2026-12-08 14:51', 'cancelled');            // cancelled → ignored
        $a = $this->task(7);
        $b = $this->task(7);
        $c = $this->task(7);

        $plan = $this->plan('urgent', [$a, $b, $c]);

        self::assertSame([
            $a => '2026-12-08 14:41',
            $b => '2026-12-08 14:46',
            $c => '2026-12-08 14:51',
        ], $this->localMap($plan));
        self::assertSame('2026-12-08 14:51', Carbon::parse((string) $plan->lastPublishAt)->timezone(self::TZ)->format('Y-m-d H:i'));
        self::assertSame([7], $plan->distributionMeta['site_ids']);
    }

    public function test_normal_skips_taken_days_and_reschedule_excludes_own_slot(): void
    {
        $this->task(7, '2026-12-09 10:00', 'waiting');
        $own = $this->task(7, '2026-12-08 18:00'); // being rescheduled: its own slot must not block today
        $x = $this->task(7);

        $plan = $this->plan('normal', [$own, $x]);

        self::assertSame([
            $own => '2026-12-08 14:35',
            $x => '2026-12-10 14:35',
        ], $this->localMap($plan));
    }

    public function test_sites_are_allocated_independently_and_ordered_by_time(): void
    {
        $a = $this->task(7);
        $b = $this->task(9);
        $c = $this->task(7);

        $plan = $this->plan('urgent', [$a, $b, $c]);

        self::assertSame('2026-12-08 14:35', $this->localMap($plan)[$a]);
        self::assertSame('2026-12-08 14:35', $this->localMap($plan)[$b]);
        self::assertSame('2026-12-08 14:40', $this->localMap($plan)[$c]);
        self::assertCount(3, $plan->eligibleIds);
        self::assertSame($plan->slots, array_values($plan->itemScheduleMap));
    }
}
