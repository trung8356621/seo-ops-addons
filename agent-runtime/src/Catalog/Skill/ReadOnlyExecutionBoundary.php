<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Catalog\Skill;

use Omnichannel\Addons\AgentRuntime\Catalog\AgentCapabilityCatalog;

/**
 * Structural read-only boundary for natural-language turns.
 *
 * A question may only dispatch a handler whose capability the product catalog declares as a read capability.
 * The check does not depend on routing accuracy (a misrouted question is refused here) nor on which handlers
 * happen to be registered (a connected write handler is still refused). Undeclared capabilities fail closed.
 * Write operations are only reachable through a future approved Plan, never from this path.
 *
 * A capability outside the product catalog (registered at runtime through the core AgentCapabilityCatalog
 * extension point, e.g. by another product) passes only when that registration explicitly declares
 * access_mode "read", direct execution and no confirmation. Anything else stays undeclared.
 */
final class ReadOnlyExecutionBoundary
{
    public const ALLOWED = 'allowed';
    public const UNDECLARED = 'undeclared_capability';
    public const WRITE_ACCESS = 'write_capability';
    public const WRITE_OPERATION = 'bound_to_write_operation';
    public const WRITE_SKILL = 'bound_to_write_skill';

    public function __construct(private readonly SkillCatalog $catalog) {}

    public function productId(): string
    {
        return $this->catalog->productId();
    }

    public function allowsNaturalLanguageDispatch(string $capability): bool
    {
        return $this->decision($capability) === self::ALLOWED;
    }

    public function decision(string $capability): string
    {
        $definition = $this->catalog->capability($capability);
        if (! is_array($definition)) {
            return self::declaredReadByRegistration($capability) ? self::ALLOWED : self::UNDECLARED;
        }
        if (($definition['access_mode'] ?? null) !== 'read' || ($definition['family'] ?? null) === 'EXECUTE') {
            return self::WRITE_ACCESS;
        }
        foreach ($this->catalog->writeOperations() as $operation) {
            if (($operation['handler'] ?? null) === $capability || in_array($capability, (array) ($operation['capabilities'] ?? []), true)) {
                return self::WRITE_OPERATION;
            }
        }
        foreach ($this->catalog->skills() as $skill) {
            if (($skill['access_mode'] ?? null) === 'write' && in_array($capability, (array) ($skill['capabilities'] ?? []), true)) {
                return self::WRITE_SKILL;
            }
        }

        return self::ALLOWED;
    }

    /** Runtime registrations must opt in explicitly; static core entries and silent registrations never do. */
    private static function declaredReadByRegistration(string $capability): bool
    {
        if (! AgentCapabilityCatalog::isRuntimeRegistered($capability)) {
            return false;
        }
        $metadata = AgentCapabilityCatalog::get($capability);

        return ($metadata['access_mode'] ?? null) === 'read'
            && ($metadata['execution_mode'] ?? null) === 'direct'
            && ($metadata['requires_confirmation'] ?? true) === false;
    }
}
