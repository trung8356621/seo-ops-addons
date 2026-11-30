<?php

declare(strict_types=1);

namespace Omnichannel\Addons\ContentProjects\Services\ContentProject\NewContent;

use RuntimeException;
use Throwable;

/**
 * AI output was valid (parsed + validated + deduped) but writing Draft tasks failed.
 *
 * Carries the accepted candidates so a retry can persist them again WITHOUT calling AI
 * (Run #52/#53: persistence errors were retried as provider failures and re-called AI).
 */
final class NewContentPlannerPersistenceFailure extends RuntimeException
{
    public const STAGE = 'persistence';

    /** @var array<string, mixed> */
    private array $runState = [];

    /**
     * @param  array<string, mixed>  $pending  candidates, results, note_items, chunk_id, prompt_result_ids, …
     */
    public function __construct(
        public readonly Throwable $original,
        private array $pending,
    ) {
        parent::__construct(
            'Draft persistence failed after valid AI output: '.$original::class.': '.mb_substr($original->getMessage(), 0, 300),
            0,
            $original,
        );
    }

    /**
     * Pending payload persisted in result_summary.pending_persistence (replayed with 0 AI calls).
     *
     * @return array<string, mixed>
     */
    public function pending(): array
    {
        return $this->pending + [
            'failure_stage' => self::STAGE,
            'exception_class' => $this->original::class,
            'error_message' => mb_substr($this->original->getMessage(), 0, 300),
            'failed_at' => gmdate('c'),
        ];
    }

    /**
     * @param  array<string, mixed>  $state  chunk_ledger / _batch_trace / task_ids snapshot for failRun()
     */
    public function withRunState(array $state): self
    {
        $this->runState = $state;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function runState(): array
    {
        return $this->runState;
    }
}
