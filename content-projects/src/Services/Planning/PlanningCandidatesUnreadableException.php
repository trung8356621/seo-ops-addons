<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\Planning;

/** The candidates of a website could not be read. Never the same as "there are none": no shortage follows from it. */
final class PlanningCandidatesUnreadableException extends \RuntimeException
{
    public function __construct(public readonly int $siteId, public readonly string $kind, string $site, ?\Throwable $previous = null)
    {
        parent::__construct('Chưa đọc được '.($kind === 'rewrite' ? 'bài cũ' : 'từ khóa').' của website '.$site.'.', 0, $previous);
    }
}
