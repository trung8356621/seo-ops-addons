<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentActorAccessContext;
use Omnichannel\Addons\AgentRuntime\Business\BusinessAnswer;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityAccess;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRequest;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Domain\AgentProjectScope;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Response\AgentResponse;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

final class AgentBusinessCapabilityFrameworkTest extends TestCase
{
    protected function tearDown(): void
    {
        BusinessCapabilityRegistry::flush();
        parent::tearDown();
    }

    #[Test]
    public function site_scope_access_and_role_are_enforced_server_side(): void
    {
        BusinessCapabilityRegistry::swap([$this->capability('manager')]);
        $this->bindContext(new AgentActorAccessContext(7, 'manager', [], [5], true, true));
        $capability = BusinessCapabilityRegistry::definitions()['test.cap'];

        $global = BusinessCapabilityRegistry::handle($capability, ['user_id' => 7, 'scope' => AgentProjectScope::global(), 'message' => 'x'], $this->app);
        self::assertSame(BusinessAnswer::SCOPE_REQUIRED, $global->sources[0]['status']);

        $assigned = BusinessCapabilityRegistry::handle($capability, ['user_id' => 7, 'scope' => AgentProjectScope::assigned(), 'message' => 'x'], $this->app);
        self::assertSame(BusinessAnswer::SCOPE_REQUIRED, $assigned->sources[0]['status']);

        $foreign = BusinessCapabilityRegistry::handle($capability, ['user_id' => 7, 'scope' => AgentProjectScope::site(3), 'message' => 'x'], $this->app);
        self::assertSame(BusinessAnswer::FORBIDDEN, $foreign->sources[0]['status']);
        self::assertSame(0, FakeBusinessHandler::$calls);

        $ok = BusinessCapabilityRegistry::handle($capability, ['user_id' => 7, 'scope' => AgentProjectScope::site(5), 'message' => 'x'], $this->app);
        self::assertSame('ok', $ok->sources[0]['status']);
        self::assertSame(5, FakeBusinessHandler::$lastSite);

        $this->bindContext(new AgentActorAccessContext(8, 'content_manager', [], [5], false, false));
        $low = BusinessCapabilityRegistry::handle($capability, ['user_id' => 8, 'scope' => AgentProjectScope::site(5), 'message' => 'x'], $this->app);
        self::assertSame(BusinessAnswer::FORBIDDEN, $low->sources[0]['status']);
    }

    #[Test]
    public function service_failure_is_reported_without_a_finding_or_exception_detail(): void
    {
        BusinessCapabilityRegistry::swap([new BusinessCapability('test.fail', 'F', 'F', 'seo', '/^never$/u', ['XX01'], [FakeBusinessHandler::class, 'fail'])]);
        $this->bindContext(new AgentActorAccessContext(7, 'manager', [], [5], true, true));
        $response = BusinessCapabilityRegistry::handle(BusinessCapabilityRegistry::definitions()['test.fail'], ['user_id' => 7, 'scope' => AgentProjectScope::site(5)], $this->app);
        self::assertSame(BusinessAnswer::UNAVAILABLE, $response->sources[0]['status']);
        self::assertStringNotContainsString('secret', json_encode($response->toArray(), JSON_UNESCAPED_UNICODE));
    }

    #[Test]
    public function router_resolves_a_registered_phrase_and_handlers_dispatch(): void
    {
        BusinessCapabilityRegistry::swap([$this->capability('content_manager')]);
        $this->bindContext(new AgentActorAccessContext(7, 'manager', [], [5], true, true));
        $evaluator = $this->createMock(WeightedRouteEvaluator::class);
        $evaluator->expects($this->never())->method('evaluate');
        $route = (new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig()))->route('Kiểm tra năng lực thử nghiệm wave hai');
        self::assertSame('test.cap', $route->capability);
        self::assertSame('deterministic', $route->evidenceKind);
        self::assertTrue(AgentCapabilityCatalog::isRuntimeRegistered('test.cap'));

