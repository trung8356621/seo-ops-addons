<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Console;

use Illuminate\Console\Command;
use Omnichannel\Addons\ContentProjects\Services\Planning\PlanningCountedPlanService;

/** Counts articles already handed over through standalone plans towards the target of a month plan. Dry run by default. */
final class PlanningCountPlansCommand extends Command
{
    protected $signature = 'seo-ops:planning-count-plans {session : session_ref} {month : YYYY-MM} {plans* : plan_ref of standalone plans} {--actor= : user id recorded} {--apply : write; without it only reports}';

    protected $description = 'Count standalone plans towards the target of a month plan (dry run unless --apply)';

    public function handle(PlanningCountedPlanService $service): int
    {
        try {
            $result = $service->count((string) $this->argument('session'), (string) $this->argument('month'), array_map('strval', (array) $this->argument('plans')),
                $this->option('actor') !== null ? (int) $this->option('actor') : null, (bool) $this->option('apply'));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
