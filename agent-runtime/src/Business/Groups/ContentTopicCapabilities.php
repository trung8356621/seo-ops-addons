<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Groups;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\ContentTopicHandler;

final class ContentTopicCapabilities
{
    /** @return list<BusinessCapability> */
    public static function capabilities(): array
    {
        return [
            new BusinessCapability(
                'biz.topic.gaps',
                'Topics without articles',
                'Topical Map Topics that no article covers yet, most keywords first.',
                'topics',
                '/topic (?:nào )?chưa có bài|chủ đề (?:nào )?chưa có bài/u',
                ['CP02'],
                [ContentTopicHandler::class, 'topicGaps'],
            ),
            new BusinessCapability(
                'biz.topic.map',
                'Topical Map overview',
                'Topical Map: Topics with keyword and article counts, coverage, status, tags.',
                'topics',
                '/topical map|bản đồ (?:chủ đề|topic)/u',
                ['CP02'],
                [ContentTopicHandler::class, 'topicalMap'],
            ),
        ];
    }
}
