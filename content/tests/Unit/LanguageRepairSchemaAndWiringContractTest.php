<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Tests\Unit;

use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Services\PromptTestPublishService;
use ReflectionClass;
use Tests\TestCase;

final class LanguageRepairSchemaAndWiringContractTest extends TestCase
{
    public function test_migration_creates_approved_queue_tables_and_concurrency_columns(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        $schema->dropIfExists('seo_article_language_issues');
        $schema->dropIfExists('seo_article_language_repair_batches');

        $migration = require __DIR__.'/../../database/migrations/2026_11_29_190000_create_seo_article_language_repair_queue_tables.php';
        $migration->up();

        self::assertTrue($schema->hasTable('seo_article_language_issues'));
        self::assertTrue($schema->hasTable('seo_article_language_repair_batches'));
        foreach ([
            'article_id', 'site_id', 'target_language', 'source_text', 'block_locator',
            'content_fingerprint', 'issue_fingerprint', 'last_scan_uuid', 'generation_run_id',
            'status', 'repair_output', 'lock_version',
        ] as $column) {
            self::assertTrue($schema->hasColumn('seo_article_language_issues', $column), $column);
        }
    }

    public function test_writer_persistence_scans_only_after_verified_body_commit(): void
    {
        $source = (string) file_get_contents(
            (string) (new ReflectionClass(PromptTestPublishService::class))->getFileName(),
        );

        $hashVerified = strpos($source, "if (\$persistedHash !== \$intendedHash)");
        $scan = strpos($source, "safeAncillary('language_issue_scan'");
        self::assertIsInt($hashVerified);
        self::assertIsInt($scan);
        self::assertGreaterThan($hashVerified, $scan);
        self::assertStringContainsString('ArticleLanguageIssueScanService::class', $source);
    }
}
