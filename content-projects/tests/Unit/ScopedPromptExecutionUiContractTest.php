<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource;
use Omnichannel\Addons\ContentProjects\Filament\Resources\SeoProjectResource\Pages\ViewSeoProject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ScopedPromptExecutionUiContractTest extends TestCase
{
    public function test_manager_ui_uses_canonical_run_with_immutable_version_inputs(): void
    {
        $resource = $this->source(SeoProjectResource::class);
        $page = $this->source(ViewSeoProject::class);

        self::assertStringContainsString("Action::make('scoped_prompt_test_run')", $resource);
        self::assertStringContainsString('SeoAccessControl::canManageContentProjectWorkflow()', $resource);
        self::assertStringContainsString("->whereNull('article_id')", $resource);
        self::assertStringContainsString('ScopedPromptDefinitionResolver::OUTLINE_VERSION_INPUT', $resource);
        self::assertStringContainsString('ScopedPromptDefinitionResolver::WRITING_VERSION_INPUT', $resource);
        self::assertStringContainsString('->snapshotFromInput([', $resource);
        self::assertStringContainsString('static::startGeneratePendingItems($project, SeoProjectRun::MODE_TEST', $resource);
        self::assertStringNotContainsString('current_prompt_version_id =', $resource);
        self::assertStringContainsString('makeScopedPromptTestRunAction($project)', $page);
    }

    private function source(string $class): string
    {
        $path = (new ReflectionClass($class))->getFileName();
        self::assertIsString($path);

        return (string) file_get_contents($path);
    }
}
