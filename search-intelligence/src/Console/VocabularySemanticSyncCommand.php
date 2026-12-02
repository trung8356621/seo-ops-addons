<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticIndexService;

/**
 * Manual, per-site sync of the Vocabulary System Tag inventory into the semantic vocabulary index.
 * Indexes only keywords that already carry the System Tag; it does not backfill History.
 */
final class VocabularySemanticSyncCommand extends Command
{
    protected $signature = 'semantic:vocabulary-sync
        {siteId : Site id}
        {--language= : Index language (default: semantic.vocabulary_retrieval.language)}';

    protected $description = 'Sync Vocabulary System Tag keywords of one site into the seo-ops-semantic vocabulary index';

    public function handle(VocabularySemanticIndexService $index): int
    {
        if (! VocabularySemanticIndexService::enabled()) {
            $this->line((string) json_encode(['status' => 'skipped', 'reason' => 'vocabulary_retrieval_disabled']));

            return self::SUCCESS;
        }

        $language = $this->option('language');
        $language = is_string($language) && trim($language) !== '' ? trim($language) : null;
        $started = hrtime(true);
        try {
            $stats = $index->syncSite((int) $this->argument('siteId'), $language);
        } catch (\Throwable $e) {
            $this->line((string) json_encode([
                'status' => 'failed',
                'exception' => $e::class,
                'message' => mb_substr($e->getMessage(), 0, 300),
            ], JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }

        $this->line((string) json_encode($stats + [
            'status' => 'ok',
            'elapsed_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
