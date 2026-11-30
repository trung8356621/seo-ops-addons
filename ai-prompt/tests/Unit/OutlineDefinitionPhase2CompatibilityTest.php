<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;
use Omnichannel\Addons\AiPrompt\SectionedFree\SectionedFreeSectionUnit;
use Omnichannel\Addons\AiPrompt\Services\PromptRunnerService;
use Omnichannel\Addons\AiPrompt\Services\SeoPromptPartsCompiler;
use Omnichannel\Addons\AiPrompt\Services\WritingMultiplePassStepPlanner;
use Omnichannel\Addons\Content\Services\OutlineStructuredRowsNormalizer;
use Omnichannel\Addons\ContentProjects\Support\WorkflowExecutionSnapshot;
use ReflectionClass;
use Tests\TestCase;

final class OutlineDefinitionPhase2CompatibilityTest extends TestCase
{
    private const FIXTURE_SHA256 = '911f9a4fe4c482db5fefe70cb56edef372d6a198df92b93608f5dd4d1c5ffbea';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('wp_options');
        Schema::create('wp_options', function (Blueprint $table): void {
            $table->id();
            $table->string('option_name')->nullable();
            $table->longText('option_value')->nullable();
            $table->string('autoload')->nullable();
        });
    }

    public function test_production_definition_22_r2_fixture_is_exact_and_dry_compiles(): void
    {
        $fixture = $this->fixture();
        self::assertSame(self::FIXTURE_SHA256, hash_file('sha256', $fixture));

        $compiled = $this->runner()->compilePrompt($this->prompt(), [
            'input' => 'may túi giữ nhiệt size lớn',
            'article_length' => '1800',
        ]);

        self::assertStringContainsString('Topic, Keywords & Instructions: `may túi giữ nhiệt size lớn`', $compiled);
        self::assertStringContainsString('Target Article Length: `1800` words', $compiled);
        self::assertStringNotContainsString('{{input}}', $compiled);
        self::assertStringNotContainsString('{{article_length}}', $compiled);
        self::assertStringContainsString('Số từ mục tiêu:', $compiled);
        self::assertStringContainsString('Gợi ý triển khai:', $compiled);
        self::assertStringContainsString('The H2 allocation must NOT include the word allocations of its child H3 headings.', $compiled);
        self::assertStringContainsString('Do NOT answer FAQ questions.', $compiled);
        self::assertStringContainsString('Do NOT add CTA-specific headings, placeholders, or instructions.', $compiled);
    }

    public function test_faq_binding_does_not_become_a_feature_request(): void
    {
        $withoutFaqNode = WorkflowExecutionSnapshot::tryFromArray([
            'workflow_id' => 22,
            'flow_data_hash' => str_repeat('a', 64),
            'nodes' => [['node_id' => 'outline', 'hook_key' => 'article.outline.generate', 'type' => 'prompt']],
        ]);
        $withFaqNode = WorkflowExecutionSnapshot::tryFromArray([
            'workflow_id' => 22,
            'flow_data_hash' => str_repeat('b', 64),
            'nodes' => [
                ['node_id' => 'outline', 'hook_key' => 'article.outline.generate', 'type' => 'prompt'],
                ['node_id' => 'faq', 'hook_key' => 'article.faq.generate@0.1.0', 'type' => 'prompt'],
            ],
        ]);

        self::assertNotNull($withoutFaqNode);
        self::assertNotNull($withFaqNode);
        self::assertArrayNotHasKey('faq', $withoutFaqNode->specializedFeatureRequests());
        self::assertTrue($withFaqNode->specializedFeatureRequests()['faq']['requested'] ?? false);

        $compiledWithoutRequest = $this->runner()->compilePrompt($this->prompt(), [
            'input' => 'chủ đề',
            'article_length' => '1000',
            'specialized_features' => json_encode($withoutFaqNode->specializedFeatureRequests()),
        ]);
        $compiledWithRequest = $this->runner()->compilePrompt($this->prompt(), [
            'input' => 'chủ đề',
            'article_length' => '1000',
            'specialized_features' => json_encode($withFaqNode->specializedFeatureRequests()),
        ]);

        self::assertSame($compiledWithoutRequest, $compiledWithRequest);
    }

    public function test_structured_rows_and_planner_preserve_b3_contract(): void
    {
        $outline = <<<'MD'
# Tiêu đề

[MỞ BÀI — KHÔNG HEADING]
Số từ mục tiêu: 100
Gợi ý triển khai: Mở thẳng vào nhu cầu người đọc.

## Tiêu chí lựa chọn
Số từ mục tiêu: 0
Gợi ý triển khai: Chỉ kết nối các mục con.

### Kích thước phù hợp
Số từ mục tiêu: 500
Gợi ý triển khai: Nêu cách đánh giá kích thước.

## Kết luận
Số từ mục tiêu: 100
Gợi ý triển khai: Chốt quyết định thực tế.

## Câu hỏi thường gặp
MD;
        $rows = (new OutlineStructuredRowsNormalizer())->normalize($outline);

        self::assertSame(['intro', 'h2', 'h3', 'conclusion', 'faq'], array_column($rows, 'kind'));
        self::assertSame([100, 0, 500, 100, null], array_column($rows, 'target_words'));
        self::assertSame('row_2', $rows[2]['parent_id']);
        self::assertStringNotContainsString('Số từ mục tiêu', $rows[2]['note']);
        self::assertStringContainsString('Nêu cách đánh giá kích thước.', $rows[2]['note']);

        $plan = (new WritingMultiplePassStepPlanner())->planFromRows($rows, 700);
        self::assertSame('outline_target_words', $plan->meta['allocation_source'] ?? null);
        self::assertSame(700, $plan->meta['outline_allocation_total'] ?? null);
        self::assertSame(700, $plan->meta['normalized_allocation_total'] ?? null);
        self::assertSame(1, $plan->meta['ai_unit_count'] ?? null);
        self::assertCount(2, $plan->units);
        self::assertSame(700, $plan->units[0]->preferredTargetWords);
        self::assertSame(0, $plan->units[0]->outlineNodes[1]['target_words'] ?? null);
        self::assertInstanceOf(SectionedFreeSectionUnit::class, $plan->units[1]);
        self::assertSame(SectionedFreeSectionUnit::ROLE_FAQ, $plan->units[1]->role);
        self::assertSame(0, $plan->units[1]->preferredTargetWords);
    }

    private function fixture(): string
    {
        return __DIR__.'/../Fixtures/outline-prompt-definition-22-28.11.26-r2.md';
    }

    private function prompt(): SeoPrompt
    {
        return new SeoPrompt([
            'id' => 22,
            'hook_key' => 'article.outline.generate',
            'name' => '28.11.26-r2',
            'markdown_content' => (string) file_get_contents($this->fixture()),
        ]);
    }

    private function runner(): PromptRunnerService
    {
        $reflection = new ReflectionClass(PromptRunnerService::class);
        /** @var PromptRunnerService $runner */
        $runner = $reflection->newInstanceWithoutConstructor();
        $property = $reflection->getProperty('partsCompiler');
        $property->setAccessible(true);
        $property->setValue($runner, new SeoPromptPartsCompiler());

        return $runner;
    }
}
