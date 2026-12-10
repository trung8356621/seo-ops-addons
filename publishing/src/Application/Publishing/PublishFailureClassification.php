<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Application\Publishing;

use Carbon\CarbonInterface;

/**
 * Canonical publish failure classification result.
 *
 * transient = the cause is infrastructure that recovers by itself (worker, network, WordPress
 * 5xx/429, request body dropped before WordPress ran). Transient failures retry without an
 * attempt limit; see PublishingRetryPolicy.
 */
final class PublishFailureClassification
{
    public function __construct(
        public readonly bool $retryable,
        public readonly string $code,
        public readonly string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?CarbonInterface $retryAfter = null,
        public readonly bool $transient = false,
    ) {}
}
