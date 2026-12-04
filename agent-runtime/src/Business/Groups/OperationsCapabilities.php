<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Groups;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\OperationsHandler;

final class OperationsCapabilities
{
    /** @return list<BusinessCapability> */
    public static function capabilities(): array
    {
        return [
            new BusinessCapability(
                'biz.ops.data_quality',
                'Site data quality',
                'Site Health evidence: WordPress reachability, token, snapshot, heartbeat, sync, capability gaps.',
                'operations',
                '/chất lượng dữ liệu|sức khỏe (?:dữ liệu|kết nối|website)|data quality|site health/u',
                ['OS08'],
                [OperationsHandler::class, 'dataQuality'],
                'planner',
            ),
            new BusinessCapability(
                'biz.ops.wp_sync',
                'WordPress sync state',
                'Latest WordPress sync run, heartbeat and Content Project publish queue counts for one site.',
                'operations',
                '/(?:trạng thái|tình trạng) đồng bộ(?: wordpress| wp)?|đồng bộ wordpress|wordpress sync|wp sync/u',
                ['OS04'],
                [OperationsHandler::class, 'wordpressSync'],
                'planner',
            ),
        ];
    }
}
