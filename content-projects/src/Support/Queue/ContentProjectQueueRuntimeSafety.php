<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Support\Queue;

/**
 * Pure read-only evaluator for Content Project queue vs database retry_after
 * and dedicated consumer evidence (cron/systemd snippets).
 * No DB/cache/queue mutation — safe for artisan diagnostics and unit tests.
 */
final class ContentProjectQueueRuntimeSafety
{
    public const DEFAULT_RUN_QUEUE = 'seo-content-run';

    public const EXPECTED_JOB_TIMEOUT = 900;

    public const EXPECTED_JOB_TRIES = 1;

    public const EXPECTED_JOB_UNIQUE_FOR = 900;

    public const PRODUCTION_RETRY_AFTER_TARGET = 1200;

    public const DEFAULT_CRON_PATH = '/etc/cron.d/seo-ops';

    /**
     * @param  array{
     *     queue_connection?: mixed,
     *     retry_after?: mixed,
     *     run_queue?: mixed,
     *     job_timeout?: mixed,
     *     job_tries?: mixed,
     *     job_unique_for?: mixed,
     *     pcntl?: bool|null,
     *     dedicated_consumer_found?: bool|null,
     *     shared_worker_includes_run_queue?: bool|null,
     *     consumer_evidence_source?: string|null
     * }  $snapshot
     * @return array{
     *     safe: bool,
     *     failures: list<string>,
     *     lines: list<string>,
     *     queue_connection: string,
     *     run_queue: string,
     *     job_timeout: int,
     *     job_tries: int,
     *     job_unique_for: int,
     *     retry_after: int|null,
     *     pcntl: string,
     *     dedicated_consumer_found: bool|null,
     *     shared_worker_includes_run_queue: bool|null
     * }
     */
    public static function evaluate(array $snapshot): array
    {
        $failures = [];

        $queueConnection = trim((string) ($snapshot['queue_connection'] ?? ''));
        if ($queueConnection === '') {
            $failures[] = 'queue connection could not be resolved';
        }

        $runQueue = trim((string) ($snapshot['run_queue'] ?? ''));
        if ($runQueue === '') {
            $failures[] = 'Content Project run queue is empty';
        }

        $jobTimeout = self::positiveIntOrNull($snapshot['job_timeout'] ?? null);
        $jobTries = self::positiveIntOrNull($snapshot['job_tries'] ?? null);
        $jobUniqueFor = self::positiveIntOrNull($snapshot['job_unique_for'] ?? null);

        if ($jobTimeout === null) {
            $failures[] = 'job timeout contract could not be read';
            $jobTimeoutDisplay = 0;
        } else {
            $jobTimeoutDisplay = $jobTimeout;
        }

        if ($jobTries === null) {
            $failures[] = 'job tries contract could not be read';
            $jobTriesDisplay = 0;
        } else {
            $jobTriesDisplay = $jobTries;
        }

        if ($jobUniqueFor === null) {
            $failures[] = 'job uniqueFor contract could not be read';
            $jobUniqueForDisplay = 0;
        } else {
            $jobUniqueForDisplay = $jobUniqueFor;
        }

        $retryAfter = self::positiveIntOrNull($snapshot['retry_after'] ?? null);
        if ($retryAfter === null) {
            $failures[] = 'retry_after is null or invalid';
        } elseif ($jobTimeout !== null && $retryAfter <= $jobTimeout) {
            $failures[] = sprintf(
                'retry_after (%d) must be greater than job timeout (%d)',
                $retryAfter,
                $jobTimeout,
            );
        }

        $dedicated = array_key_exists('dedicated_consumer_found', $snapshot)
            ? self::nullableBool($snapshot['dedicated_consumer_found'])
            : null;
        $sharedContamination = array_key_exists('shared_worker_includes_run_queue', $snapshot)
            ? self::nullableBool($snapshot['shared_worker_includes_run_queue'])
            : null;
        $evidenceSource = trim((string) ($snapshot['consumer_evidence_source'] ?? ''));

        if ($sharedContamination === true) {
            $failures[] = 'shared/general worker includes Content Project run queue (must be dedicated only)';
        }
        if ($dedicated === false) {
            $failures[] = 'dedicated consumer for Content Project run queue was not found';
        }
        if ($dedicated === null) {
            $failures[] = 'dedicated consumer evidence could not be verified';
        }

        $pcntlRaw = $snapshot['pcntl'] ?? null;
        $pcntlLabel = match (true) {
            $pcntlRaw === true => 'enabled',
            $pcntlRaw === false => 'disabled',
            default => 'unknown',
        };

        $safe = $failures === [];

        $lines = [
            'Queue connection: '.($queueConnection !== '' ? $queueConnection : '(unresolved)'),
            'Content Project queue: '.($runQueue !== '' ? $runQueue : '(empty)'),
            'Job timeout: '.$jobTimeoutDisplay,
            'Job tries: '.$jobTriesDisplay,
            'Job uniqueFor: '.$jobUniqueForDisplay,
            'retry_after: '.($retryAfter ?? 'null'),
            'pcntl: '.$pcntlLabel,
            'Dedicated consumer: '.self::triStateLabel($dedicated),
            'Shared worker includes run queue: '.self::triStateLabel($sharedContamination),
            'Consumer evidence: '.($evidenceSource !== '' ? $evidenceSource : '(none)'),
            '',
        ];

        if ($safe) {
            $lines[] = 'PASS retry_after is greater than job timeout';
            $lines[] = 'PASS dedicated Content Project queue consumer is present';
        } else {
            $lines[] = 'FAIL unsafe queue runtime configuration';
            foreach ($failures as $failure) {
                $lines[] = '- '.$failure;
            }
        }

        $lines[] = '';
        $lines[] = 'Expected dedicated worker queue: '.($runQueue !== '' ? $runQueue : self::DEFAULT_RUN_QUEUE);

        return [
            'safe' => $safe,
            'failures' => $failures,
            'lines' => $lines,
            'queue_connection' => $queueConnection,
            'run_queue' => $runQueue,
            'job_timeout' => $jobTimeoutDisplay,
            'job_tries' => $jobTriesDisplay,
            'job_unique_for' => $jobUniqueForDisplay,
            'retry_after' => $retryAfter,
            'pcntl' => $pcntlLabel,
            'dedicated_consumer_found' => $dedicated,
            'shared_worker_includes_run_queue' => $sharedContamination,
        ];
    }

