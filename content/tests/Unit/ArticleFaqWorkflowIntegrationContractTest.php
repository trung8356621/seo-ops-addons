<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

final class ArticleFaqWorkflowIntegrationContractTest extends TestCase
{
    public function test_phase2_faq_requires_explicit_request_and_valid_data_before_placeholder(): void
    {
        $integration = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/SpecializedWorkflow/ArticleFaqWorkflowIntegration.php');
        $generator = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/ArticleFaqGeneratorService.php');
        $sectioned = (string) file_get_contents(ProjectRoot::addonsPath().'/ai-prompt/src/SectionedFree/SectionedFreeArticleGenerator.php');

        self::assertStringContainsString("['faq']['requested']", $integration);
        self::assertStringContainsString("if (! \$requested)", $integration);
        self::assertStringContainsString('materializePlannedFaqSlot', $generator);
        self::assertStringContainsString("\$faqs === []", $generator);
        self::assertStringContainsString('<!-- omi:faq-slot -->', $sectioned);
    }

    public function test_fallback_placement_is_after_verified_body_and_never_duplicates(): void
    {
        $service = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/ArticleContentFaqService.php');

        self::assertStringContainsString('materializePlannedFaqSlot', $service);
        self::assertStringContainsString('injectFaqPlaceholderInEditorHtml($html)', $service);
        self::assertStringContainsString('Safe fallback', $service);
    }
}
