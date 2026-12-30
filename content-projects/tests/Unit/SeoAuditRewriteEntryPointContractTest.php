<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\SeoAuditExistingContentSuggestionService;
use PHPUnit\Framework\TestCase;

/**
 * Every Rewrite Draft entry point (Tạo nháp cải thiện / Thêm vào Draft / Thêm đã chọn / Fill MCP /
 * Idea candidates) must reach the Shared Planning intake — never a direct legacy Rewrite assignment.
 */
final class SeoAuditRewriteEntryPointContractTest extends TestCase
{
    private function src(string $relative): string
    {
        $path = dirname(__DIR__, 2).'/src/'.$relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function test_ui_entry_points_route_through_the_suggestion_commands(): void
    {
        $ui = $this->src('Filament/Resources/SeoProjectResource/Concerns/InteractsWithSeoAuditSuggestions.php');
        self::assertMatchesRegularExpression('/function addSelectedSuggestions\(\).*?addSuggestionRowsByIds\(/s', $ui);
        self::assertMatchesRegularExpression('/function addOneSuggestion\(int \$articleId\).*?addSuggestionRowsByIds\(/s', $ui);
        self::assertMatchesRegularExpression('/function addSuggestionRowsByIds\(.*?new AddSeoAuditSuggestionsCommand\(/s', $ui);
        self::assertMatchesRegularExpression('/function fillSuggestions\(\).*?new FillSeoAuditSuggestionsCommand\(/s', $ui);
        self::assertStringNotContainsString('assignArticles(', $ui);

        self::assertStringContainsString('$this->planner->addToDraftProject(', $this->src('Services/ContentProject/Application/Handlers/AddSeoAuditSuggestionsHandler.php'));
        self::assertStringContainsString('$this->planner->fillSuggestions(', $this->src('Services/ContentProject/Application/Handlers/FillSeoAuditSuggestionsHandler.php'));
        self::assertStringContainsString('$this->seoAuditPlanner->addToDraftProject(', $this->src('Services/ContentProject/IdeaCandidates/IdeaCandidateDraftPlannerService.php'));
    }

    public function test_planner_queues_rewrite_rows_before_any_assignment_and_has_no_legacy_fallback(): void
    {
        $planner = $this->src('Services/ContentProject/SeoAudit/SeoAuditSuggestionPlannerService.php');
        $branch = strpos($planner, 'if ($rewriteIntake && $taskType === SeoProjectTask::TYPE_REWRITE)');
        $assign = strpos($planner, '$this->assignment->assignArticles(');
        self::assertNotFalse($branch);
        self::assertNotFalse($assign);
        self::assertLessThan($assign, $branch, 'Rewrite rows leave the loop before the legacy assignment.');
        self::assertStringNotContainsString('planRewriteBriefs(', $planner, 'Task-first attach mode is no longer an entry point.');
        self::assertStringContainsString('->planIntake(', $planner);
        self::assertSame(2, substr_count($planner, '$this->queueRewriteIntake('), 'Add + Fill both queue intake.');
    }

    public function test_handlers_report_queued_rewrites_as_success(): void
    {
        foreach (['AddSeoAuditSuggestionsHandler', 'FillSeoAuditSuggestionsHandler'] as $handler) {
            $src = $this->src('Services/ContentProject/Application/Handlers/'.$handler.'.php');
            self::assertStringContainsString('if ($added <= 0 && $queued <= 0) {', $src, $handler);
        }
    }

    public function test_persister_creates_draft_only_from_complete_ai_result(): void
    {
        $persister = $this->src('Services/ContentProject/SeoAudit/RewriteBrief/SeoAuditRewriteIntakePersister.php');
        self::assertStringContainsString("if (\$keyword === '' || \$title === '' || \$brief === '') {", $persister);
        self::assertStringContainsString('$task->secondary_description = SeoAuditRewriteBriefApplier::briefText(', $persister);
        self::assertStringNotContainsString('$task->description =', $persister, 'SEO Audit reason is never replaced by the brief.');
    }

    public function test_exact_article_id_list_parsing(): void
    {
        self::assertSame([3089, 3114, 3115, 3121, 3196], SeoAuditExistingContentSuggestionService::parseArticleIdList('3089, 3114, 3115, 3121, 3196'));
        self::assertSame([3089, 3114, 3115], SeoAuditExistingContentSuggestionService::parseArticleIdList("#3089 #3114;3115 3089"));
        self::assertSame([], SeoAuditExistingContentSuggestionService::parseArticleIdList('balo 3089'));
        self::assertSame([], SeoAuditExistingContentSuggestionService::parseArticleIdList(''));
    }

    public function test_draft_planner_exposes_exact_id_preview_then_v2_intake(): void
    {
        $ui = $this->src('Filament/Resources/SeoProjectResource/Concerns/InteractsWithSeoAuditSuggestions.php');
        self::assertStringContainsString('public function previewRewriteArticleIds(): void', $ui);
        self::assertMatchesRegularExpression('/function confirmRewriteArticleIds\(\).*?SeoAuditRewriteBriefFeature::enabled\(\).*?rewriteIdPreviewIds.*?ACTION_REWRITE.*?new AddSeoAuditSuggestionsCommand\(/s', $ui);
        self::assertStringContainsString('candidatesForArticleIds(', $ui, 'Selections outside the current page are resolved, not dropped.');
        self::assertMatchesRegularExpression('/function previewRewriteArticleIds\(\).*?->articleAssignedContentProjectId\(/s', $ui, 'Preview uses the persistence duplicate rule.');

        $blade = (string) file_get_contents(dirname(__DIR__, 3).'/seo-content-ai-compat/resources/views/components/content-project-draft-planner.blade.php');
        self::assertStringContainsString('data-rewrite-by-id="1"', $blade);
        self::assertStringContainsString('wire:click="previewRewriteArticleIds"', $blade);
        self::assertStringContainsString('wire:click="confirmRewriteArticleIds"', $blade);
    }
}
