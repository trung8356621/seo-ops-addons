<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentGenerationInputService;
use PHPUnit\Framework\TestCase;

/**
 * External Agent must use the Generator's canonical subject builder and keyword selector (no mirror).
 */
final class ExternalAgentSharedCanonicalInputTest extends TestCase
{
    public function test_external_agent_shares_builder_and_keyword_selector(): void
    {
        $external = (string) file_get_contents(
            (string) (new \ReflectionClass(ExternalAgentGenerationInputService::class))->getFileName(),
        );
        $forArticle = substr($external, (int) strpos($external, 'public function forArticle'), 1400);
        self::assertStringContainsString('ContentProjectTaskCanonicalInputBuilder::stamp(', $forArticle);
        self::assertStringContainsString('->selectTarget(', $external);
        self::assertStringNotContainsString('preparePhraseForStorage', $external);
    }
}
