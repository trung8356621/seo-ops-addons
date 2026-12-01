<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Content\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\Content\Models\SeoArticleLanguageRepairBatch;
use Omnichannel\Addons\Content\Services\LanguageRepair\LanguageRepairRunner;

final class ApplyLanguageRepairBatchCommand extends Command
{
    protected $signature = 'content:language-repair:apply {--batch= : Repair batch ID}';

    protected $description = 'BLR-C: (re)apply persisted repair outputs of one batch. Never calls AI.';

    public function handle(LanguageRepairRunner $runner): int
    {
        if (! (bool) config('language-repair.repair_enabled', false)) {
            $this->error('BLR repair is disabled (SEO_LANGUAGE_REPAIR_ENABLED=false).');

            return self::FAILURE;
        }
        $batch = SeoArticleLanguageRepairBatch::query()->find((int) $this->option('batch'));
        if (! $batch instanceof SeoArticleLanguageRepairBatch) {
            $this->error('Batch not found.');

            return self::FAILURE;
        }

        $this->line((string) json_encode($runner->applyStored($batch), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
