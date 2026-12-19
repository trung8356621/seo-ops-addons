<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

use Illuminate\Support\Facades\DB;

/**
 * Request accounting for paid/quota-limited providers.
 *
 * Every live provider request is written here (outcome used|failed), and so is every refusal by the guard
 * (outcome refused, 0 requests). Reused evidence costs nothing and is not a ledger row. The guard refuses a run
 * before any request when it would exceed the owner's daily cap for that provider or the provider's own remaining
 * credits (when the account endpoint reported them). Caps: config search-intelligence.api_evidence.daily_requests
 * (per provider, default DEFAULT_DAILY) — a guard against runaway loops, not a billing system.
 */
final class ApiQuotaLedger
{
    public const C = 'omi_seo_ai';

    private const T = 'seo_api_quota_ledger';

    public const DEFAULT_DAILY = 30;

    public const OUTCOMES = ['used', 'failed', 'refused'];

    public function dailyCap(string $provider): int
    {
        $cfg = config('search-intelligence.api_evidence.daily_requests');
        $v = is_array($cfg) ? ($cfg[$provider] ?? $cfg['default'] ?? null) : $cfg;

        return is_numeric($v) && (int) $v >= 0 ? (int) $v : self::DEFAULT_DAILY;
    }

    public function usedToday(int $ownerId, string $provider): int
    {
        return (int) DB::connection(self::C)->table(self::T)
            ->where('owner_user_id', $ownerId)->where('provider', $provider)
            ->whereIn('outcome', ['used', 'failed'])
            ->where('created_at', '>=', now()->utc()->startOfDay())
            ->sum('requests');
    }

    /**
     * Throws api_quota_exceeded (429) when `requests` live calls would exceed a limit. Records the refusal.
     *
     * @param  array{connection_ref?: ?string, operation?: string, consumer?: ?string, consumer_ref?: ?string, actor_user_id?: ?int}  $ctx
     * @return array{daily_cap: int, used_today: int, remaining_today: int, credits_remaining: ?int}
     */
    public function guard(int $ownerId, string $provider, int $requests, ?int $creditsRemaining, array $ctx = []): array
    {
        $cap = $this->dailyCap($provider);
        $used = $this->usedToday($ownerId, $provider);
        $budget = ['daily_cap' => $cap, 'used_today' => $used, 'remaining_today' => max(0, $cap - $used), 'credits_remaining' => $creditsRemaining];
        if ($requests <= 0) {
            return $budget;
        }
        $reason = match (true) {
            $used + $requests > $cap => 'daily_cap',
            $creditsRemaining !== null && $creditsRemaining < $requests => 'provider_credits',
            default => null,
        };
        if ($reason !== null) {
            $this->record($ownerId, $provider, 0, 'refused', $ctx + ['note' => $reason.': cần '.$requests.' lượt', 'credits_before' => $creditsRemaining]);
            throw new ApiEvidenceException('api_quota_exceeded', $reason === 'daily_cap'
                ? 'Vượt giới hạn '.$cap.' lượt/ngày cho '.$provider.' (đã dùng '.$used.').'
                : 'Nhà cung cấp chỉ còn '.$creditsRemaining.' lượt, cần '.$requests.'.', 429, ['reason' => $reason] + $budget + ['requested' => $requests]);
        }

        return $budget;
    }

    /**
     * @param  array{connection_ref?: ?string, operation?: string, credits_before?: ?int, credits_after?: ?int, evidence_ref?: ?string, consumer?: ?string, consumer_ref?: ?string, actor_user_id?: ?int, note?: ?string}  $ctx
     */
    public function record(int $ownerId, string $provider, int $requests, string $outcome, array $ctx = []): void
    {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw new \InvalidArgumentException('Unknown quota outcome '.$outcome);
        }
        DB::connection(self::C)->table(self::T)->insert([
            'owner_user_id' => $ownerId,
            'connection_ref' => $ctx['connection_ref'] ?? null,
            'provider' => $provider,
            'operation' => (string) ($ctx['operation'] ?? ''),
            'requests' => max(0, $requests),
            'outcome' => $outcome,
            'credits_before' => $ctx['credits_before'] ?? null,
            'credits_after' => $ctx['credits_after'] ?? null,
            'evidence_ref' => $ctx['evidence_ref'] ?? null,
            'consumer' => isset($ctx['consumer']) ? mb_substr((string) $ctx['consumer'], 0, 64) : null,
            'consumer_ref' => isset($ctx['consumer_ref']) ? mb_substr((string) $ctx['consumer_ref'], 0, 64) : null,
            'actor_user_id' => $ctx['actor_user_id'] ?? null,
            'note' => isset($ctx['note']) ? mb_substr((string) $ctx['note'], 0, 500) : null,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public function summary(int $ownerId, ?string $provider = null, int $days = 30): array
    {
        $q = DB::connection(self::C)->table(self::T)->where('owner_user_id', $ownerId)->where('created_at', '>=', now()->subDays(max(1, min(365, $days))));
        if ($provider !== null) {
            $q->where('provider', $provider);
        }
        $rows = $q->selectRaw('provider, outcome, SUM(requests) as requests, COUNT(*) as entries')->groupBy('provider', 'outcome')->get();
        $by = [];
        foreach ($rows as $r) {
            $by[(string) $r->provider][(string) $r->outcome] = ['requests' => (int) $r->requests, 'entries' => (int) $r->entries];
        }
        $out = [];
        foreach ($by as $p => $o) {
            $out[] = ['provider' => $p, 'used' => $o['used']['requests'] ?? 0, 'failed' => $o['failed']['requests'] ?? 0, 'refused_runs' => $o['refused']['entries'] ?? 0, 'daily_cap' => $this->dailyCap($p), 'used_today' => $this->usedToday($ownerId, $p)];
        }
        $recent = DB::connection(self::C)->table(self::T)->where('owner_user_id', $ownerId)->orderByDesc('id')->limit(20)
            ->get(['provider', 'operation', 'requests', 'outcome', 'credits_before', 'credits_after', 'evidence_ref', 'consumer', 'consumer_ref', 'note', 'created_at'])
            ->map(static fn (object $r): array => (array) $r)->all();

        return ['days' => $days, 'providers' => $out, 'recent' => $recent];
    }
}
