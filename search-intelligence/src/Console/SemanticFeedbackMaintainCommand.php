<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\SearchIntelligence\Services\SemanticTag\Feedback\SemanticFeedbackRecorder;

/**
 * Semantic Behavioral Learning V1 — maintenance.
 *
 *   php artisan semantic-feedback:maintain --purge-article=14480 --force   remove one article's feedback (TEST cleanup)
 *   php artisan semantic-feedback:maintain --prune-batches [--days=60]     drop old batch rows (stats are kept)
 *   php artisan semantic-feedback:maintain --prune-empty [--min-age-minutes=1440]   drop stats emptied by retracts
 *
 * Never touches keywords, Semantic Tags or memberships.
 */
final class SemanticFeedbackMaintainCommand extends Command
{
    protected $signature = 'semantic-feedback:maintain
        {--purge-article=* : Article id(s) whose feedback evidence is removed and stats recomputed}
        {--prune-batches : Delete batch rows older than --days}
        {--days= : Batch retention (default semantic_tags.feedback_batch_retention_days)}
        {--prune-empty : Delete stats with no evidence left (retracted signals)}
        {--min-age-minutes=1440 : Only empty stats idle at least this long}
        {--force : Required for --purge-article}';

    protected $description = 'Semantic Behavioral Learning: purge TEST article feedback, prune old batch rows and empty stats';

    public function handle(SemanticFeedbackRecorder $recorder): int
    {
        if (! SemanticFeedbackRecorder::available()) {
            $this->error('seo_semantic_feedback_* tables are missing.');

            return self::FAILURE;
        }
        $articles = array_values(array_filter(array_map('intval', (array) $this->option('purge-article'))));
        if ($articles !== [] && ! $this->option('force')) {
            $this->error('--purge-article requires --force.');

            return self::FAILURE;
        }
        foreach ($articles as $id) {
            $r = $recorder->purgeArticle($id);
            $this->info(sprintf('article %d: %d evidence rows removed, %d stats recomputed', $id, $r['evidence_removed'], $r['stats_recomputed']));
        }
        if ($this->option('prune-batches')) {
            $days = (int) ($this->option('days') ?? config('semantic_tags.feedback_batch_retention_days', 60));
            $this->info(sprintf('%d batch rows older than %d days removed', $recorder->pruneBatches($days), $days));
        }

        if ($this->option('prune-empty')) {
            $this->info(sprintf('%d empty stats removed', $recorder->pruneEmptyStats((int) $this->option('min-age-minutes'))));
        }

        return self::SUCCESS;
    }
}
