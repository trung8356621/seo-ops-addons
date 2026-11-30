<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

final class ArticleMetadataWorkflowIntegrationContractTest extends TestCase
{
    public function test_title_is_resolved_before_outline_and_only_when_requested(): void
    {
        $create = (string) file_get_contents(ProjectRoot::addonsPath().'/content-projects/src/Services/CreateArticlesFromTaskService.php');
        $service = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/SpecializedWorkflow/ArticleMetadataWorkflowIntegration.php');

        self::assertStringContainsString('suggestTitle($context->variables', $create);
        self::assertStringContainsString('applyPreOutlineTitleSuggestion($context, $task)', $create);
        self::assertStringContainsString('_phase2_title_suggested_before_outline', $create);
        self::assertStringContainsString("['title']['requested']", $service);
        self::assertStringContainsString('article.title_suggestion', $service);
    }

    public function test_meta_uses_final_body_and_keeps_metadata_protection(): void
    {
        $service = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/SpecializedWorkflow/ArticleMetadataWorkflowIntegration.php');
        $writing = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/ArticleWritingExecutionService.php');

        self::assertStringContainsString("\$variables['post_content'] = (string) (\$fresh->body", $service);
        self::assertStringContainsString('No allow-update marker', $service);
        self::assertStringNotContainsString("_allow_article_metadata_update' => '1'", $service);
        self::assertTrue(strpos($writing, 'applyFaqWorkflow') < strpos($writing, 'applyMetaDescriptionWorkflow'));
        self::assertTrue(strpos($writing, 'applyMetaDescriptionWorkflow') < strpos($writing, 'attachGeneratedCtas'));
    }
}
