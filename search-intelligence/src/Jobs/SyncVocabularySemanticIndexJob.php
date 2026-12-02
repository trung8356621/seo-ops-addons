<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Omnichannel\Addons\SearchIntelligence\Services\KeywordIntelligence\VocabularySemanticIndexService;

/**
 * Task 1B.1 — sync the site Vocabulary System Tag inventory into the semantic vocabulary index.
 * Unique per site (bursty ingestion collapses into one sync); idempotent; never part of Generate.
 */
final class SyncVocabularySemanticIndexJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $uniqueFor = 600;

    public int $timeout = 900;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(
        public readonly int $siteId,
        public readonly ?string $language = null,
    ) {
        $this->onQueue('seo');
    }

    public function uniqueId(): string
    {
        return 'vocabulary-semantic-index:'.$this->siteId;
    }

    public function handle(VocabularySemanticIndexService $index): void
    {
        if (! VocabularySemanticIndexService::enabled() || $this->siteId <= 0) {
            return;
        }

        $index->syncSite($this->siteId, $this->language);
    }
}
