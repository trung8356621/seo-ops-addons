<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialStatus as S;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOpsStateClassifier;
use PHPUnit\Framework\TestCase;

/**
 * Acceptance A–G for the single editorial status resolver.
 * NORMAL = chưa Generate thành công · CẦN BIÊN TẬP = Generate thành công, chưa duyệt · ĐÃ BIÊN TẬP = đã duyệt.
 */
final class ContentProjectEditorialStatusTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function item(array $overrides = []): array
    {
        return array_merge([
            'task_status' => 'pending',
            'type' => 'create',
            'article_id' => 0,
            'execution_status' => '',
            'generation_completed_at' => null,
            'task_created_at' => '2026-08-01T08:00:00+07:00',
            'review_status' => 'draft',
            'approval_at' => null,
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private static function generated(array $overrides = []): array
    {
        return self::item(array_merge([
            'task_status' => 'completed',
            'article_id' => 13626,
            'execution_status' => 'success',
            'generation_completed_at' => '2026-08-05T10:00:00+07:00',
        ], $overrides));
    }

    public function test_a_new_item_is_normal(): void
    {
        self::assertSame(S::NORMAL, S::resolve(self::item()));
    }

    public function test_b_generate_success_is_needs_editing_for_create_and_rewrite(): void
    {
        self::assertSame(S::NEEDS_EDITING, S::resolve(self::generated()));
        self::assertSame(S::NEEDS_EDITING, S::resolve(self::generated(['type' => 'rewrite', 'article_id' => 4370])));
    }

    public function test_b_running_or_intermediate_step_stays_normal(): void
    {
        // Outline / Vocabulary done but workflow still running (task not completed).
        self::assertSame(S::NORMAL, S::resolve(self::item(['task_status' => 'writing', 'article_id' => 13626, 'execution_status' => 'processing'])));
        // A newer attempt queued on an already generated item.
        self::assertSame(S::NORMAL, S::resolve(self::generated(['execution_status' => 'pending'])));
    }

    public function test_c_approval_after_generation_is_edited(): void
    {
        self::assertSame(S::EDITED, S::resolve(self::generated([
            'review_status' => 'approved',
            'approval_at' => '2026-08-06T09:00:00+07:00',
        ])));
        // Finalized (archived) after approval keeps Đã biên tập.
        self::assertSame(S::EDITED, S::resolve(self::generated([
            'review_status' => 'archived',
            'approval_at' => '2026-08-07T09:00:00+07:00',
        ])));
    }

    public function test_c_unapprove_returns_to_needs_editing(): void
    {
        self::assertSame(S::NEEDS_EDITING, S::resolve(self::generated([
            'review_status' => 'pending_review',
            'approval_at' => '2026-08-06T09:00:00+07:00',
        ])));
    }

    public function test_d_repeated_approval_keeps_one_edited_item(): void
    {
        $rows = [self::generated(['review_status' => 'approved', 'approval_at' => '2026-08-09T09:00:00+07:00'])];
        self::assertSame([S::NORMAL => 0, S::NEEDS_EDITING => 0, S::EDITED => 1], S::count($rows));
    }

    public function test_e_generate_failure_is_not_success_even_with_article_id(): void
    {
        self::assertSame(S::NORMAL, S::resolve(self::item([
            'task_status' => 'failed', 'article_id' => 4370, 'execution_status' => 'failed',
        ])));
        // Error acknowledged (task flipped to completed) — latest attempt still failed.
        self::assertSame(S::NORMAL, S::resolve(self::generated(['execution_status' => 'failed'])));
        // Skipped attempt with no successful generation of this job.
        self::assertSame(S::NORMAL, S::resolve(self::generated(['execution_status' => 'skipped', 'generation_completed_at' => null])));
    }

    public function test_f_rewrite_existing_article_with_old_approval_is_not_edited(): void
    {
        $existing = self::item([
            'type' => 'rewrite',
            'article_id' => 4370,
            'review_status' => 'approved',
            'approval_at' => '2026-05-01T09:00:00+07:00',
            'task_created_at' => '2026-08-01T08:00:00+07:00',
        ]);
        // Not generated yet for this job → Normal, old approval ignored.
        self::assertSame(S::NORMAL, S::resolve($existing));

        // Generated for this job → Cần biên tập until approved again.
        $rewritten = array_merge($existing, [
            'task_status' => 'completed',
            'execution_status' => 'success',
            'generation_completed_at' => '2026-08-10T10:00:00+07:00',
        ]);
        self::assertSame(S::NEEDS_EDITING, S::resolve($rewritten));

        self::assertSame(S::EDITED, S::resolve(array_merge($rewritten, ['approval_at' => '2026-08-11T09:00:00+07:00'])));
    }

    public function test_f_improve_uses_join_time_as_anchor(): void
    {
        $improve = self::item([
            'type' => 'improve', 'task_status' => 'pending', 'article_id' => 900,
            'review_status' => 'approved', 'approval_at' => '2026-07-01T09:00:00+07:00',
        ]);
        self::assertSame(S::NEEDS_EDITING, S::resolve($improve));
        self::assertSame(S::EDITED, S::resolve(array_merge($improve, ['approval_at' => '2026-08-02T09:00:00+07:00'])));
    }

    public function test_g_counters_equal_filters_and_are_disjoint(): void
    {
        $rows = [
            self::item(),
            self::item(['task_status' => 'failed', 'article_id' => 4370, 'execution_status' => 'failed']),
            self::generated(),
            self::generated(['is_content_manager_reviewed' => true, 'viewed_generation_completed_at' => '2026-08-05T10:00:00+07:00']),
            self::generated(['review_status' => 'approved', 'approval_at' => '2026-08-06T09:00:00+07:00']),
        ];
        $counts = S::count($rows);
        self::assertSame([S::NORMAL => 2, S::NEEDS_EDITING => 2, S::EDITED => 1], $counts);
        self::assertSame(count($rows), array_sum($counts));

        $summary = ContentProjectOpsStateClassifier::countSummary($rows);
        self::assertSame(2, $summary['normal']);
        self::assertSame(2, $summary['recently_completed']);
        self::assertSame(1, $summary['waiting_review']);

        foreach ([['normal', 2], ['recently_completed', 2], ['in_review_reporting', 1]] as [$filter, $expected]) {
            $hits = array_filter($rows, static fn (array $r): bool => ContentProjectOpsStateClassifier::matchesSummaryFilter($r, $filter));
            self::assertCount($expected, $hits, $filter);
        }
        foreach ($rows as $row) {
            $memberships = 0;
            foreach (['normal', 'recently_completed', 'in_review_reporting'] as $filter) {
                $memberships += ContentProjectOpsStateClassifier::matchesSummaryFilter($row, $filter) ? 1 : 0;
            }
            self::assertSame(1, $memberships);
        }
    }

    public function test_precomputed_status_wins(): void
    {
        self::assertSame(S::EDITED, S::resolve(['editorial_status' => S::EDITED]));
    }
}