        $registry = new AgentOperationHandlerRegistry();
        BusinessCapabilityRegistry::registerHandlers($registry, $this->app);
        self::assertTrue($registry->canDispatch('test.cap'));
        $response = $registry->dispatch('test.cap', ['user_id' => 7, 'scope' => AgentProjectScope::site(5), 'message' => 'x']);
        self::assertInstanceOf(AgentResponse::class, $response);
    }

    #[Test]
    public function answer_rows_are_bounded_and_scalar(): void
    {
        $rows = array_map(static fn (int $i): array => ['a' => $i, 'b' => ['x' => $i], 'secret' => 'no'], range(1, 40));
        $response = BusinessAnswer::make('k', BusinessAnswer::OK, 'T', 'svc')->dataset('keyword', 'entity', $rows)->toResponse();
        $dataset = $response->data['datasets'][0];
        self::assertSame('', $response->message);
        self::assertSame([], $response->blocks);
        self::assertCount(BusinessAnswer::MAX_ROWS, $dataset['items']);
        self::assertSame(40, $dataset['total']);
        self::assertTrue($dataset['truncated']);
        self::assertSame(['limit' => BusinessAnswer::MAX_ROWS, 'offset' => 0, 'returned' => BusinessAnswer::MAX_ROWS, 'total' => 40, 'complete' => false, 'next_offset' => BusinessAnswer::MAX_ROWS], $dataset['pagination']);
    }

    #[Test]
    public function analytical_questions_keep_the_pre_wave2_route_while_factual_free_text_is_deterministic(): void
    {
        BusinessCapabilityRegistry::flush();
        $factual = [
            'Từ khóa nào bị gắn cờ chất lượng?' => 'biz.keyword.quality',
            'Có bao nhiêu từ khóa chưa thuộc nhóm?' => 'biz.keyword.clusters',
            'Topic nào chưa có bài viết?' => 'biz.topic.gaps',
            'Bài nào có điểm SEO cao nhất?' => 'biz.onpage.high_score',
            'Bài nào thiếu meta description?' => 'biz.onpage.metadata',
            'Có trang mồ côi nào không?' => 'biz.link.orphans',
            'Có link hỏng không?' => 'biz.link.broken',
            'Trạng thái đồng bộ WordPress thế nào?' => 'biz.ops.wp_sync',
        ];
        foreach ($factual as $text => $key) {
            self::assertSame($key, BusinessCapabilityRegistry::match($text)?->key, $text);
        }

        self::assertNull(BusinessCapabilityRegistry::match('Hãy xóa nhóm thiếu bài viết và chỉnh sửa các bài liên quan'));

        $analytical = [
            'Phân tích vì sao chất lượng từ khóa kém và đề xuất kế hoạch cải thiện',
            'So sánh nhóm từ khóa với topic chưa có bài để lên kế hoạch nội dung',
            'Dựa trên topical map, nên viết bài nào trước?',
            'Trang mồ côi ảnh hưởng thế nào tới thứ hạng, nên ưu tiên sửa trang nào?',
            'Bài có điểm SEO cao nhất có điểm chung gì, áp dụng cho bài yếu ra sao?',
            'Link hỏng và thiếu meta, cái nào cần xử lý trước?',
        ];
        $evaluator = $this->createMock(WeightedRouteEvaluator::class);
        $evaluator->expects($this->exactly(count($analytical)))->method('evaluate')
            ->willReturn(new \Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation('none', null, []));
        $router = new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig());
        foreach ($analytical as $text) {
            self::assertNull(BusinessCapabilityRegistry::match($text), $text);
            self::assertStringStartsNotWith('biz.', (string) $router->route($text)->capability, $text);
        }
    }

    #[Test]
    public function coverage_gap_variants_use_the_language_filtered_read_capability_and_mutations_do_not(): void
    {
        $evaluator = $this->createMock(WeightedRouteEvaluator::class);
        $evaluator->expects($this->never())->method('evaluate');
        $router = new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig());
        foreach (['Nhóm nào chưa có đủ bài viết?', 'Which topic groups do not have enough articles?', 'Topics nào đang thiếu content?'] as $text) {
            self::assertSame('keywords.landscape', $router->route($text)->capability, $text);
        }
        self::assertNull($router->deterministicRouteV1('Hãy xóa nhóm thiếu bài viết và chỉnh sửa các bài liên quan'));
    }

    #[Test]
    public function wave2_phrases_do_not_capture_existing_routing_utterances(): void
    {
        BusinessCapabilityRegistry::flush();
        $texts = [];
        foreach (['routing.json', 'cases.json'] as $file) {
            $document = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/agent/seo-ops/'.$file), true);
            array_walk_recursive($document, static function (mixed $value) use (&$texts): void {
                if (is_string($value) && str_contains($value, ' ') && mb_strlen($value) >= 8) {
                    $texts[] = $value;
                }
            });
        }
        self::assertGreaterThan(100, count($texts));
        $captured = [];
        foreach ($texts as $text) {
            $match = BusinessCapabilityRegistry::match($text);
            if ($match !== null) {
                $captured[] = $match->key.' <= '.$text;
            }
        }
        self::assertSame([], $captured);
    }

    #[Test]
    public function multi_domain_count_questions_route_to_site_totals_not_a_list(): void
    {
        BusinessCapabilityRegistry::flush();
        foreach ([
            'Website này hiện có bao nhiêu bài viết, bao nhiêu từ khóa và bao nhiêu chủ đề?',
            'Tổng số bài viết và từ khóa của site là bao nhiêu?',
            'có bao nhiêu từ khoá và bao nhiêu chủ đề',
            'How many articles and keywords does this site have?',
        ] as $question) {
            self::assertSame('biz.site.counts', BusinessCapabilityRegistry::match($question)?->key, $question);
        }
        foreach ([
            'Website có bao nhiêu bài viết?',
            'Liệt kê các bài viết và từ khóa chính',
            'Nên viết lại bài nào trong số bao nhiêu bài viết và từ khóa đang có?',
        ] as $question) {
            self::assertNotSame('biz.site.counts', BusinessCapabilityRegistry::match($question)?->key, $question);
        }
    }

    #[Test]
    public function every_registered_capability_is_well_formed(): void
    {
        BusinessCapabilityRegistry::flush();
        foreach (BusinessCapabilityRegistry::definitions() as $key => $capability) {
            self::assertMatchesRegularExpression('/^biz\.[a-z_]+\.[a-z_]+$/', $key);
            self::assertNotSame([], $capability->catalogIds, $key);
            self::assertTrue(method_exists($capability->handler[0], $capability->handler[1]), $key);
            self::assertContains($capability->minRole, ['content_manager', 'planner', 'manager'], $key);
            self::assertFalse(AgentCapabilityCatalog::known($key) && ! AgentCapabilityCatalog::isRuntimeRegistered($key), $key.' collides with a built-in capability');
        }
    }

    private function capability(string $minRole): BusinessCapability
    {
        FakeBusinessHandler::$calls = 0;

        return new BusinessCapability('test.cap', 'Test', 'Test', 'seo', '/năng lực thử nghiệm wave hai/u', ['XX01'], [FakeBusinessHandler::class, 'answer'], $minRole);
    }

    private function bindContext(AgentActorAccessContext $context): void
    {
        $this->app->instance(BusinessCapabilityAccess::class, new class($context) extends BusinessCapabilityAccess
        {
            public function __construct(private readonly AgentActorAccessContext $context) {}

            public function contextFor(int $userId): AgentActorAccessContext
            {
                return $this->context;
            }
        });
    }
}

final class FakeBusinessHandler
{
    public static int $calls = 0;

    public static ?int $lastSite = null;

    public function answer(BusinessCapabilityRequest $request): AgentResponse
    {
        self::$calls++;
        self::$lastSite = $request->siteId;

        return BusinessAnswer::make('test.cap', BusinessAnswer::OK, 'ok', 'fake')->toResponse();
    }

    public function fail(BusinessCapabilityRequest $request): AgentResponse
    {
        throw new RuntimeException('secret detail');
    }
}
