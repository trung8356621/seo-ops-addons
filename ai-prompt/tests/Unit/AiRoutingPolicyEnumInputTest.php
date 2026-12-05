<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Omnichannel\Addons\AiPrompt\Support\AiRoutingPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Agent Runtime passes the AiRoutingPolicy enum itself in answer options (tier free/pro/master);
 * CanonicalAiTextExecutionService then calls tryFromMixed() on it. It must not cast the enum to string.
 */
final class AiRoutingPolicyEnumInputTest extends TestCase
{
    public function test_enum_instances_are_returned_unchanged(): void
    {
        foreach (AiRoutingPolicy::cases() as $policy) {
            self::assertSame($policy, AiRoutingPolicy::tryFromMixed($policy));
        }
    }

    public function test_string_inputs_keep_their_existing_mapping(): void
    {
        self::assertSame(AiRoutingPolicy::FreeOnly, AiRoutingPolicy::tryFromMixed('free'));
        self::assertSame(AiRoutingPolicy::QuickFree, AiRoutingPolicy::tryFromMixed('quick-free'));
        self::assertSame(AiRoutingPolicy::Normal, AiRoutingPolicy::tryFromMixed('auto'));
        self::assertNull(AiRoutingPolicy::tryFromMixed(''));
        self::assertNull(AiRoutingPolicy::tryFromMixed(null));
        self::assertNull(AiRoutingPolicy::tryFromMixed('unknown'));
    }
}
