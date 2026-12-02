<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use InvalidArgumentException;
use Omnichannel\Addons\AiPrompt\Support\MetaDescriptionOwnership;
use Omnichannel\Addons\ContentProjects\Services\ExternalAgent\ExternalAgentSpecializedFeatureService as S;
use PHPUnit\Framework\TestCase;

/**
 * External Agent side of the specialized Meta ownership: descriptor → publish variables (also for a
 * recovered partial write, which reuses the stored descriptor), protected decision → no inference,
 * no "applied" status.
 */
final class ExternalAgentSpecializedMetaOwnershipTest extends TestCase
{
    public function test_required_meta_transfers_ownership_to_specialized_step(): void
    {
        $vars = S::withMetaOwnership(['title' => 'T'], self::descriptor(true, S::DECISION_GENERATE));

        self::assertTrue(MetaDescriptionOwnership::ownedBySpecialized($vars));
        self::assertSame('T', $vars['title']);
    }

    public function test_protected_or_not_requested_meta_keeps_writing_behaviour(): void
    {
        foreach ([[false, S::DECISION_PROTECTED_EXISTING], [false, S::DECISION_NOT_REQUESTED], [false, S::DECISION_PROMPT_NOT_BOUND]] as [$required, $decision]) {
            $vars = S::withMetaOwnership([MetaDescriptionOwnership::VAR_OWNER => MetaDescriptionOwnership::OWNER_SPECIALIZED], self::descriptor($required, $decision));
            self::assertFalse(MetaDescriptionOwnership::ownedBySpecialized($vars), $decision);
        }
        self::assertFalse(MetaDescriptionOwnership::ownedBySpecialized(S::withMetaOwnership([], [])));
    }

    public function test_recovered_write_uses_stored_descriptor_even_after_meta_was_written(): void
    {
        // Stored with the body before the specialized step ran: still "generate" on recovery.
        $stored = self::descriptor(true, S::DECISION_GENERATE);
        $stored = json_decode((string) json_encode($stored), true);

        self::assertTrue(MetaDescriptionOwnership::ownedBySpecialized(S::withMetaOwnership([], $stored)));
    }

    public function test_protected_meta_is_not_required_and_reports_protected_not_applied(): void
    {
        $service = (new \ReflectionClass(S::class))->newInstanceWithoutConstructor();
        $descriptor = self::descriptor(false, S::DECISION_PROTECTED_EXISTING);

        $plan = $service->validatePayload(null, $descriptor);
        self::assertFalse($plan[S::META_DESCRIPTION]['executed']);
        self::assertSame('protected', $plan[S::META_DESCRIPTION]['outcome']);
        self::assertTrue($service->isNoop($plan[S::META_DESCRIPTION]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SPECIALIZED_FEATURE_NOT_REQUESTED');
        $service->validatePayload([S::META_DESCRIPTION => ['status' => 'completed', 'output' => 'Meta mới']], $descriptor);
    }

    /** @return array<string, mixed> */
    private static function descriptor(bool $metaRequired, string $metaDecision): array
    {
        $off = ['required' => false, 'decision' => S::DECISION_NOT_REQUESTED, 'hook_key' => '', 'prompt_id' => null, 'prompt_content_sha256' => null, 'reason' => null];

        return [
            'source' => 'workflow_graph',
            'features' => [
                S::FEATURED_SNIPPET => $off,
                S::FAQ => $off,
                S::META_DESCRIPTION => ['required' => $metaRequired, 'decision' => $metaDecision, 'hook_key' => S::HOOKS[S::META_DESCRIPTION], 'prompt_id' => $metaRequired ? 13 : null, 'prompt_content_sha256' => null, 'reason' => null],
            ],
            'any_required' => $metaRequired,
            'fingerprint' => 'x',
        ];
    }
}
