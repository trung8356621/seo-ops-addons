<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\FaqPromptSource as F;
use Omnichannel\Addons\Content\Services\SpecializedWorkflow\ArticleFaqWorkflowIntegration;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

/**
 * Canonical FAQ input shared by the internal Generator, External Agent and the Editor.
 */
final class FaqPromptSourceTest extends TestCase
{
    public function test_generate_input_lists_only_known_facts_and_the_body(): void
    {
        $input = F::build([
            'title' => 'Balo siêu nhẹ cho bé',
            'keyword' => 'balo siêu nhẹ',
            'site_domain' => 'example.vn',
            'company' => 'Xưởng may A',
            'website_type' => 'production',
            'site_description' => 'Xưởng may balo theo đơn đặt hàng.',
            'body_text' => "## Chất liệu\nVải 210D nhẹ.",
        ]);

        self::assertStringStartsWith('FAQ task: '.F::TASK_GENERATE, $input);
        self::assertStringContainsString("Article title: Balo siêu nhẹ cho bé\nMain keyword: balo siêu nhẹ\nWebsite: example.vn · Xưởng may A · production\nWebsite context: Xưởng may balo theo đơn đặt hàng.", $input);
        self::assertStringNotContainsString('Target audience', $input, 'no audience data → nothing invented');
        self::assertStringContainsString(F::BODY_START."\n## Chất liệu\nVải 210D nhẹ.\n".F::BODY_END, $input);
        self::assertStringNotContainsStringIgnoringCase('json', $input, 'generate mode leaves the output contract to the backend');
    }

    public function test_internal_compact_input_is_title_and_description_between_markers(): void
    {
        self::assertSame(
            'FAQ task: '.F::TASK_COMPACT."\n\n".F::BODY_START."\nArticle title: Balo\nArticle description: Mô tả.\n".F::BODY_END,
            F::buildCompact(' Balo ', ' Mô tả. '),
        );
        self::assertSame('FAQ task: '.F::TASK_COMPACT."\n\n".F::BODY_START."\nArticle title: Balo\n".F::BODY_END, F::buildCompact('Balo', '  '));
        self::assertStringNotContainsStringIgnoringCase('json', F::buildCompact('Balo', 'x'), 'list contract stays in the backend');
        self::assertSame('A & B', F::description("<p>A &amp;\n B</p>"));
        self::assertSame(F::DESCRIPTION_LIMIT + 1, mb_strlen(F::description(str_repeat('a', F::DESCRIPTION_LIMIT + 50))));
    }

    public function test_target_audience_only_when_the_system_holds_it(): void
    {
        self::assertStringContainsString('Target audience: Phụ huynh có con mầm non', F::build(['target_audience' => 'Phụ huynh có con mầm non']));
        self::assertStringNotContainsString('Target audience', F::build(['target_audience' => '  ']));
    }

    public function test_existing_faqs_are_listed_to_avoid_repeats(): void
    {
        $input = F::build(['existing_faqs' => "Q: Vải nào bền?\nA: 420D."]);
        self::assertStringContainsString("FAQ items already in this article (do not repeat):\nQ: Vải nào bền?", $input);
    }

    public function test_renew_mode_rewrites_one_item_and_returns_one_object(): void
    {
        $input = F::build(['mode' => F::MODE_RENEW, 'faq_question' => 'Vải nào bền?', 'faq_answer' => '420D.', 'existing_faqs' => "Q: Khi nào thay balo?"]);

        self::assertStringStartsWith('FAQ task: '.F::TASK_RENEW, $input);
        self::assertStringContainsString("FAQ to rewrite:\nQ: Vải nào bền?\nA: 420D.", $input);
        self::assertStringContainsString("Other FAQ items in this article (do not duplicate):\nQ: Khi nào thay balo?", $input);
        self::assertStringContainsString('"question" and "answer"', F::TASK_RENEW);
        // Must never trigger / duplicate the FAQ list contract.
        self::assertStringNotContainsString('"faqs"', $input);
    }

