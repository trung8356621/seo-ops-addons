<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\AgentRun;

/** The Idea was taken back before this use of it could be written. */
final class IdeaTakenBack extends \InvalidArgumentException
{
    /** @param array<string, string> $ideas reference => name */
    public function __construct(public readonly array $ideas)
    {
        parent::__construct('Idea “'.implode('”, “', array_slice(array_values($ideas), 0, 3)).'” vừa được thu hồi khỏi Kho Idea. Tải lại Kho Idea rồi chọn lại.');
    }
}
