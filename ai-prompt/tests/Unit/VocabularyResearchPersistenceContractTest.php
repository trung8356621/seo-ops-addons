<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\Agent\Automation\Actions\Keyword\SaveKeywordVocabularyAction;
use Omnichannel\Addons\AiPrompt\Services\ArticleOutlineVocabularySplitExecutor;
use Omnichannel\Addons\AiPrompt\Services\PromptOwnership\DefaultSplitOutlinePromptsInstaller;
use Omnichannel\Addons\AiPrompt\Services\TaskWorkflowTestRunner;
use Omnichannel\Addons\Content\Support\ArticleKeywordDistinctCounter;
use Omnichannel\Addons\Content\Support\ArticleMetaKeyCatalog;
use Omnichannel\Addons\ContentProjects\Services\ContentProject\Workspace\Cleaners\OutlineWorkspaceCleaner;
use Omnichannel\Addons\ContentProjects\Services\CreateArticlesFromTaskService;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularyKeywordIntelligenceIngestionService;
use Omnichannel\Addons\SearchIntelligence\Support\KeywordIntelligence\KeywordItemPresenter;
use Omnichannel\Addons\Seo\Services\WorkflowKeywordResearchService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\ProjectRoot;

/**
 * Vocabulary Research business path contracts — decoupled from Prompt History.
 */
final class VocabularyResearchPersistenceContractTest extends TestCase
{
    public function test_vocabulary_prompt_requires_post_title_and_outline_in_hook_spec(): void
    {
        $path = ProjectRoot::addonsPath().'/ai-prompt/resources/prompt-hooks/v01/article.vocabulary.generate@0.1.0.json';
        $spec = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($spec);
        self::assertTrue((bool) ($spec['input_schema']['post_title']['required'] ?? false));
        self::assertTrue((bool) ($spec['input_schema']['outline']['required'] ?? false));
        self::assertSame(['post_title', 'outline'], $spec['metadata']['required_inputs'] ?? null);
    }

    public function test_default_vocabulary_markdown_binds_input_anchor(): void
    {
        $md = DefaultSplitOutlinePromptsInstaller::VOCABULARY_MARKDOWN;
        self::assertStringContainsString('{{input}}', $md);
        self::assertStringNotContainsString('cho chủ đề trên', $md);
    }

    public function test_split_executor_bind_vocabulary_variables_guard(): void
    {
        $executor = (new ReflectionClass(ArticleOutlineVocabularySplitExecutor::class))
            ->newInstanceWithoutConstructor();

        $missingInput = $executor->bindVocabularyVariables(
            [],
            [],
            '## Outline body',
        );
        self::assertArrayHasKey('__error', $missingInput);
        self::assertStringContainsString('input', (string) $missingInput['__error']);

        $missingOutline = $executor->bindVocabularyVariables(
            ['post_title' => 'May Túi Đeo Chéo Canvas Camel'],
            [],
            '  ',
        );
        self::assertArrayHasKey('__error', $missingOutline);
        self::assertStringContainsString('outline', (string) $missingOutline['__error']);

        $ok = $executor->bindVocabularyVariables(
            ['input' => 'túi đeo chéo', 'post_title' => 'May Túi Đeo Chéo Canvas Camel', 'focus_keyword' => 'túi đeo chéo'],
            [],
            '## H2 Intro',
        );
        self::assertArrayNotHasKey('__error', $ok);
        self::assertSame('túi đeo chéo', $ok['input']);
        self::assertSame('May Túi Đeo Chéo Canvas Camel', $ok['post_title']);
        self::assertSame('## H2 Intro', $ok['outline']);
        self::assertSame('túi đeo chéo', $ok['keyword']);
    }

    public function test_canonical_save_action_and_persistence_targets(): void
    {
        $def = SaveKeywordVocabularyAction::definition();
        self::assertSame('keyword.vocabulary.save', $def->key);

        $actionSrc = (string) file_get_contents(
            (string) (new ReflectionClass(SaveKeywordVocabularyAction::class))->getFileName(),
        );
        self::assertStringContainsString("meta_key' => 'seo_article_keywords'", $actionSrc);
        self::assertStringContainsString('ingestVocabularySuggestGroupsSafe', $actionSrc);
        self::assertStringContainsString("'prompt_result_id'", $actionSrc);
        self::assertStringContainsString("'required' => false", $actionSrc);

        $svcSrc = (string) file_get_contents(
            (string) (new ReflectionClass(WorkflowKeywordResearchService::class))->getFileName(),
        );
        self::assertStringContainsString('KeywordPersistenceService', $svcSrc);
        self::assertStringContainsString('ingestVocabularySuggestGroupsSafe', $svcSrc);
    }

    public function test_archive_outline_cleaner_sweeps_article_vocabulary_meta_without_keyword_inventory(): void
    {
        self::assertSame('seo_article_keywords', ArticleKeywordDistinctCounter::META_KEY);
        self::assertArrayHasKey(ArticleKeywordDistinctCounter::META_KEY, ArticleMetaKeyCatalog::definitions());
        self::assertSame(
            ArticleMetaKeyCatalog::CLASS_RUNTIME,
            ArticleMetaKeyCatalog::definitions()[ArticleKeywordDistinctCounter::META_KEY]['class'] ?? null,
        );

        $cleanerSrc = (string) file_get_contents(
            (string) (new ReflectionClass(OutlineWorkspaceCleaner::class))->getFileName(),
        );
        self::assertStringContainsString('ArticleKeywordDistinctCounter::META_KEY', $cleanerSrc);
        self::assertStringNotContainsString('vocab_evidence', $cleanerSrc);
        self::assertStringNotContainsString('TYPE_SUGGEST', $cleanerSrc);
        self::assertStringNotContainsString('seo_keyword_groups', $cleanerSrc);
    }

