<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Filament\Pages\ContentProjectSeoAuditPlanner;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAddonPath;

/**
 * Draft "Hủy duyệt": bulk + per-row revert Reviewed → Unreviewed.
 */
final class DraftPlanningUnreviewContractTest extends TestCase
{
    private function pageSource(): string
    {
        return (string) file_get_contents(
            (string) (new ReflectionClass(ContentProjectSeoAuditPlanner::class))->getFileName(),
        );
    }

    private function methodChunk(string $name, int $len = 3200): string
    {
        $page = $this->pageSource();
        $start = strpos($page, 'function '.$name);
        self::assertNotFalse($start, $name.' missing');
        $next = strpos($page, "\n    public function ", $start + 10);

        return substr($page, $start, $next !== false ? $next - $start : $len);
    }

    public function test_bulk_unreview_only_clears_planning_review_fields(): void
    {
        $chunk = $this->methodChunk('markUnreviewedSelected');

        self::assertStringContainsString('canManageContentProjectWorkflow', $chunk);
        self::assertStringContainsString('ensurePlanningReviewColumnAvailable', $chunk);
        self::assertStringContainsString("->where('project_id', (int) \$project->getKey())", $chunk);
        self::assertStringContainsString("->whereIn('id', \$ids)", $chunk);
        self::assertStringContainsString("->whereNotNull('planning_reviewed_at')", $chunk);
        self::assertStringContainsString('$task->planning_reviewed_at = null;', $chunk);
        self::assertStringContainsString('$task->planning_reviewed_by = null;', $chunk);
        self::assertStringContainsString("'unreviewed_ids'", $chunk);

        // Must not touch brief / keyword / title / other data, nor bypass Rewrite Brief state.
        foreach ([
            '$task->planning_description', '$task->description', '$task->keyword', '$task->title',
            '$task->source_content', '$task->site_id', '$task->status', '$task->type', 'rewrite_brief',
            'RewriteBrief', 'content_manager_reviewed', 'review_status', 'archived_at', 'auto_approve', 'split(',
        ] as $needle) {
            self::assertStringNotContainsString($needle, $chunk, 'Unreview must not touch: '.$needle);
        }
    }

    public function test_bulk_approve_and_per_row_toggle_unchanged(): void
    {
        $approve = $this->methodChunk('markReviewedSelected');
        self::assertStringContainsString('$task->planning_reviewed_at = $now;', $approve);
        self::assertStringContainsString('$skippedNoDomain++', $approve);

        $toggle = $this->methodChunk('setPlanningReviewed');
        self::assertStringContainsString('$task->planning_reviewed_at = null;', $toggle);
        self::assertStringContainsString('$task->planning_reviewed_by = null;', $toggle);
    }

    public function test_ui_has_bulk_unreview_next_to_review_and_updates_badges(): void
    {
        $items = LegacyAddonPath::read('resources/views/components/content-project-draft-items.blade.php');

        $review = strpos($items, 'data-draft-bulk-action="review"');
        $unreview = strpos($items, 'data-draft-bulk-action="unreview"');
        $move = strpos($items, 'data-draft-bulk-action="move-to-idea"');
        self::assertNotFalse($review);
        self::assertNotFalse($unreview);
        self::assertNotFalse($move);
        self::assertTrue($review < $unreview && $unreview < $move, 'Hủy duyệt must sit right after Duyệt.');

        self::assertStringContainsString('@click="bulkMarkUnreviewed()"', $items);
        self::assertStringContainsString('wire:target="markUnreviewedSelected"', $items);
        self::assertStringContainsString('labelBulkMarkUnreviewed', $items);
        self::assertStringContainsString('planning_bulk_mark_unreviewed', $items);

        $start = strpos($items, 'async bulkMarkUnreviewed()');
        self::assertNotFalse($start);
        $js = substr($items, $start, 2600);
        self::assertStringContainsString('this.selected.includes(row.id) && row.planning_reviewed', $js);
        self::assertStringContainsString('this.lw().markUnreviewedSelected(ids)', $js);
        self::assertStringContainsString('this.counts.reviewed = Math.max(0, this.counts.reviewed - 1);', $js);
        self::assertStringContainsString('this.counts.unreviewed += 1;', $js);
        self::assertStringContainsString('this.applyVisibility();', $js);

        // Per-row revert at the Duyệt column stays wired.
        self::assertStringContainsString('@click="toggleReview(row)"', $items);
        self::assertStringContainsString(':title="row.planning_reviewed ? markUnreviewed : markReviewed"', $items);
    }

    public function test_lang_keys_exist(): void
    {
        foreach (['vi' => 'Hủy duyệt', 'en' => 'Unreview'] as $locale => $label) {
            $lang = LegacyAddonPath::read('lang/'.$locale.'/filament.php');
            self::assertStringContainsString("'planning_bulk_mark_unreviewed' => '".$label."'", $lang);
            self::assertStringContainsString("'planning_bulk_mark_unreviewed_completed'", $lang);
            self::assertStringContainsString("'planning_bulk_mark_unreviewed_body'", $lang);
            self::assertStringContainsString("'planning_bulk_mark_unreviewed_none'", $lang);
        }
    }
}
