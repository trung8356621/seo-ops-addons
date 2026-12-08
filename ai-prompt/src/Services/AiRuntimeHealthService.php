<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services;

use Omnichannel\Addons\AiPrompt\DataTransfer\AiFailureDecision;
use Omnichannel\Addons\AiPrompt\DataTransfer\RoutedAiCandidate;
use Omnichannel\Addons\AiPrompt\Models\AiRuntimeHealthState;
use Omnichannel\Addons\AiPrompt\Models\SeoAiModel;
use Omnichannel\Addons\AiPrompt\Support\AiFailureClass;
use Omnichannel\Addons\AiPrompt\Support\AiFailureScope;
use Omnichannel\Addons\AiPrompt\Support\AiExecutionProfile;
use Omnichannel\Addons\AiPrompt\Support\AiModelArea;
use Omnichannel\Addons\AiPrompt\Support\AiRoutesExhaustionClassifier;
use Omnichannel\Addons\AiPrompt\Support\AiRuntimeHealthStatus;
use App\Models\ApiConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AiRuntimeHealthService
{
    public const CONNECTION_NAME = 'mysql';

    public const COOLDOWN_MINUTES = 3;

    /** Exclusive half-open window after connection cooldown expires (shared across workers). */
    public const CONNECTION_PROBE_SECONDS = 45;

    private const DEGRADED_THRESHOLD = 3;

    /**
     * Consecutive no-response timeouts on one connection (any model) before a bounded connection
     * cooldown. Reset by any success on the connection; recovery via the shared half-open probe.
     */
    public const TRANSPORT_TIMEOUT_CONNECTION_THRESHOLD = 2;

    private const UNAVAILABLE_THRESHOLD = 5;

    /** @var array<int, \Illuminate\Support\Carbon> */
    private static array $runtimeSuppressedFreeLanes = [];

    /**
     * Half-open probes won by this process, keyed "{userId}:{connectionId}" → exclusive-until + route.
     *
     * @var array<string, array{until: string, route: string}>
     */
    private static array $heldConnectionProbes = [];

    /**
     * Request-/cooldown-scoped paid suppress keyed by "{connectionId}:{profile}".
     * Blocks text.longform paid on a connection without disabling text.reasoning.
     *
     * @var array<string, \Illuminate\Support\Carbon>
     */
    private static array $runtimeProfilePaidBudgetBlocks = [];

    public static function clearSuppressedFreeLanes(): void
    {
        self::$runtimeSuppressedFreeLanes = [];
    }

    public static function clearHeldConnectionProbes(): void
    {
        self::$heldConnectionProbes = [];
    }

    public static function clearProfilePaidBudgetBlocks(): void
    {
        self::$runtimeProfilePaidBudgetBlocks = [];
    }

    public function __construct(
        private readonly ?AiRuntimeHealthNotificationPublisher $notifications = null,
    ) {}

    public function skipReason(int $userId, RoutedAiCandidate $candidate): ?string
    {
        // SSOT: api_connections.paid_locked only (paid lane). Free candidates ignore this.
        // Deprecated: ai_runtime_health_states.paid_locked is observability — not enforcement.
        if ($candidate->isFree === false && $this->connectionPaidLaneLocked($candidate->connection)) {
            return 'connection_paid_locked';
        }

        // Profile-scoped paid budget suppression is owned by AiRouteCapacityPolicy
        // (ProfileBudgetSuppressionRule) — not connection-global health skip.

        // Per-connection Free Pool circuit breaker (hard-lock / daily quota / resync / probe / model quarantine).
        if ($candidate->isFree) {
            $poolSkip = (new OpenRouterFreePoolHealthService())->skipReasonForCandidate($candidate);
            if ($poolSkip !== null) {
                return $poolSkip;
            }
        }

        // Connection-level free lane suppression (e.g. OpenRouter free-tier daily quota exhausted)
        if ($candidate->isFree && $this->isConnectionFreeLaneSuppressed($candidate->connection)) {
            return 'free_lane_suppressed';
        }

        if (! $this->tableReady()) {
            return null;
        }

        $connectionId = (int) $candidate->connection->id;
        $connectionHealth = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId);

        if ($connectionHealth !== null) {
            if ($connectionHealth->health_status === AiRuntimeHealthStatus::ConnectionLocked->value) {
                return 'connection_locked';
            }

            if ($this->isOnCooldown($connectionHealth)) {
                if ($this->isLegacyRateLimitedConnectionCooldown($connectionHealth)) {
                    $this->neutralizeLegacyRateLimitedConnectionCooldown($connectionHealth);
                } else {
                    return 'connection_cooldown';
                }
            }

            // After cooldown expires: one shared probe across workers; others stay suppressed.
            if ($this->connectionNeedsHalfOpenProbe($connectionHealth)
                && ! $this->claimConnectionProbe($userId, $connectionId, $connectionHealth, $candidate->physicalRouteKey())) {
                return 'connection_cooldown';
            }
        }

        $modelId = $candidate->seoAiModelId;
        if ($modelId !== null) {
            $modelHealth = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_MODEL, $modelId);
            if ($modelHealth !== null) {
                if ($modelHealth->health_status === AiRuntimeHealthStatus::Unavailable->value) {
                    return 'model_unavailable';
                }

                if ($this->isOnCooldown($modelHealth)) {
                    return 'model_cooldown';
                }
            }
        }

        return null;
    }

    public function recordSuccess(int $userId, RoutedAiCandidate $candidate): void
    {
        if ($candidate->isFree) {
            (new OpenRouterFreePoolHealthService())->recordSuccess($candidate);
        }

        if (! $this->tableReady()) {
            return;
        }

        $now = now();
        $connectionId = (int) $candidate->connection->id;

        $this->mutateSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId, $connectionId, function (AiRuntimeHealthState $row) use ($now, $userId): void {
            $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
            $row->total_attempts++;
            $row->success_count++;
            $row->consecutive_failures = 0;
            $row->last_success_at = $now;
            $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
            $counts['consecutive_connection'] = 0;
            $counts['consecutive_paid_lane'] = 0;
            $counts['consecutive_transport_timeout'] = 0;
            $row->failure_counts = $counts;
            if (! $row->manual_unlock_required && ! $row->paid_locked) {
                $row->health_status = AiRuntimeHealthStatus::Healthy->value;
                $row->cooldown_until = null;
            }
            $this->clearConnectionProbeState($row);
            $this->maybeNotifyRecovery($userId, $row, $previous);
        });

        if ($candidate->seoAiModelId !== null) {
            $this->mutateSubject(
                $userId,
                AiRuntimeHealthState::SUBJECT_MODEL,
                (int) $candidate->seoAiModelId,
                $connectionId,
                function (AiRuntimeHealthState $row) use ($now, $candidate, $userId): void {
                    $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
                    $row->total_attempts++;
                    $row->success_count++;
                    $row->consecutive_failures = 0;
                    $row->last_success_at = $now;
                    // Success recovers hard Unavailable too (probe / post-repair path).
                    $row->health_status = AiRuntimeHealthStatus::Healthy->value;
                    $row->cooldown_until = null;
                    $this->updateModelLastError($candidate, null);
                    $this->maybeNotifyRecovery($userId, $row, $previous, $candidate);
                },
            );
        }
    }

    public function recordFailure(int $userId, RoutedAiCandidate $candidate, AiFailureDecision $decision): void
    {
        $this->maybeRefreshCatalogOnStrongStale($userId, $candidate, $decision);

        if ($candidate->isFree) {
            $this->recordFreePoolHealthFailure($userId, $candidate, $decision);
        }

        if (! $decision->affectsRuntimeHealth) {
            return;
        }

        if (! $this->tableReady()) {
            return;
        }

        $now = now();
        $connectionId = (int) $candidate->connection->id;
        $errorCode = $decision->errorCode ?? ($decision->httpStatus !== null ? (string) $decision->httpStatus : null);

        if ($decision->suppressConnectionFree
            || $decision->scope === AiFailureScope::ConnectionFree
            || $decision->category === AiFailureClass::DailyFreeQuotaExhausted
        ) {
            $this->suppressConnectionFreeLane($candidate->connection, $decision);

            // Observability: mutate connection subject for failure counts, but do NOT lock connection, do NOT lock paid lane, do NOT cooldown connection.
            $this->mutateSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId, $connectionId, function (AiRuntimeHealthState $row) use ($decision, $now, $errorCode, $userId): void {
                $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
                $this->incrementFailureCounters($row, $errorCode, $decision, $now);
                $this->maybeNotifyFailure($userId, $row, $previous, $decision);
            });

            // CRITICAL: DO NOT mark model cooldown on SUBJECT_MODEL!
            // Requirement 2: KHÔNG mark từng physical model cooldown.
            return;
        }

        $applyConnectionPaidLock = false;
        $applyProfilePaidBudgetBlock = false;
        $this->mutateSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId, $connectionId, function (AiRuntimeHealthState $row) use ($decision, $now, $errorCode, $userId, &$applyConnectionPaidLock, &$applyProfilePaidBudgetBlock): void {
            $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
            $this->incrementFailureCounters($row, $errorCode, $decision, $now);
            $this->bumpScopedConsecutiveCounters($row, $decision);

            // Hard lock only when classifier requests it (credential / account). Soft
            // connection failures (relay / gateway) stay on bounded cooldown — never escalate
            // to ConnectionLocked via consecutive counters alone.
            if ($decision->lockConnection) {
                $row->health_status = AiRuntimeHealthStatus::ConnectionLocked->value;
                $row->manual_unlock_required = true;
                $this->clearConnectionProbeState($row);
            } elseif ($decision->lockConnectionPaid
                || (($this->scopedConsecutive($row, 'consecutive_paid_lane') >= self::DEGRADED_THRESHOLD)
                    && $decision->lockConnectionPaid)) {
                // Observability only — authoritative paid lock is api_connections via ConnectionPaidLockService.
                // Only when lockConnectionPaid (BillingExhausted). Request-scoped budget must not land here.
                $row->health_status = AiRuntimeHealthStatus::BudgetLimited->value;
                $row->paid_locked = true; // deprecated mirror; not used for route enforcement
                $row->manual_unlock_required = true;
                $applyConnectionPaidLock = true;
            } elseif ($decision->category === AiFailureClass::InsufficientBudgetForRequest) {
                // Profile-scoped only — do not mark connection paid_locked.
                $row->health_status = $this->degradedOrExisting($row)->value;
                $applyProfilePaidBudgetBlock = true;
            } elseif ($decision->applyCooldown && $this->cooldownAppliesToConnection($decision)) {
                // Model-scoped transient/429 must not cooldown the whole connection —
                // sibling models on the same connection must still be tried in-route.
                $minutes = self::COOLDOWN_MINUTES;
                $consecutive = $this->scopedConsecutive($row, 'consecutive_connection');
                if ($consecutive >= self::DEGRADED_THRESHOLD) {
                    $minutes = min(15, self::COOLDOWN_MINUTES * $consecutive);
                }
                $row->cooldown_until = now()->addMinutes($minutes);
                $row->health_status = $this->degradedOrExisting($row)->value;
                $this->clearConnectionProbeState($row);
            }

            if ($decision->errorCode === AiProviderFailureClassifier::TRANSPORT_TIMEOUT_CODE && ! $decision->lockConnection) {
                $this->clearConnectionProbeState($row);
                $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
                $timeouts = (int) ($counts['consecutive_transport_timeout'] ?? 0) + 1;
                $counts['consecutive_transport_timeout'] = $timeouts;
                if ($timeouts >= self::TRANSPORT_TIMEOUT_CONNECTION_THRESHOLD) {
                    // Escalate to a soft connection cooldown; last_scope=connection lets the
                    // half-open probe reopen it after expiry. Never a hard lock / disable.
                    $counts['last_scope'] = AiFailureScope::Connection->value;
                    $row->cooldown_until = now()->addMinutes(self::COOLDOWN_MINUTES);
                    $row->health_status = $this->degradedOrExisting($row)->value;
                }
                $row->failure_counts = $counts;
            }

            $this->maybeNotifyFailure($userId, $row, $previous, $decision);
        });

        if ($applyConnectionPaidLock) {
            app(ConnectionPaidLockService::class)->addReason(
                $candidate->connection,
                \Omnichannel\Addons\AiPrompt\Support\PaidLockReason::BudgetLimited,
            );
            $candidate->connection->refresh();
        }

        if ($applyProfilePaidBudgetBlock) {
            $this->suppressConnectionPaidForProfile($candidate);
        }

        if ($decision->category === AiFailureClass::BillingExhausted
            || $decision->category === AiFailureClass::InsufficientBudgetForRequest
        ) {
            try {
                app(\Omnichannel\Addons\AiPrompt\Services\RouteCapacity\AiRouteCapacityPolicy::class)
                    ->invalidateBalance((int) $candidate->connection->id);
            } catch (\Throwable) {
                \Omnichannel\Addons\AiPrompt\Services\RouteCapacity\AiProviderBalanceSnapshotCache::clear();
            }
        }

        if ($candidate->seoAiModelId !== null) {
            $this->mutateSubject(
                $userId,
                AiRuntimeHealthState::SUBJECT_MODEL,
                (int) $candidate->seoAiModelId,
                $connectionId,
                function (AiRuntimeHealthState $row) use ($decision, $now, $errorCode, $userId, $candidate): void {
                    $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
                    $this->incrementFailureCounters($row, $errorCode, $decision, $now);

                    if ($decision->markModelUnavailable || $decision->category === AiFailureClass::ModelNotFound) {
                        $row->health_status = AiRuntimeHealthStatus::Unavailable->value;
                    } elseif ($decision->applyCooldown && ! $this->cooldownAppliesToConnection($decision)) {
                        // Connection-scoped cooldown already suppresses every model on the connection —
                        // do not also poison the physical model (blocks half-open probe recovery).
                        $row->cooldown_until = now()->addMinutes(self::COOLDOWN_MINUTES);
                        // Soft/transient failures stay Degraded — never permanent Unavailable.
                        $row->health_status = $this->statusAfterProviderFailure($row, $decision)->value;
                    } else {
                        $row->health_status = $this->statusAfterProviderFailure($row, $decision)->value;
                    }

                    $this->updateModelLastError($candidate, $decision);
                    $this->maybeNotifyFailure($userId, $row, $previous, $decision, $candidate);
                },
            );
        }
    }

    public function unlockConnection(int $userId, int $connectionId): void
    {
        if (! $this->tableReady()) {
            return;
        }

        $row = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId);
        if ($row === null) {
            return;
        }

        $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
        $row->health_status = AiRuntimeHealthStatus::Healthy->value;
        $row->manual_unlock_required = false;
        $row->paid_locked = false; // deprecated mirror
        $row->cooldown_until = null;
        $row->save();
        $this->clearConnectionBudgetLockReason($connectionId);
        $this->maybeNotifyRecovery($userId, $row, $previous);
    }

    /**
     * Clear connection locks for every routing owner that recorded health on this API connection.
     * Used after credentials are fixed — owner user_id on health rows can diverge from auth().
     */
    public function unlockConnectionForApiConnection(int $connectionId): int
    {
        if (! $this->tableReady() || $connectionId <= 0) {
            return 0;
        }

        $cleared = 0;
        $rows = AiRuntimeHealthState::query()
            ->where('subject_type', AiRuntimeHealthState::SUBJECT_CONNECTION)
            ->where(function ($query) use ($connectionId): void {
                $query->where('subject_id', $connectionId)
                    ->orWhere('api_connection_id', $connectionId);
            })
            ->get();

        foreach ($rows as $row) {
            $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
            $needsClear = $row->health_status === AiRuntimeHealthStatus::ConnectionLocked->value
                || $row->manual_unlock_required
                || $row->paid_locked
                || $row->cooldown_until !== null;
            if (! $needsClear) {
                continue;
            }
            $row->health_status = AiRuntimeHealthStatus::Healthy->value;
            $row->manual_unlock_required = false;
            $row->paid_locked = false; // deprecated mirror
            $row->cooldown_until = null;
            $row->save();
            $cleared++;
            $this->maybeNotifyRecovery((int) $row->user_id, $row, $previous);
        }

        $this->clearConnectionBudgetLockReason($connectionId);

        return $cleared;
    }

    public function enablePaidRoutes(int $userId, int $connectionId): void
    {
        // Authoritative: remove budget_limited from api_connections (keeps manual_free_only).
        $this->clearConnectionBudgetLockReason($connectionId);

        if (! $this->tableReady()) {
            return;
        }

        $row = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId);
        if ($row === null) {
            return;
        }

        $previous = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
        $row->paid_locked = false; // deprecated mirror
        if ($row->health_status === AiRuntimeHealthStatus::BudgetLimited->value) {
            $row->health_status = AiRuntimeHealthStatus::Healthy->value;
            $row->manual_unlock_required = false;
        }
        $row->save();
        $this->maybeNotifyRecovery($userId, $row, $previous);
    }

    /**
     * Configured connections LEFT JOIN health state (unused → No data).
     *
     * @return list<array<string, mixed>>
     */
    public function connectionHealthRows(int $userId): array
    {
        $healthById = [];
        if ($this->tableReady()) {
            foreach (AiRuntimeHealthState::query()
                ->where('user_id', $userId)
                ->where('subject_type', AiRuntimeHealthState::SUBJECT_CONNECTION)
                ->get() as $row) {
                $healthById[(int) $row->subject_id] = $row;
            }
        }

        $out = [];
        $seen = [];
        foreach (app(AiModelPriorityService::class)->aiConnections($userId) as $connection) {
            $id = (int) $connection->id;
            $seen[$id] = true;
            $row = $healthById[$id] ?? null;
            $out[] = $this->presentConnectionRow($connection, $row);
        }

        foreach ($healthById as $id => $row) {
            if (isset($seen[$id])) {
                continue;
            }
            $connection = $row->apiConnection;
            $out[] = $this->presentConnectionRow($connection, $row, $id);
        }

        return $out;
    }

    /**
     * Configured area-enabled models LEFT JOIN health state (unused → No data).
     *
     * @return list<array<string, mixed>>
     */
    public function modelHealthRows(int $userId): array
    {
        $healthById = [];
        if ($this->tableReady()) {
            foreach (AiRuntimeHealthState::query()
                ->where('user_id', $userId)
                ->where('subject_type', AiRuntimeHealthState::SUBJECT_MODEL)
                ->get() as $row) {
                $healthById[(int) $row->subject_id] = $row;
            }
        }

        $priorities = app(AiModelPriorityService::class);
        $out = [];
        $seen = [];
        foreach ([
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::TextFast,
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::TextLongform,
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::TextReasoning,
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::Image,
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::Video,
        ] as $area) {
            foreach ($priorities->areaEnabledModels($userId, $area) as $model) {
                $id = (int) $model->id;
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $out[] = $this->presentModelRow($model, $healthById[$id] ?? null, $this->areaDisplayLabel($area));
            }
        }

        foreach ($healthById as $id => $row) {
            if (isset($seen[$id])) {
                continue;
            }
            $model = SeoAiModel::query()->with('apiConnection')->find($id);
            $out[] = $this->presentModelRow($model, $row, null);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentConnectionRow(
        ?\App\Models\ApiConnection $connection,
        ?AiRuntimeHealthState $row,
        ?int $fallbackId = null,
    ): array {
        $id = $connection !== null ? (int) $connection->id : (int) ($fallbackId ?? $row?->subject_id ?? 0);
        // Prefer health row keyed by connection owner; fall back to any lock on this connection.
        if ($row === null && $connection !== null && $this->tableReady()) {
            $ownerId = app(AiRoutingOwnerResolver::class)->forConnection($connection);
            if ($ownerId > 0) {
                $row = $this->findSubject($ownerId, AiRuntimeHealthState::SUBJECT_CONNECTION, $id);
            }
            if ($row === null) {
                $row = AiRuntimeHealthState::query()
                    ->where('subject_type', AiRuntimeHealthState::SUBJECT_CONNECTION)
                    ->where('subject_id', $id)
                    ->where(function ($query): void {
                        $query->where('health_status', AiRuntimeHealthStatus::ConnectionLocked->value)
                            ->orWhere('manual_unlock_required', true)
                            ->orWhere('paid_locked', true);
                    })
                    ->orderByDesc('updated_at')
                    ->first();
            }
        }
        $status = $row !== null
            ? (AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData)
            : AiRuntimeHealthStatus::NoData;

        return [
            'connection_id' => $id,
            'connection_name' => $connection !== null ? (string) $connection->name : '#'.$id,
            'provider' => $connection !== null ? (string) $connection->provider : '',
            'health_status' => $status->value,
            'health_label' => $status->label(),
            'paid_locked' => (bool) ($row?->paid_locked ?? false), // deprecated mirror; SSOT is api_connections
            'paid_lock_reasons' => $connection !== null
                ? app(ConnectionPaidLockService::class)->reasonValues($connection)
                : [],
            'connection_paid_locked' => $connection !== null
                ? app(ConnectionPaidLockService::class)->isPaidLocked($connection)
                : false,
            'manual_unlock_required' => (bool) ($row?->manual_unlock_required ?? false),
            'success_count' => (int) ($row?->success_count ?? 0),
            'failure_count' => (int) ($row?->failure_count ?? 0),
            'last_failure_class' => $row?->last_failure_class,
            'last_error_code' => $row?->last_error_code,
            'last_failure_message' => $row?->last_failure_message,
            'consecutive_failures' => (int) ($row?->consecutive_failures ?? 0),
            'last_success_at' => $row?->last_success_at?->format('H:i'),
            'last_success_at_raw' => $row?->last_success_at?->toIso8601String(),
            'action' => $row !== null ? $this->connectionAction($row) : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentModelRow(
        ?SeoAiModel $model,
        ?AiRuntimeHealthState $row,
        ?string $areaLabel,
    ): array {
        $id = $model !== null ? (int) $model->id : (int) ($row?->subject_id ?? 0);
        $connection = $model?->apiConnection ?? $row?->apiConnection;
        $status = $row !== null
            ? (AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData)
            : AiRuntimeHealthStatus::NoData;

        return [
            'model_id' => $id,
            'model_name' => $model !== null ? (string) ($model->display_name ?: $model->raw_model_name) : '#'.$id,
            'raw_model_name' => $model !== null ? (string) $model->raw_model_name : '',
            'provider' => $connection !== null ? (string) $connection->provider : '',
            'connection_name' => $connection !== null ? (string) $connection->name : '',
            'area_label' => $areaLabel ?? '—',
            'health_status' => $status->value,
            'health_label' => $status->label(),
            'success_count' => (int) ($row?->success_count ?? 0),
            'failure_count' => (int) ($row?->failure_count ?? 0),
            'consecutive_failures' => (int) ($row?->consecutive_failures ?? 0),
            'last_failure_class' => $row?->last_failure_class,
            'last_error_code' => $row?->last_error_code,
            'last_success_at' => $row?->last_success_at?->format('d/m H:i'),
            'last_success_at_raw' => $row?->last_success_at?->toIso8601String(),
        ];
    }

    private function areaDisplayLabel(\Omnichannel\Addons\AiPrompt\Support\AiModelArea $area): string
    {
        return match ($area) {
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::TextFast => 'Fast Text',
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::TextLongform => 'Long-form Text',
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::TextReasoning => 'Reasoning Text',
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::Image => 'Image',
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::Video => 'Video',
            \Omnichannel\Addons\AiPrompt\Support\AiModelArea::Decision => 'Decision Models',
            default => $area->value,
        };
    }

    private function tableReady(): bool
    {
        try {
            return Schema::connection($this->connectionName())->hasTable('ai_runtime_health_states');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Authoritative paid-lane lock on api_connections (manual_free_only and/or budget_limited).
     * Re-reads by id so mid-run locks applied via a sibling candidate instance are visible
     * when PRIMARY and SECONDARY lanes hold distinct DTO connection objects.
     */
    private function recordFreePoolHealthFailure(
        int $userId,
        RoutedAiCandidate $candidate,
        AiFailureDecision $decision,
    ): void {
        $pool = new OpenRouterFreePoolHealthService();
        $eligible = $this->estimateEligibleFreePoolSize($userId, $candidate);
        $pool->recordQualifyingFailure($userId, $candidate, $decision, $eligible);
    }

    private function maybeRefreshCatalogOnStrongStale(
        int $userId,
        RoutedAiCandidate $candidate,
        AiFailureDecision $decision,
    ): void {
        try {
            $catalog = function_exists('app') && app()->bound(AiModelCatalogFreshnessService::class)
                ? app(AiModelCatalogFreshnessService::class)
                : new AiModelCatalogFreshnessService();
            $catalog->onStrongStaleModelError($candidate->connection, $decision, $userId);
        } catch (\Throwable) {
        }
    }

    private function estimateEligibleFreePoolSize(int $userId, RoutedAiCandidate $candidate): int
    {
        try {
            $members = (new OpenRouterFreePoolService())->runtimeMembers($userId, AiModelArea::FreeModels);
            $connectionId = (int) $candidate->connection->id;
            $profile = AiExecutionProfile::tryFrom($candidate->profile);
            $count = 0;
            foreach ($members as $model) {
                if (! $model instanceof SeoAiModel) {
                    continue;
                }
                if ((int) $model->api_connection_id !== $connectionId) {
                    continue;
                }
                if ((string) ($model->status ?? '') === SeoAiModel::STATUS_INACTIVE) {
                    continue;
                }
                if (Schema::hasColumn('seo_ai_models', 'is_hidden') && (bool) ($model->is_hidden ?? false)) {
                    continue;
                }
                if ($profile !== null) {
                    $caps = app(ModelCapabilityRegistry::class);
                    if (! $caps->satisfiesAll(
                        $candidate->connection,
                        (string) $model->raw_model_name,
                        $profile->requiredCapabilityKeys(),
                    )) {
                        continue;
                    }
                }
                $count++;
            }

            return max(0, $count);
        } catch (\Throwable) {
            return 0;
        }
    }

    private function connectionPaidLaneLocked(ApiConnection $connection): bool
    {
        $id = (int) $connection->id;
        if ($id <= 0) {
            return (bool) ($connection->getAttribute('paid_locked') ?? false);
        }

        try {
            if (! Schema::connection($connection->getConnectionName() ?: $this->connectionName())
                ->hasColumn('api_connections', 'paid_locked')) {
                return false;
            }
            $fresh = ApiConnection::query()->find($id);
            if ($fresh instanceof ApiConnection) {
                $locked = (bool) ($fresh->getAttribute('paid_locked') ?? false);
                $connection->setAttribute('paid_locked', $locked);
                if (array_key_exists('paid_lock_reasons', $fresh->getAttributes())) {
                    $connection->setAttribute('paid_lock_reasons', $fresh->getAttribute('paid_lock_reasons'));
                }

                return $locked;
            }
        } catch (\Throwable) {
        }

        return (bool) ($connection->getAttribute('paid_locked') ?? false);
    }

    /**
     * Suppress paid lane for one execution profile on a connection (not global provider disable).
     */
    public function suppressConnectionPaidForProfile(RoutedAiCandidate $candidate): void
    {
        if ($candidate->isFree) {
            return;
        }

        $profile = trim((string) $candidate->profile);
        if ($profile === '') {
            return;
        }

        $key = ((int) $candidate->connection->id).':'.$profile;
        self::$runtimeProfilePaidBudgetBlocks[$key] = now()->addMinutes(self::COOLDOWN_MINUTES);
    }

    /**
     * Profile-scoped paid budget suppress lookup for {@see ProfileBudgetSuppressionRule}.
     */
    public function paidProfileBudgetSkipReason(RoutedAiCandidate $candidate): ?string
    {
        if ($candidate->isFree) {
            return null;
        }

        $profile = trim((string) $candidate->profile);
        if ($profile === '') {
            return null;
        }

        $key = ((int) $candidate->connection->id).':'.$profile;
        $until = self::$runtimeProfilePaidBudgetBlocks[$key] ?? null;
        if ($until === null) {
            return null;
        }

        if ($until->isPast()) {
            unset(self::$runtimeProfilePaidBudgetBlocks[$key]);

            return null;
        }

        return 'connection_paid_profile_budget_limited';
    }

    private function clearConnectionBudgetLockReason(int $connectionId): void
    {
        if ($connectionId <= 0) {
            return;
        }

        $connection = ApiConnection::query()->find($connectionId);
        if (! $connection instanceof ApiConnection) {
            return;
        }

        app(ConnectionPaidLockService::class)->removeReason(
            $connection,
            \Omnichannel\Addons\AiPrompt\Support\PaidLockReason::BudgetLimited,
        );
    }

    private function connectionName(): string
    {
        return (string) config('database.core_connection', self::CONNECTION_NAME);
    }

    private function findSubject(int $userId, string $subjectType, int $subjectId): ?AiRuntimeHealthState
    {
        return AiRuntimeHealthState::query()
            ->where('user_id', $userId)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->first();
    }

    /**
     * @param  callable(AiRuntimeHealthState): void  $mutator
     */
    private function mutateSubject(
        int $userId,
        string $subjectType,
        int $subjectId,
        ?int $connectionId,
        callable $mutator,
    ): void {
        if ($userId <= 0) {
            logger()->warning('AI runtime health skipped: missing owner user_id', [
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'api_connection_id' => $connectionId,
            ]);

            return;
        }

        DB::connection($this->connectionName())->transaction(function () use ($userId, $subjectType, $subjectId, $connectionId, $mutator): void {
            $row = AiRuntimeHealthState::query()
                ->lockForUpdate()
                ->firstOrCreate(
                    [
                        'user_id' => $userId,
                        'subject_type' => $subjectType,
                        'subject_id' => $subjectId,
                    ],
                    [
                        'api_connection_id' => $connectionId,
                        'health_status' => AiRuntimeHealthStatus::NoData->value,
                    ],
                );

            if ($connectionId !== null && $row->api_connection_id === null) {
                $row->api_connection_id = $connectionId;
            }

            $mutator($row);
            $row->save();
        });
    }

    private function incrementFailureCounters(
        AiRuntimeHealthState $row,
        ?string $errorCode,
        AiFailureDecision $decision,
        \Illuminate\Support\Carbon $now,
    ): void {
        $row->total_attempts++;
        $row->failure_count++;
        $row->consecutive_failures++;
        $row->last_failure_at = $now;
        $row->last_error_code = $errorCode;
        $row->last_failure_class = $decision->category->value;
        $row->last_failure_message = $decision->safeMessage;

        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
        if ($errorCode !== null && $errorCode !== '') {
            $counts[$errorCode] = (int) ($counts[$errorCode] ?? 0) + 1;
        }
        // Persist scope/category so legacy RateLimited connection cooldown can be reconciled safely.
        $counts['last_scope'] = $decision->scope->value;
        $counts['last_category'] = $decision->category->value;
        $counts['last_http_status'] = $decision->httpStatus;
        $row->failure_counts = $counts;
    }

    private function bumpScopedConsecutiveCounters(AiRuntimeHealthState $row, AiFailureDecision $decision): void
    {
        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
        if ($decision->scope === AiFailureScope::Model || $decision->scope === AiFailureScope::System) {
            $row->failure_counts = $counts;

            return;
        }
        if ($decision->lockConnectionPaid || $decision->scope === AiFailureScope::ConnectionPaid) {
            $counts['consecutive_paid_lane'] = (int) ($counts['consecutive_paid_lane'] ?? 0) + 1;
            // Paid-lane failure must not inflate connection breaker.
        } elseif ($decision->lockConnection || $decision->scope === AiFailureScope::Connection) {
            $counts['consecutive_connection'] = (int) ($counts['consecutive_connection'] ?? 0) + 1;
        }
        $row->failure_counts = $counts;
    }

    private function scopedConsecutive(AiRuntimeHealthState $row, string $key): int
    {
        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];

        return (int) ($counts[$key] ?? 0);
    }

    private function statusFromConsecutiveFailures(AiRuntimeHealthState $row): AiRuntimeHealthStatus
    {
        if (AiRoutesExhaustionClassifier::isSoftProviderFailureClass((string) ($row->last_failure_class ?? ''))) {
            return AiRuntimeHealthStatus::Degraded;
        }

        if ($row->consecutive_failures >= self::UNAVAILABLE_THRESHOLD) {
            return AiRuntimeHealthStatus::Unavailable;
        }

        if ($row->consecutive_failures >= self::DEGRADED_THRESHOLD) {
            return AiRuntimeHealthStatus::Degraded;
        }

        return AiRuntimeHealthStatus::Degraded;
    }

    private function statusAfterProviderFailure(AiRuntimeHealthState $row, AiFailureDecision $decision): AiRuntimeHealthStatus
    {
        if (AiRoutesExhaustionClassifier::isSoftProviderFailureClass($decision->category->value)
            || $decision->applyCooldown) {
            return AiRuntimeHealthStatus::Degraded;
        }

        return $this->statusFromConsecutiveFailures($row);
    }

    /**
     * Earliest future cooldown among candidates (model or connection). Null if none.
     *
     * @param  list<RoutedAiCandidate>  $candidates
     */
    public function nextAvailableAt(int $userId, array $candidates): ?\Illuminate\Support\Carbon
    {
        if (! $this->tableReady() || $candidates === []) {
            return null;
        }

        $earliest = null;
        $now = now();
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof RoutedAiCandidate) {
                continue;
            }
            $connectionId = (int) $candidate->connection->id;
            $connectionHealth = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId);
            if ($connectionHealth !== null && $this->isOnCooldown($connectionHealth) && $connectionHealth->cooldown_until !== null) {
                $until = $connectionHealth->cooldown_until instanceof \Illuminate\Support\Carbon
                    ? $connectionHealth->cooldown_until
                    : \Illuminate\Support\Carbon::parse((string) $connectionHealth->cooldown_until);
                if ($until->gt($now) && ($earliest === null || $until->lt($earliest))) {
                    $earliest = $until->copy();
                }
            }
            $modelId = $candidate->seoAiModelId;
            if ($modelId === null) {
                continue;
            }
            $modelHealth = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_MODEL, (int) $modelId);
            if ($modelHealth !== null && $this->isOnCooldown($modelHealth) && $modelHealth->cooldown_until !== null) {
                $until = $modelHealth->cooldown_until instanceof \Illuminate\Support\Carbon
                    ? $modelHealth->cooldown_until
                    : \Illuminate\Support\Carbon::parse((string) $modelHealth->cooldown_until);
                if ($until->gt($now) && ($earliest === null || $until->lt($earliest))) {
                    $earliest = $until->copy();
                }
            }
        }

        return $earliest;
    }

    /**
     * @param  list<RoutedAiCandidate>  $candidates
     */
    public function retryAfterSeconds(int $userId, array $candidates, int $minimumSeconds = 10, int $maximumSeconds = 300): ?int
    {
        $at = $this->nextAvailableAt($userId, $candidates);
        if ($at === null) {
            return null;
        }
        $seconds = max(0, (int) now()->diffInSeconds($at, false));

        return max($minimumSeconds, min($maximumSeconds, $seconds));
    }

    private function degradedOrExisting(AiRuntimeHealthState $row): AiRuntimeHealthStatus
    {
        $current = AiRuntimeHealthStatus::tryFrom($row->health_status);
        if ($current === AiRuntimeHealthStatus::ConnectionLocked || $current === AiRuntimeHealthStatus::BudgetLimited) {
            return $current;
        }

        return AiRuntimeHealthStatus::Degraded;
    }

    public function isConnectionFreeLaneSuppressed(ApiConnection $connection): bool
    {
        $connectionId = (int) $connection->id;
        if (isset(self::$runtimeSuppressedFreeLanes[$connectionId])) {
            $resetAt = self::$runtimeSuppressedFreeLanes[$connectionId];
            if (now()->lessThan($resetAt)) {
                return true;
            }
            unset(self::$runtimeSuppressedFreeLanes[$connectionId]);
        }

        $meta = $connection->getAttribute('metadata');
        if (! is_array($meta)) {
            return false;
        }

        $until = $meta['free_lane_suppressed_until'] ?? null;
        if (! is_string($until) || $until === '') {
            return false;
        }

        try {
            $resetAt = \Illuminate\Support\Carbon::parse($until);
            if (now()->lessThan($resetAt)) {
                return true;
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    public function suppressConnectionFreeLane(ApiConnection $connection, AiFailureDecision $decision): void
    {
        $connectionId = (int) $connection->id;
        $resetAt = null;
        if ($decision->freeDailyResetAt !== null && $decision->freeDailyResetAt !== '') {
            try {
                $parsed = \Illuminate\Support\Carbon::parse($decision->freeDailyResetAt);
                if ($parsed->isFuture()) {
                    $resetAt = $parsed;
                }
            } catch (\Throwable) {
            }
        }
        if ($resetAt === null && is_string($decision->rateLimitReset) && $decision->rateLimitReset !== '') {
            try {
                $parsed = \Illuminate\Support\Carbon::parse($decision->rateLimitReset);
                if ($parsed->isFuture()) {
                    $resetAt = $parsed;
                }
            } catch (\Throwable) {
            }
        }
        if ($resetAt === null) {
            // Prefer provider evidence; otherwise configurable temporary cooldown — never hard-code marketing day resets.
            $cfg = app(FreePoolResilienceSettingsService::class)->get((int) ($connection->user_id ?? 0));
            $minutes = max(1, (int) $cfg[FreePoolResilienceSettingsService::KEY_FIRST_PROBE_MINUTES]);
            $resetAt = now()->addMinutes($minutes);
        }

        self::$runtimeSuppressedFreeLanes[$connectionId] = $resetAt;

        $meta = is_array($connection->getAttribute('metadata')) ? $connection->getAttribute('metadata') : [];
        $meta['free_lane_suppressed_until'] = $resetAt->toIso8601String();
        $meta['free_daily_reset_at'] = $resetAt->toIso8601String();
        if ($decision->limitSource !== null) {
            $meta['free_tier_daily_limit_source'] = $decision->limitSource;
        }
        if ($decision->rateLimitLimit !== null) {
            $meta['rate_limit_limit'] = $decision->rateLimitLimit;
        }
        if ($decision->rateLimitRemaining !== null) {
            $meta['rate_limit_remaining'] = $decision->rateLimitRemaining;
        }
        if ($decision->rateLimitReset !== null) {
            $meta['rate_limit_reset'] = $decision->rateLimitReset;
        }

        $connection->setAttribute('metadata', $meta);
        if ($connection->exists) {
            try {
                $connection->save();
            } catch (\Throwable) {
            }
        }
    }

    private function isOnCooldown(AiRuntimeHealthState $row): bool
    {
        return $row->cooldown_until !== null && $row->cooldown_until->isFuture();
    }

    private function cooldownAppliesToConnection(AiFailureDecision $decision): bool
    {
        // Rate limits and daily free quotas must never cool down the whole connection — free and paid models
        // often share one OpenRouter key but have different rate-limit buckets.
        if ($decision->category === AiFailureClass::RateLimited
            || $decision->category === AiFailureClass::DailyFreeQuotaExhausted) {
            return false;
        }

        // Paid-lane failures must not cooldown the whole connection (free lane stays usable).
        return $decision->scope === AiFailureScope::Connection;
    }

    /**
     * Soft connection cooldown recovery: after cooldown_until passes, require one shared probe
     * before reopening the connection to all bulk workers.
     */
    private function connectionNeedsHalfOpenProbe(AiRuntimeHealthState $row): bool
    {
        if ($row->manual_unlock_required
            || $row->health_status === AiRuntimeHealthStatus::ConnectionLocked->value
            || $row->health_status === AiRuntimeHealthStatus::BudgetLimited->value
            || $row->health_status === AiRuntimeHealthStatus::Healthy->value
            || $row->health_status === AiRuntimeHealthStatus::NoData->value) {
            return false;
        }

        if ($this->isOnCooldown($row)) {
            return false;
        }

        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
        $scope = (string) ($counts['last_scope'] ?? '');
        if ($scope !== AiFailureScope::Connection->value) {
            return false;
        }

        // Hard-lock categories must not enter half-open via this path.
        $category = (string) ($counts['last_category'] ?? '');
        if (in_array($category, [
            AiFailureClass::CredentialInvalid->value,
            AiFailureClass::AccountRestricted->value,
            AiFailureClass::BillingExhausted->value,
        ], true)) {
            return false;
        }

        return (int) ($counts['consecutive_connection'] ?? 0) > 0
            || $row->cooldown_until !== null
            || $row->last_failure_at !== null;
    }

    /**
     * Atomically claim the half-open probe window. Winner returns true (eligible);
     * other workers keep seeing connection_cooldown until probe resolves or window ends.
     */
    private function claimConnectionProbe(int $userId, int $connectionId, AiRuntimeHealthState $row, string $probeRoute): bool
    {
        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
        $exclusiveUntil = $counts['probe_exclusive_until'] ?? null;
        // Re-entrant for the route that won the probe in this process: routing asks skipReason()
        // several times per execution (planner, lookahead, attempt loop). Without this the planner's
        // lookahead consumed the probe and the attempt loop skipped it → the connection never reopened.
        $held = self::$heldConnectionProbes[$userId.':'.$connectionId] ?? null;
        if (is_array($held) && is_string($exclusiveUntil) && $held['until'] === $exclusiveUntil && $held['route'] === $probeRoute) {
            try {
                if (\Illuminate\Support\Carbon::parse($exclusiveUntil)->isFuture()) {
                    return true;
                }
            } catch (\Throwable) {
            }
        }
        if (is_string($exclusiveUntil) && $exclusiveUntil !== '') {
            try {
                if (\Illuminate\Support\Carbon::parse($exclusiveUntil)->isFuture()) {
                    return false;
                }
            } catch (\Throwable) {
            }
        }

        $claimed = false;
        $this->mutateSubject(
            $userId,
            AiRuntimeHealthState::SUBJECT_CONNECTION,
            $connectionId,
            $connectionId,
            function (AiRuntimeHealthState $fresh) use (&$claimed): void {
                $freshCounts = is_array($fresh->failure_counts) ? $fresh->failure_counts : [];
                $until = $freshCounts['probe_exclusive_until'] ?? null;
                if (is_string($until) && $until !== '') {
                    try {
                        if (\Illuminate\Support\Carbon::parse($until)->isFuture()) {
                            $claimed = false;

                            return;
                        }
                    } catch (\Throwable) {
                    }
                }
                $freshCounts['probe_exclusive_until'] = now()->addSeconds(self::CONNECTION_PROBE_SECONDS)->toIso8601String();
                $freshCounts['probe_claimed_at'] = now()->toIso8601String();
                $fresh->failure_counts = $freshCounts;
                $claimed = true;
            },
        );
        if ($claimed) {
            $fresh = $this->findSubject($userId, AiRuntimeHealthState::SUBJECT_CONNECTION, $connectionId);
            $freshCounts = is_array($fresh?->failure_counts) ? $fresh->failure_counts : [];
            self::$heldConnectionProbes[$userId.':'.$connectionId] = [
                'until' => (string) ($freshCounts['probe_exclusive_until'] ?? ''),
                'route' => $probeRoute,
            ];
        }

        return $claimed;
    }

    private function clearConnectionProbeState(AiRuntimeHealthState $row): void
    {
        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
        unset($counts['probe_exclusive_until'], $counts['probe_claimed_at']);
        $row->failure_counts = $counts;
    }

    /**
     * Pre-fix poison: RateLimited was persisted as connection_cooldown.
     * Do not treat as full-connection block; keep valid 401/402/403 locks intact.
     */
    private function isLegacyRateLimitedConnectionCooldown(AiRuntimeHealthState $row): bool
    {
        if ($row->manual_unlock_required
            || $row->paid_locked
            || $row->health_status === AiRuntimeHealthStatus::ConnectionLocked->value
            || $row->health_status === AiRuntimeHealthStatus::BudgetLimited->value) {
            return false;
        }

        $class = (string) ($row->last_failure_class ?? '');
        if ($class === AiFailureClass::RateLimited->value) {
            return true;
        }

        $counts = is_array($row->failure_counts) ? $row->failure_counts : [];
        $category = (string) ($counts['last_category'] ?? '');

        return $category === AiFailureClass::RateLimited->value;
    }

    private function neutralizeLegacyRateLimitedConnectionCooldown(AiRuntimeHealthState $row): void
    {
        if (! $this->isLegacyRateLimitedConnectionCooldown($row)) {
            return;
        }

        $row->cooldown_until = null;
        if ($row->health_status === AiRuntimeHealthStatus::Degraded->value
            || $row->health_status === AiRuntimeHealthStatus::Unavailable->value) {
            $row->health_status = AiRuntimeHealthStatus::Healthy->value;
        }
        $row->save();
    }

    /**
     * @return array{label: string, action: string}|null
     */
    private function connectionAction(AiRuntimeHealthState $row): ?array
    {
        if ($row->health_status === AiRuntimeHealthStatus::ConnectionLocked->value) {
            return ['label' => 'Enable connection', 'action' => 'unlock_connection'];
        }

        if ($row->paid_locked
            || $row->health_status === AiRuntimeHealthStatus::BudgetLimited->value) {
            return ['label' => 'Enable paid routes', 'action' => 'enable_paid_routes'];
        }

        return null;
    }

    private function updateModelLastError(RoutedAiCandidate $candidate, ?AiFailureDecision $decision): void
    {
        if ($candidate->seoAiModelId === null) {
            return;
        }

        $model = SeoAiModel::query()->find($candidate->seoAiModelId);
        if ($model === null) {
            return;
        }

        if ($decision === null) {
            return;
        }

        $model->update([
            'last_error' => mb_substr($decision->safeMessage, 0, 2000),
        ]);
    }

    private function maybeNotifyFailure(
        int $userId,
        AiRuntimeHealthState $row,
        AiRuntimeHealthStatus $previous,
        AiFailureDecision $decision,
        ?RoutedAiCandidate $candidate = null,
    ): void {
        if ($this->notifications === null) {
            return;
        }

        $current = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
        if ($previous === $current) {
            return;
        }

        $this->notifications->onHealthTransition($userId, $row, $previous, $current, $decision, $candidate);
    }

    private function maybeNotifyRecovery(
        int $userId,
        AiRuntimeHealthState $row,
        AiRuntimeHealthStatus $previous,
        ?RoutedAiCandidate $candidate = null,
    ): void {
        if ($this->notifications === null) {
            return;
        }

        $current = AiRuntimeHealthStatus::tryFrom($row->health_status) ?? AiRuntimeHealthStatus::NoData;
        if ($previous === $current || ! $this->isRecoverableTransition($previous, $current)) {
            return;
        }

        $this->notifications->onHealthRecovered($userId, $row, $previous, $current, $candidate);
    }

    private function isRecoverableTransition(AiRuntimeHealthStatus $previous, AiRuntimeHealthStatus $current): bool
    {
        if ($current !== AiRuntimeHealthStatus::Healthy) {
            return false;
        }

        return in_array($previous, [
            AiRuntimeHealthStatus::Degraded,
            AiRuntimeHealthStatus::Unavailable,
            AiRuntimeHealthStatus::BudgetLimited,
            AiRuntimeHealthStatus::ConnectionLocked,
        ], true);
    }
}
