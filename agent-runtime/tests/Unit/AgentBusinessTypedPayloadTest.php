<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\ContentTopicHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\InternalLinkHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\KeywordSemanticHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\OnPageHandler;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\OperationsHandler;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Unified Skill Catalog M4: the 11 biz.* answers carry a machine-readable typed payload (agent.typed-data.v1)
 * next to the unchanged Markdown presentation. Types come from the product Data Type registry.
 */
final class AgentBusinessTypedPayloadTest extends TestCase
{
    /** @return array<string, AgentResponse> one OK answer per capability, from the presenters' real input contracts */
    private function answers(): array
    {
        $topic = new ContentTopicHandler();
        $overview = [
            'summary' => ['topic_count' => 2, 'total_keywords' => 30, 'total_articles' => 4],
            'topics' => [
                ['id' => 11, 'name' => 'Balo laptop', 'keyword_count' => 20, 'article_count' => 4, 'coverage' => 'covered', 'status' => 'active', 'tags' => [['name' => 'core']]],
                ['id' => 12, 'name' => 'Balo du lịch', 'keyword_count' => 10, 'article_count' => 0, 'coverage' => 'none', 'status' => 'active', 'tags' => []],
            ],
        ];
        $links = new InternalLinkHandler();
        $keywords = new KeywordSemanticHandler();
        $onpage = new OnPageHandler();
        $ops = new OperationsHandler();
        $health = [
            'health' => 'healthy', 'wp_reachable' => true, 'token_ok' => true, 'snapshot_received' => true, 'capabilities_loaded' => true,
            'last_heartbeat_at' => '2026-12-05 08:00:00', 'heartbeat_status' => 'ok', 'last_sync' => '2026-12-05 07:00:00', 'sync_status' => 'completed',
            'sync_started_at' => '2026-12-05 06:59:00', 'sync_finished_at' => '2026-12-05 07:00:00', 'waiting_articles' => 3, 'publishing' => 1, 'publish_failed' => 0,
            'link_health_status' => 'completed', 'link_health_last_finished_at' => '2026-12-04 22:00:00', 'link_health_broken_candidates' => 7, 'capability_gaps' => [],
        ];

        return [
            'biz.topic.map' => $topic->presentTopicalMap($overview, false),
            'biz.topic.gaps' => $topic->presentTopicalMap($overview, true),
            'biz.link.orphans' => $links->presentOrphans(
                ['available' => true, 'source' => 'link_maps', 'total_internal_links' => 120, 'eligible_articles' => 40, 'articles_without_internal_links' => 2, 'articles_single_internal_link' => 5],
                [['title' => 'Bài A', 'ref' => 'article:31'], ['title' => 'Bài B', 'ref' => 'article:32']],
            ),
            'biz.link.broken' => $links->presentBrokenLinks($health),
            'biz.keyword.quality' => $keywords->presentKeywordQuality([
                'total' => 100, 'scanned' => 100, 'unique_tagged' => 12, 'unique_tagged_percent' => 12.0, 'unique_excluded' => 1, 'scan_status' => 'completed',
                'tags' => [['code' => 'too_short', 'label' => 'Quá ngắn', 'count' => 8, 'percent' => 8.0], ['code' => 'duplicate', 'label' => 'Trùng', 'count' => 4, 'percent' => 4.0]],
            ]),
            'biz.keyword.clusters' => $keywords->presentKeywordClusters(1, 3, [
                ['id' => 5, 'name' => 'Balo', 'representative_phrase' => 'balo laptop', 'member_count' => 9, 'topic_count' => 1, 'is_manual' => false, 'members' => [['phrase' => 'balo laptop'], ['phrase' => 'balo đi học']]],
            ]),
            'biz.keyword.vocabulary' => $keywords->presentSemanticVocabulary('balo laptop', [
                ['keyword_id' => 77, 'phrase' => 'ngăn chống sốc', 'score' => 0.8123, 'heading' => 'Tính năng'],
            ]),
            'biz.onpage.high_score' => $onpage->presentHighScore([
                'items' => [['article_ref' => 'article:9', 'title' => 'T', 'focus_keyword' => 'k', 'seo_score' => 92]],
                'universe' => ['audit_scope_total' => 10, 'audited_total' => 8, 'eligible_total' => 5],
            ]),
            'biz.onpage.metadata' => $onpage->presentMetadata('2026-12-05 05:00:00', [
                ['type' => 'missing_seo_title', 'severity' => 'high', 'count' => 6, 'updated_at' => null],
            ]),
            'biz.ops.data_quality' => $ops->presentDataQuality($health),
            'biz.ops.wp_sync' => $ops->presentWordPressSync($health),
        ];
    }

