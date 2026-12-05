<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AgentRuntime\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class AgentActorAccessResolverTest extends TestCase
{
    public function test_business_access_uses_the_given_user_not_the_signed_in_one(): void
    {
        // B-35: MCP / External Agent turns have no web session; biz.* must resolve sites for the connection owner.
        $resolver = (string) file_get_contents(dirname(__DIR__, 2).'/src/Access/AgentActorAccessResolver.php');
        self::assertStringNotContainsString('SeoAccessControl::accessibleSiteIds()', $resolver);
        self::assertSame(2, substr_count($resolver, '$this->siteIdsFor($user)'), 'content manager and other roles both use the given user');
    }
}
