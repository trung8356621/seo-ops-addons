<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Application\Publishing;

final readonly class PublishingSiteIncidentSignal
{
    public function __construct(
        public string $category,
        public string $stateStatus,
        public string $severity,
        public string $errorCode,
        public string $fingerprint,
        public string $reason,
        public int $confirmThreshold,
    ) {}
}
