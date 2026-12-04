<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectItemOperationsReadModel;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectInReviewReportingDefinition;
use Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectOpsStateClassifier;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Đã biên tập = approval valid for the job. Publishing Queue membership and the Content
 * Manager Save stamp are workflow facts, not approvals. Queue items stay in the editorial
 * scope (counted once) so the three editorial counters sum to the project total.
 */
final class ContentProjectEditedCountUnionTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function generated(array $overrides = []): array
    {
        return array_merge([
            'task_status' => 'completed',
            'article_id' => 13626,
            'generation_status' => 'completed',
            'execution_status' => 'success',
            'generation_completed_at' => '2026-11-01T00:00:00+00:00',
            'review_status' => 'draft',
            'lifecycle' => 'review',
            'queue_status' => 'none',
        ], $overrides);
    }

    public function test_queue_membership_alone_is_not_edited(): void
    {
        $queued = self::generated([
            'in_publishing_queue' => true,
            'publishing_queued_at' => '2026-11-02T00:00:00+00:00',
        ]);
        self::assertFalse(ContentProjectInReviewReportingDefinition::matches($queued));
        self::assertSame('needs_editing', ContentProjectOpsStateClassifier::classify($queued)['editorial_status']);
    }

    public function test_approved_queue_item_counts_as_edited_even_when_queue_waiting(): void
    {
        $queuedWaiting = self::generated([
            'in_publishing_queue' => true,
            'publishing_queued_at' => '2026-11-02T00:00:00+00:00',
            'queue_status' => 'waiting',
            'review_status' => 'approved',
            'approval_at' => '2026-11-01T08:00:00+00:00',
        ]);
        self::assertTrue(ContentProjectInReviewReportingDefinition::matches($queuedWaiting));
        self::assertSame(1, ContentProjectOpsStateClassifier::countSummary([$queuedWaiting])['waiting_review']);
    }

    public function test_cm_stamp_without_approval_is_not_edited(): void
    {
        self::assertFalse(ContentProjectInReviewReportingDefinition::matches(self::generated([
            'is_content_manager_reviewed' => true,
            'content_manager_reviewed_at' => '2026-11-01T00:00:00+00:00',
        ])));
    }

    public function test_repeated_approval_counts_one_item(): void
    {
        // Approval history size is not an input; newest approval evidence only.
        $row = self::generated(['review_status' => 'approved', 'approval_at' => '2026-11-05T00:00:00+00:00']);
        $counts = ContentProjectOpsStateClassifier::countSummary([$row]);
        self::assertSame(1, $counts['waiting_review']);
        self::assertSame(0, $counts['recently_completed']);
        self::assertSame(0, $counts['normal']);
    }

    public function test_counters_are_disjoint_and_sum_to_scope(): void
    {
        $rows = [
            ['task_status' => 'pending', 'type' => 'create', 'article_id' => 0],
            self::generated(),
            self::generated(['task_status' => 'failed', 'execution_status' => 'failed', 'generation_completed_at' => null]),
            self::generated(['review_status' => 'approved', 'approval_at' => '2026-11-03T00:00:00+00:00']),
            self::generated(['in_publishing_queue' => true, 'publishing_queued_at' => '2026-11-02T00:00:00+00:00']),
        ];
        $counts = ContentProjectOpsStateClassifier::countSummary($rows);
        self::assertSame(2, $counts['normal']);
        self::assertSame(2, $counts['recently_completed']);
        self::assertSame(1, $counts['waiting_review']);
        self::assertSame(count($rows), $counts['normal'] + $counts['recently_completed'] + $counts['waiting_review']);
        foreach (['normal', 'needs_review', 'in_review'] as $filter) {
            $matched = array_filter($rows, static fn (array $r): bool => ContentProjectOpsStateClassifier::matchesSummaryFilter($r, $filter));
            $key = ['normal' => 'normal', 'needs_review' => 'recently_completed', 'in_review' => 'waiting_review'][$filter];
            self::assertCount($counts[$key], $matched, 'filter == counter for '.$filter);
        }
    }

    public function test_detail_read_model_counts_and_lists_editorial_over_working_set_only(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(ContentProjectItemOperationsReadModel::class))->getFileName(),
        );
        self::assertStringContainsString('ContentProjectEditorialEvidenceLoader::forTaskIds', $src);
        $start = strpos($src, 'public function forProject');
        $end = strpos($src, 'public function forSiteMonth', (int) $start);
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $chunk = substr($src, (int) $start, (int) $end - (int) $start);
        // Publishing Queue is a separate compartment: never listed or counted as Đã biên tập here.
        self::assertStringContainsString('->inContentProjectWorkingSet()', $chunk);
        self::assertStringContainsString('self::applyEditorialCounts($stats, $listRows)', $chunk);
        self::assertStringNotContainsString('readOnlyPublishingQueueRow', $src);
        self::assertStringNotContainsString('isEditorialFilter', $src);
        self::assertStringNotContainsString('$editedWorkingSet + $publishingQueueCount', $src);
    }

    public function test_listing_index_counts_working_set_only(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(\Omnichannel\Addons\ContentProjects\Support\ContentProject\ContentProjectEditorialListIndex::class))->getFileName(),
        );
        self::assertStringContainsString('->inContentProjectWorkingSet()', $src);
    }
}
