<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Commands;

use Omnichannel\Addons\ContentProjects\Services\ContentProject\Application\Contracts\ContentProjectCommand;

/** Change the label monthly / standalone of a Content Project. Tasks, articles, writer and month stay as they are. */
final class ChangeContentProjectTypeCommand implements ContentProjectCommand
{
    public function __construct(
        public readonly string|int $projectRef,
        public readonly string $projectType,
    ) {}

    public function name(): string
    {
        return 'content_project.change_type';
    }
}
