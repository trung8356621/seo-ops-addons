<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\ContentTopicHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\InternalLinkHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\OnPageHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\OperationsHandler;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Workspace\AgentDefinitionRegistry;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Batches B–E: presenters keep zero / not synced / missing apart; presets route deterministically;
 * handlers survive missing tables on the real services.
 */
final class AgentBusinessBatchesTest extends TestCase
{

    #[Test]
    public function topical_map_distinguishes_no_topics_from_no_gaps(): void
    {
        $handler = new ContentTopicHandler();
        self::assertSame(BusinessAnswer::NOT_SYNCED, $handler->presentTopicalMap(['summary' => ['topic_count' => 0], 'topics' => []], false)->sources[0]['status']);
        $overview = ['summary' => ['topic_count' => 3, 'total_keywords' => 30, 'total_articles' => 4, 'source_updated_at' => '2026-12-01'], 'topics' => [
            ['name' => 'A', 'keyword_count' => 5, 'article_count' => 0, 'coverage' => 'none', 'status' => 'gap', 'tags' => [['id' => 1, 'name' => 'Tag1']]],
            ['name' => 'B', 'keyword_count' => 9, 'article_count' => 0, 'coverage' => 'none', 'status' => 'gap', 'tags' => []],
            ['name' => 'C', 'keyword_count' => 16, 'article_count' => 4, 'coverage' => 'good', 'status' => 'ok', 'tags' => []],
        ]];
        $gaps = $handler->presentTopicalMap($overview, true);
        self::assertSame(BusinessAnswer::OK, $gaps->sources[0]['status']);
        self::assertSame(['B', 'A'], array_column($gaps->data['datasets'][0]['items'], 'name'));
        $map = $handler->presentTopicalMap($overview, false);
        self::assertCount(3, $map->data['datasets'][0]['items']);
        self::assertSame(['Tag1'], $map->data['datasets'][0]['items'][0]['tags']);
        $covered = $handler->presentTopicalMap(['summary' => ['topic_count' => 1], 'topics' => [['name' => 'C', 'article_count' => 2]]], true);
        self::assertSame(BusinessAnswer::EMPTY, $covered->sources[0]['status']);
        $truncated = $handler->presentTopicalMap(['summary' => ['topic_count' => 900], 'topics' => [['name' => 'C', 'article_count' => 2]]], false);
        self::assertSame(900, $truncated->data['summary']['topic_count']);
        self::assertSame(1, $truncated->data['summary']['topics_read']);
    }

    #[Test]
    public function high_score_needs_scored_articles_and_metadata_needs_a_findings_sync(): void
    {
        $handler = new OnPageHandler();
        self::assertSame(BusinessAnswer::EMPTY, $handler->presentHighScore(['items' => [], 'universe' => ['audit_scope_total' => 0]])->sources[0]['status']);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $handler->presentHighScore(['items' => [], 'universe' => ['audit_scope_total' => 10, 'audited_total' => 0, 'eligible_total' => 0]])->sources[0]['status']);
        self::assertSame(BusinessAnswer::MISSING_DATA, $handler->presentHighScore(['items' => [], 'universe' => ['audit_scope_total' => 10, 'audited_total' => 6, 'eligible_total' => 0]])->sources[0]['status']);
        $ok = $handler->presentHighScore(['items' => [['article_ref' => 'article:9', 'title' => 'T', 'focus_keyword' => 'k', 'seo_score' => 0, 'reason_details' => ['x']]], 'universe' => ['audit_scope_total' => 10, 'audited_total' => 8, 'eligible_total' => 5]]);
        self::assertSame(0, $ok->data['datasets'][1]['items'][0]['seo_score']);
        self::assertArrayNotHasKey('reason_details', $ok->data['datasets'][0]['items'][0]);

