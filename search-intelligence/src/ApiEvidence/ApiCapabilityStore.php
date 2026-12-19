<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Persistent capability tags per API Connection.
 *
 * State rules:
 *  - declared   adapter catalog (synced lazily, never overwrites a stronger state);
 *  - discovered an agent proposed it from documentation/metadata (never upgrades itself to verified);
 *  - verified   a contract-checked request succeeded (Quick Audit) — carries evidence_ref and verified_at;
 *  - failed     a non-transient error (auth, plan, contract). Transient errors (429/5xx/timeout) only update
 *               last_error/checked_at and keep the previous state.
 *  Read-time: verified older than VERIFIED_TTL_DAYS is reported "stale"; a tag is never removed because a check
 *  failed or could not run.
 */
final class ApiCapabilityStore
{
    public const C = 'omi_seo_ai';

    private const T = 'seo_api_capabilities';

    private const MAX_PROPOSALS = 20;

    /**
     * Insert the adapter declarations missing for these connections. Idempotent and race-safe (unique index).
     *
     * @param  list<array{connection_ref: string, provider: string}>  $connections
     */
    public function syncDeclared(int $ownerId, array $connections): void
    {
        $now = now();
        $rows = [];
        foreach ($connections as $c) {
            foreach (ApiCapabilityCatalog::declarations()[$c['provider']] ?? [] as $d) {
                $rows[] = [
                    'owner_user_id' => $ownerId,
                    'connection_ref' => $c['connection_ref'],
                    'provider' => $c['provider'],
                    'capability' => $d['capability'],
                    'operation' => $d['operation'],
                    'state' => ApiCapabilityCatalog::STATE_DECLARED,
                    'source' => 'adapter',
                    'reason' => mb_substr($d['note'], 0, 1000),
                    'doc_url' => $d['doc_url'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        if ($rows !== []) {
            DB::connection(self::C)->table(self::T)->insertOrIgnore($rows);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $ownerId, ?string $connectionRef = null, ?string $capability = null): array
    {
        $q = DB::connection(self::C)->table(self::T)->where('owner_user_id', $ownerId)->where('capability', '!=', ApiCapabilityCatalog::DISCOVERY);
        if ($connectionRef !== null) {
            $q->where('connection_ref', $connectionRef);
        }
        if ($capability !== null) {
            $q->where('capability', $capability);
        }

        return array_map(fn (object $r): array => $this->present($r), $q->orderBy('connection_ref')->orderBy('capability')->orderBy('operation')->get()->all());
    }

    /**
     * Best effective state of one capability across the owner's connections (verified > stale > discovered >
     * declared > failed). null when no connection declares it.
     *
     * @return array<string, mixed>|null
     */
    public function best(int $ownerId, string $capability): ?array
    {
        $rank = [ApiCapabilityCatalog::STATE_VERIFIED => 5, ApiCapabilityCatalog::STATE_STALE => 4, ApiCapabilityCatalog::STATE_DISCOVERED => 3, ApiCapabilityCatalog::STATE_DECLARED => 2, ApiCapabilityCatalog::STATE_FAILED => 1];
        $best = null;
        foreach ($this->list($ownerId, null, $capability) as $row) {
            if ($best === null || ($rank[$row['effective_state']] ?? 0) > ($rank[$best['effective_state']] ?? 0)) {
                $best = $row;
            }
        }

        return $best;
    }

    /**
     * Agent-assisted discovery. Proposals become "discovered" (or annotate an existing tag); they never verify a
     * capability, never override "failed" or "verified", and never carry URLs other than an https documentation
     * link. Always records the discovery pass (even with zero proposals) so it is not re-run each turn.
     *
     * @param  list<array<string, mixed>>  $proposals  {capability, operation?, reason, doc_url?}
     * @return array{accepted: list<array<string, mixed>>, rejected: list<array<string, mixed>>, discovery: array<string, mixed>}
     */
    public function propose(int $ownerId, string $connectionRef, string $provider, array $proposals, string $agent, ?string $summary = null): array
    {
        if (count($proposals) > self::MAX_PROPOSALS) {
            throw new ApiEvidenceException('too_many_proposals', 'Tối đa '.self::MAX_PROPOSALS.' đề xuất mỗi lần.', 422);
        }
        $db = DB::connection(self::C);
        $now = now();
        $accepted = [];
        $rejected = [];
        foreach (array_values($proposals) as $i => $p) {
            $cap = (string) ($p['capability'] ?? '');
            $op = trim((string) ($p['operation'] ?? ''));
            $reason = trim((string) ($p['reason'] ?? ''));
            $doc = isset($p['doc_url']) ? trim((string) $p['doc_url']) : null;
            $why = match (true) {
                ! ApiCapabilityCatalog::isCapability($cap) => 'unknown_capability',
                ! ApiCapabilityCatalog::isValidOperation($op) || ApiCapabilityCatalog::isDerived($op) => 'invalid_operation',
                $reason === '' => 'reason_required',
                $doc !== null && $doc !== '' && (! str_starts_with($doc, 'https://') || filter_var($doc, FILTER_VALIDATE_URL) === false || mb_strlen($doc) > 500) => 'invalid_doc_url',
                default => null,
            };
            if ($why !== null) {
                $rejected[] = ['index' => $i, 'capability' => $cap, 'operation' => $op, 'code' => $why];

                continue;
            }
            $existing = $db->table(self::T)->where(['owner_user_id' => $ownerId, 'connection_ref' => $connectionRef, 'capability' => $cap, 'operation' => $op])->first();
            $meta = ['agent_reason' => mb_substr($reason, 0, 1000), 'agent_doc_url' => $doc ?: null, 'agent' => mb_substr($agent, 0, 80), 'proposed_at' => $now->toIso8601String()];
            if ($existing === null) {
                $db->table(self::T)->insertOrIgnore([
                    'owner_user_id' => $ownerId, 'connection_ref' => $connectionRef, 'provider' => $provider, 'capability' => $cap, 'operation' => $op,
                    'state' => ApiCapabilityCatalog::STATE_DISCOVERED, 'source' => 'agent', 'reason' => mb_substr($reason, 0, 1000), 'doc_url' => $doc ?: null,
                    'proposed_by' => mb_substr($agent, 0, 80), 'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'created_at' => $now, 'updated_at' => $now,
                ]);
                $accepted[] = ['capability' => $cap, 'operation' => $op, 'state' => ApiCapabilityCatalog::STATE_DISCOVERED, 'result' => 'created'];

                continue;
            }
            $upd = ['meta' => json_encode(array_merge($this->meta($existing), $meta), JSON_UNESCAPED_UNICODE), 'proposed_by' => mb_substr($agent, 0, 80), 'updated_at' => $now];
            $result = 'annotated';
            if ($existing->state === ApiCapabilityCatalog::STATE_DECLARED) {
                $upd += ['state' => ApiCapabilityCatalog::STATE_DISCOVERED, 'source' => 'agent'];
                $result = 'discovered';
            }
            $db->table(self::T)->where('id', $existing->id)->update($upd);
            $accepted[] = ['capability' => $cap, 'operation' => $op, 'state' => $upd['state'] ?? $existing->state, 'result' => $result];
        }
        $discovery = $this->recordDiscovery($ownerId, $connectionRef, $provider, $agent, count($accepted), count($rejected), $summary);

        return ['accepted' => $accepted, 'rejected' => $rejected, 'discovery' => $discovery];
    }

    /**
     * Result of a contract-checked request for one capability operation.
     *
     * @param  bool  $transient  429 / 5xx / timeout / php-fpm saturation: keep the previous state.
     */
    public function recordCheck(int $ownerId, string $connectionRef, string $provider, string $capability, string $operation, bool $ok, ?string $evidenceRef = null, ?string $error = null, bool $transient = false, string $source = 'quick_audit', ?CarbonInterface $at = null): void
    {
        $db = DB::connection(self::C);
        $at ??= now();
        $key = ['owner_user_id' => $ownerId, 'connection_ref' => $connectionRef, 'capability' => $capability, 'operation' => $operation];
        $db->table(self::T)->insertOrIgnore($key + ['provider' => $provider, 'state' => ApiCapabilityCatalog::STATE_DECLARED, 'source' => 'adapter', 'created_at' => now(), 'updated_at' => now()]);
        $upd = ['checked_at' => $at, 'updated_at' => now()];
        if ($ok) {
            $upd += ['state' => ApiCapabilityCatalog::STATE_VERIFIED, 'source' => $source, 'verified_at' => $at, 'evidence_ref' => $evidenceRef, 'last_error' => null];
        } else {
            $upd['last_error'] = $error !== null ? mb_substr($error, 0, 500) : 'failed';
            if (! $transient) {
                $upd += ['state' => ApiCapabilityCatalog::STATE_FAILED, 'source' => $source];
            }
        }
        $db->table(self::T)->where($key)->update($upd);
    }

    /**
     * Whether the lightweight agent discovery task is due for a connection: never run, older than DISCOVERY_TTL_DAYS,
     * or the connection changed after the last pass.
     *
     * @return array{due: bool, reason: string, last_run_at: ?string, last_result: ?array<string, mixed>}
     */
    public function discoveryStatus(int $ownerId, string $connectionRef, ?CarbonInterface $connectionUpdatedAt = null): array
    {
        $row = DB::connection(self::C)->table(self::T)->where(['owner_user_id' => $ownerId, 'connection_ref' => $connectionRef, 'capability' => ApiCapabilityCatalog::DISCOVERY])->first();
        if ($row === null || $row->checked_at === null) {
            return ['due' => true, 'reason' => 'never_run', 'last_run_at' => null, 'last_result' => null];
        }
        $last = \Illuminate\Support\Carbon::parse($row->checked_at);
        $reason = match (true) {
            $connectionUpdatedAt !== null && $connectionUpdatedAt->greaterThan($last) => 'connection_changed',
            $last->lt(now()->subDays(ApiCapabilityCatalog::DISCOVERY_TTL_DAYS)) => 'expired',
            default => 'fresh',
        };

        return ['due' => $reason !== 'fresh', 'reason' => $reason, 'last_run_at' => $last->toIso8601String(), 'last_result' => $this->meta($row) ?: null];
    }

    /** @return array<string, mixed> */
    private function recordDiscovery(int $ownerId, string $connectionRef, string $provider, string $agent, int $accepted, int $rejected, ?string $summary): array
    {
        $db = DB::connection(self::C);
        $key = ['owner_user_id' => $ownerId, 'connection_ref' => $connectionRef, 'capability' => ApiCapabilityCatalog::DISCOVERY, 'operation' => ''];
        $meta = ['agent' => mb_substr($agent, 0, 80), 'accepted' => $accepted, 'rejected' => $rejected, 'none_found' => $accepted === 0, 'summary' => $summary !== null ? mb_substr($summary, 0, 1000) : null];
        $db->table(self::T)->insertOrIgnore($key + ['provider' => $provider, 'state' => ApiCapabilityCatalog::STATE_DECLARED, 'source' => 'agent', 'created_at' => now(), 'updated_at' => now()]);
        $db->table(self::T)->where($key)->update(['checked_at' => now(), 'proposed_by' => mb_substr($agent, 0, 80), 'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

        return $meta + ['run_at' => now()->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function present(object $r): array
    {
        $state = (string) $r->state;
        $effective = $state;
        if ($state === ApiCapabilityCatalog::STATE_VERIFIED && $r->verified_at !== null && \Illuminate\Support\Carbon::parse($r->verified_at)->lt(now()->subDays(ApiCapabilityCatalog::VERIFIED_TTL_DAYS))) {
            $effective = ApiCapabilityCatalog::STATE_STALE;
        }
        $def = ApiCapabilityCatalog::CAPABILITIES[$r->capability] ?? null;
        $decl = ApiCapabilityCatalog::declaration((string) $r->provider, (string) $r->capability, (string) $r->operation);

        return [
            'connection_ref' => (string) $r->connection_ref,
            'provider' => (string) $r->provider,
            'capability' => (string) $r->capability,
            'label' => $def['label'] ?? (string) $r->capability,
            'kind' => $def['kind'] ?? null,
            'operation' => (string) $r->operation,
            'derived' => ApiCapabilityCatalog::isDerived((string) $r->operation),
            'requests_per_call' => $decl['requests'] ?? null,
            'state' => $state,
            'effective_state' => $effective,
            'source' => (string) $r->source,
            'reason' => $r->reason,
            'doc_url' => $r->doc_url,
            'evidence_ref' => $r->evidence_ref,
            'last_error' => $r->last_error,
            'checked_at' => $r->checked_at !== null ? \Illuminate\Support\Carbon::parse($r->checked_at)->toIso8601String() : null,
            'verified_at' => $r->verified_at !== null ? \Illuminate\Support\Carbon::parse($r->verified_at)->toIso8601String() : null,
            'desktop_taxonomy' => $def['desktop'] ?? [],
            'market_research_capability' => $def['market_research'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function meta(object $row): array
    {
        $m = is_string($row->meta ?? null) ? json_decode($row->meta, true) : null;

        return is_array($m) ? $m : [];
    }
}
