<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;


use Tests\Support\ProjectRoot;
use PHPUnit\Framework\TestCase;

/**
 * article.completed runs nothing: its WordPress rule is detached; sample graph disabled;
 * dispatch-publish-request listens to article.publish_requested only.
 */
final class ArticleCompletedOwnershipTest extends TestCase
{
    public function test_seeder_keeps_the_article_completed_rule_detached(): void
    {
        $source = (string) file_get_contents(
            ProjectRoot::addonsPath().'/agent/src/Automation/BusinessHook/Seed/AutomationDefaultRulesSeeder.php',
        );

        self::assertStringContainsString("'name' => 'article > wordpress'", $source);
        self::assertStringContainsString('promoteArticleOwnershipRules', $source);
        self::assertMatchesRegularExpression(
            "/code: 'sync-article-to-wordpress'[\\s\\S]{0,700}'is_enabled' => false[\\s\\S]{0,200}actions: \\[\\]/",
            $source,
        );
        self::assertStringContainsString('ArticleCompleted->value', $source);
    }

    public function test_dispatch_publish_request_uses_publish_requested_not_completed(): void
    {
        $source = (string) file_get_contents(
            ProjectRoot::addonsPath().'/agent/src/Automation/BusinessHook/Seed/AutomationDefaultRulesSeeder.php',
        );

        self::assertStringContainsString("'name' => 'article.publish.request > wordpress'", $source);
        self::assertStringContainsString('ArticlePublishRequested->value', $source);
        // Must not seed dispatch-publish-request on article.completed anymore.
        self::assertDoesNotMatchRegularExpression(
            "/code:\\s*'dispatch-publish-request'[\\s\\S]{0,400}ArticleCompleted/",
            $source,
        );
    }

    public function test_graph_sample_forced_disabled(): void
    {
        $source = (string) file_get_contents(
            ProjectRoot::addonsPath().'/agent/src/Automation/BusinessHook/Seed/AutomationDefaultRulesSeeder.php',
        );

        self::assertStringContainsString('sample: article complete pipeline (graph)', $source);
        self::assertStringContainsString('AutomationRuleClassification::Sample', $source);
        self::assertStringContainsString("->where('code', 'article-complete-pipeline-graph')", $source);
    }

    public function test_scheduled_runner_emits_publish_requested_only(): void
    {
        $source = (string) file_get_contents(
            ProjectRoot::addonsPath().'/publishing/src/Services/ScheduledArticlePublishRunner.php',
        );
        self::assertStringContainsString('ArticlePublishRequested', $source);
        self::assertStringNotContainsString('WordPressArticleSyncService', $source);
        self::assertStringNotContainsString('publishForArticle', $source);
    }
}
