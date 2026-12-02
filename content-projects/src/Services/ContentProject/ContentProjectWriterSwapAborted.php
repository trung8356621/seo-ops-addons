<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject;

use RuntimeException;

/**
 * Internal: thrown inside the writer-swap transaction to roll back the first reassignment
 * when the second one fails. Carries the failure result back to the caller.
 */
final class ContentProjectWriterSwapAborted extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $result
     */
    public function __construct(public readonly array $result)
    {
        parent::__construct((string) ($result['code'] ?? 'writer_swap_aborted'));
    }
}
