<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectRoot;

final class CtaTerminalWorkflowContractTest extends TestCase
{
    public function test_pre_mutation_fingerprint_and_atomic_claim_are_used(): void
    {
        $writing = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/ArticleWritingExecutionService.php');
        $service = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/CtaAutomation/CtaAutomationService.php');

        self::assertStringContainsString('Capture before CTA mutation', $writing);
        self::assertStringContainsString('sourceFingerprint', $writing);
        self::assertStringContainsString("Cache::lock('article-cta-terminal:", $service);
        self::assertStringContainsString('findIdempotent', $service);
    }

    public function test_resume_with_mutated_body_does_not_call_ai_again(): void
    {
        $service = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/CtaAutomation/CtaAutomationService.php');

        self::assertStringContainsString("str_contains(\$html, 'data-cta-run=\"')", $service);
        self::assertStringContainsString("['status' => 'already_applied'", $service);
        self::assertStringContainsString("['status' => 'in_flight'", $service);
    }

    public function test_legacy_path_remains_when_terminal_flag_is_disabled(): void
    {
        $writing = (string) file_get_contents(ProjectRoot::addonsPath().'/content/src/Services/ArticleWritingExecutionService.php');

        self::assertStringContainsString('if (! $terminalEnabled)', $writing);
        self::assertStringContainsString('->attachGenerated($article);', $writing);
    }
}
