<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Access\AgentWorkHistoryService;
use Omnichannel\Addons\AgentRuntime\Access\AgentWorkStatsService;
use Omnichannel\Addons\AgentRuntime\Business\BusinessCapabilityRegistry;
use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;
use Omnichannel\Addons\AgentRuntime\Integration\SeoOpsAgentIntegration;
use Omnichannel\Addons\AgentRuntime\Routing\LocalAgentToolRouter;
use Omnichannel\Addons\AgentRuntime\Welcome\AgentWelcomeQuestions;
use Omnichannel\Addons\AgentRuntime\Workspace\AgentAvailabilityResolver;
use Omnichannel\Addons\AgentRuntime\Workspace\AgentDefinitionRegistry;
use Omnichannel\Addons\AgentRuntime\Workspace\AgentWorkspacePresenter;
use Omnichannel\Addons\AgentRuntime\Workspace\WorkspaceThreadTag;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

final class AgentWorkspaceRegistryTest extends TestCase
{
    private const CATALOG_PREFIX_COUNTS = [
        'ST' => 10, 'RS' => 10, 'KW' => 14, 'CP' => 12, 'CW' => 17, 'OP' => 14, 'IL' => 12,
        'TE' => 20, 'PF' => 14, 'OF' => 12, 'AI' => 12, 'SP' => 18, 'PM' => 18, 'OS' => 20,
    ];

    protected function setUp(): void
    {
        AgentWorkStatsService::registerCapability();
        AgentWorkHistoryService::registerCapability();
        SeoOpsAgentIntegration::registerCapabilities();
        BusinessCapabilityRegistry::registerCatalog();
    }

    private function registry(): AgentDefinitionRegistry
    {
        return new AgentDefinitionRegistry(null, static fn (string $key): bool => AgentCapabilityCatalog::known($key));
    }

    #[Test]
    public function shipped_definitions_are_valid_unique_and_reference_known_capabilities(): void
    {
        $registry = $this->registry();
        $agents = $registry->all();

        self::assertNotEmpty($agents);
        self::assertSame('1.0.0', $registry->version());
        $catalogIds = [];
        foreach ($agents as $id => $agent) {
            self::assertSame($id, $agent->id);
            foreach ([...$agent->capabilities, ...$agent->optionalCapabilities] as $key) {
                self::assertTrue(AgentCapabilityCatalog::known($key), "{$id} → {$key}");
            }
            foreach ($agent->catalogIds as $catalogId) {
                self::assertArrayNotHasKey($catalogId, $catalogIds, "Catalog id {$catalogId} is mapped to two cards.");
                $catalogIds[$catalogId] = $id;
                $prefix = substr($catalogId, 0, 2);
                self::assertLessThanOrEqual(self::CATALOG_PREFIX_COUNTS[$prefix], (int) substr($catalogId, 2));
            }
        }
    }

    #[Test]
    public function required_capabilities_of_shipped_agents_are_available_today(): void
    {
        foreach ($this->registry()->all() as $agent) {
            foreach ($agent->capabilities as $key) {
                self::assertTrue(AgentCapabilityCatalog::isAvailable($key), "{$agent->id} requires unavailable {$key}");
            }
        }
    }

    #[Test]
    public function every_analysis_task_is_a_prompt_the_existing_router_already_knows(): void
    {
        $known = $this->knownRoutablePrompts();
        $router = (new ReflectionClass(LocalAgentToolRouter::class))->newInstanceWithoutConstructor();
        $deterministic = static function (string $prompt) use ($router): ?string {
            foreach (['workStatsRoute', 'workHistoryRoute', 'businessCapabilityRoute'] as $method) {
                $reflection = new \ReflectionMethod(LocalAgentToolRouter::class, $method);
                $route = $reflection->invoke($router, $prompt);
                if ($route !== null) {
                    return (string) $route->capability;
                }
            }

            return null;
        };

        foreach ($this->registry()->all() as $agent) {
            foreach ($agent->tasks as $task) {
                $prompt = $task['prompt'];
                self::assertTrue(
                    isset($known[$prompt]) || $deterministic($prompt) !== null,
                    "Task {$agent->id}.{$task['id']} is not a routing example, welcome question or deterministic route: {$prompt}",
                );
            }
        }
    }

