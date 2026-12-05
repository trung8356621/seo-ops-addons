<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Groups;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\OnPageHandler;

final class OnPageCapabilities
{
    /** @return list<BusinessCapability> */
    public static function capabilities(): array
    {
        return [
            new BusinessCapability(
                'biz.onpage.high_score',
                'High-score articles',
                'Highest stored SEO scores in the SEO Audit eligible universe.',
                'articles',
                '/bài (?:viết )?(?:nào )?(?:có )?(?:điểm )?seo (?:score )?cao nhất|bài (?:viết )?điểm (?:seo )?cao nhất|seo score cao nhất|high[- ]score (?:article|asset)s?/u',
                ['OP05'],
                [OnPageHandler::class, 'highScoreAssets'],
            ),
            new BusinessCapability(
                'biz.onpage.metadata',
                'Metadata audit',
                'Open SEO findings for missing SEO title, missing meta description, unexpected noindex.',
                'articles',
                '/thiếu (?:seo title|meta description|meta|tiêu đề seo)|kiểm tra (?:meta|metadata)|metadata audit/u',
                ['OP07'],
                [OnPageHandler::class, 'metadataAudit'],
            ),
        ];
    }
}