    #[Test]
    public function every_business_answer_carries_a_typed_payload_matching_the_data_type_registry(): void
    {
        $catalog = SkillCatalog::load(dirname(__DIR__, 2).'/resources/agent/seo-ops/catalog');
        $expected = [
            'biz.topic.map' => ['topic'], 'biz.topic.gaps' => ['topic_gap_finding'], 'biz.link.orphans' => ['orphan_page_finding'],
            'biz.link.broken' => ['link_health_report'], 'biz.keyword.quality' => ['keyword_quality_report'], 'biz.keyword.clusters' => ['keyword_group'],
            'biz.keyword.vocabulary' => ['keyword'], 'biz.onpage.high_score' => ['article', 'seo_audit_result'], 'biz.onpage.metadata' => ['metadata_finding'],
            'biz.ops.data_quality' => ['site_health_report'], 'biz.ops.wp_sync' => ['sync_run'],
        ];
        $answers = $this->answers();
        self::assertSame(array_keys($expected), array_keys($answers));
        foreach ($answers as $capability => $response) {
            $data = $response->data;
            self::assertSame(BusinessAnswer::DATA_SCHEMA, $data['schema'], $capability);
            self::assertSame('seo-ops', $data['product_id'], $capability);
            self::assertSame($capability, $data['capability']);
            self::assertSame($response->sources[0]['status'], $data['state'], $capability);
            self::assertSame($expected[$capability], array_column($data['datasets'], 'type'), $capability);
            foreach ($data['datasets'] as $dataset) {
                $type = $catalog->dataType($dataset['type']);
                self::assertNotNull($type, $dataset['type']);
                self::assertSame($type['schema'], $dataset['type_schema'], $capability);
                self::assertSame($type['kind'], $dataset['kind'], $capability);
                self::assertContains($capability, $type['read_capabilities'], $capability.' is not a declared reader of '.$dataset['type']);
                self::assertNotEmpty($dataset['items'], $capability);
                foreach ($dataset['items'] as $item) {
                    $unknown = array_diff(array_keys($item), $type['fields']);
                    self::assertSame([], array_values($unknown), $capability.' emits fields outside '.$dataset['type']);
                }
            }
            // Markdown presentation is still the first block; the payload never replaces it.
            self::assertSame('markdown', $response->blocks[0]['type'], $capability);
            self::assertArrayHasKey('data', $response->toArray(), $capability);
        }
    }

    #[Test]
    public function typed_items_keep_raw_values_and_reuse_existing_refs(): void
    {
        $a = $this->answers();
        self::assertSame('topic:11', $a['biz.topic.map']->data['datasets'][0]['items'][0]['ref']);
        self::assertSame(['core'], $a['biz.topic.map']->data['datasets'][0]['items'][0]['tags']);
        self::assertSame(['topic:12'], array_column($a['biz.topic.gaps']->data['datasets'][0]['items'], 'subject_ref'));
        self::assertSame(['article:31', 'article:32'], array_column($a['biz.link.orphans']->data['datasets'][0]['items'], 'subject_ref'));
        self::assertTrue($a['biz.link.orphans']->data['summary']['confirmed']);
        self::assertSame(7, $a['biz.link.broken']->data['datasets'][0]['items'][0]['broken_candidates']);
        self::assertSame(8.0, $a['biz.keyword.quality']->data['datasets'][0]['items'][0]['percent']); // raw number, not "8.0%"
        self::assertSame('keyword_group:5', $a['biz.keyword.clusters']->data['datasets'][0]['items'][0]['ref']);
        self::assertSame('keyword:77', $a['biz.keyword.vocabulary']->data['datasets'][0]['items'][0]['ref']);
        self::assertSame(0.8123, $a['biz.keyword.vocabulary']->data['datasets'][0]['items'][0]['score']);
        self::assertSame('article:9', $a['biz.onpage.high_score']->data['datasets'][1]['items'][0]['subject_ref']);
        self::assertSame(92, $a['biz.onpage.high_score']->data['datasets'][1]['items'][0]['seo_score']);
        self::assertSame(['missing_seo_title', 'missing_meta_description', 'unexpected_noindex'], array_column($a['biz.onpage.metadata']->data['datasets'][0]['items'], 'code'));
        self::assertNull($a['biz.onpage.metadata']->data['datasets'][0]['items'][1]['severity']); // no "—" placeholder in data
        self::assertContains(['check' => 'wp_reachable', 'value' => true], $a['biz.ops.data_quality']->data['datasets'][0]['items']);
        self::assertSame(3, $a['biz.ops.wp_sync']->data['datasets'][0]['items'][0]['waiting_articles']);
    }