    public function test_body_text_keeps_structure_and_drops_markers(): void
    {
        $html = "<p>Mở bài [[cta:phone]]</p>\n<h2>Chất liệu</h2><p>Vải &amp; khóa.</p><ul><li>210D</li><li>420D</li></ul>"
            .'<table><tr><th>Bộ phận</th><th>Nên chọn</th></tr><tr><td>Đáy</td><td>420D</td></tr></table>'
            ."<h2>Câu hỏi thường gặp</h2>\n<p></p><p class=\"omi-faq-placeholder\" data-omi-faq=\"1\">[omi_faq]</p>"
            .'<!-- omi:faq-slot --><h2>Kết luận</h2><p>Chốt.</p>'
            .'<section data-omi-featured-snippet="phase2"><h2>Tiêu chí</h2><p>Bảng.</p></section>';

        $text = F::bodyText($html);

        self::assertStringContainsString("## Chất liệu\n\nVải & khóa.", $text);
        self::assertStringContainsString("- 210D\n- 420D", $text);
        self::assertStringContainsString("Bộ phận | Nên chọn\nĐáy | 420D", $text);
        self::assertStringContainsString('## Tiêu chí', $text, 'body after the Featured Snippet is the source');
        foreach (['[omi_faq]', 'omi:faq-slot', '[[cta:', '<', 'Câu hỏi thường gặp'] as $gone) {
            self::assertStringNotContainsString($gone, $text, $gone);
        }
        self::assertStringContainsString("## Kết luận\n\nChốt.", $text);
    }

    public function test_body_text_is_bounded(): void
    {
        $text = F::bodyText('<p>'.str_repeat('a', F::BODY_LIMIT + 50).'</p>');
        self::assertStringEndsWith('[… article text truncated]', $text);
        self::assertLessThanOrEqual(F::BODY_LIMIT + 40, mb_strlen($text));
    }

    public function test_item_context_comes_from_writing_variables(): void
    {
        self::assertSame(['tone' => 'Thân thiện', 'keyword' => 'balo'], ArticleFaqWorkflowIntegration::promptContextFromVariables(['tone' => ' Thân thiện ', 'focus_keyword' => 'balo', 'keyword' => 'x']));
        self::assertSame(['keyword' => 'x'], ArticleFaqWorkflowIntegration::promptContextFromVariables(['tone' => '', 'keyword' => 'x', 'specialized_features' => []]));
        self::assertSame([], ArticleFaqWorkflowIntegration::promptContextFromVariables(['tone' => ['array']]));
    }

    public function test_every_faq_entrypoint_uses_the_canonical_builder(): void
    {
        $vars = self::src('ai-prompt/src/Services/ArticleFaqPromptVariablesService.php');
        $gen = self::src('content/src/Services/ArticleFaqGeneratorService.php');
        $editor = self::src('content/src/Services/ArticleFaqEditorService.php');
        $integration = self::src('content/src/Services/SpecializedWorkflow/ArticleFaqWorkflowIntegration.php');
        $writing = self::src('content/src/Services/ArticleWritingExecutionService.php');
        $ea = self::src('content-projects/src/Services/ExternalAgent/ExternalAgentSpecializedFeatureService.php');
        $heading = self::src('content/src/Services/ArticleHeadingAiGenerateService.php');

        $from = (int) strpos($vars, 'public function buildForFaqGeneration(');
        $faqBuilder = substr($vars, $from, (int) strpos($vars, 'private function effectiveFaqTone(', $from) - $from);
        self::assertStringNotContainsString('resolveArticleDescription', $faqBuilder, 'Meta Description is never FAQ context');
        self::assertStringNotContainsString('meta_description', $faqBuilder);

        self::assertStringContainsString('->buildForFaqGeneration($article, array_merge(', $gen);
        // Internal FAQ Generate uses the Compact Input; the Native Agent path (buildPromptVariables) is unchanged.
        self::assertStringContainsString('->buildForInternalFaqGenerate($article', $gen);
        self::assertStringContainsString("'mode' => 'renew'", $editor);
        self::assertStringContainsString('->buildForFaqGeneration($article, [', $editor);
        self::assertStringContainsString('promptContext: $promptContext', $integration);
        self::assertStringContainsString('ArticleFaqWorkflowIntegration::promptContextFromVariables($variables)', $writing);
        self::assertStringContainsString('$this->compileFaq($withSnippet, $args, $base)', $ea);
        self::assertStringContainsString('ArticleFaqWorkflowIntegration::promptContextFromVariables(', $ea);
        // Other prompts that share the legacy builder are unchanged.
        self::assertStringContainsString('->buildForArticle($article)', $heading);
        self::assertStringContainsString('public function buildForArticle(SeoArticle $article, array $extra = []): array', $vars);
    }

    private static function src(string $relative): string
    {
        return (string) file_get_contents(ProjectRoot::addonsPath().'/'.$relative);
    }
}
