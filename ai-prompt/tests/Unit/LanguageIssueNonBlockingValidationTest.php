<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Exceptions\PromptRunException;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionValidator;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class LanguageIssueNonBlockingValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('language-repair.detection_enabled', true);
        config()->set('language-repair.shadow_mode', false);
        config()->set('language-repair.non_blocking', true);
        Schema::connection('omi_seo_ai')->dropIfExists('seo_article_language_issues');
        Schema::connection('omi_seo_ai')->create('seo_article_language_issues', function (Blueprint $table): void {
            $table->id();
        });
    }

    public function test_free_section_does_not_retry_only_for_language_drift(): void
    {
        $output = 'Nội dung hữu ích hoặc夫妇 dùng chung. '.str_repeat('Thông tin phù hợp và rõ ràng. ', 130);

        $words = (new SectionedFreeSectionValidator())->assertAcceptable($output, $this->unit(), 'vi');

        self::assertGreaterThan(120, $words);
    }

    public function test_paid_single_softens_only_unexpected_script_rejection(): void
    {
        $method = new ReflectionMethod(PromptRunnerService::class, 'assertGeneratedContentQuality');
        $method->setAccessible(true);
        $runner = (new ReflectionClass(PromptRunnerService::class))->newInstanceWithoutConstructor();
        $prompt = new SeoPrompt(['hook_key' => 'article.content.generate']);

        $method->invoke($runner, 'Nội dung hoặc夫妇 và mồ hôi浸湿 áo.', $prompt, ['language' => 'vi']);
        self::assertTrue(true);

        $this->expectException(PromptRunException::class);
        $method->invoke($runner, 'Nội dung bị hỏng �.', $prompt, ['language' => 'vi']);
    }

    public function test_non_blocking_requires_reliable_issue_storage(): void
    {
        Schema::connection('omi_seo_ai')->dropIfExists('seo_article_language_issues');

        $this->expectException(PromptRunException::class);
        (new SectionedFreeSectionValidator())->assertAcceptable(
            'Nội dung hoặc夫妇 dùng chung. '.str_repeat('Thông tin phù hợp. ', 130),
            $this->unit(),
            'vi',
        );
    }

    public function test_non_blocking_does_not_disable_control_corruption_validation(): void
    {
        $this->expectException(PromptRunException::class);
        (new SectionedFreeSectionValidator())->assertAcceptable(
            'Nội dung lỗi �. '.str_repeat('Thông tin phù hợp. ', 130),
            $this->unit(),
            'vi',
        );
    }

    private function unit(): SectionedFreeSectionUnit
    {
        return new SectionedFreeSectionUnit(
            sectionId: 'section_1',
            order: 0,
            label: 'Nội dung',
            role: SectionedFreeSectionUnit::ROLE_BODY,
            outlineNodes: [],
            requiredPoints: [],
            targetMinWords: 120,
            targetMaxWords: 300,
            preferredTargetWords: 180,
        );
    }
}
