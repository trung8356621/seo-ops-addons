<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOwnership as O;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

/**
 * Specialized Meta Description ownership: decision, Writing instruction, backend drop of Writing's
 * meta line, truthful persist status, and the wiring shared by the internal Generator / External Agent.
 */
final class MetaDescriptionOwnershipTest extends TestCase
{
    public function test_new_article_without_meta_is_owned_by_specialized_step(): void
    {
        self::assertSame(O::DECISION_GENERATE, O::decide(true, true, '', false, true));
        $vars = O::stamp(['input' => 'outline'], O::DECISION_GENERATE);
        self::assertTrue(O::ownedBySpecialized($vars));
    }

    public function test_existing_meta_is_protected_and_writing_keeps_its_behaviour(): void
    {
        self::assertSame(O::DECISION_PROTECTED_EXISTING, O::decide(true, true, 'Mô tả do user sửa', false, true));
        self::assertSame(O::DECISION_PROTECTED_EXISTING, O::decide(true, true, 'Mô tả', false, false));
        $vars = O::stamp([O::VAR_OWNER => O::OWNER_SPECIALIZED], O::DECISION_PROTECTED_EXISTING);
        self::assertFalse(O::ownedBySpecialized($vars));
        self::assertArrayNotHasKey(O::VAR_OWNER, $vars);
    }

    public function test_explicit_metadata_update_action_allows_regeneration(): void
    {
        self::assertSame(O::DECISION_GENERATE, O::decide(true, true, 'Mô tả', true, true));
    }

    public function test_workflow_without_meta_or_flag_off_changes_nothing(): void
    {
        self::assertSame(O::DECISION_NOT_REQUESTED, O::decide(true, false, '', false, true));
        self::assertSame(O::DECISION_NOT_REQUESTED, O::decide(false, true, '', false, true));
        $vars = O::stamp(['input' => 'x'], O::DECISION_NOT_REQUESTED);
        self::assertSame(['input' => 'x'], O::applyWritingInstruction($vars));
        self::assertSame('Meta cũ', O::writingCandidate('Meta cũ', $vars));
    }

    public function test_unbound_meta_prompt_keeps_writing_as_meta_source(): void
    {
        self::assertSame(O::DECISION_PROMPT_NOT_BOUND, O::decide(true, true, '', false, false));
        self::assertFalse(O::ownedBySpecialized(O::stamp([], O::DECISION_PROMPT_NOT_BOUND)));
    }

    public function test_writing_instruction_is_appended_once(): void
    {
        $vars = O::stamp(['input' => "[START_TASK_1_OUTLINE]\n# H1\n[END_TASK_1_OUTLINE]"], O::DECISION_GENERATE);
        $once = O::applyWritingInstruction($vars);
        $twice = O::applyWritingInstruction($once);

        self::assertStringEndsWith(O::WRITING_INSTRUCTION, $once['input']);
        self::assertStringStartsWith('[START_TASK_1_OUTLINE]', $once['input']);
        self::assertSame($once, $twice);
        self::assertSame(1, substr_count($twice['input'], O::WRITING_INSTRUCTION));
        // Prompt #5 contract wording: "unless the input explicitly says another step will supply them".
        self::assertStringContainsString('another step will supply the Meta description', O::WRITING_INSTRUCTION);
    }

    public function test_writing_meta_line_is_dropped_when_specialized_owns_it(): void
    {
        $owned = O::stamp([], O::DECISION_GENERATE);
        self::assertNull(O::writingCandidate('Meta description model vẫn trả về', $owned));
    }

    public function test_status_applied_only_when_written(): void
    {
        self::assertSame('applied', O::persistStatus(true));
        self::assertSame('protected', O::persistStatus(false));
    }

    public function test_publish_service_never_persists_owned_writing_meta_and_reports_writes(): void
    {
        $src = self::src('ai-prompt/src/Services/PromptTestPublishService.php');

        // Both the real publish and the side-effect-free preview (External Agent compile context).
        self::assertSame(2, substr_count($src, 'MetaDescriptionOwnership::writingCandidate($prepared[\'meta_description\'], $variables)'));
        self::assertStringContainsString('public function persistSuggestedMetaDescription(SeoArticle $article, string $metaDescription, array $variables = []): bool', $src);
        $persist = self::between($src, 'private function persistMetaDescription(', 'public function persistSuggestedMetaDescription(');
        self::assertStringContainsString("if (\$currentMeta !== '' && ! \$this->allowsMetadataUpdate(\$variables)) {\n            return false;", str_replace("\r\n", "\n", $persist));
        self::assertStringContainsString('return true;', $persist);
    }

    public function test_shared_compiler_appends_instruction_only_for_writing_input(): void
    {
        $src = self::src('ai-prompt/src/Services/PromptRunnerService.php');
        $prep = self::between($src, 'private function prepareArticleWritingCompileVariables(', 'public function compileRawPrompt(');

        self::assertStringContainsString("if (isset(\$referenced['input'])) {", $prep);
        self::assertStringContainsString('MetaDescriptionOwnership::applyWritingInstruction($variables)', $prep);
    }

    public function test_internal_generator_and_external_agent_share_one_decision(): void
    {
        $integration = self::src('content/src/Services/SpecializedWorkflow/ArticleMetadataWorkflowIntegration.php');
        $writing = self::src('content/src/Services/ArticleWritingExecutionService.php');
        $ea = self::src('content-projects/src/Services/ExternalAgent/ExternalAgentSpecializedFeatureService.php');
        $input = self::src('content-projects/src/Services/ExternalAgent/ExternalAgentGenerationInputService.php');
        $write = self::src('content-projects/src/Services/ExternalAgent/ExternalAgentResultWriteService.php');

        // Internal: stamped before Writing (fresh run and retry), protected meta skips inference.
        self::assertSame(2, substr_count($writing, '$this->stampMetaDescriptionOwnership($variables,'));
        $apply = self::between($integration, 'public function applyMetaDescription(', 'public function decideMetaDescription(');
        self::assertLessThan(strpos($apply, '$this->execute('), strpos($apply, 'DECISION_PROTECTED_EXISTING'));
        self::assertStringContainsString('MetaDescriptionOwnership::persistStatus($written)', $integration);
        self::assertStringNotContainsString("return ['status' => 'applied'];", $integration);

        // External Agent: same decision, same owner for compile, preview and result_write.
        self::assertStringContainsString('$this->metaIntegration()->decideMetaDescription($article, $requests)', $ea);
        self::assertStringContainsString('self::publishVariablesForDescriptor($task, $article ?? new SeoArticle, $descriptor)', $ea);
        self::assertStringContainsString('$this->withWritingMetaOwnership($variables, $task, $article)', $input);
        self::assertStringContainsString('ExternalAgentSpecializedFeatureService::publishVariablesForDescriptor($task, $article, $descriptor)', $write);
        // Partial write recovery validates against the descriptor stored with the body.
        self::assertStringContainsString("\$storedSteps['descriptor']", $write);
    }

    public function test_seo_title_flow_is_untouched(): void
    {
        self::assertStringNotContainsString('SEO title', O::WRITING_INSTRUCTION.' ');
        self::assertStringContainsString('output only the other missing SEO fields', O::WRITING_INSTRUCTION);
    }

    private static function src(string $relative): string
    {
        return (string) file_get_contents(ProjectRoot::addonsPath().'/'.$relative);
    }

    private static function between(string $haystack, string $from, string $to): string
    {
        $start = (int) strpos($haystack, $from);
        $end = strpos($haystack, $to, $start);

        return substr($haystack, $start, ($end === false ? strlen($haystack) : $end) - $start);
    }
}
