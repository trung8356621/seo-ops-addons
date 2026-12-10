<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Contract: Desktop KF Opt V2 inventory-export uses GET; POST must keep returning "Use GET."
 * Source-level so CI can gate without calling a live Provider or VPS.
 */
final class FoundationInventoryExportContractTest extends TestCase
{
    public function test_inventory_export_route_is_get_only(): void
    {
        $provider = file_get_contents(dirname(__DIR__, 2).'/src/Services/ContentPlanning/ContentPlanningWorkflowProvider.php');
        self::assertNotFalse($provider);
        self::assertMatchesRegularExpression(
            "/'foundation\\.inventory-export'\\s*=>\\s*false/",
            $provider,
            'inventory-export must remain GET-only (false in $routes write map)'
        );
        self::assertStringContainsString("\$routes[\$key] ? 'Use POST.' : 'Use GET.'", $provider);
        self::assertMatchesRegularExpression(
            "/'foundation\\.retrieve'\\s*=>\\s*true/",
            $provider,
            'retrieve stays POST (write / ledger mark)'
        );
    }

    public function test_start_resumes_empty_methodology_without_minting_run(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2).'/src/Services/Foundation/SiteFoundationService.php');
        self::assertNotFalse($src);
        self::assertStringContainsString('$legacyNamed', $src);
        self::assertStringContainsString("\$method === ''", $src);
        self::assertStringContainsString("'methodology_version' => self::METHODOLOGY_VERSION", $src);
        // Empty methodology must not be treated as named legacy that forces a new run_ref.
        self::assertDoesNotMatchRegularExpression(
            '/\$legacyRun\s*=\s*\$row->run_ref\s*&&\s*\(\s*\$method\s*===\s*\'\'\s*\|\|/',
            $src,
            'empty methodology must not mint a new run_ref on Continue'
        );
    }

    public function test_status_does_not_isolate_empty_methodology_as_legacy_execution(): void
    {
        $src = file_get_contents(dirname(__DIR__, 2).'/src/Services/Foundation/SiteFoundationService.php');
        self::assertNotFalse($src);
        self::assertStringContainsString("\$method !== '' && \$method !== self::METHODOLOGY_VERSION", $src);
        self::assertDoesNotMatchRegularExpression(
            '/if \(\$method === \'\' \|\| \$method !== self::METHODOLOGY_VERSION\)/',
            $src,
            'empty methodology must keep coverage visible (not legacy_execution null)'
        );
    }
}
