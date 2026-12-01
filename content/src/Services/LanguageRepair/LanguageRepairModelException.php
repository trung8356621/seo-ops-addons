<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Services\LanguageRepair;

use RuntimeException;

final class LanguageRepairModelException extends RuntimeException
{
    public function __construct(
        public readonly string $failureCode,
        public readonly ?int $promptResultId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($failureCode, 0, $previous);
    }
}
