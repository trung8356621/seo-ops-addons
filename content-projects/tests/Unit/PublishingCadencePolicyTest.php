<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Carbon\Carbon;
use InvalidArgumentException;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Publishing\PublishingCadencePolicy;
use PHPUnit\Framework\TestCase;

/**
 * Urgent (1 / 5 min) + Normal (1 / day) — pure allocation, no DB, no WordPress.
 */
final class PublishingCadencePolicyTest extends TestCase
{
    private const TZ = 'Asia/Ho_Chi_Minh';

    private function now(): Carbon
    {
        return Carbon::parse('2026-12-08 14:30:20', self::TZ);
    }

    /** @param list<Carbon> $slots @return list<string> */
    private function local(array $slots): array
    {
        return array_map(static fn (Carbon $c): string => $c->copy()->timezone(self::TZ)->format('Y-m-d H:i'), $slots);
    }

    public function test_only_two_modes(): void
    {
        self::assertSame(['urgent', 'normal'], PublishingCadencePolicy::modes());
        self::assertFalse(PublishingCadencePolicy::isCadenceMode('quick'));
        self::assertFalse(PublishingCadencePolicy::isCadenceMode('monthly_even'));
        $this->expectException(InvalidArgumentException::class);
        (new PublishingCadencePolicy)->allocate('in_day', 1, [], self::TZ, $this->now());
    }

    public function test_urgent_every_five_minutes_from_now_plus_safety(): void
    {
        $slots = (new PublishingCadencePolicy)->allocate('urgent', 4, [], self::TZ, $this->now());

        self::assertSame(['2026-12-08 14:35', '2026-12-08 14:40', '2026-12-08 14:45', '2026-12-08 14:50'], $this->local($slots));
        self::assertSame('UTC', $slots[0]->timezoneName);
    }

    public function test_urgent_skips_existing_scheduled_slots(): void
    {
        $occupied = [
            Carbon::parse('2026-12-08 14:37', self::TZ),
            Carbon::parse('2026-12-08 14:50', self::TZ)->utc()->toIso8601String(),
        ];
        $slots = (new PublishingCadencePolicy)->allocate('urgent', 3, $occupied, self::TZ, $this->now());

        // 14:35 clashes with 14:37 → 14:42; 14:47 clashes with 14:50 → 14:55; then 15:00.
        self::assertSame(['2026-12-08 14:42', '2026-12-08 14:55', '2026-12-08 15:00'], $this->local($slots));
        $this->assertMinGap($slots, $occupied, 5 * 60);
    }

    public function test_normal_one_per_day_without_month_bound(): void
    {
        $slots = (new PublishingCadencePolicy)->allocate('normal', 40, [], self::TZ, $this->now());

        self::assertCount(40, $slots);
        self::assertSame('2026-12-08 14:35', $this->local($slots)[0]);
        self::assertSame('2027-01-16 14:35', $this->local($slots)[39]); // crosses month + year
        $days = array_map(static fn (string $l): string => substr($l, 0, 10), $this->local($slots));
        self::assertCount(40, array_unique($days));
    }

    public function test_normal_skips_days_already_taken_on_site(): void
    {
        $occupied = [
            Carbon::parse('2026-12-08 09:00', self::TZ), // today taken (even earlier today)
            Carbon::parse('2026-12-10 20:00', self::TZ),
        ];
        $slots = (new PublishingCadencePolicy)->allocate('normal', 3, $occupied, self::TZ, $this->now());

        self::assertSame(['2026-12-09 14:35', '2026-12-11 14:35', '2026-12-12 14:35'], $this->local($slots));
    }

    public function test_eligibility_loads_article_so_update_existing_items_are_excluded(): void
    {
        // Regression 2026-12-08: without the article/WP link, rewrite items looked schedulable
        // and schedulePlan then rejected the whole batch ("Bai viet lai se cap nhat ngay").
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/ContentProject/ContentProjectAutoScheduleService.php');
        self::assertStringContainsString("->with(['article.wordpressLink'])", $src);
    }

    public function test_zero_count_returns_empty(): void
    {
        self::assertSame([], (new PublishingCadencePolicy)->allocate('urgent', 0, [], self::TZ, $this->now()));
    }

    /**
     * @param  list<Carbon>  $slots
     * @param  list<string|Carbon>  $occupied
     */
    private function assertMinGap(array $slots, array $occupied, int $gapSeconds): void
    {
        $all = array_merge(
            array_map(static fn (Carbon $c): int => $c->getTimestamp(), $slots),
            array_map(static fn (string|Carbon $c): int => ($c instanceof Carbon ? $c : Carbon::parse($c))->getTimestamp(), $occupied),
        );
        sort($all);
        for ($i = 1; $i < count($all); $i++) {
            self::assertGreaterThanOrEqual($gapSeconds, $all[$i] - $all[$i - 1]);
        }
    }
}
