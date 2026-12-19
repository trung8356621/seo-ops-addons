<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

/** Client-facing error of the API Capability / Evidence layer: {code, message, http status, details}. */
final class ApiEvidenceException extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(private readonly string $errorCode, string $message, private readonly int $httpStatus = 422, private readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return $this->details;
    }
}
