<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Console;

use Omnichannel\Addons\ContentProjects\Jobs\RunContentProjectArticleJob;
use Omnichannel\Addons\ContentProjects\Support\Queue\ContentProjectQueueRuntimeSafety;
use Omnichannel\Addons\ContentProjects\Support\RunEngine\ContentProjectRunEngineFeature;
use Illuminate\Console\Command;
use ReflectionClass;
use Throwable;

/**
 * Read-only preflight: database retry_after vs RunContentProjectArticleJob contract
 * plus host evidence that a dedicated seo-content-run consumer exists.
 * Does not consume jobs; does not mutate cache/DB/queue.
 */
final class QueueRuntimeCheckCommand extends Command
{
    protected $signature = 'seo:queue-runtime-check
        {--cron= : Optional cron file path (default /etc/cron.d/seo-ops or SEO_OPS_CRON_PATH)}';

    protected $description = 'Read-only check: Content Project queue contract, retry_after, and dedicated consumer evidence.';

    public function handle(): int
    {
        try {
            $snapshot = $this->collectSnapshot();
        } catch (Throwable $e) {
            $this->error('FAIL could not read queue runtime contract: '.$e->getMessage());
            $this->line('Expected dedicated worker queue: '.ContentProjectQueueRuntimeSafety::DEFAULT_RUN_QUEUE);

            return self::FAILURE;
        }

        $result = ContentProjectQueueRuntimeSafety::evaluate($snapshot);

        foreach ($result['lines'] as $line) {
            $this->line($line);
        }

        return $result['safe'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array<string, mixed>
     */
    private function collectSnapshot(): array
    {
        $connection = (string) config('queue.default', '');
        $retryAfter = null;
        if ($connection !== '') {
            $retryAfter = config('queue.connections.'.$connection.'.retry_after');
        }

        $job = new ReflectionClass(RunContentProjectArticleJob::class);
        $runQueue = ContentProjectRunEngineFeature::queueName();
        $consumer = $this->probeDedicatedConsumer($runQueue);

        return [
            'queue_connection' => $connection,
            'retry_after' => $retryAfter,
            'run_queue' => $runQueue,
            'job_timeout' => (int) $job->getProperty('timeout')->getDefaultValue(),
            'job_tries' => (int) $job->getProperty('tries')->getDefaultValue(),
            'job_unique_for' => (int) $job->getProperty('uniqueFor')->getDefaultValue(),
            'pcntl' => extension_loaded('pcntl'),
            'dedicated_consumer_found' => $consumer['dedicated_consumer_found'],
            'shared_worker_includes_run_queue' => $consumer['shared_worker_includes_run_queue'],
            'consumer_evidence_source' => $consumer['consumer_evidence_source'],
        ];
    }

    /**
     * @return array{
     *     dedicated_consumer_found: bool|null,
     *     shared_worker_includes_run_queue: bool|null,
     *     consumer_evidence_source: string
     * }
     */
    private function probeDedicatedConsumer(string $runQueue): array
    {
        $paths = $this->cronCandidatePaths();
        $readable = [];
        foreach ($paths as $path) {
            if (is_string($path) && $path !== '' && is_readable($path)) {
                $readable[] = $path;
            }
        }

        if ($readable === []) {
            return [
                'dedicated_consumer_found' => null,
                'shared_worker_includes_run_queue' => null,
                'consumer_evidence_source' => 'unreadable: '.implode(', ', $paths),
            ];
        }

        $dedicated = false;
        $contaminated = false;
        $sources = [];
        foreach ($readable as $path) {
            $text = (string) file_get_contents($path);
            $inspected = ContentProjectQueueRuntimeSafety::inspectConsumerText($text, $runQueue);
            $dedicated = $dedicated || $inspected['dedicated_consumer_found'];
            $contaminated = $contaminated || $inspected['shared_worker_includes_run_queue'];
            $sources[] = $path;
        }

        return [
            'dedicated_consumer_found' => $dedicated,
            'shared_worker_includes_run_queue' => $contaminated,
            'consumer_evidence_source' => implode(', ', $sources),
        ];
    }

    /**
     * @return list<string>
     */
    private function cronCandidatePaths(): array
    {
        $option = trim((string) ($this->option('cron') ?? ''));
        if ($option !== '') {
            return [$option];
        }

        $env = trim((string) env('SEO_OPS_CRON_PATH', ''));
        if ($env !== '') {
            return [$env];
        }

        return [
            ContentProjectQueueRuntimeSafety::DEFAULT_CRON_PATH,
            // Legacy aaPanel hosts may still keep a panel-exported shell fragment.
            '/www/server/cron/seo-ops',
        ];
    }
}
