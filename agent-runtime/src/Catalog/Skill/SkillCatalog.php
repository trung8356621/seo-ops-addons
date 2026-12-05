<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Catalog\Skill;

use RuntimeException;

/**
 * Product-scoped Skill Catalog: versioned JSON registries owned by one product backend.
 *
 * Product independent: it knows nothing about any product's skills, handlers or permissions. A product ships a
 * catalog directory with manifest.json naming its registries (skills, capabilities, data types, write operations,
 * retrieval policy, routing groups); every definition carries the product_id of that manifest.
 *
 * Status and access mode describe what the Agent may do: only a read skill in an executable status whose
 * capability is connected may be answered by a read handler. Write skills never dispatch from a question; write
 * operations are contracts until a Plan workflow exists.
 */
final class SkillCatalog
{
    public const MANIFEST_SCHEMA = 'agent.skill-catalog.manifest.v1';

    public const STATUSES = ['planned', 'development', 'testing', 'active', 'disabled'];

    /** Statuses a read skill may be answered in (testing: generic capability, behaviour still being verified). */
    public const EXECUTABLE_STATUSES = ['active', 'testing'];

    /** Runtime boundary: outside QA only active skills execute; testing skills are QA-only; planned/development/disabled never. */
    public const RUNTIME_STATUSES = ['active'];

    public const QA_STATUSES = ['active', 'testing'];

    public const ACCESS_MODES = ['read', 'write'];

    /** @var array<string, array<string, mixed>> */
    private array $skills = [];

    /** @var array<string, array<string, mixed>> */
    private array $capabilities = [];

    /** @var array<string, array<string, mixed>> */
    private array $dataTypes = [];

    /** @var array<string, array<string, mixed>> */
    private array $writeOperations = [];

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, array<string, mixed>>  $documents  registry name => decoded document
     */
    private function __construct(private readonly string $directory, private readonly array $manifest, private readonly array $documents)
    {
        foreach ([['skills', 'skills'], ['capabilities', 'capabilities'], ['data_types', 'data_types'], ['write_operations', 'operations']] as [$doc, $list]) {
            $target = match ($doc) {
                'skills' => 'skills',
                'capabilities' => 'capabilities',
                'data_types' => 'dataTypes',
                default => 'writeOperations',
            };
            foreach ((array) ($documents[$doc][$list] ?? []) as $entry) {
                if (is_array($entry) && is_string($entry['id'] ?? null)) {
                    // Duplicates are reported by the validator; the first definition wins here.
                    $this->{$target}[$entry['id']] ??= $entry;
                }
            }
        }
    }

    public static function load(string $directory): self
    {
        $manifest = self::read($directory.'/manifest.json');
        if (($manifest['schema'] ?? null) !== self::MANIFEST_SCHEMA || ! is_string($manifest['product_id'] ?? null) || ! is_array($manifest['files'] ?? null)) {
            throw new RuntimeException('Skill catalog manifest is missing or invalid.');
        }
        $documents = [];
        foreach ($manifest['files'] as $name => $file) {
            $documents[(string) $name] = self::read($directory.'/'.(string) $file);
        }

        return new self($directory, $manifest, $documents);
    }

    public function productId(): string
    {
        return (string) $this->manifest['product_id'];
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->manifest;
    }

    /** @return array<string, mixed> */
    public function document(string $name): array
    {
        return (array) ($this->documents[$name] ?? []);
    }

    /** @return array<string, array<string, mixed>> */
    public function skills(): array
    {
        return $this->skills;
    }

    /** @return array<string, mixed>|null */
    public function skill(string $id): ?array
    {
        return $this->skills[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function capabilities(): array
    {
        return $this->capabilities;
    }

    /** @return array<string, mixed>|null */
    public function capability(string $id): ?array
    {
        return $this->capabilities[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function dataTypes(): array
    {
        return $this->dataTypes;
    }

    /** @return array<string, mixed>|null */
    public function dataType(string $id): ?array
    {
        return $this->dataTypes[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function writeOperations(): array
    {
        return $this->writeOperations;
    }

    /** Skill ids (product-local) whose definition names this capability. */
    public function skillIdsForCapability(string $capability): array
    {
        $ids = [];
        foreach ($this->skills as $id => $skill) {
            if (in_array($capability, (array) ($skill['capabilities'] ?? []), true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** A read skill may be answered by its read handler: executable status, read access, at least one capability. */
    public function isExecutableRead(string $id): bool
    {
        $skill = $this->skill($id);

        return $skill !== null && ($skill['access_mode'] ?? null) === 'read'
            && in_array($skill['status'] ?? null, self::EXECUTABLE_STATUSES, true) && (array) ($skill['capabilities'] ?? []) !== [];
    }

    /** Executable in this runtime mode: active always; testing only when the runtime runs in QA mode. */
    public function isRuntimeExecutable(string $id, bool $qaMode = false): bool
    {
        return $this->isExecutableRead($id)
            && in_array($this->skill($id)['status'] ?? null, $qaMode ? self::QA_STATUSES : self::RUNTIME_STATUSES, true);
    }

    /** @return array<string, mixed> */
    private static function read(string $path): array
    {
        $raw = @file_get_contents($path);
        $document = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($document)) {
            throw new RuntimeException('Skill catalog file is missing or invalid: '.basename($path));
        }

        return $document;
    }
}
