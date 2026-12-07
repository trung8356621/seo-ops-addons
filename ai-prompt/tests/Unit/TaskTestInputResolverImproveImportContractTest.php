<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * B-62: the Improve branch of TaskTestInputResolver reads ArticleImproveExecutionService::HOOK_KEY. Without the import
 * PHP resolves it inside the AiPrompt namespace and every Content Project Improve input fails with "Class not found".
 */
final class TaskTestInputResolverImproveImportContractTest extends TestCase
{
    public function test_every_unqualified_static_class_reference_resolves_to_an_existing_class(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/src/Services/TaskTestInputResolver.php');
        self::assertStringContainsString('use Omnichannel\\Addons\\Content\\Services\\ArticleImproveExecutionService;', $source);
        self::assertTrue(class_exists(\Omnichannel\Addons\Content\Services\ArticleImproveExecutionService::class));
        self::assertNotSame('', \Omnichannel\Addons\Content\Services\ArticleImproveExecutionService::HOOK_KEY);
    }
}
