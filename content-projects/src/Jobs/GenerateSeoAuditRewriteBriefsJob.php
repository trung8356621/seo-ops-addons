<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Jobs;

use Omnichannel\Addons\ContentProjects\Services\ContentProject\SeoAudit\RewriteBrief\SeoAuditRewriteBriefService;
use Omnichannel\Addons\SearchFoundation\Services\SeoDatabaseConnectionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Async SEO Audit Rewrite brief generation for one planner run (≤ 5 articles per AI request).
 * Same uniqueness model as GenerateNewContentSuggestionsJob: one queued slice + one worker per run.
 * Failed items re-dispatch with backoff; successful batches/items are never re-run.
 */
final class GenerateSeoAuditRewriteBriefsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    public int $uniqueFor = 960;

    public function __construct(
        public readonly int $plannerRunId,
        public readonly int $actorId,
    ) {}

    public function uniqueId(): string
    {
        return 'content-project-seo-audit-rewrite-brief:run:'.$this->plannerRunId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->uniqueId()))
                ->releaseAfter(15)
                ->expireAfter($this->uniqueFor),
        ];
    }

    public function handle(
        SeoDatabaseConnectionService $databaseConnection,
        SeoAuditRewriteBriefService $service,
    ): void {
        $databaseConnection->bootstrapLegacySharedConnection();

        $result = $service->executeRun($this->plannerRunId, $this->actorId > 0 ? $this->actorId : null);

        if (! empty($result['needs_retry'])) {
            self::dispatch($this->plannerRunId, $this->actorId)
                ->delay(now()->addSeconds(max(1, (int) $result['retry_delay_seconds'])));
        }

        if (is_array($result['notify'] ?? null)) {
            $this->notifyActor($result['notify']);
        }
    }

    /**
     * @param  array{created: int, failed: int, skipped: int}  $summary
     */
    private function notifyActor(array $summary): void
    {
        if ($this->actorId <= 0) {
            return;
        }
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('notifications')) {
                return;
            }
            $user = \App\Models\User::query()->find($this->actorId);
            if ($user === null) {
                return;
            }
            $body = sprintf(
                'Đã tạo %d nháp Rewrite có Content Brief AI. Lỗi AI (không tạo nháp): %d. Bỏ qua: %d.',
                (int) $summary['created'],
                (int) $summary['failed'],
                (int) $summary['skipped'],
            );
            $notification = \Filament\Notifications\Notification::make()
                ->title('AI Rewrite brief — run #'.$this->plannerRunId)
                ->body($body);
            ((int) $summary['failed'] > 0 ? $notification->warning() : $notification->success())->sendToDatabase($user);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
