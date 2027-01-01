<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\AgentRun\ManagerActionEffects;
use Omnichannel\Addons\ContentProjects\Services\BusinessFacts\BusinessFactsWorkflow;
use Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningWorkflow;
use PHPUnit\Framework\TestCase;

/** The effects table names every action the Manager workflows serve, and nothing a prohibition must stop slips through. */
final class ManagerActionEffectsTest extends TestCase
{
    /** @return array<string, bool> workflow.action => isWrite, read from the route tables themselves */
    private static function routes(): array
    {
        $src = dirname(__DIR__, 2).'/src/Services/';
        $provider = (string) file_get_contents($src.'ContentPlanning/ContentPlanningWorkflowProvider.php');
        $table = substr($provider, (int) strpos($provider, '$routes = ['), (int) strpos($provider, '$facts = ') - (int) strpos($provider, '$routes = ['));
        preg_match_all("/'([a-z0-9-]+\.[a-z0-9-]+)' => (true|false)/", $table, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $key, $write]) {
            $out[$key] = $write === 'true';
        }
        foreach (['market-research' => 'MarketResearch/MarketResearchWorkflow.php', 'api-evidence' => 'ApiEvidence/ApiEvidenceWorkflow.php'] as $workflow => $file) {
            $text = (string) file_get_contents($src.$file);
            preg_match_all("/^        '([a-z0-9-]+)' => (true|false),/m", $text, $m, PREG_SET_ORDER);
            foreach ($m as [, $action, $write]) {
                $out[$workflow.'.'.$action] = $write === 'true';
            }
        }
        foreach (PlanningWorkflow::routes() as $action => $write) {
            $out['planning.'.$action] = $write;
        }
        foreach (BusinessFactsWorkflow::ACTIONS as $action => $write) {
            $out['industry.'.$action] = $write;
        }

        return $out;
    }

    public function test_every_action_is_declared_and_nothing_else_is(): void
    {
        $routes = self::routes();
        self::assertGreaterThan(200, count($routes), 'the route tables were found');
        self::assertSame([], array_values(array_diff(array_keys($routes), ManagerActionEffects::declared())), 'actions without declared effects');
        self::assertSame([], array_values(array_diff(ManagerActionEffects::declared(), array_keys($routes))), 'declared actions that no longer exist');
        self::assertSame(count(ManagerActionEffects::declared()), count(array_unique(ManagerActionEffects::declared())));
    }

    public function test_the_provider_serves_every_workflow_it_has_routes_for(): void
    {
        $served = (new \ReflectionClass(ContentPlanningWorkflowProvider::class))->newInstanceWithoutConstructor()->workflows();
        $routed = array_values(array_unique(array_map(static fn (string $key): string => explode('.', $key, 2)[0], array_keys(self::routes()))));
        sort($served);
        sort($routed);
        self::assertSame($routed, $served, 'the Manager API answers 404 for a workflow that is not in this list');
    }

    public function test_reads_write_nothing_and_a_post_without_effects_is_a_known_read(): void
    {
        $table = new ManagerActionEffects;
        $silent = [];
        foreach (self::routes() as $key => $write) {
            [$workflow, $action] = explode('.', $key, 2);
            $effects = $table->effects($workflow, $action);
            self::assertSame([], array_diff($effects ?? [], [...ManagerActionEffects::WRITES, 'spends_quota']), $key);
            if (! $write) {
                self::assertSame([], $effects, $key.' is a GET');
            } elseif ($effects === []) {
                $silent[] = $key;
            }
        }
        sort($silent);
        // POST only because they take lists. Adding one here means somebody checked that it writes nothing.
        self::assertSame([
            'foundation.strategy-swap-preview', 'generation.step-input', 'planning.agent-validate', 'planning.agent-validate-ideas', 'planning.execution-preview', 'planning.idea-context',
            'planning.plan-simulate', 'planning.prepare-audit', 'planning.prepare-impact', 'planning.session-handoff-preview',
        ], $silent);
    }

    public function test_what_hands_over_publishes_or_changes_settings_is_stopped_by_its_prohibition(): void
    {
        $table = new ManagerActionEffects;
        $forbids = $table->constraints();
        $stopped = static fn (string $constraint, string $key): bool => array_intersect($forbids[$constraint], (array) $table->effects(...explode('.', $key, 2))) !== [];
        foreach (['planning.session-handoff', 'planning.session-deploy', 'planning.schedule-deploy', 'planning.standalone-deploy', 'planning.execution-confirm', 'content-plans.publish', 'seo-audit.publish'] as $key) {
            self::assertTrue($stopped('no_assign', $key), $key);
            self::assertTrue($stopped('simulate_only', $key), $key);
        }
        self::assertTrue($stopped('no_publish', 'foundation.link-sync'));
        self::assertTrue($stopped('no_settings_change', 'planning.settings-save'));
        self::assertTrue($stopped('no_approve', 'planning.session-approve-plan'));
        self::assertTrue($stopped('simulate_only', 'planning.session-start'));
        self::assertFalse($stopped('simulate_only', 'planning.plan-simulate'));
        self::assertNull($table->effects('planning', 'not-an-action'));
    }
}