    /**
     * Parse cron/systemd unit text for dedicated vs contaminated queue:work consumers.
     *
     * @return array{
     *     dedicated_consumer_found: bool,
     *     shared_worker_includes_run_queue: bool,
     *     dedicated_lines: list<string>,
     *     contaminated_lines: list<string>
     * }
     */
    public static function inspectConsumerText(string $text, string $runQueue): array
    {
        $runQueue = trim($runQueue);
        $dedicatedLines = [];
        $contaminatedLines = [];

        if ($runQueue === '' || trim($text) === '') {
            return [
                'dedicated_consumer_found' => false,
                'shared_worker_includes_run_queue' => false,
                'dedicated_lines' => [],
                'contaminated_lines' => [],
            ];
        }

        foreach (preg_split("/\R/", $text) ?: [] as $rawLine) {
            $line = trim((string) $rawLine);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (! str_contains($line, 'queue:work')) {
                continue;
            }
            if (! preg_match('/--queue=([^\s]+)/', $line, $m)) {
                continue;
            }

            $queues = array_values(array_filter(array_map(
                static fn (string $q): string => trim($q),
                explode(',', (string) $m[1]),
            ), static fn (string $q): bool => $q !== ''));

            if ($queues === []) {
                continue;
            }

            $hasRun = in_array($runQueue, $queues, true);
            if (! $hasRun) {
                continue;
            }

            if (count($queues) === 1) {
                $dedicatedLines[] = $line;
            } else {
                $contaminatedLines[] = $line;
            }
        }

        return [
            'dedicated_consumer_found' => $dedicatedLines !== [],
            'shared_worker_includes_run_queue' => $contaminatedLines !== [],
            'dedicated_lines' => $dedicatedLines,
            'contaminated_lines' => $contaminatedLines,
        ];
    }

    private static function positiveIntOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return null;
        }

        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value) && is_numeric($value)) {
            $int = (int) $value;

            return $int > 0 ? $int : null;
        }

        if (is_float($value)) {
            $int = (int) $value;

            return $int > 0 ? $int : null;
        }

        return null;
    }

    private static function nullableBool(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }

        return null;
    }

    private static function triStateLabel(?bool $value): string
    {
        return match ($value) {
            true => 'yes',
            false => 'no',
            null => 'unknown',
        };
    }
}
