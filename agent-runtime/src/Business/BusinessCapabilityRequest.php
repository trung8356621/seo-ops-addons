<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business;

/**
 * Validated input for a Wave 2 business capability: always one site the actor may read.
 */
final readonly class BusinessCapabilityRequest
{
    /** @param array<string, mixed> $parameters */
    public function __construct(
        public int $userId,
        public int $siteId,
        public string $role,
        public string $message,
        public array $parameters = [],
        public ?string $dataLanguage = null,
    ) {}
}
