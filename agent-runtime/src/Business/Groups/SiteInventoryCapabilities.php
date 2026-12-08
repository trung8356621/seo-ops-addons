<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Business\Groups;

use Omnichannel\Addons\AgentRuntime\Business\BusinessCapability;
use Omnichannel\Addons\AgentRuntime\Business\Handlers\SiteInventoryHandler;

/**
 * Multi-domain totals ("bao nhiêu bài viết, bao nhiêu từ khóa và bao nhiêu chủ đề?"). A count question that names
 * at least two inventory domains is answered from backend aggregates in one typed answer — never as a list of one
 * domain with pagination warnings. Single-domain questions keep their existing routes.
 */
final class SiteInventoryCapabilities
{
    private const COUNT = '(?=.*(?:bao nhiêu|tổng số|số lượng|tổng cộng|how many|how much|total number|count of))';
    private const ARTICLES = '(?=.*(?:bài viết|bài đăng|\bbài\b|\barticles?\b|\bposts?\b))';
    private const KEYWORDS = '(?=.*(?:từ khóa|từ khoá|keywords?))';
    private const TOPICS = '(?=.*(?:chủ đề|topics?))';

    /** @return list<BusinessCapability> */
    public static function capabilities(): array
    {
        return [
            new BusinessCapability(
                'biz.site.counts',
                'Site inventory totals',
                'Totals for several inventory domains of one site at once: website articles (with status breakdown), keywords and topics.',
                'operations',
                '/^'.self::COUNT.'(?:'.self::ARTICLES.self::KEYWORDS.'|'.self::ARTICLES.self::TOPICS.'|'.self::KEYWORDS.self::TOPICS.')/us',
                ['ST02'],
                [SiteInventoryHandler::class, 'counts'],
                'content_manager',
            ),
        ];
    }
}
