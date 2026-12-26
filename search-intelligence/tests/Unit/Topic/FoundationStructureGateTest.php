<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit\Topic;

use Omnichannel\Addons\SearchFoundation\Contracts\FoundationStructureGuard;
use Omnichannel\Addons\SearchIntelligence\Enums\Topic\TopicGroupingRebuildMode;
use Omnichannel\Addons\SearchIntelligence\Jobs\RebuildTopicsFromKeywordGroupsJob;
use Omnichannel\Addons\SearchIntelligence\Support\Topic\FoundationStructureGate;
use Tests\TestCase;

final class FoundationStructureGateTest extends TestCase
{
    private function guard(bool $confirmed): object
    {
        $guard = new class($confirmed) implements FoundationStructureGuard
        {
            /** @var list<array{0: int, 1: ?int}> */
            public array $resets = [];

            public function __construct(private bool $confirmed) {}

            public function isConfirmed(int $siteId): bool
            {
                return $this->confirmed;
            }

            public function markStructureReset(int $siteId, ?int $actorId): void
            {
                $this->resets[] = [$siteId, $actorId];
            }
        };
        $this->app->instance(FoundationStructureGuard::class, $guard);

        return $guard;
    }

    public function test_confirmed_foundation_refuses_a_reset_nobody_accepted(): void
    {
        $guard = $this->guard(true);
        try {
            FoundationStructureGate::beforeFullReset(4, null);
            self::fail('a confirmed Foundation was reset silently');
        } catch (\RuntimeException $e) {
            self::assertSame(409, $e->getCode());
            self::assertStringStartsWith(FoundationStructureGate::BLOCKED, $e->getMessage());
        }
        self::assertSame([], $guard->resets);

        FoundationStructureGate::beforeFullReset(4, 9);
        self::assertSame([[4, 9]], $guard->resets, 'accepted: the confirmation is taken back by that person');
    }

    public function test_unconfirmed_foundation_resets_as_before(): void
    {
        $guard = $this->guard(false);
        FoundationStructureGate::beforeFullReset(4, null);
        self::assertSame([], $guard->resets);
    }

    public function test_the_job_carries_who_accepted_and_reads_jobs_queued_before_the_field(): void
    {
        self::assertSame(9, (new RebuildTopicsFromKeywordGroupsJob(4, TopicGroupingRebuildMode::FULL_RESET, 9))->foundationResetBy);
        $old = (new \ReflectionClass(RebuildTopicsFromKeywordGroupsJob::class))->newInstanceWithoutConstructor();
        self::assertNull($old->foundationResetBy ?? null);
    }

    public function test_the_page_checks_role_and_acceptance_on_the_server(): void
    {
        $concern = (string) file_get_contents(dirname(__DIR__, 3).'/src/Filament/Resources/KeywordResource/Pages/Concerns/ReclustersSiteTopics.php');
        self::assertStringContainsString('if (! $allowed || ! $acceptFoundationReset) {', $concern);
        self::assertStringContainsString('SeoAccessControl::canAccessManagerFeatures()', $concern);
    }
}
