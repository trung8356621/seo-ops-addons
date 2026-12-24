<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningAutomationService;
use PHPUnit\Framework\TestCase;

/** The content mix the Owner approved is written into the child plans exactly; totals stay. */
final class PlanningContentMixAdjustTest extends TestCase
{
    public function test_counts_are_exact_and_the_agent_fields_stay(): void
    {
        $plans = [
            ['group' => 'new', 'title' => 'A', 'topics' => ['x y'], 'sites' => [['site_id' => 1, 'count' => 20, 'topic_refs' => ['ms:1']]]],
            ['group' => 'rewrite', 'title' => 'B', 'sites' => [['site_id' => 1, 'count' => 5]]],
        ];
        $out = PlanningAutomationService::withContentMix($plans, ['new' => [1 => 39], 'rewrite' => [1 => 10]], ['new' => [1 => 10], 'rewrite' => [1 => 3]], 'Owner duyệt');
        self::assertSame(['count' => 39, 'product_count' => 10, 'site_id' => 1, 'topic_refs' => ['ms:1']], $out[0]['sites'][0]);
        self::assertSame(3, $out[1]['sites'][0]['product_count']);
        self::assertSame('Owner duyệt', $out[0]['mix_reason']);
        self::assertSame(['x y'], $out[0]['topics']);
    }

    public function test_several_plans_and_a_site_the_agent_left_out(): void
    {
        $plans = [
            ['group' => 'new', 'title' => 'A', 'sites' => [['site_id' => 1, 'count' => 2]]],
            ['group' => 'new', 'title' => 'B', 'sites' => [['site_id' => 1, 'count' => 1]]],
        ];
        $out = PlanningAutomationService::withContentMix($plans, ['new' => [1 => 10, 2 => 6]], ['new' => [1 => 7, 2 => 4]]);
        $sum = ['count' => [], 'product_count' => []];
        foreach ($out as $plan) {
            foreach ($plan['sites'] as $s) {
                self::assertLessThanOrEqual($s['count'], $s['product_count']);
                foreach (['count', 'product_count'] as $k) {
                    $sum[$k][$s['site_id']] = ($sum[$k][$s['site_id']] ?? 0) + $s[$k];
                }
            }
        }
        self::assertSame([1 => 10, 2 => 6], $sum['count']);
        self::assertSame([1 => 7, 2 => 4], $sum['product_count']);
    }

    public function test_more_products_than_items_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PlanningAutomationService::withContentMix([], ['new' => [1 => 5]], ['new' => [1 => 6]]);
    }
}