        self::assertSame(BusinessAnswer::NOT_SYNCED, $handler->presentMetadata(null, [])->sources[0]['status']);
        $clean = $handler->presentMetadata('2026-12-01 10:00:00', []);
        self::assertSame(BusinessAnswer::EMPTY, $clean->sources[0]['status']);
        $found = $handler->presentMetadata('2026-12-01 10:00:00', [['type' => 'missing_meta_description', 'severity' => 'medium', 'count' => 12, 'updated_at' => null]]);
        self::assertSame(12, $found->data['datasets'][0]['items'][1]['affected_articles']);
        self::assertSame(0, $found->data['datasets'][0]['items'][0]['affected_articles']);
    }

    #[Test]
    public function orphans_are_never_claimed_without_a_link_graph(): void
    {
        $handler = new InternalLinkHandler();
        self::assertSame(BusinessAnswer::NOT_SYNCED, $handler->presentOrphans(['available' => false, 'source' => 'unavailable'], [])->sources[0]['status']);
        self::assertSame(BusinessAnswer::MISSING_DATA, $handler->presentOrphans(['available' => true, 'source' => 'link_analysis_snapshot', 'total_internal_links' => 40], [])->sources[0]['status']);
        $empty = $handler->presentOrphans(['available' => true, 'source' => 'link_maps', 'total_internal_links' => 0, 'eligible_articles' => 80, 'articles_without_internal_links' => 80], []);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $empty->sources[0]['status']);
        self::assertStringNotContainsString('80/80', json_encode($empty->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $ok = $handler->presentOrphans(['available' => true, 'source' => 'link_maps', 'total_internal_links' => 120, 'eligible_articles' => 80, 'articles_without_internal_links' => 7, 'articles_single_internal_link' => 9], [['title' => 'X', 'ref' => 'article:3']]);
        self::assertSame(BusinessAnswer::OK, $ok->sources[0]['status']);
        self::assertStringContainsString('7/80', json_encode($ok->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $caveat = $handler->presentOrphans(['available' => true, 'source' => 'link_maps', 'total_internal_links' => 120, 'eligible_articles' => 80, 'articles_without_internal_links' => 7], [], 20);
        self::assertStringContainsString('20 internal link chưa xác định', json_encode($caveat->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::assertSame(BusinessAnswer::OK, $caveat->sources[0]['status']);
        $partial = $handler->presentOrphans(['available' => true, 'source' => 'link_maps', 'total_internal_links' => 564, 'eligible_articles' => 1064, 'articles_without_internal_links' => 856], [['title' => 'X', 'ref' => 'article:3']], 3956);
        self::assertSame(BusinessAnswer::MISSING_DATA, $partial->sources[0]['status']);
        self::assertFalse($partial->data['datasets'][0]['items'][0]['confirmed']);
        self::assertStringContainsString('564/4520', json_encode($partial->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    #[Test]
    public function broken_links_require_a_link_health_run(): void
    {
        $handler = new InternalLinkHandler();
        self::assertSame(BusinessAnswer::NOT_SYNCED, $handler->presentBrokenLinks(['link_health_status' => null])->sources[0]['status']);
        self::assertSame(BusinessAnswer::EMPTY, $handler->presentBrokenLinks(['link_health_status' => 'completed', 'link_health_broken_candidates' => 0, 'link_health_last_finished_at' => 'x'])->sources[0]['status']);
        $running = $handler->presentBrokenLinks(['link_health_status' => 'running', 'link_health_broken_candidates' => 3]);
        self::assertSame(BusinessAnswer::OK, $running->sources[0]['status']);
        self::assertStringContainsString('chưa hoàn tất', json_encode($running->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::assertStringContainsString('ứng viên', json_encode($running->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    #[Test]
    public function operations_views_hide_exception_text_and_mark_never_checked(): void
    {
        $handler = new OperationsHandler();
        self::assertSame(BusinessAnswer::UNAVAILABLE, $handler->presentDataQuality([])->sources[0]['status']);
        $broken = ['wp_reachable' => 'unknown_due_to_missing_data', 'token_ok' => 'unknown_due_to_missing_data', 'health' => 'unknown', 'message' => 'Không đọc được health evidence: SQLSTATE secret'];
        $response = $handler->presentDataQuality($broken);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $response->sources[0]['status']);
        self::assertStringNotContainsString('SQLSTATE', json_encode($response->toArray(), JSON_UNESCAPED_UNICODE));
        $healthy = $handler->presentDataQuality(['wp_reachable' => 'yes', 'token_ok' => 'configured', 'health' => 'healthy', 'capability_gaps' => ['media'], 'snapshot_received' => true]);
        self::assertSame(BusinessAnswer::OK, $healthy->sources[0]['status']);
        $checks = array_column($healthy->data['datasets'][0]['items'], 'value', 'check');
        self::assertSame('configured', $checks['token_ok']);
        self::assertSame('healthy', $checks['health']);

        self::assertSame(BusinessAnswer::NOT_SYNCED, $handler->presentWordPressSync(['sync_status' => null, 'last_sync' => null])->sources[0]['status']);
        $sync = $handler->presentWordPressSync(['sync_status' => 'completed', 'last_sync' => 'x', 'publish_failed' => 2]);
        self::assertSame(2, $sync->data['datasets'][0]['items'][0]['publish_failed']);
    }

    #[Test]
    public function handlers_degrade_safely_on_real_services_without_data(): void
    {
        $this->app->instance(BusinessCapabilityAccess::class, new class extends BusinessCapabilityAccess
        {
            public function __construct() {}

            public function contextFor(int $userId): AgentActorAccessContext
            {
                return new AgentActorAccessContext($userId, 'manager', [], [5], true, true);
            }
        });
        $definitions = BusinessCapabilityRegistry::definitions();
        foreach (['biz.topic.map', 'biz.topic.gaps', 'biz.onpage.high_score', 'biz.onpage.metadata', 'biz.link.orphans', 'biz.link.broken', 'biz.ops.data_quality', 'biz.ops.wp_sync'] as $key) {
            $response = BusinessCapabilityRegistry::handle($definitions[$key], ['user_id' => 1, 'scope' => AgentProjectScope::site(5), 'message' => 'x'], $this->app);
            self::assertNotSame(BusinessAnswer::OK, $response->sources[0]['status'], $key);
            self::assertSame($key, $response->sources[0]['name'], $key);
        }
    }

    #[Test]
    public function operations_capabilities_are_refused_to_content_managers(): void
    {
        $this->app->instance(BusinessCapabilityAccess::class, new class extends BusinessCapabilityAccess
        {
            public function __construct() {}

            public function contextFor(int $userId): AgentActorAccessContext
            {
                return new AgentActorAccessContext($userId, 'content_manager', [1], [5], false, false);
            }
        });
        $definitions = BusinessCapabilityRegistry::definitions();
        foreach (['biz.ops.data_quality', 'biz.ops.wp_sync'] as $key) {
            $response = BusinessCapabilityRegistry::handle($definitions[$key], ['user_id' => 1, 'scope' => AgentProjectScope::site(5)], $this->app);
            self::assertSame(BusinessAnswer::FORBIDDEN, $response->sources[0]['status'], $key);
        }
    }
}
