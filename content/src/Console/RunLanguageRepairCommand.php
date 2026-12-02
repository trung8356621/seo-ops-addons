<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairRunner;

final class RunLanguageRepairCommand extends Command
{
    protected $signature = 'content:language-repair:run
        {--site= : Only the site routing-owner group (e.g. 5)}
        {--language= : Only this target language (e.g. vi)}
        {--article=* : Canary filter: only these Article IDs}
        {--force : Allow a group below the batch threshold}
        {--dry-run : Claim, revalidate and print the prompt inside a rolled-back transaction; no AI, no writes}
        {--no-apply : Persist validated outputs only (apply later with content:language-repair:apply)}
        {--max-batches= : Process at most this many request batches per group (canary)}';

    protected $description = 'BLR-B/C: repair foreign-script contamination for eligible language-issue groups.';

    public function handle(LanguageRepairRunner $runner): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! (bool) config('language-repair.repair_enabled', false)) {
            $this->error('BLR repair is disabled (SEO_LANGUAGE_REPAIR_ENABLED=false). Use --dry-run to inspect.');

            return self::FAILURE;
        }

        $reports = $runner->run(
            $this->option('site') !== null ? (int) $this->option('site') : null,
            $this->option('language') !== null ? (string) $this->option('language') : null,
            array_values(array_filter(array_map('intval', (array) $this->option('article')))),
            (bool) $this->option('force'),
            $dryRun,
            ! (bool) $this->option('no-apply'),
            $this->option('max-batches') !== null ? max(1, (int) $this->option('max-batches')) : null,
        );

        if ($reports === []) {
            $this->info('No pending language-issue group matched.');
        }
        foreach ($reports as $report) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
