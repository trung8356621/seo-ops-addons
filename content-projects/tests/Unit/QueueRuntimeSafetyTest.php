<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Tests\Unit;

use Omnichannel\Addons\ContentProjects\Support\Queue\ContentProjectQueueRuntimeSafety;
use PHPUnit\Framework\TestCase;

/**
 * Pure safety-matrix for retry_after vs RunContentProjectArticleJob timeout
 * and dedicated consumer evidence.
 */
final class QueueRuntimeSafetyTest extends TestCase
{
    /** @return array<string, mixed> */
    private function baseSafeSnapshot(array $overrides = []): array
    {
        return array_merge([
            'queue_connection' => 'database',
            'retry_after' => 1200,
            'run_queue' => 'seo-content-run',
            'job_timeout' => 900,
            'job_tries' => 1,
            'job_unique_for' => 900,
            'pcntl' => true,
            'dedicated_consumer_found' => true,
            'shared_worker_includes_run_queue' => false,
            'consumer_evidence_source' => 'test',
        ], $overrides);
    }

    public function test_safe_when_retry_after_greater_than_timeout(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot());

        self::assertTrue($result['safe']);
        self::assertSame([], $result['failures']);
        self::assertContains('PASS retry_after is greater than job timeout', $result['lines']);
        self::assertContains('PASS dedicated Content Project queue consumer is present', $result['lines']);
    }

    public function test_unsafe_when_retry_after_equals_timeout(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'retry_after' => 900,
        ]));

        self::assertFalse($result['safe']);
        self::assertNotEmpty($result['failures']);
        self::assertStringContainsString('retry_after (900) must be greater than job timeout (900)', $result['failures'][0]);
    }

    public function test_unsafe_when_retry_after_smaller_than_timeout(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'retry_after' => 90,
            'pcntl' => false,
        ]));

        self::assertFalse($result['safe']);
        self::assertStringContainsString('retry_after (90) must be greater than job timeout (900)', $result['failures'][0]);
        self::assertContains('FAIL unsafe queue runtime configuration', $result['lines']);
    }

    public function test_unsafe_when_run_queue_empty(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'run_queue' => '',
        ]));

        self::assertFalse($result['safe']);
        self::assertContains('Content Project run queue is empty', $result['failures']);
    }

    public function test_unsafe_when_retry_after_null(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'retry_after' => null,
        ]));

        self::assertFalse($result['safe']);
        self::assertContains('retry_after is null or invalid', $result['failures']);
    }

    public function test_unsafe_when_dedicated_consumer_missing(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'dedicated_consumer_found' => false,
        ]));

        self::assertFalse($result['safe']);
        self::assertContains('dedicated consumer for Content Project run queue was not found', $result['failures']);
    }

    public function test_unsafe_when_shared_worker_includes_run_queue(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'shared_worker_includes_run_queue' => true,
        ]));

        self::assertFalse($result['safe']);
        self::assertContains(
            'shared/general worker includes Content Project run queue (must be dedicated only)',
            $result['failures'],
        );
    }

    public function test_unsafe_when_consumer_evidence_unknown(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot([
            'dedicated_consumer_found' => null,
            'shared_worker_includes_run_queue' => null,
        ]));

        self::assertFalse($result['safe']);
        self::assertContains('dedicated consumer evidence could not be verified', $result['failures']);
    }

    public function test_inspect_consumer_text_detects_dedicated_and_contamination(): void
    {
        $cron = <<<'CRON'
* * * * * www-data php artisan queue:work --queue=automation,seo,media_generation,default
* * * * * www-data php artisan queue:work --queue=seo-content-run --max-jobs=1
# * * * * * www-data php artisan queue:work --queue=seo-content-run,default
CRON;

        $ok = ContentProjectQueueRuntimeSafety::inspectConsumerText($cron, 'seo-content-run');
        self::assertTrue($ok['dedicated_consumer_found']);
        self::assertFalse($ok['shared_worker_includes_run_queue']);

        $bad = ContentProjectQueueRuntimeSafety::inspectConsumerText(
            "* * * * * root php artisan queue:work --queue=seo,seo-content-run,default\n",
            'seo-content-run',
        );
        self::assertFalse($bad['dedicated_consumer_found']);
        self::assertTrue($bad['shared_worker_includes_run_queue']);
    }

    public function test_output_notes_expected_dedicated_queue(): void
    {
        $result = ContentProjectQueueRuntimeSafety::evaluate($this->baseSafeSnapshot());

        self::assertContains('Expected dedicated worker queue: seo-content-run', $result['lines']);
        self::assertContains('Dedicated consumer: yes', $result['lines']);
    }
}
