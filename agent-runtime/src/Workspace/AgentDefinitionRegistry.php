<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Workspace;

use JsonException;
use RuntimeException;

/**
 * Loads and validates the version-controlled Agent Workspace definitions.
 * The JSON names existing capabilities and pages; it never names classes.
 */
final class AgentDefinitionRegistry
{
    public const SCHEMA = 'seo-ops.agent-workspace.definitions.v1';

    /** @var array<string, AgentDefinition>|null */
    private ?array $agents = null;

    /** @var list<array{id: string, label: string}> */
    private array $categories = [];

    private string $version = '';

    /** @var callable(string): bool */
    private $capabilityKnown;

    /** @param callable(string): bool|null $capabilityKnown */
    public function __construct(private readonly ?string $path = null, ?callable $capabilityKnown = null)
    {
        $this->capabilityKnown = $capabilityKnown ?? static fn (string $key): bool => true;
    }

    public static function defaultPath(): string
    {
        return dirname(__DIR__, 2).'/resources/agent/workspace/agents.json';
    }

    /** @return array<string, AgentDefinition> */
    public function all(): array
    {
        $this->load();

        return $this->agents;
    }

    public function get(string $id): ?AgentDefinition
    {
        return $this->all()[$id] ?? null;
    }

    /** @return list<array{id: string, label: string}> */
    public function categories(): array
    {
        $this->load();

        return $this->categories;
    }

    public function version(): string
    {
        $this->load();

        return $this->version;
    }

