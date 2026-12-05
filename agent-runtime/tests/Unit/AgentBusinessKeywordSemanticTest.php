<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\BusinessMessageInput;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\KeywordSemanticHandler;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AgentBusinessKeywordSemanticTest extends TestCase
{
    #[Test]
    public function batch_a_phrases_route_to_their_capability(): void
    {
        foreach ([
            'Đánh giá chất lượng keyword của website' => 'biz.keyword.quality',
            'Keyword nào kém chất lượng?' => 'biz.keyword.quality',
            'Kiểm tra chất lượng bộ từ khóa' => 'biz.keyword.quality',
            'Tóm tắt các nhóm keyword hiện có' => 'biz.keyword.clusters',
            'Có bao nhiêu từ khóa chưa thuộc nhóm?' => 'biz.keyword.clusters',
            'Từ vựng ngữ nghĩa cho "balo laptop"' => 'biz.keyword.vocabulary',
        ] as $message => $expected) {
            self::assertSame($expected, BusinessCapabilityRegistry::match($message)?->key, $message);
        }
        foreach (['Hiển thị danh sách keyword của website', 'Website này đang theo dõi những từ khóa SEO nào?', 'Bài nào SEO thấp?'] as $message) {
            self::assertNull(BusinessCapabilityRegistry::match($message), $message);
        }
    }

    #[Test]
    public function keyword_quality_keeps_not_scanned_apart_from_zero_issues(): void
    {
        $handler = new KeywordSemanticHandler();
        $empty = $handler->presentKeywordQuality(['total' => 0, 'scanned' => 0]);
        self::assertSame(BusinessAnswer::EMPTY, $empty->sources[0]['status']);

        $notScanned = $handler->presentKeywordQuality(['total' => 120, 'scanned' => 0, 'tags' => []]);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $notScanned->sources[0]['status']);
        self::assertStringContainsString('không phải là 0 vấn đề', json_encode($notScanned->data, JSON_UNESCAPED_UNICODE));

        $clean = $handler->presentKeywordQuality(['total' => 10, 'scanned' => 10, 'unique_tagged' => 0, 'tags' => [['code' => 'CTA_ANCHOR', 'label' => 'CTA', 'count' => 0]]]);
        self::assertSame(BusinessAnswer::EMPTY, $clean->sources[0]['status']);

        $partial = $handler->presentKeywordQuality([
            'total' => 100, 'scanned' => 60, 'unique_tagged' => 9, 'unique_tagged_percent' => 9.0, 'unique_excluded' => 2,
            'scan_status' => 'running', 'scan_stale' => true, 'scan_error' => 'SQLSTATE secret',
            'tags' => [
                ['code' => 'GENERIC_ANCHOR', 'label' => 'Anchor chung chung', 'count' => 3, 'percent' => 3.0],
                ['code' => 'DUPLICATE_VARIANT', 'label' => 'Biến thể trùng', 'count' => 7, 'percent' => 7.0],
            ],
        ]);
        self::assertSame(BusinessAnswer::OK, $partial->sources[0]['status']);
        self::assertSame('KeywordQualityService::summary', $partial->sources[0]['request']);
        self::assertSame('DUPLICATE_VARIANT', $partial->data['datasets'][0]['items'][0]['code']);
        $json = json_encode($partial->toArray(), JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('40 keyword chưa được quét', $json);
        self::assertStringNotContainsString('SQLSTATE', $json);
        self::assertStringContainsString('không xóa', $json);
    }

    #[Test]
    public function clusters_report_no_groups_as_not_built(): void
    {
        $handler = new KeywordSemanticHandler();
        $none = $handler->presentKeywordClusters(0, 40, []);
        self::assertSame(BusinessAnswer::NOT_SYNCED, $none->sources[0]['status']);
        self::assertStringContainsString('40 keyword', json_encode($none->data, JSON_UNESCAPED_UNICODE));

        $groups = [];
        for ($i = 1; $i <= 30; $i++) {
            $groups[] = ['id' => $i, 'name' => 'Nhóm '.$i, 'representative_phrase' => 'kw '.$i, 'member_count' => $i, 'topic_count' => 1, 'is_manual' => $i === 1,
                'members' => array_map(static fn (int $m): array => ['keyword_id' => $m, 'phrase' => 'm'.$m], range(1, 8))];
        }
        $ok = $handler->presentKeywordClusters(64, 5, $groups);
        self::assertSame(BusinessAnswer::OK, $ok->sources[0]['status']);
        $groups = $ok->data['datasets'][0];
        self::assertCount(BusinessAnswer::MAX_ROWS, $groups['items']);
        self::assertSame(['m1', 'm2', 'm3', 'm4', 'm5'], $groups['items'][0]['sample_phrases']);
        self::assertTrue($groups['items'][0]['is_manual']);
        self::assertSame(64, $groups['pagination']['total']);
        self::assertSame(25, $groups['pagination']['returned']);
        self::assertFalse($groups['pagination']['complete']);
    }

    #[Test]
    public function unassigned_keyword_questions_route_to_keyword_data_not_topic_gaps(): void
    {
        foreach (['Tìm các từ khóa chưa được gán chủ đề.', 'Keyword nào chưa thuộc nhóm?', 'list unassigned keywords'] as $message) {
            self::assertSame('biz.keyword.clusters', BusinessCapabilityRegistry::match($message)?->key, $message);
        }
        self::assertSame('topic', KeywordSemanticHandler::asksForUnassigned('Tìm các từ khóa chưa được gán chủ đề.'));
        self::assertSame('group', KeywordSemanticHandler::asksForUnassigned('Keyword nào chưa thuộc nhóm?'));
        self::assertNull(KeywordSemanticHandler::asksForUnassigned('Liệt kê 10 nhóm từ khóa hiện có.'));

        $page = array_map(static fn (int $i): array => ['keyword_id' => $i, 'phrase' => 'kw '.$i], range(1, BusinessAnswer::MAX_ROWS));
        $response = (new KeywordSemanticHandler())->presentUnassignedKeywords('topic', 176, $page);
        $dataset = $response->data['datasets'][0];
        self::assertSame('keyword', $dataset['type']);
        self::assertSame(['ref' => 'keyword:1', 'phrase' => 'kw 1'], $dataset['items'][0]);
        self::assertSame(176, $dataset['pagination']['total']);
        self::assertFalse($dataset['pagination']['complete']);
        self::assertSame(176, $response->data['summary']['keywords_without_topic']);
        self::assertSame(BusinessAnswer::EMPTY, (new KeywordSemanticHandler())->presentUnassignedKeywords('group', 0, [])->data['state']);
    }

    #[Test]
    public function vocabulary_needs_a_focus_and_empty_is_not_a_conclusion(): void
    {
        self::assertSame('balo laptop', BusinessMessageInput::subject('Từ vựng ngữ nghĩa cho "balo laptop"'));
        self::assertSame('balo laptop', BusinessMessageInput::subject('Từ vựng ngữ nghĩa cho balo laptop?'));
        self::assertNull(BusinessMessageInput::subject('Từ vựng ngữ nghĩa cho website'));
        self::assertNull(BusinessMessageInput::subject('Từ vựng ngữ nghĩa'));

        $handler = new KeywordSemanticHandler();
        $empty = $handler->presentSemanticVocabulary('balo', []);
        self::assertSame(BusinessAnswer::EMPTY, $empty->sources[0]['status']);
        self::assertStringContainsString('không có nghĩa', json_encode($empty->toArray(), JSON_UNESCAPED_UNICODE));
        $ok = $handler->presentSemanticVocabulary('balo', [['keyword_id' => 1, 'phrase' => 'balo chống nước', 'score' => 0.8123, 'heading' => 'Semantic keywords']]);
        self::assertSame(0.8123, $ok->data['datasets'][0]['items'][0]['score']);
        self::assertArrayNotHasKey('keyword_id', $ok->data['datasets'][0]['items'][0]);
    }

    #[Test]
    public function handlers_run_against_the_real_services_when_data_is_missing(): void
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
        $missingFocus = BusinessCapabilityRegistry::handle($definitions['biz.keyword.vocabulary'], ['user_id' => 1, 'scope' => AgentProjectScope::site(5), 'message' => 'Từ vựng ngữ nghĩa'], $this->app);
        self::assertSame(BusinessAnswer::MISSING_DATA, $missingFocus->sources[0]['status']);

        foreach (['biz.keyword.quality', 'biz.keyword.clusters'] as $key) {
            $response = BusinessCapabilityRegistry::handle($definitions[$key], ['user_id' => 1, 'scope' => AgentProjectScope::site(5), 'message' => 'x'], $this->app);
            self::assertContains($response->sources[0]['status'], [BusinessAnswer::EMPTY, BusinessAnswer::NOT_SYNCED, BusinessAnswer::UNSUPPORTED, BusinessAnswer::UNAVAILABLE], $key);
            self::assertNotSame(BusinessAnswer::OK, $response->sources[0]['status'], $key);
        }
    }
}
