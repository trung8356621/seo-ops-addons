<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\AiPrompt\Models\PromptVersion;
use Omnichannel\Addons\AiPrompt\Models\SeoPrompt;

final class ScopedPromptDefinitionResolver
{
    public const SNAPSHOT_KEY = 'scoped_prompt_definitions';
    public const OUTLINE_VERSION_INPUT = 'outline_prompt_version_id';
    public const WRITING_VERSION_INPUT = 'writing_prompt_version_id';

    /** @var array<string, list<string>> */
    private const ALLOWED_HOOKS = [
        'outline' => ['article.outline.generate', 'article.outline.structure.generate'],
        'writing' => ['article.content.generate'],
    ];

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function snapshotFromInput(array $input): array
    {
        $snapshot = ['schema_version' => 1];
        foreach (['outline' => self::OUTLINE_VERSION_INPUT, 'writing' => self::WRITING_VERSION_INPUT] as $scope => $key) {
            $versionId = (int) ($input[$key] ?? 0);
            if ($versionId > 0) {
                $snapshot[$scope] = $this->snapshotVersion($versionId, $scope);
            }
        }

        return $snapshot;
    }

    /** @param array<string, mixed>|null $snapshot */
    public function promptForScope(?array $snapshot, string $scope): ?SeoPrompt
    {
        $entry = is_array($snapshot[$scope] ?? null) ? $snapshot[$scope] : null;
        if ($entry === null) {
            return null;
        }

        $versionId = (int) ($entry['prompt_version_id'] ?? 0);
        $promptId = (int) ($entry['prompt_id'] ?? 0);
        $expectedHash = strtolower(trim((string) ($entry['content_sha256'] ?? '')));
        $version = $versionId > 0 ? PromptVersion::query()->find($versionId) : null;
        if (! $version instanceof PromptVersion || (int) $version->prompt_id !== $promptId) {
            throw new \RuntimeException("Scoped {$scope} Prompt Definition is unavailable or no longer matches its snapshot.");
        }

        $this->assertHookAllowed($scope, (string) ($version->hook_key ?? ''));
        $actualHash = hash('sha256', (string) ($version->markdown_content ?? ''));
        if ($expectedHash === '' || ! hash_equals($expectedHash, $actualHash)) {
            throw new \RuntimeException("Scoped {$scope} Prompt Definition content hash mismatch.");
        }

        $prompt = $version->toCompilePrompt();
        $prompt->setAttribute('current_prompt_version_id', $versionId);
        $prompt->setAttribute('scoped_prompt_version_id', $versionId);
        $prompt->setAttribute('scoped_prompt_content_sha256', $actualHash);

        return $prompt;
    }

    /** @param array<string, mixed>|null $snapshot */
    public function writingPromptOrFallback(SeoPrompt $fallback, ?array $snapshot): SeoPrompt
    {
        return $this->promptForScope($snapshot, 'writing') ?? $fallback;
    }

    /** @return array<string, mixed> */
    private function snapshotVersion(int $versionId, string $scope): array
    {
        $version = PromptVersion::query()->find($versionId);
        if (! $version instanceof PromptVersion) {
            throw new \InvalidArgumentException("Prompt Definition version #{$versionId} does not exist.");
        }
        $hook = trim((string) ($version->hook_key ?? ''));
        $this->assertHookAllowed($scope, $hook);
        $markdown = (string) ($version->markdown_content ?? '');

        return [
            'scope' => $scope,
            'prompt_id' => (int) $version->prompt_id,
            'prompt_version_id' => (int) $version->id,
            'version_label' => trim((string) ($version->version_label ?? '')) ?: null,
            'hook_key' => $hook,
            'content_sha256' => hash('sha256', $markdown),
            'content_bytes' => strlen($markdown),
        ];
    }

    private function assertHookAllowed(string $scope, string $hook): void
    {
        if (! in_array($hook, self::ALLOWED_HOOKS[$scope] ?? [], true)) {
            throw new \InvalidArgumentException("Prompt Definition is not valid for scoped {$scope} execution ({$hook}).");
        }
    }
}
