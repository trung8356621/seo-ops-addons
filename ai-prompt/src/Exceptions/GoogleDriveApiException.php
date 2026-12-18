<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Exceptions;

/**
 * Normalized Google Drive failure. Messages never contain tokens or secrets.
 */
final class GoogleDriveApiException extends \RuntimeException
{
    public const NOT_CONNECTED = 'not_connected';

    public const REAUTHORIZATION_REQUIRED = 'reauthorization_required';

    public const FORBIDDEN = 'forbidden';

    public const NOT_FOUND = 'not_found';

    public const RATE_LIMITED = 'rate_limited';

    public const SERVER_ERROR = 'server_error';

    public const INVALID_REQUEST = 'invalid_request';

    public const OUTSIDE_ROOT = 'outside_root';

    public const UNSUPPORTED_TYPE = 'unsupported_type';

    public const NETWORK = 'network';

    public function __construct(
        public readonly string $kind,
        string $message,
        public readonly int $httpStatus = 0,
        public readonly ?string $reason = null,
    ) {
        parent::__construct($message, $httpStatus);
    }

    public function isRetryable(): bool
    {
        return in_array($this->kind, [self::RATE_LIMITED, self::SERVER_ERROR, self::NETWORK], true);
    }

    public function requiresReauthorization(): bool
    {
        return in_array($this->kind, [self::REAUTHORIZATION_REQUIRED, self::NOT_CONNECTED], true);
    }

    /**
     * @return array{kind: string, message: string, http_status: int, reason: string|null, retryable: bool}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'message' => $this->getMessage(),
            'http_status' => $this->httpStatus,
            'reason' => $this->reason,
            'retryable' => $this->isRetryable(),
        ];
    }
}
