<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Concerns\InteractsWithContentProjectPublishingActions;
use Omnichannel\Addons\Publishing\Filament\Pages\PublishingQueueHub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAddonPath;

final class PublishingQueueOptimisticUiContractTest extends TestCase
{
    public function test_publishing_queue_has_no_bulk_selection_or_select_page(): void
    {
        $list = $this->view('components/content-project-items-list.blade.php');
        $toolbar = $this->view('components/content-project-filter-toolbar.blade.php');
        $hub = $this->view('filament/pages/publishing-queue-hub.blade.php');
        $hubPhp = $this->source(PublishingQueueHub::class);

        self::assertStringContainsString(':show-checkbox="false"', $hub);
        self::assertStringNotContainsString('content-project-bulk-selection-toolbar', $hub);
        self::assertStringNotContainsString('$store.pqOpsUi.selectPage()', $toolbar);
        self::assertStringNotContainsString('$store.pqOpsUi.togglePage()', $list);
        self::assertStringNotContainsString('$store.pqOpsUi.toggleRow', $list);
        self::assertStringNotContainsString('function selectPage', $hubPhp);
        self::assertStringNotContainsString('function bulkPublishNow', $hubPhp);
    }

    public function test_last_activity_processing_is_optimistic_and_reconciles(): void
    {
        $list = $this->view('components/content-project-items-list.blade.php');
        $menu = $this->view('components/publishing-queue-item-actions-menu.blade.php');
        $hub = $this->view('filament/pages/publishing-queue-hub.blade.php');
        $readModel = $this->source(\Omnichannel\Addons\ContentProjects\Services\ContentProject\ContentProjectPublishingQueueReadModel::class);

        self::assertStringContainsString("kind: 'publishing'", $menu);
        self::assertStringContainsString("\$dispatch('cp-ops-row-processing'", $menu);
        self::assertStringContainsString('is_activity_processing', $list);
        self::assertStringContainsString('is_activity_processing', $readModel);
        $activityPos = strpos($readModel, "row['is_activity_processing']");
        self::assertNotFalse($activityPos);
        $activityChunk = substr($readModel, $activityPos, 180);
        self::assertStringContainsString('PUBLISHING', $activityChunk);
        self::assertStringNotContainsString('AWAITING_DELIVERY', $activityChunk);
        self::assertStringContainsString('pendingTaskIds', $hub);
        self::assertStringContainsString('processingRows = {}', $hub);
    }

    public function test_optimistic_click_does_not_dispatch_command_twice(): void
    {
        $menu = $this->view('components/publishing-queue-item-actions-menu.blade.php');
        $trait = $this->source(InteractsWithContentProjectPublishingActions::class);

        self::assertStringContainsString('wire:click="publishOneNow', $menu);
        self::assertStringNotContainsString('$wire.publishOneNow', $menu);
        self::assertSame(1, substr_count($menu, 'wire:click="publishOneNow({{ $tid }})"'));
        self::assertStringContainsString('if (($this->bulkRunning ?? false) === true)', $trait);
        self::assertStringContainsString('ContentProjectCommandBus', $trait);
        self::assertSame(1, substr_count($trait, '->dispatch('));
    }

    /**
     * @param  list<array{task_id: int}>  $rows
     * @return list<int>
     */
    private function selectPageIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row['task_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function pqCheckboxChunk(string $list): string
    {
        $start = strpos($list, '$isPublishingQueue');
        self::assertNotFalse($start);
        $toggle = strpos($list, 'toggleRow', $start);
        self::assertNotFalse($toggle);

        return substr($list, $start, $toggle - $start + 80);
    }

    private function view(string $relative): string
    {
        return (string) file_get_contents(LegacyAddonPath::resolve('resources/views/'.$relative));
    }

    /**
     * @param  class-string  $class
     */
    private function source(string $class): string
    {
        $file = (new ReflectionClass($class))->getFileName();
        self::assertNotFalse($file);

        return (string) file_get_contents($file);
    }
}
