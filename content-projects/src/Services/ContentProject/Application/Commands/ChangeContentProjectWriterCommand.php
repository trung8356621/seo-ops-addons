<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands;

use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommand;

/**
 * Change Writer of a Content Project.
 *
 * Optional swap mode ($swapWithProjectRef set): the project receives $newWriterId (writer of the
 * swap project) and the swap project receives the project's original writer — atomically.
 * $expectedCurrentWriterId / $newWriterId are the assignments the operator confirmed; they are
 * revalidated under row locks before applying.
 */
final class ChangeContentProjectWriterCommand implements ContentProjectCommand
{
    public function __construct(
        public readonly string|int $projectRef,
        public readonly int $newWriterId,
        public readonly string|int|null $swapWithProjectRef = null,
        public readonly ?int $expectedCurrentWriterId = null,
    ) {}

    public function isSwap(): bool
    {
        return $this->swapWithProjectRef !== null;
    }

    public function name(): string
    {
        return 'content_project.change_writer';
    }
}
