<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards the test harness: every class this change adds or modifies must load from the same addons checkout as
 * this test file (a worktree, or the main checkout). A shared Composer classmap that still points at another
 * checkout would otherwise test stale code while reporting green.
 */
final class ApiEvidenceClassResolutionTest extends TestCase
{
    /** @return list<class-string> */
    public static function classes(): array
    {
        return [
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityCatalog::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityStore::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiCapabilityTagPresenter::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceException::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceRedactor::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceService::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiEvidenceStore::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\ApiQuotaLedger::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\SerpApiTrendsNormalizer::class,
            \Omnichannel\Addons\SearchIntelligence\ApiEvidence\SerpEvidenceNormalizer::class,
            \Omnichannel\Addons\SearchIntelligence\Console\ApiEvidenceRecoverCommand::class,
            \Omnichannel\Addons\SearchIntelligence\Providers\Serp\SerpApiProvider::class,
            \Omnichannel\Addons\SearchIntelligence\SearchIntelligenceServiceProvider::class,
            \Omnichannel\Addons\ContentProjects\Services\ApiEvidence\ApiEvidenceWorkflow::class,
            \Omnichannel\Addons\ContentProjects\Services\ContentPlanning\ContentPlanningWorkflowProvider::class,
            \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchSerpEvidence::class,
            \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchToolAccess::class,
            \Omnichannel\Addons\ContentProjects\Services\MarketResearch\MarketResearchWorkflow::class,
            \Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource::class,
        ];
    }

    public function test_changed_classes_load_from_this_checkout(): void
    {
        $root = self::norm((string) realpath(dirname(__DIR__, 3)));
        $this->assertNotSame('', $root);
        $wrong = [];
        foreach (self::classes() as $class) {
            $file = self::norm((string) (new \ReflectionClass($class))->getFileName());
            if (! str_starts_with($file, $root.'/')) {
                $wrong[] = $class.' => '.$file;
            }
        }
        $this->assertSame([], $wrong, 'classes resolved outside '.$root);
        // The modified provider must expose this change's API (a stale copy would not).
        $this->assertTrue(method_exists(\Omnichannel\Addons\SearchIntelligence\Providers\Serp\SerpApiProvider::class, 'fetchEngineEvidence'));
    }

    private static function norm(string $p): string
    {
        $real = realpath($p);

        return strtolower(rtrim(str_replace('\\', '/', $real !== false ? $real : $p), '/'));
    }
}
