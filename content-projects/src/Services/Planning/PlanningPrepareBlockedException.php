<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/**
 * Planning refused because Prepare is not complete (code planning_prepare_required) or because the session itself
 * was created without passing the Prepare gate (code planning_session_ineligible). Carries the readiness read model
 * so the Desktop can show exactly what is missing.
 */
final class PlanningPrepareBlockedException extends \RuntimeException
{
    /** @param array<string, mixed> $readiness */
    public function __construct(
        string $message,
        private readonly array $readiness = [],
        private readonly string $errorCode = 'planning_prepare_required',
    ) {
        parent::__construct($message, 423);
    }

    /** @return array<string, mixed> */
    public function readiness(): array
    {
        return $this->readiness;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
