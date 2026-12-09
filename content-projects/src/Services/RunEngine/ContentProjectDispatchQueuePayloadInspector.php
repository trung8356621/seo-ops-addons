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
            [$connection, $table] = $this->jobsLocation();
            if ($connection === null || $table === null) {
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

    /**
     * True when a matching job row is already reserved (worker claim in flight / running).
     *
     * @param  array<string, mixed>  $activeDispatch
     */
    public function hasReservedMatchingPayload(array $activeDispatch): bool
    {
        $token = trim((string) ($activeDispatch['token'] ?? ''));
        if ($token === '') {
            return false;
        }

        try {
            [$connection, $table] = $this->jobsLocation();
            if ($connection === null || $table === null) {
                return false;
            }

            return DB::connection($connection)
                ->table($table)
                ->where('queue', ContentProjectRunEngineFeature::queueName())
                ->where('payload', 'like', '%'.$token.'%')
                ->whereNotNull('reserved_at')
                ->exists();
        } catch (\Throwable) {
            // Uncertainty: treat as live claim so watchdog does not purge.
            return true;
        }
    }

    /**
     * Delete only unreserved jobs for this dispatch token on the Content Project queue.
     * Used when a job sat unclaimed past the hard worker-death lease (dedicated worker absent).
     * Never deletes reserved/in-flight rows. Never touches other queues.
     *
     * @param  array<string, mixed>  $activeDispatch
     */
    public function purgeUnreservedMatchingPayloads(array $activeDispatch): int
    {
        $token = trim((string) ($activeDispatch['token'] ?? ''));
        if ($token === '') {
            return 0;
        }

        try {
            [$connection, $table] = $this->jobsLocation();
            if ($connection === null || $table === null) {
                return 0;
            }

            // Refuse to delete while any matching row is reserved (concurrent claim).
            if ($this->hasReservedMatchingPayload($activeDispatch)) {
                return 0;
            }

            return (int) DB::connection($connection)
                ->table($table)
                ->where('queue', ContentProjectRunEngineFeature::queueName())
                ->where('payload', 'like', '%'.$token.'%')
                ->whereNull('reserved_at')
                ->delete();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function jobsLocation(): array
    {
        $configuredConnection = config('queue.connections.database.connection');
        $connection = is_string($configuredConnection) && trim($configuredConnection) !== ''
            ? $configuredConnection
            : (string) config('database.default');
        $table = (string) config('queue.connections.database.table', 'jobs');
        if ($table === '' || ! Schema::connection($connection)->hasTable($table)) {
            return [null, null];
        }

        return [$connection, $table];
    }
}
