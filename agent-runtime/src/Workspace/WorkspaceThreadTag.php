<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Workspace;

/**
 * Turns an optional `hostContext.agent` hint into thread metadata. The tag is
 * history only: it never changes routing, retrieval, scope or permissions.
 */
final class WorkspaceThreadTag
{
    /**
     * @param  array<string, mixed>  $payload  raw turn payload
     * @return array{id: string, version: int, task_id: ?string, definitions: string}|null
     */
    public static function fromPayload(array $payload, ?AgentDefinitionRegistry $registry): ?array
    {
        if ($registry === null) {
            return null;
        }
        $hint = $payload['hostContext']['agent'] ?? null;
        if (! is_array($hint)) {
            return null;
        }
        $id = is_string($hint['id'] ?? null) ? trim($hint['id']) : '';
        if ($id === '' || preg_match('/^[a-z][a-z0-9_]{2,63}$/', $id) !== 1) {
            return null;
        }
        try {
            $agent = $registry->get($id);
            $version = $registry->version();
        } catch (\Throwable) {
            return null;
        }
        if ($agent === null) {
            return null;
        }
        $taskId = is_string($hint['taskId'] ?? null) ? trim($hint['taskId']) : '';

        return [
            'id' => $agent->id,
            'version' => $agent->version,
            'task_id' => $taskId !== '' && $agent->task($taskId) !== null ? $taskId : null,
            'definitions' => $version,
        ];
    }

    /** Registry only when the Workspace feature is enabled. */
    public static function registryWhenEnabled(): ?AgentDefinitionRegistry
    {
        try {
            if (! (bool) config('agent-runtime.workspace.enabled', false)) {
                return null;
            }

            return app(AgentWorkspaceFactory::class)->registry();
        } catch (\Throwable) {
            return null;
        }
    }
}
