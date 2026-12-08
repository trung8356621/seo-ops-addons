<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Tests\Unit;



use Tests\Support\ProjectRoot;
use Tests\Support\LegacyAddonPath;
use PHPUnit\Framework\TestCase;

/**
 * Hub "all projects" must not abort(404) on row schedule actions.
 */
final class PublishingQueueHubScheduleWithoutProjectContractTest extends TestCase
{
    public function test_hub_resolves_project_from_task_instead_of_abort_404(): void
    {
        $src = (string) file_get_contents(
            ProjectRoot::addonsPath().'/publishing/src/Filament/Pages/PublishingQueueHub.php',
        );

        self::assertStringContainsString('actionProjectOverride', $src);
        self::assertStringContainsString('withProjectFromTask', $src);
        self::assertStringContainsString('loadAccessibleProjectForTasks', $src);
        self::assertStringContainsString('function scheduleOneCadence', $src);
        self::assertStringContainsString('throw new Halt', $src);
        self::assertStringNotContainsString('abort(404)', $src);
    }

    public function test_row_menu_offers_only_urgent_and_normal_cadence(): void
    {
        $blade = (string) file_get_contents(
            LegacyAddonPath::resolve('resources/views/components/publishing-queue-item-actions-menu.blade.php'),
        );
        self::assertStringContainsString('scheduleOneCadence({{ $tid }}, \'urgent\')', $blade);
        self::assertStringContainsString('scheduleOneCadence({{ $tid }}, \'normal\')', $blade);
        self::assertStringNotContainsString('scheduleOneInMinutes', $blade);
        self::assertStringNotContainsString('scheduleOneAt', $blade);
        self::assertStringNotContainsString('datetime-local', $blade);

        $toolbar = (string) file_get_contents(
            LegacyAddonPath::resolve('resources/views/components/content-project-bulk-selection-toolbar.blade.php'),
        );
        self::assertStringContainsString("runBulk('bulkScheduleCadence'", $toolbar);
        self::assertStringNotContainsString('bulkScheduleInMinutes', $toolbar);
        self::assertStringNotContainsString('bulkScheduleTomorrowMorning', $toolbar);
        self::assertStringNotContainsString('datetime-local', $toolbar);
    }
}
