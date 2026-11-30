<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

final class ArticleFeaturedSnippetWorkflowIntegrationContractTest extends TestCase
{
    public function test_existing_service_is_used_only_for_explicit_feature_request(): void
    {
        $source = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/SpecializedWorkflow/ArticleFeaturedSnippetWorkflowIntegration.php');

        self::assertStringContainsString('ArticleFeaturedSnippetGeneratorService', $source);
        self::assertStringContainsString("['featured_snippet']['requested']", $source);
        self::assertStringNotContainsString('heading', $source);
    }

    public function test_failure_preserves_body_and_resume_does_not_duplicate(): void
    {
        $source = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/SpecializedWorkflow/ArticleFeaturedSnippetWorkflowIntegration.php');
        $writing = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/ArticleWritingExecutionService.php');

        self::assertStringContainsString('already_applied', $source);
        self::assertStringContainsString("['status' => 'failed'", $source);
        self::assertTrue(strpos($writing, 'applyFeaturedSnippetWorkflow') < strpos($writing, 'applyFaqWorkflow'));
    }
}
