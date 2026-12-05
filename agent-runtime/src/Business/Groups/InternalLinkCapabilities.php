<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Groups;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\InternalLinkHandler;

final class InternalLinkCapabilities
{
    /** @return list<BusinessCapability> */
    public static function capabilities(): array
    {
        return [
            new BusinessCapability(
                'biz.link.orphans',
                'Orphan pages',
                'Eligible articles with no inbound internal link, only when the link map exists.',
                'internal_links',
                '/trang mồ côi|bài (?:viết )?mồ côi|orphan (?:page|article)s?|bài (?:nào )?chưa có (?:internal link|link nội bộ) (?:nào )?trỏ (?:tới|đến)/u',
                ['IL03'],
                [InternalLinkHandler::class, 'orphanPages'],
            ),
            new BusinessCapability(
                'biz.link.broken',
                'Broken link candidates',
                'Latest Link Health run: status, finish time, broken link candidates.',
                'internal_links',
                '/link (?:bị )?hỏng|liên kết (?:bị )?hỏng|broken links?|link health/u',
                ['IL10'],
                [InternalLinkHandler::class, 'brokenLinks'],
            ),
        ];
    }
}
