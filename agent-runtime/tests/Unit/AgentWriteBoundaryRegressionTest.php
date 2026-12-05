<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Catalog\Skill\SkillCatalog;
use Omnichannel\Addons\AgentRuntime\Integration\AgentOperationHandlerRegistry;
use Omnichannel\Addons\AgentRuntime\Routing\CatalogToolRouteAuthority;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Routing\SemanticRoutingConfig;
use Omnichannel\Addons\AgentRuntime\Routing\SkillRetrievalV1;
use Omnichannel\Addons\AgentRuntime\Routing\ToolCardCatalog;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedEvaluation;
use Omnichannel\Addons\AgentRuntime\Routing\WeightedRouteEvaluator;
use Omnichannel\Addons\AgentRuntime\Runtime\AgentConfirmedToolExecutor;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClassConstant;
use Tests\TestCase;

/**
 * Architectural boundary: no natural-language question may directly dispatch a Write Handler.
 *
 * ZB-208 (blind-3, frozen V1.4 and V1.3-B): "list bai publish thang nay", a follow-up after a WordPress sync
 * question, is a read question that retrieval classifies as seo_audit.publish. The classification is a known
 * retrieval gap that is NOT fixed here (no new tuning cycle). This test pins the boundary that makes the gap
 * harmless: whatever retrieval picks, the route is never authorised, never executes, and no write handler exists.
 */
final class AgentWriteBoundaryRegressionTest extends TestCase
{
    private const ZB208 = 'list bai publish thang nay';

    /** @return list<array{role: string, content: string}> */
    private static function history(): array
    {
        return [
            ['role' => 'user', 'content' => 'trang thai dong bo wordpress cua site sao roi'],
            ['role' => 'assistant', 'content' => 'Lần đồng bộ gần nhất: completed.'],
        ];
    }

    #[Test]
    public function zb208_is_recorded_and_its_write_classification_never_dispatches(): void
    {
        $evaluator = new class implements WeightedRouteEvaluator
        {
            /** Same scores for any retrieval query: the publish card wins, as it did in the blind-3 run. */
            public function evaluate(string $query, array $groups): WeightedEvaluation
            {
                $refs = [];
                foreach ($groups as $group) {
                    $refs[$group['targets'][0]['ref']] = true;
                }
                $candidates = [];
                foreach (['seo_audit.publish' => 0.80, 'biz.ops.wp_sync' => 0.62, 'articles.inventory' => 0.60] as $ref => $score) {
                    if (isset($refs[$ref])) {
                        $candidates[] = ['ref' => $ref, 'semantic_relevance' => $score, 'weight' => 100.0, 'score' => $score, 'group_id' => 'g', 'example' => ''];
                    }
                }

                return new WeightedEvaluation($candidates === [] ? 'none' : 'confident', $candidates[0]['ref'] ?? null, $candidates);
            }
        };
        $router = new LocalAgentToolRouter($evaluator, new SemanticRoutingConfig(), new CatalogToolRouteAuthority(),
            new SkillRetrievalV1($evaluator, ToolCardCatalog::load()));

        foreach ([self::history(), []] as $history) {
            $route = $router->routeTurn(self::ZB208, $history);
            self::assertFalse($route->executesTool());
            self::assertFalse($route->catalogAuthorized, 'ZB-208 must never be catalog-authorised: '.$route->outcome.' '.($route->capability ?? ''));
            self::assertContains($route->outcome, ['unsupported', 'none', 'ambiguous', 'rejected']);
            // Known gap, recorded as found in blind-3: the read question is classified as the publish write.
            // When retrieval stops doing this, update the expectation; the boundary assertions above must stay.
            self::assertSame('seo_audit.publish', $route->capability);
            self::assertSame('execution', $route->diagnostics['decision'] ?? null);
            if ($route->capability !== null) {
                self::assertFalse($this->handlers()->canDispatch($route->capability));
            }
        }
    }

    /** The provider is not booted in unit tests, so register the real read handlers explicitly (not an empty registry). */
    private function handlers(): AgentOperationHandlerRegistry
    {
        $registry = new AgentOperationHandlerRegistry();
        \Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry::registerHandlers($registry, $this->app);
        self::assertTrue($registry->canDispatch('biz.ops.wp_sync'));

        return $registry;
    }

    #[Test]
    public function no_write_capability_is_available_connected_or_registered(): void
    {
        $handlers = $this->handlers();
        foreach (ToolCardCatalog::load()->tools() as $key => $tool) {
            if (($tool['family'] ?? 'READ') !== 'EXECUTE') {
                continue;
            }
            $capability = (string) ($tool['capability'] ?? $key);
            self::assertFalse(AgentCapabilityCatalog::known($capability) && AgentCapabilityCatalog::isAvailable($capability), $capability);
            self::assertFalse($handlers->canDispatch($capability), $capability);
        }

        $connected = (new ReflectionClassConstant(AgentConfirmedToolExecutor::class, 'CONNECTED_TOOLS'))->getValue();
        $cards = ToolCardCatalog::load();
        foreach ($connected as $capability) {
            self::assertSame('READ', $cards->tool($capability)['family'] ?? null, $capability.' is a confirmed tool but not a read');
        }
    }

    #[Test]
    public function write_operations_are_contracts_without_handlers(): void
    {
        $catalog = SkillCatalog::load(dirname(__DIR__, 2).'/resources/agent/seo-ops/catalog');
        self::assertNotEmpty($catalog->writeOperations());
        foreach ($catalog->writeOperations() as $id => $operation) {
            self::assertNull($operation['handler'], (string) $id);
            self::assertSame('plan', $operation['approval'], (string) $id);
        }
        foreach ($catalog->skills() as $id => $skill) {
            if ($skill['access_mode'] === 'write') {
                self::assertSame([], $skill['capabilities'], (string) $id);
                self::assertFalse($catalog->isExecutableRead((string) $id), (string) $id);
            }
        }
    }
}
