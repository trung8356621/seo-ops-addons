<?php

declare(strict_types=1);

namespace Omnichannel\Addons\Publishing\Application\Publishing;

use Carbon\CarbonInterface;

/**
 * Publish retry policy.
 *
 * Backoff after the N-th failed attempt: 5 → 15 → 30 → 60 → 120 minutes, then stays at 120.
 *
 * - Transient failures (worker stall, network/timeout, WordPress 408/429/5xx, request body
 *   dropped by the site's web server before WordPress ran) retry with no attempt limit: they
 *   recover on their own once infrastructure is back, and every retry is safe because the
 *   publisher links an existing remote post before creating one. Past
 *   PROLONGED_RETRY_WARNING_ATTEMPTS the item is flagged "retrying for a long time" (log + UI)
 *   but never stops for that reason alone.
 * - Unclassified retryable failures are capped at MAX_ATTEMPTS, then go to needs_attention.
 * - Permanent failures never retry.
 */
final class PublishingRetryPolicy
{
    /** Cap for retryable failures whose cause is not known to be transient. */
    public const MAX_ATTEMPTS = PublishOperationKeyFactory::MAX_ATTEMPTS;

    /** After this many attempts a still-retrying transient item is flagged as prolonged. */
    public const PROLONGED_RETRY_WARNING_ATTEMPTS = 4;

    public const LEASE_MINUTES = 5;

    /** Minutes after delivery_dispatched_at without publisher_started_at → DELIVERY_WORKER_STALLED */
    public const AWAITING_WORKER_MINUTES = 10;

    /** @var list<int> delay (minutes) after the 1st, 2nd, … failed attempt; the last value repeats. */
    public const BACKOFF_MINUTES = [5, 15, 30, 60, 120];

    public function maxAttempts(): int
    {
        return self::MAX_ATTEMPTS;
    }

    public function leaseExpiresAt(?CarbonInterface $from = null): CarbonInterface
    {
        return ($from ?? now('UTC'))->copy()->utc()->addMinutes(self::LEASE_MINUTES);
    }

    /**
     * Attempt cap for failures that are NOT known to be transient.
     * Use shouldRetry() when a classification is available.
     */
    public function canRetry(int $attemptCount): bool
    {
        return $attemptCount < self::MAX_ATTEMPTS;
    }

    public function shouldRetry(PublishFailureClassification $classification, int $attemptCount): bool
    {
        if (! $classification->retryable) {
            return false;
        }

        return $classification->transient || $this->canRetry($attemptCount);
    }

    public function isProlonged(int $attemptCount): bool
    {
        return $attemptCount > self::PROLONGED_RETRY_WARNING_ATTEMPTS;
    }

    public function backoffMinutes(int $attemptCountJustFailed): int
    {
        $index = max(1, $attemptCountJustFailed) - 1;

        return self::BACKOFF_MINUTES[min($index, count(self::BACKOFF_MINUTES) - 1)];
    }

    /**
     * Never null: whether to retry is shouldRetry()'s decision, not the schedule's.
     * A server-provided Retry-After wins when it is later than the backoff.
     */
    public function nextRetryAt(int $attemptCountJustFailed, ?CarbonInterface $override = null): CarbonInterface
    {
        $backoff = now('UTC')->addMinutes($this->backoffMinutes($attemptCountJustFailed));

        if ($override !== null && $override->greaterThan($backoff)) {
            return $override;
        }

        return $backoff;
    }
}
