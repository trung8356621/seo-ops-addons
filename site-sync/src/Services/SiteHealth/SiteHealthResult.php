<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SiteSync\Services\SiteHealth;

final readonly class SiteHealthResult
{
    /** @param array<string, array{status: string, detail?: string}> $stages */
    public function __construct(
        public bool $healthy,
        public string $status,
        public string $severity,
        public ?string $errorCode,
        public string $reason,
        public array $stages,
        public ?string $technicalError = null,
        public string $source = 'hosting_probe',
        public ?string $fingerprint = null,
        public ?string $incidentCategory = null,
        public ?int $confirmThreshold = null,
        public ?int $distinctAffectedCount = null,
    ) {}

    /** @param array<string, array{status: string, detail?: string}> $stages */
    public static function ok(
        array $stages,
        string $source = 'hosting_probe',
        ?string $fingerprint = null,
        ?string $incidentCategory = null,
    ): self {
        return new self(true, 'healthy', 'info', null, 'OK', $stages, null, $source, $fingerprint, $incidentCategory);
    }

    /** @param array<string, array{status: string, detail?: string}> $stages */
    public static function failed(
        string $status,
        string $severity,
        string $code,
        string $reason,
        array $stages,
        ?string $technical = null,
        string $source = 'hosting_probe',
        ?string $fingerprint = null,
        ?string $incidentCategory = null,
        ?int $confirmThreshold = null,
        ?int $distinctAffectedCount = null,
    ): self {
        return new self(
            false,
            $status,
            $severity,
            $code,
            $reason,
            $stages,
            SiteHealthSanitizer::clean($technical),
            $source,
            $fingerprint,
            $incidentCategory,
            $confirmThreshold,
            $distinctAffectedCount,
        );
    }
}
