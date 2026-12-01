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

    public function test_run_985_attempts_one_and_two_accept_local_drift_after_strict_marker_coverage(): void
    {
        $unit = $this->run985Unit();
        $fixtureRoot = dirname(__DIR__).'/Fixtures/sectioned-free';
        $outputs = [
            (string) file_get_contents($fixtureRoot.'/run-985-attempt-1.md'),
            (string) file_get_contents($fixtureRoot.'/run-985-attempt-2.md'),
        ];

        foreach ($outputs as $output) {
            self::assertGreaterThan(120, (new SectionedFreeSectionValidator())->assertAcceptable(
                $output,
                $unit,
                'vi',
                ['Màu pastel mở rộng視野 trong hướng dẫn Outline.'],
            ));
        }
    }

    public function test_article_14429_devanagari_drift_is_non_blocking_like_other_local_drift(): void
    {
        $output = 'Áo hoodie oversized phối với gile len oversized tạo hiệu ứng layer ढीला, phù hợp phong cách streetwear. '
            .str_repeat('Thông tin phù hợp và rõ ràng. ', 130);

        self::assertGreaterThan(120, (new SectionedFreeSectionValidator())->assertAcceptable($output, $this->unit(), 'vi'));

        config()->set('language-repair.non_blocking', false);
        $this->expectException(PromptRunException::class);
        (new SectionedFreeSectionValidator())->assertAcceptable($output, $this->unit(), 'vi');
    }

    public function test_non_blocking_keeps_broad_language_drift_blocking(): void
    {
        $this->expectException(PromptRunException::class);
        (new SectionedFreeSectionValidator())->assertAcceptable(
            str_repeat('This section is written in the wrong language and should remain blocked because it cannot be repaired locally. ', 15),
            $this->unit(),
            'vi',
        );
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

    private function run985Unit(): SectionedFreeSectionUnit
    {
        $nodes = array_map(static fn (string $rowId): array => [
            'kind' => 'section',
            'heading' => 'Nội dung',
            'level' => 2,
            'body' => '',
            'emit_heading' => false,
            'row_id' => $rowId,
            'target_words' => 90,
        ], ['row_14', 'row_15', 'row_16']);

        return new SectionedFreeSectionUnit(
            sectionId: 'group_42750cd6a0c7',
            order: 0,
            label: 'Màu sắc và chất liệu',
            role: SectionedFreeSectionUnit::ROLE_BODY,
            outlineNodes: $nodes,
            requiredPoints: [],
            targetMinWords: 180,
            targetMaxWords: 319,
            preferredTargetWords: 261,
            sourceRowIds: ['row_14', 'row_15', 'row_16'],
        );
    }
}