    public function test_post_article_success_finalize_cleans_meta_only_after_persistence(): void
    {
        $finalizeSrc = (string) file_get_contents(
            (string) (new ReflectionClass(
                \Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\ArticleVocabularyFinalizeService::class
            ))->getFileName(),
        );
        self::assertStringContainsString('persistInventoryAndCleanupMeta', $finalizeSrc);
        self::assertStringContainsString('persistGroupsAndCleanupMeta', $finalizeSrc);
        self::assertStringContainsString('ingestVocabularySuggestGroupsSafe', $finalizeSrc);
        self::assertStringContainsString('ArticleKeywordDistinctCounter::META_KEY', $finalizeSrc);
        self::assertStringContainsString('persistence_partial_no_stamp', $finalizeSrc);
        self::assertStringContainsString('ingestion_unavailable', $finalizeSrc);
        self::assertStringNotContainsString('KeywordFocusAttach', $finalizeSrc);

        $runnerSrc = (string) file_get_contents(
            (string) (new ReflectionClass(TaskWorkflowTestRunner::class))->getFileName(),
        );
        self::assertStringContainsString('ArticleVocabularyFinalizeService', $runnerSrc);
        self::assertStringContainsString('article_markdown_published', $runnerSrc);
        self::assertStringNotContainsString(
            "meta_key' => 'seo_article_keywords'",
            $this->persistWorkflowMetaSource($runnerSrc),
        );

        $tagSrc = (string) file_get_contents(
            (string) (new ReflectionClass(
                \Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey::class
            ))->getFileName(),
        );
        self::assertStringContainsString('siteSystemTagVocabulary', $tagSrc);
        self::assertSame(
            'site.9.system_tag.vocabulary',
            \Omnichannel\Addons\SearchFoundation\Enums\KeywordMetaKey::siteSystemTagVocabulary(9),
        );
    }

    private function persistWorkflowMetaSource(string $runnerSrc): string
    {
        $start = strpos($runnerSrc, 'function persistWorkflowMeta');
        self::assertNotFalse($start);
        $chunk = substr($runnerSrc, $start, 1200);

        return $chunk;
    }

    public function test_content_project_outline_only_uses_canonical_system_workflow_and_persists_artifacts(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(CreateArticlesFromTaskService::class))->getFileName(),
        );
        self::assertStringContainsString('runOutlineVocabularyViaSystemWorkflow', $src);
        self::assertStringContainsString('WorkflowExecutionMode::FromNode', $src);
        self::assertStringContainsString('WorkflowGraphScope::OutlineVocabulary', $src);
        self::assertStringContainsString('applyParsedMetaFromSteps', $src);
        self::assertStringContainsString('finalizeWorkflowGraphRun', $src);
        self::assertStringNotContainsString('$this->workflowRunner->runFromNodeId(', $src);
        self::assertStringNotContainsString('$this->workflowRunner->runSingleStep(', $src);
    }

    public function test_runner_outline_vocabulary_scope_keeps_save_action(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(TaskWorkflowTestRunner::class))->getFileName(),
        );
        self::assertStringContainsString('skipContentWriting', $src);
        self::assertStringContainsString('isAllowedInOutlineVocabularyScope', $src);
        self::assertStringContainsString('shouldSkipForOutlineVocabularyScope', $src);
        self::assertStringContainsString('WorkflowExecutionScope', $src);
        self::assertStringContainsString('SKIP_REASON_OUTLINE_ONLY_SCOPE', $src);
        self::assertStringContainsString("actionType === 'save_vocabulary_research'", $src);
        self::assertStringContainsString('không có dữ liệu từ khóa', $src);
    }

    public function test_suggest_ingestion_does_not_read_prompt_history(): void
    {
        $ingest = (string) file_get_contents(
            (string) (new ReflectionClass(VocabularyKeywordIntelligenceIngestionService::class))->getFileName(),
        );
        self::assertStringContainsString('article_vocabulary', $ingest);
        self::assertStringContainsString('Vocabulary Suggest', $ingest);
        self::assertStringNotContainsString('PromptResult::', $ingest);
        self::assertStringNotContainsString('latest prompt', $ingest);
        self::assertStringNotContainsString('article.outline.generate', $ingest);
    }

    public function test_presenter_exposes_current_operational_state_not_retired_source_tags(): void
    {
        $src = (string) file_get_contents(
            (string) (new ReflectionClass(KeywordItemPresenter::class))->getFileName(),
        );
        self::assertStringContainsString("'code' => 'seo_hidden'", $src);
        self::assertStringContainsString("'code' => 'mcp_excluded'", $src);
        self::assertStringContainsString("'code' => 'mcp_included'", $src);
        self::assertStringNotContainsString('keyword_item_tag_vocabulary_suggest', $src);
        self::assertStringNotContainsString('keyword_item_tag_mcp_suggest', $src);
        self::assertStringNotContainsString('KeywordSourceNormalizer::AI_GENERATED', $src);
        self::assertStringNotContainsString('KeywordSourceNormalizer::KEYWORD_DISCOVERY', $src);
    }

    public function test_persistence_survives_optional_prompt_audit_reference(): void
    {
        $actionSrc = (string) file_get_contents(
            (string) (new ReflectionClass(SaveKeywordVocabularyAction::class))->getFileName(),
        );
        // prompt_result_id filtered out when null/0 — not required for identity.
        self::assertStringContainsString('array_filter', $actionSrc);
        self::assertDoesNotMatchRegularExpression(
            "/prompt_result_id.{0,80}required'\\s*=>\\s*true/s",
            $actionSrc,
        );
        self::assertStringNotContainsString('cascade', $actionSrc);
        self::assertStringNotContainsString('onDelete', $actionSrc);
    }
}
