<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Seo\Tests\Unit;

use Omnichannel\Addons\Seo\Services\Notifications\Publishers\RunnerHealthNotificationPublisher;
use PHPUnit\Framework\TestCase;

final class RunnerHealthRetiredAgentDispatcherTest extends TestCase
{
    public function test_agent_dispatcher_is_retired_and_its_notification_resolved_not_monitored(): void
    {
        $class = new \ReflectionClass(RunnerHealthNotificationPublisher::class);
        $runners = $class->getReflectionConstant('RUNNERS')?->getValue();
        $retired = $class->getReflectionConstant('RETIRED_RUNNERS')?->getValue();

        self::assertIsArray($runners);
        self::assertArrayNotHasKey('agent_automation_dispatch', $runners);
        self::assertSame(['publishing', 'automation_dispatch', 'site_sync_reconciler'], array_keys($runners));
        self::assertSame(['agent_automation_dispatch'], $retired);

        $source = (string) file_get_contents((string) $class->getFileName());
        self::assertStringNotContainsString("'agent_dispatch_due'", $source);
        self::assertStringContainsString('$this->resolveRetiredRunners($tenantOwnerId);', $source);
        // History is kept: resolve() only, never delete.
        self::assertStringNotContainsString('->delete(', $source);
    }
}