    #[Test]
    public function work_stats_tasks_hit_the_deterministic_route_and_inventory_tasks_do_not(): void
    {
        $router = (new ReflectionClass(LocalAgentToolRouter::class))->newInstanceWithoutConstructor();
        $stats = new \ReflectionMethod(LocalAgentToolRouter::class, 'workStatsRoute');
        $history = new \ReflectionMethod(LocalAgentToolRouter::class, 'workHistoryRoute');
        $agent = $this->registry()->get('content_production_manager');
        self::assertNotNull($agent);

        self::assertNotNull($stats->invoke($router, $agent->task('my_month')['prompt']));
        self::assertNotNull($stats->invoke($router, $agent->task('remaining')['prompt']));
        self::assertNotNull($history->invoke($router, $agent->task('history')['prompt']));
        self::assertNull($stats->invoke($router, $agent->task('open_projects')['prompt']));
        self::assertNull($history->invoke($router, $agent->task('open_projects')['prompt']));
    }

    #[Test]
    public function analysis_agents_are_read_only_and_workflow_links_stay_inside_seo_panel(): void
    {
        foreach ($this->registry()->all() as $agent) {
            if ($agent->type === 'analysis') {
                self::assertSame('read_only', $agent->executionPolicy, $agent->id);
                self::assertNotEmpty($agent->tasks, $agent->id);
            }
            if (in_array($agent->type, ['workflow', 'shortcut'], true)) {
                self::assertSame('workflow_handoff', $agent->executionPolicy, $agent->id);
                self::assertSame([], $agent->tasks, $agent->id);
            }
            foreach ($agent->workflows as $workflow) {
                self::assertStringStartsWith('/seo', $workflow['path']);
                self::assertStringNotContainsString('//', $workflow['path']);
            }
        }
    }

