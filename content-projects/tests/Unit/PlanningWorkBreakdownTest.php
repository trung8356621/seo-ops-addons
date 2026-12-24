<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkBreakdownService;
use PHPUnit\Framework\TestCase;

/**
 * Pure checks of the draft staff plan: no database, no provider.
 */
final class PlanningWorkBreakdownTest extends TestCase
{
    private function item(int $site, string $ref, string $kind, string $keyword, ?int $volume = null, ?float $score = null, ?string $topic = null): array
    {
        return ['ref' => $ref, 'plan_ref' => 'cp_'.$kind, 'site_id' => $site, 'domain' => 'site'.$site.'.test', 'kind' => $kind, 'keyword' => $keyword, 'title' => $keyword, 'search_volume' => $volume, 'seo_score' => $score, 'topic' => $topic];
    }

    private function writers(array $remaining): array
    {
        $out = [];
        foreach ($remaining as $id => $left) {
            $out[] = ['id' => $id, 'name' => 'W'.$id, 'remaining' => $left, 'counted' => true];
        }

        return $out;
    }

    public function test_tokens_fold_vietnamese_and_drop_function_words(): void
    {
        $s = new PlanningWorkBreakdownService;
        $this->assertSame(['may', 'balo', 'gia', 're'], $s->tokens('May Balô giá rẻ'));
        $this->assertSame(['tui', 'vai', 'khong', 'det', 'de', 'dung', 'qua'], $s->tokens('Túi vải không dệt để đựng quà'));
        $this->assertSame(['in', 'the', 'nhua', 'mau', 'do'], $s->tokens('In thẻ nhựa màu đỏ'), 'meaningful words survive diacritic folding');
        $this->assertSame(['xuong', 'may', 'tui'], $s->tokens('xưởng may túi'));
        $this->assertSame(['dia', 'chi', 'may', 'balo'], $s->tokens('Địa chỉ may balo'));
    }

    public function test_a_cluster_named_from_an_old_article_keeps_its_vietnamese_marks(): void
    {
        $svc = app(PlanningWorkBreakdownService::class);
        $row = static fn (int $id, string $keyword, string $title): array => ['id' => $id, 'site_id' => 1, 'object_type' => 'article', 'object_id' => $id, 'original' => ['focus_keyword' => $keyword, 'title' => $title]];
        $labels = $svc->clusterLabels([$row(1, 'kỹ thuật may đáy balo', 'x'), $row(2, '', 'Cấu tạo Balo'), $row(3, 'ky thuat may', 'Kỹ thuật may'), $row(4, '', '')]);
        $this->assertSame(['Kỹ thuật', 'Cấu tạo', 'Kỹ thuật', 'Khác'], array_column($labels, 'cluster'));
    }

    public function test_cross_site_duplicate_with_existing_article_is_resolved_by_evidence_and_owner_can_override(): void
    {
        $s = new PlanningWorkBreakdownService;
        $items = [
            $this->item(1, 'keyword:1', 'new', 'May balo giá rẻ', 900),
            $this->item(2, 'keyword:2', 'new', 'may balô giá rẻ', 1500),
            $this->item(3, 'article:3', 'rewrite', 'Giá rẻ may balo', null, 40.0),
            $this->item(1, 'keyword:4', 'new', 'balo du lịch nữ', 300),
        ];
        $plan = $s->build($items, $this->writers([10 => 20, 11 => 20]), ['month' => '2027-01', 'today' => '2026-12-21']);
        $dups = array_values(array_filter($plan['exceptions'], static fn (array $e): bool => $e['type'] === 'cross_site_duplicate'));
        $this->assertCount(1, $dups);
        $this->assertSame('blocking', $dups[0]['severity']);
        $this->assertSame('3:article:3', $dups[0]['recommended_keep'], 'an existing article on one website keeps the topic');
        // Evidence is a basis: resolved without the Owner (who only handles what has no basis).
        $this->assertSame('evidence', $dups[0]['basis']);
        $this->assertSame('recommended', $dups[0]['decision']);
        $this->assertSame('evidence', $dups[0]['decision_source']);
        $this->assertFalse($dups[0]['decision_required']);
        $this->assertTrue($plan['owner_review']['ready_to_assign']);
        $this->assertSame(0, $plan['owner_review']['decisions_open']);
        $this->assertSame(1, $plan['owner_review']['resolved_by_evidence']);
        $this->assertTrue($plan['draft']);
        $this->assertFalse($plan['creates_projects']);
        $this->assertFalse($plan['assigns_staff']);
        $this->assertSame('agent_prepares_staff_reviews', $plan['workflow']);

        $decided = $plan;
        $this->assertSame(2, $decided['totals']['held']);
        $byKey = array_column($decided['items'], null, 'key');
        $this->assertSame('planned', $byKey['3:article:3']['status']);
        $this->assertSame('held', $byKey['1:keyword:1']['status']);
        $this->assertNull($byKey['1:keyword:1']['writer_id'], 'held items get no writer');

        $all = $s->build($items, $this->writers([10 => 20, 11 => 20]), ['month' => '2027-01', 'today' => '2026-12-21', 'decisions' => [$dups[0]['key'] => 'keep_all']]);
        $this->assertSame(0, $all['totals']['held']);
        $this->assertSame('owner', array_values(array_filter($all['exceptions'], static fn (array $e): bool => $e['type'] === 'cross_site_duplicate'))[0]['decision_source']);
        $this->assertTrue($all['owner_review']['ready_to_assign']);
    }

