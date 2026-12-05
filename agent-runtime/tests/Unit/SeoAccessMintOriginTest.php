<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use Omnichannel\Addons\AgentRuntime\Retrieval\SeoAccessExecutor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SeoAccessMintOriginTest extends TestCase
{
    #[Test]
    public function minted_access_urls_are_read_from_the_mint_origin(): void
    {
        // Lab behind a public tunnel: APP_URL is public, self-calls must stay on the internal base.
        self::assertSame(
            'http://web/api/v1/access/tok/',
            SeoAccessExecutor::onMintOrigin('https://lab.example/api/v1/access/tok/', 'http://web/api/v1/services/seo/access'),
        );
        // Normal deployment: same origin, unchanged.
        self::assertSame(
            'https://app.example:8443/api/v1/access/tok',
            SeoAccessExecutor::onMintOrigin('https://app.example:8443/api/v1/access/tok', 'https://app.example:8443/api/v1/services/seo/access'),
        );
        // Anything that is not an SEO Access URL is left alone (the URL policy still rejects foreign hosts).
        self::assertSame(
            'https://other.example/elsewhere',
            SeoAccessExecutor::onMintOrigin('https://other.example/elsewhere', 'http://web/api/v1/services/seo/access'),
        );
    }
}
