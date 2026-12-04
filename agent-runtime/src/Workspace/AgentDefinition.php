<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Workspace;

/**
 * One Agent Workspace card. Configuration only: it names capabilities, tasks
 * and existing workflow pages, and never carries business logic.
 */
final class AgentDefinition
{
    public const TYPES = ['analysis', 'workflow', 'shortcut', 'monitoring'];

    public const POLICIES = ['read_only', 'workflow_handoff'];

    public const CONTEXTS = ['site', 'article', 'project'];

    /**
     * @param  list<string>  $catalogIds
     * @param  list<string>  $capabilities
     * @param  list<string>  $optionalCapabilities
     * @param  list<string>  $requiredContext
     * @param  list<string>  $permissions
     * @param  list<array{id: string, label: string, prompt: string}>  $tasks
     * @param  list<array{id: string, label: string, path: string, description: string}>  $workflows
     * @param  list<string>  $limitations
     */
    public function __construct(
        public readonly string $id,
        public readonly int $version,
        public readonly array $catalogIds,
        public readonly string $name,
        public readonly string $nameVi,
        public readonly string $category,
        public readonly string $icon,
        public readonly string $type,
        public readonly string $description,
        public readonly array $capabilities,
        public readonly array $optionalCapabilities,
        public readonly array $requiredContext,
        public readonly array $permissions,
        public readonly string $executionPolicy,
        public readonly string $outputContract,
        public readonly array $tasks,
        public readonly array $workflows,
        public readonly array $limitations,
    ) {}

    public function requiresSite(): bool
    {
        return in_array('site', $this->requiredContext, true);
    }

    public function usesChat(): bool
    {
        return in_array($this->type, ['analysis', 'monitoring'], true) && $this->tasks !== [];
    }

    public function task(string $taskId): ?array
    {
        foreach ($this->tasks as $task) {
            if ($task['id'] === $taskId) {
                return $task;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'catalog_ids' => $this->catalogIds,
            'name' => $this->name,
            'name_vi' => $this->nameVi,
            'category' => $this->category,
            'icon' => $this->icon,
            'type' => $this->type,
            'description' => $this->description,
            'capabilities' => $this->capabilities,
            'optional_capabilities' => $this->optionalCapabilities,
            'required_context' => $this->requiredContext,
            'permissions' => $this->permissions,
            'execution_policy' => $this->executionPolicy,
            'output_contract' => $this->outputContract,
            'tasks' => $this->tasks,
            'workflows' => $this->workflows,
            'limitations' => $this->limitations,
        ];
    }
}