    public function test_overlap_is_a_warning_only(): void
    {
        $s = new PlanningWorkBreakdownService;
        $plan = $s->build([
            $this->item(1, 'keyword:1', 'new', 'túi vải không dệt in logo giá rẻ', 100),
            $this->item(2, 'keyword:2', 'new', 'túi vải không dệt in logo', 100),
            $this->item(2, 'keyword:3', 'new', 'túi vải không dệt in logo theo yêu cầu', 50),
        ], $this->writers([10 => 10]), ['month' => '2027-01', 'today' => '2026-12-21']);
        $overlaps = array_values(array_filter($plan['exceptions'], static fn (array $e): bool => $e['type'] === 'cross_site_overlap'));
        $this->assertNotEmpty($overlaps);
        foreach ($overlaps as $o) {
            $this->assertSame('warning', $o['severity']);
            $this->assertCount(2, array_unique($o['sites']), 'overlap is always between two websites');
        }
        $this->assertTrue($plan['owner_review']['ready_to_assign'], 'overlaps never block assignment');
    }

    public function test_priority_capacity_site_affinity_reviewer_and_deadlines(): void
    {
        $s = new PlanningWorkBreakdownService;
        $items = [];
        for ($i = 1; $i <= 10; $i++) {
            $items[] = $this->item(1, 'keyword:'.$i, 'new', 'balo học sinh mẫu '.$i, $i * 100, null, 'Balo học sinh');
        }
        for ($i = 11; $i <= 16; $i++) {
            $items[] = $this->item(2, 'keyword:'.$i, 'new', 'túi canvas số '.$i, null, null, 'Túi canvas');
        }
        $items[] = $this->item(2, 'article:90', 'rewrite', 'Bài cũ điểm thấp', null, 35.0);
        $items[] = $this->item(2, 'article:91', 'rewrite', 'Bài cũ điểm khá', null, 65.0);
        $items[] = $this->item(2, 'article:92', 'rewrite', 'Bài cũ chưa chấm', null, null);
        $plan = $s->build($items, $this->writers([10 => 12, 11 => 6, 12 => 0]), ['month' => '2027-01', 'today' => '2026-12-21']);
        $byKey = array_column($plan['items'], null, 'key');

        $this->assertSame('P1', $byKey['1:keyword:10']['priority'], 'top 20% search volume');
        $this->assertSame('P1', $byKey['1:keyword:9']['priority']);
        $this->assertSame('P3', $byKey['1:keyword:1']['priority']);
        $this->assertSame('P3', $byKey['2:keyword:11']['priority'], 'unknown volume is never P1');
        $this->assertSame('P1', $byKey['2:article:90']['priority']);
        $this->assertSame('P2', $byKey['2:article:91']['priority']);
        $this->assertSame('P2', $byKey['2:article:92']['priority']);

        // Capacity: 12 + 6 = 18 slots for 19 items; writer 12 has no capacity.
        $this->assertSame(18, $plan['totals']['planned']);
        $this->assertSame(1, $plan['totals']['unplaced']);
        $this->assertTrue($plan['owner_review']['ready_to_assign'], 'shortage is a warning; assignment fills what fits');
        $this->assertContains('capacity_shortage', array_column($plan['exceptions'], 'type'));
        $writers = array_column($plan['writers'], null, 'id');
        $this->assertArrayNotHasKey(12, $writers);
        $this->assertLessThanOrEqual(12, $writers[10]['assigned']);
        $this->assertLessThanOrEqual(6, $writers[11]['assigned']);

        // A cluster stays with one writer while it fits.
        $balo = array_values(array_filter($plan['items'], static fn (array $r): bool => $r['cluster'] === 'Balo học sinh'));
        $this->assertCount(1, array_unique(array_column($balo, 'writer_id')));
        $this->assertSame('keyword_foundation_topic', $balo[0]['cluster_source']);

        foreach ($plan['items'] as $r) {
            if ($r['status'] !== 'planned') {
                continue;
            }
            // Agent prepares, ONE employee is responsible and reviews: no staff reviewer split.
            $this->assertSame($r['writer_id'], $r['staff_id']);
            $this->assertArrayNotHasKey('reviewer_id', $r);
            $this->assertMatchesRegularExpression('/^2027-01-\d\d$/', (string) $r['prepare_due']);
            $this->assertGreaterThan($r['prepare_due'], $r['review_due']);
            $this->assertNotSame('7', (new \DateTimeImmutable($r['prepare_due']))->format('N'), 'no Sunday deadlines');
        }
        // P1 of a writer is due no later than their P3.
        foreach ([10, 11] as $w) {
            $mine = array_values(array_filter($plan['items'], static fn (array $r): bool => $r['writer_id'] === $w));
            $p1 = array_filter($mine, static fn (array $r): bool => $r['priority'] === 'P1');
            $p3 = array_filter($mine, static fn (array $r): bool => $r['priority'] === 'P3');
            if ($p1 !== [] && $p3 !== []) {
                $this->assertLessThanOrEqual(min(array_column($p3, 'prepare_due')), max(array_column($p1, 'prepare_due')));
            }
        }
    }

    public function test_no_writer_blocks_and_current_month_starts_today(): void
    {
        $s = new PlanningWorkBreakdownService;
        $plan = $s->build([$this->item(1, 'keyword:1', 'new', 'balo', 10)], [], ['month' => '2026-12', 'today' => '2026-12-21']);
        $this->assertFalse($plan['owner_review']['ready_to_assign']);
        $this->assertSame('2026-12-21', $plan['workdays']['first']);
        $empty = $s->build([], [], ['month' => '2026-12', 'today' => '2026-12-21']);
        $this->assertTrue($empty['owner_review']['ready_to_assign'], 'nothing left to assign is not an exception');
    }
}
