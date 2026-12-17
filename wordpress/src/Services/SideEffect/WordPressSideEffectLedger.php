<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\SideEffect;

use App\Support\RuntimeLogger;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Omnichannel\Addons\WordPress\Models\WordPressSideEffectAttempt;
use Omnichannel\Addons\WordPress\Models\WordpressArticleLink;

/**
 * Audit Log of WordPress side effects. Every write attempt (and every deliberate skip) is one row:
 * operation, origin/actor, HTTP result, WP status before/after, skip/failure reason.
 * Ledger failures never break the WP write, but are reported (never silent).
 */
final class WordPressSideEffectLedger
{
    /** @var array<string, bool> */
    private static array $columns = [];

    private static bool $failureReported = false;

    /**
     * @return int Attempt id (0 if table missing)
     */
    public function begin(
        string $operation,
        WordPressExecutionContext $context,
    ): int {
        try {
            $row = WordPressSideEffectAttempt::query()->create($this->withOptional([
                ...$this->contextAttributes($operation, $context),
                'status' => 'allowed',
                'created_at' => now(),
            ], [
                'wp_status_before' => $this->observedStatus($context->articleId()),
            ]));

            return (int) $row->id;
        } catch (\Throwable $e) {
            $this->reportFailure('begin', $operation, $e);

            return 0;
        }
    }

    /**
     * @param  array{http_status?: int|null, wp_status_after?: string|null, detail?: array<string, mixed>|null}  $outcome
     */
    public function complete(int $attemptId, ?int $remotePostId = null, array $outcome = []): void
    {
        if ($attemptId <= 0) {
            return;
        }

        try {
            WordPressSideEffectAttempt::query()->whereKey($attemptId)->update($this->withOptional([
                'status' => 'completed',
                'remote_post_id' => $remotePostId,
                'completed_at' => now(),
            ], $this->outcomeColumns($outcome)));
        } catch (\Throwable $e) {
            $this->reportFailure('complete', (string) $attemptId, $e);
        }
    }

    /**
     * @param  array{http_status?: int|null, wp_status_after?: string|null, detail?: array<string, mixed>|null}  $outcome
     */
    public function fail(int $attemptId, string $reason, array $outcome = []): void
    {
        if ($attemptId <= 0) {
            return;
        }

        try {
            WordPressSideEffectAttempt::query()->whereKey($attemptId)->update($this->withOptional([
                'status' => 'failed',
                'blocked_reason' => mb_substr($reason, 0, 500),
                'completed_at' => now(),
            ], $this->outcomeColumns($outcome)));
        } catch (\Throwable $e) {
            $this->reportFailure('fail', (string) $attemptId, $e);
        }
    }

    /**
     * A deliberate non-write (e.g. editor-sync skipped): nothing was sent to WordPress.
     *
     * @param  array<string, mixed>  $detail
     */
    public function recordSkipped(
        string $operation,
        WordPressExecutionContext $context,
        string $reason,
        array $detail = [],
    ): void {
        try {
            WordPressSideEffectAttempt::query()->create($this->withOptional([
                ...$this->contextAttributes($operation, $context),
                'status' => 'skipped',
                'blocked_reason' => mb_substr($reason, 0, 500),
                'created_at' => now(),
                'completed_at' => now(),
            ], [
                'wp_status_before' => $this->observedStatus($context->articleId()),
                'detail' => $detail !== [] ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
            ]));
        } catch (\Throwable $e) {
            $this->reportFailure('skipped', $operation, $e);
        }
    }

    public function recordBlocked(
        string $operation,
        ?WordPressExecutionContext $context,
        string $reason,
        ?string $correlationId,
    ): void {
        try {
            WordPressSideEffectAttempt::query()->create([
                'operation' => $operation,
                'origin' => $context?->origin() ?? 'missing',
                'correlation_id' => $correlationId ?? (string) Str::uuid(),
                'automation_execution_id' => $context instanceof AutomationWordPressContext
                    ? $context->automationExecutionId
                    : null,
                'automation_node_execution_id' => $context instanceof AutomationWordPressContext
                    ? $context->automationNodeExecutionId
                    : null,
                'user_id' => $context instanceof ManualWordPressContext ? $context->userId : null,
                'article_id' => $context?->articleId(),
                'site_id' => $context?->siteId(),
                'idempotency_key' => $context instanceof AutomationWordPressContext
                    ? $context->idempotencyKey
                    : null,
                'status' => 'blocked',
                'blocked_reason' => mb_substr($reason, 0, 500),
                'created_at' => now(),
                'completed_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $this->reportFailure('blocked', $operation, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function contextAttributes(string $operation, WordPressExecutionContext $context): array
    {
        return [
            'operation' => $operation,
            'origin' => $context->origin(),
            'correlation_id' => $context->correlationId(),
            'automation_execution_id' => $context instanceof AutomationWordPressContext
                ? $context->automationExecutionId
                : null,
            'automation_node_execution_id' => $context instanceof AutomationWordPressContext
                ? $context->automationNodeExecutionId
                : null,
            'user_id' => $context instanceof ManualWordPressContext ? $context->userId : null,
            'article_id' => $context->articleId(),
            'site_id' => $context->siteId(),
            'idempotency_key' => $context instanceof AutomationWordPressContext
                ? $context->idempotencyKey
                : ($context instanceof ManualWordPressContext ? $context->requestId : null),
        ];
    }

    /**
     * @param  array{http_status?: int|null, wp_status_after?: string|null, detail?: array<string, mixed>|null}  $outcome
     * @return array<string, mixed>
     */
    private function outcomeColumns(array $outcome): array
    {
        return [
            'http_status' => isset($outcome['http_status']) ? (int) $outcome['http_status'] : null,
            'wp_status_after' => isset($outcome['wp_status_after']) && $outcome['wp_status_after'] !== ''
                ? mb_substr((string) $outcome['wp_status_after'], 0, 32)
                : null,
            'detail' => isset($outcome['detail']) && is_array($outcome['detail']) && $outcome['detail'] !== []
                ? json_encode($outcome['detail'], JSON_UNESCAPED_UNICODE)
                : null,
        ];
    }

    /**
     * Optional columns are written only when the column exists and the value is known.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $optional
     * @return array<string, mixed>
     */
    private function withOptional(array $base, array $optional): array
    {
        foreach ($optional as $column => $value) {
            if ($value !== null && $this->hasColumn($column)) {
                $base[$column] = $value;
            }
        }

        return $base;
    }

    private function observedStatus(?int $articleId): ?string
    {
        if ($articleId === null || $articleId <= 0 || ! $this->hasColumn('wp_status_before')) {
            return null;
        }
        try {
            $status = WordpressArticleLink::query()->where('article_id', $articleId)->value('observed_post_status');
        } catch (\Throwable) {
            return null;
        }

        return is_string($status) && $status !== '' ? mb_substr($status, 0, 32) : null;
    }

    private function hasColumn(string $column): bool
    {
        if (! array_key_exists($column, self::$columns)) {
            try {
                self::$columns[$column] = Schema::connection('omi_seo_ai')->hasColumn('wordpress_side_effect_attempts', $column);
            } catch (\Throwable) {
                self::$columns[$column] = false;
            }
        }

        return self::$columns[$column];
    }

    private function reportFailure(string $stage, string $ref, \Throwable $e): void
    {
        if (self::$failureReported) {
            return;
        }
        self::$failureReported = true;
        RuntimeLogger::warning('wordpress.side_effect_ledger_write_failed', [
            'stage' => $stage,
            'ref' => $ref,
            'error' => mb_substr($e->getMessage(), 0, 300),
        ]);
    }
}
