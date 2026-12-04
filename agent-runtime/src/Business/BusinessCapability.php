<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business;

/**
 * Agent Workspace Wave 2: one read-only business capability backed by an existing SEO-OPS service.
 *
 * The definition only describes routing and access. The handler is a container-resolved method
 * that delegates to the canonical business service; no business logic lives here.
 */
final readonly class BusinessCapability
{
    /**
     * @param  list<string>  $catalogIds  Master Catalog / G12 IDs served by this capability.
     * @param  array{0: class-string, 1: string}  $handler
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public string $module,
        public string $pattern,
        public array $catalogIds,
        public array $handler,
        public string $minRole = 'content_manager',
    ) {}

    public function matches(string $normalizedMessage): bool
    {
        return preg_match($this->pattern, $normalizedMessage) === 1;
    }
}
