<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Jobs;

use App\Core\Performance\HeavyWorkloadMiddleware;
use App\Core\Performance\OptionalBackgroundHeavy;
use Omnichannel\Addons\SearchIntelligence\Services\GscCanonicalSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class SyncGscSiteSnapshotJob implements OptionalBackgroundHeavy, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 120;

    public int $tries = 2;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public int $siteId,
        public int $userId,
        public bool $optionalBackground = false,
    ) {}

    public function isOptionalBackgroundHeavy(): bool
    {
        return $this->optionalBackground;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new HeavyWorkloadMiddleware()];
    }

    /**
     * @return array{ok: bool, message: string, query_count: int}
     */
    public function handle(GscCanonicalSyncService $syncService): array
    {
        $result = $syncService->syncSnapshotAndCurrentMonth($this->siteId, $this->userId);

        return [
            'ok' => (bool) ($result['snapshot_ok'] ?? $result['ok'] ?? false),
            'message' => (string) ($result['message'] ?? ''),
            'query_count' => (int) ($result['query_count'] ?? 0),
            'snapshot_ok' => (bool) ($result['snapshot_ok'] ?? false),
            'daily_ok' => (bool) ($result['daily_ok'] ?? false),
            'daily_status' => (string) ($result['daily_status'] ?? 'unknown'),
        ];
    }
}