    #[Test]
    public function registry_rejects_duplicates_unknown_capabilities_and_external_links(): void
    {
        $base = json_decode((string) file_get_contents(AgentDefinitionRegistry::defaultPath()), true);
        $first = $base['agents'][0];

        $cases = [
            'duplicate' => fn (array $doc): array => [...$doc, 'agents' => [$first, $first]],
            'capability' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'capabilities' => ['nope.capability']]]],
            'category' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'category' => 'unknown']]],
            'external' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'type' => 'shortcut', 'execution_policy' => 'workflow_handoff', 'tasks' => [], 'workflows' => [['id' => 'x', 'label' => 'X', 'path' => 'https://evil.example/seo']]]]],
            'analysis_write' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'execution_policy' => 'workflow_handoff']]],
            'catalog' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'catalog_ids' => ['ZZ01']]]],
            'permission' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'permissions' => ['root']]]],
            'empty_tasks' => fn (array $doc): array => [...$doc, 'agents' => [[...$first, 'tasks' => []]]],
        ];
        foreach ($cases as $name => $mutate) {
            $path = tempnam(sys_get_temp_dir(), 'aw');
            file_put_contents($path, json_encode($mutate($base), JSON_UNESCAPED_UNICODE));
            try {
                (new AgentDefinitionRegistry($path, static fn (string $key): bool => AgentCapabilityCatalog::known($key)))->all();
                self::fail("Case {$name} should be rejected.");
            } catch (RuntimeException) {
                self::assertTrue(true);
            } finally {
                @unlink($path);
            }
        }
    }

    #[Test]
    public function availability_checks_permission_then_dependency_then_site(): void
    {
        $agent = $this->registry()->get('seo_assistant');
        self::assertNotNull($agent);

        $denied = new AgentAvailabilityResolver(static fn (): bool => false, static fn (): bool => true);
        self::assertSame('unauthorized', $denied->resolve($agent, 7)['state']);

        $missing = new AgentAvailabilityResolver(static fn (): bool => true, static fn (): bool => false);
        $result = $missing->resolve($agent, 7);
        self::assertSame('dependency_missing', $result['state']);
        self::assertSame(['articles.inventory'], $result['missing']);

        $ok = new AgentAvailabilityResolver(static fn (): bool => true, static fn (): bool => true);
        self::assertSame('needs_site', $ok->resolve($agent, null)['state']);
        self::assertSame('available', $ok->resolve($agent, 7)['state']);

        $shortcut = $this->registry()->get('operations_monitor');
        self::assertSame('available', $ok->resolve($shortcut, null)['state']);
    }

    #[Test]
    public function presenter_payload_is_static_and_filters_unknown_current_site(): void
    {
        $presenter = new AgentWorkspacePresenter(
            $this->registry(),
            new AgentAvailabilityResolver(static fn (string $p): bool => $p !== 'manager', static fn (): bool => true),
        );
        $payload = $presenter->payload([['id' => 3, 'domain' => 'a.test'], ['id' => 5, 'domain' => 'b.test']], 99, false, ['total' => 203]);

        self::assertNull($payload['current_site_id']);
        self::assertNull($payload['internal_backlog']);
        self::assertCount(2, $payload['sites']);
        $byId = array_column($payload['agents'], null, 'id');
        self::assertSame('unauthorized', $byId['ai_usage_analyst']['availability']['state']);
        self::assertSame('needs_site', $byId['seo_assistant']['availability']['state']);
        self::assertSame(3, $presenter->payload([['id' => 3, 'domain' => 'a.test']], 3, true, ['total' => 203])['current_site_id']);
    }

    #[Test]
    public function thread_tag_only_accepts_registered_agents_and_known_tasks(): void
    {
        $registry = $this->registry();
        $tag = WorkspaceThreadTag::fromPayload(['hostContext' => ['agent' => ['id' => 'seo_audit_analyst', 'taskId' => 'low_score']]], $registry);
        self::assertSame(['id' => 'seo_audit_analyst', 'version' => 1, 'task_id' => 'low_score', 'definitions' => '1.0.0'], $tag);

        self::assertNull(WorkspaceThreadTag::fromPayload(['hostContext' => ['agent' => ['id' => 'ghost_agent']]], $registry));
        self::assertNull(WorkspaceThreadTag::fromPayload(['hostContext' => ['agent' => ['id' => 'DROP TABLE']]], $registry));
        self::assertNull(WorkspaceThreadTag::fromPayload(['hostContext' => []], $registry));
        self::assertNull(WorkspaceThreadTag::fromPayload(['hostContext' => ['agent' => ['id' => 'seo_assistant']]], null));
        self::assertNull(WorkspaceThreadTag::fromPayload(['hostContext' => ['agent' => ['id' => 'seo_assistant', 'taskId' => 'made_up']]], $registry)['task_id']);
    }

    /** @return array<string, true> */
    private function knownRoutablePrompts(): array
    {
        $known = [];
        $routing = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/agent/seo-ops/routing.json'), true);
        foreach ((array) ($routing['modules'] ?? []) as $modules) {
            foreach ((array) $modules as $module) {
                foreach ((array) ($module['examples'] ?? []) as $example) {
                    $known[(string) $example] = true;
                }
            }
        }
        foreach ((array) ($routing['global'] ?? []) as $module) {
            foreach ((array) ($module['examples'] ?? []) as $example) {
                $known[(string) $example] = true;
            }
        }
        foreach (AgentWelcomeQuestions::modules() as $module) {
            foreach ($module['questions'] as $question) {
                $known[$question['text']] = true;
            }
        }

        return $known;
    }
}
