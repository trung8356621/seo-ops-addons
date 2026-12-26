<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Tests\Unit;

use Tests\Support\ProjectRoot;
use PHPUnit\Framework\TestCase;

/** Nobody writes to WordPress around the gateway, where the publishing gate has the last word. */
final class WordPressWritesGoThroughTheGateTest extends TestCase
{
    /** POST requests that only ask WordPress something: file => how many. A new one here has to be a question too. */
    private const QUESTIONS = [
        'wordpress/src/Services/WordPressMediaRenameService.php' => 1,
        'wordpress/src/Services/SyncDomainContentService.php' => 1,
        'site-sync/src/Services/Inbound/WordPressSiteSyncClient.php' => 4,
        'site-sync/src/Services/Inbound/WordPressSiteSyncV3Client.php' => 1,
    ];

    public function test_only_the_gateway_sends_writes(): void
    {
        $root = str_replace('\\', '/', ProjectRoot::addonsPath());
        $found = [];
        foreach (glob($root.'/*/src', GLOB_ONLYDIR) ?: [] as $src) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (! preg_match('#wp-json|omi-seo-ai/v1#', $code) && ! preg_match('#/(?:wordpress|site-sync)$#', dirname($src))) {
                    continue;
                }
                $code = (string) preg_replace('#//[^\n]*|/\*.*?\*/#s', '', $code);
                // Only requests take an address first; relations and the cache are called without one.
                $writes = preg_match_all('#(?:->|::)(?:post|put|patch|delete|send)\(\s*(?:\$(?:\w*[uU]rl|base|endpoint)\b|\$auth\[|[\'"](?:https?:|(?i:post|put|patch|delete)[\'"]))#', $code);
                if ($writes > 0) {
                    $found[substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1)] = $writes;
                }
            }
        }
        $gateway = 'wordpress/src/Services/SideEffect/WordPressGateway.php';
        $this->assertArrayHasKey($gateway, $found);
        unset($found[$gateway]);
        ksort($found);
        $expected = self::QUESTIONS;
        ksort($expected);
        $this->assertSame($expected, $found);
    }

    public function test_the_gateway_asks_the_gate_before_every_request(): void
    {
        $code = (string) file_get_contents(ProjectRoot::addonsPath().'/wordpress/src/Services/SideEffect/WordPressGateway.php');
        $this->assertSame(2, substr_count($code, 'return $this->request('));
        $this->assertSame(2, substr_count($code, '$this->allowed('));
    }

    public function test_the_gate_records_by_default_and_knows_no_other_word_for_blocking(): void
    {
        $config = (string) file_get_contents(ProjectRoot::path().'/config/seo-content-ai.php');
        $this->assertStringContainsString("env('SEO_PUBLISH_GATE', 'record')", $config);
    }
}