    #[Test]
    public function the_markdown_presentation_is_unchanged(): void
    {
        $a = $this->answers();
        self::assertSame('8.0%', $a['biz.keyword.quality']->blocks[1]['rows'][0]['percent']);
        self::assertSame('—', $a['biz.onpage.metadata']->blocks[1]['rows'][1]['severity']);
        self::assertSame('Có', $a['biz.ops.data_quality']->blocks[1]['rows'][3]['value']);
        self::assertStringContainsString('Topical Map có 2 Topic', $a['biz.topic.map']->message);
    }

    #[Test]
    public function non_ok_states_keep_an_empty_typed_payload_instead_of_a_finding(): void
    {
        $orphans = (new InternalLinkHandler())->presentOrphans(['available' => true, 'source' => 'link_maps', 'total_internal_links' => 0, 'eligible_articles' => 40], []);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $orphans->data['state']);
        self::assertSame([], $orphans->data['datasets']);
        $quality = (new KeywordSemanticHandler())->presentKeywordQuality(['total' => 50, 'scanned' => 0]);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $quality->data['state']);
        self::assertSame([], $quality->data['datasets']);
        $vocab = (new KeywordSemanticHandler())->presentSemanticVocabulary('x', []);
        self::assertSame(BusinessAnswer::EMPTY, $vocab->data['state']);
        self::assertSame(0, $vocab->data['datasets'][0]['total']);
    }

    #[Test]
    public function dataset_items_are_bounded_and_truncation_is_explicit(): void
    {
        $groups = array_map(static fn (int $i): array => ['id' => $i, 'name' => 'G'.$i, 'member_count' => 1, 'members' => []], range(1, 40));
        $data = (new KeywordSemanticHandler())->presentKeywordClusters(60, 0, $groups)->data;
        self::assertCount(BusinessAnswer::MAX_ROWS, $data['datasets'][0]['items']);
        self::assertSame(60, $data['datasets'][0]['total']);
        self::assertTrue($data['datasets'][0]['truncated']);
    }

    #[Test]
    public function the_registry_stamps_site_ref_and_catalog_skill_ids_once(): void
    {
        BusinessCapabilityRegistry::flush();
        $this->app->instance(BusinessCapabilityAccess::class, new class extends BusinessCapabilityAccess
        {
            public function __construct() {}

            public function contextFor(int $userId): AgentActorAccessContext
            {
                return new AgentActorAccessContext(7, 'manager', [], [5], true, true);
            }
        });
        $capability = new BusinessCapability('biz.link.broken', 'Broken', 'Broken', 'internal_links', '/^never$/u', ['IL10'], [FakeBrokenLinkHandler::class, 'answer']);
        BusinessCapabilityRegistry::swap([$capability]);
        $response = BusinessCapabilityRegistry::handle($capability, ['user_id' => 7, 'scope' => AgentProjectScope::site(5), 'message' => 'link hỏng'], $this->app);
        self::assertSame('site:5', $response->data['site_ref']);
        self::assertSame(['IL10'], $response->data['skill_ids']);
        self::assertSame(['IL03'], BusinessCapabilityRegistry::skillIdsFor('biz.link.orphans'));
        self::assertSame([], BusinessCapabilityRegistry::skillIdsFor('seo_audit.publish')); // no skill dispatches a write capability

        $refused = BusinessCapabilityRegistry::handle($capability, ['user_id' => 7, 'scope' => AgentProjectScope::site(3), 'message' => 'x'], $this->app);
        self::assertSame(BusinessAnswer::FORBIDDEN, $refused->data['state']);
        self::assertArrayNotHasKey('site_ref', $refused->data); // refusals are not stamped with a site the user cannot see
        BusinessCapabilityRegistry::flush();
    }
}

final class FakeBrokenLinkHandler
{
    public function answer(BusinessCapabilityRequest $request): AgentResponse
    {
        return (new InternalLinkHandler())->presentBrokenLinks(['link_health_status' => 'completed', 'link_health_last_finished_at' => null, 'link_health_broken_candidates' => 2]);
    }
}
