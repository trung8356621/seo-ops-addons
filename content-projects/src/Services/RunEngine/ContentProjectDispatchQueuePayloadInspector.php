<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\RunEngine;

use Omnichannel\Addons\ContentProjects\Support\RunEngine\ContentProjectRunEngineFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Fail-closed proof that a queued dispatch no longer has a database queue payload. */
final class ContentProjectDispatchQueuePayloadInspector
{
    /** @param array<string, mixed> $activeDispatch */
    public function isConfirmedMissing(array $activeDispatch): bool
    {
        $token = trim((string) ($activeDispatch['token'] ?? ''));
        if ($token === '') {
            return false;
        }

        try {
            $configuredConnection = config('queue.connections.database.connection');
            $connection = is_string($configuredConnection) && trim($configuredConnection) !== ''
                ? $configuredConnection
                : (string) config('database.default');
            $table = (string) config('queue.connections.database.table', 'jobs');
            if ($table === '' || ! Schema::connection($connection)->hasTable($table)) {
                return false;
            }

            return ! DB::connection($connection)
                ->table($table)
                ->where('queue', ContentProjectRunEngineFeature::queueName())
                ->where('payload', 'like', '%'.$token.'%')
                ->exists();
        } catch (\Throwable) {
            // Storage uncertainty must never revoke a potentially live dispatch.
            return false;
        }
    }
}