    private function load(): void
    {
        if ($this->agents !== null) {
            return;
        }
        $path = $this->path ?? self::defaultPath();
        $raw = is_file($path) ? file_get_contents($path) : false;
        if (! is_string($raw)) {
            throw new RuntimeException('Agent Workspace definitions file is missing.');
        }
        try {
            $document = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Agent Workspace definitions are not valid JSON: '.$e->getMessage(), 0, $e);
        }
        if (! is_array($document) || ($document['schema'] ?? null) !== self::SCHEMA) {
            throw new RuntimeException('Agent Workspace definitions schema mismatch.');
        }
        $this->version = $this->string($document, 'version', 'document');

        $categoryIds = [];
        foreach ((array) ($document['categories'] ?? []) as $category) {
            $id = is_array($category) ? $this->string($category, 'id', 'category') : '';
            if (isset($categoryIds[$id])) {
                throw new RuntimeException("Duplicate Agent Workspace category [{$id}].");
            }
            $categoryIds[$id] = true;
            $this->categories[] = ['id' => $id, 'label' => $this->string($category, 'label', "category {$id}")];
        }

        $agents = [];
        foreach ((array) ($document['agents'] ?? []) as $row) {
            if (! is_array($row)) {
                throw new RuntimeException('Agent Workspace definition must be an object.');
            }
            $agent = $this->definition($row, $categoryIds);
            if (isset($agents[$agent->id])) {
                throw new RuntimeException("Duplicate Agent Workspace id [{$agent->id}].");
            }
            $agents[$agent->id] = $agent;
        }
        $this->agents = $agents;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, true>  $categories
     */
    private function definition(array $row, array $categories): AgentDefinition
    {
        $id = $this->string($row, 'id', 'agent');
        if (preg_match('/^[a-z][a-z0-9_]{2,63}$/', $id) !== 1) {
            throw new RuntimeException("Invalid Agent Workspace id [{$id}].");
        }
        $where = "agent {$id}";
        $category = $this->string($row, 'category', $where);
        if (! isset($categories[$category])) {
            throw new RuntimeException("Agent [{$id}] uses unknown category [{$category}].");
        }
        $type = $this->string($row, 'type', $where);
        if (! in_array($type, AgentDefinition::TYPES, true)) {
            throw new RuntimeException("Agent [{$id}] has invalid type [{$type}].");
        }
        $policy = $this->string($row, 'execution_policy', $where);
        if (! in_array($policy, AgentDefinition::POLICIES, true)) {
            throw new RuntimeException("Agent [{$id}] has invalid execution policy [{$policy}].");
        }
        $version = $row['version'] ?? null;
        if (! is_int($version) || $version < 1) {
            throw new RuntimeException("Agent [{$id}] needs an integer version >= 1.");
        }
        $catalogIds = $this->strings($row, 'catalog_ids', $where);
        foreach ($catalogIds as $catalogId) {
            if (preg_match('/^(ST|RS|KW|CP|CW|OP|IL|TE|PF|OF|AI|SP|PM|OS)\d{2}$/', $catalogId) !== 1) {
                throw new RuntimeException("Agent [{$id}] references invalid catalog id [{$catalogId}].");
            }
        }
        if ($catalogIds === []) {
            throw new RuntimeException("Agent [{$id}] must map at least one catalog id.");
        }
        $capabilities = $this->strings($row, 'capabilities', $where);
        $optional = $this->strings($row, 'optional_capabilities', $where);
        foreach ([...$capabilities, ...$optional] as $key) {
            if (! ($this->capabilityKnown)($key)) {
                throw new RuntimeException("Agent [{$id}] references unknown capability [{$key}].");
            }
        }
        $context = $this->strings($row, 'required_context', $where);
        foreach ($context as $item) {
            if (! in_array($item, AgentDefinition::CONTEXTS, true)) {
                throw new RuntimeException("Agent [{$id}] has invalid required context [{$item}].");
            }
        }
        $permissions = $this->strings($row, 'permissions', $where);
        foreach ($permissions as $permission) {
            if (! in_array($permission, AgentAvailabilityResolver::PERMISSIONS, true)) {
                throw new RuntimeException("Agent [{$id}] has unknown permission [{$permission}].");
            }
        }

        $tasks = [];
        foreach ((array) ($row['tasks'] ?? []) as $task) {
            $taskId = is_array($task) ? $this->string($task, 'id', "{$where} task") : '';
            $tasks[] = [
                'id' => $taskId,
                'label' => $this->string($task, 'label', "{$where} task {$taskId}"),
                'prompt' => $this->string($task, 'prompt', "{$where} task {$taskId}"),
            ];
        }
        $workflows = [];
        foreach ((array) ($row['workflows'] ?? []) as $workflow) {
            $workflowId = is_array($workflow) ? $this->string($workflow, 'id', "{$where} workflow") : '';
            $path = $this->string($workflow, 'path', "{$where} workflow {$workflowId}");
            if (preg_match('#^/seo(/[A-Za-z0-9_\-./]*)?(\?[A-Za-z0-9_=&\-]*)?$#', $path) !== 1) {
                throw new RuntimeException("Agent [{$id}] workflow [{$workflowId}] must link to an internal /seo page.");
            }
            $workflows[] = [
                'id' => $workflowId,
                'label' => $this->string($workflow, 'label', "{$where} workflow {$workflowId}"),
                'path' => $path,
                'description' => (string) ($workflow['description'] ?? ''),
            ];
        }
        if (in_array($type, ['analysis', 'monitoring'], true) && $tasks === []) {
            throw new RuntimeException("Agent [{$id}] of type [{$type}] needs at least one task.");
        }
        if (in_array($type, ['workflow', 'shortcut'], true) && $workflows === []) {
            throw new RuntimeException("Agent [{$id}] of type [{$type}] needs at least one workflow link.");
        }
        if ($type === 'analysis' && $policy !== 'read_only') {
            throw new RuntimeException("Analysis agent [{$id}] must be read_only.");
        }

        return new AgentDefinition(
            id: $id,
            version: $version,
            catalogIds: $catalogIds,
            name: $this->string($row, 'name', $where),
            nameVi: $this->string($row, 'name_vi', $where),
            category: $category,
            icon: $this->string($row, 'icon', $where),
            type: $type,
            description: $this->string($row, 'description', $where),
            capabilities: $capabilities,
            optionalCapabilities: $optional,
            requiredContext: $context,
            permissions: $permissions,
            executionPolicy: $policy,
            outputContract: $this->string($row, 'output_contract', $where),
            tasks: $tasks,
            workflows: $workflows,
            limitations: $this->strings($row, 'limitations', $where),
        );
    }

    /** @param array<string, mixed> $row */
    private function string(mixed $row, string $key, string $where): string
    {
        $value = is_array($row) ? ($row[$key] ?? null) : null;
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException("Agent Workspace {$where} is missing [{$key}].");
        }

        return trim($value);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function strings(array $row, string $key, string $where): array
    {
        $value = $row[$key] ?? [];
        if (! is_array($value)) {
            throw new RuntimeException("Agent Workspace {$where} field [{$key}] must be a list.");
        }
        $out = [];
        foreach ($value as $item) {
            if (! is_string($item) || trim($item) === '') {
                throw new RuntimeException("Agent Workspace {$where} field [{$key}] must contain strings.");
            }
            $out[] = trim($item);
        }

        return array_values(array_unique($out));
    }
}
