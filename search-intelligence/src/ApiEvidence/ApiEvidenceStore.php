<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Server-side evidence shared by every Desktop client of an owner.
 *
 * - Identity: `ref` (SERP-xxxxxxxx = first 8 hex of sha256("search_id|query|retrieved_at"), the formula Desktop already
 *   uses, so a ref is the same on every client), unique; (owner, provider, provider_request_id), unique per owner.
 * - Reuse: `fingerprint` = sha256 of provider + operation + normalized request parameters (query lower-cased and
 *   space-collapsed). findFresh() returns the newest evidence whose fresh_until is in the future.
 * - Immutable: a stored payload is never rewritten; storing the same ref/request again returns the existing row.
 * - No secrets: payloads are scanned for api_key=… and refused when one is found.
 */
final class ApiEvidenceStore
{
    public const C = 'omi_seo_ai';

    private const T = 'seo_api_evidence';

    public const ORIGINS = ['live', 'recovered', 'import'];

    /** Parameters that identify a request (order-independent). Anything else is ignored by the fingerprint. */
    private const FINGERPRINT_KEYS = ['q', 'gl', 'hl', 'location', 'device', 'num', 'data_type', 'geo', 'date', 'cat', 'gprop', 'tz', 'client'];

    /** @param array<string, mixed> $params */
    public static function fingerprint(string $provider, string $operation, array $params): string
    {
        $norm = [];
        foreach (self::FINGERPRINT_KEYS as $k) {
            $v = $params[$k] ?? null;
            if ($v === null || $v === '') {
                continue;
            }
            $v = is_scalar($v) ? (string) $v : json_encode($v);
            $norm[$k] = in_array($k, ['q', 'location'], true) ? self::normalizeText($v) : strtolower(trim($v));
        }
        ksort($norm);

        return hash('sha256', strtolower($provider).'|'.$operation.'|'.json_encode($norm, JSON_UNESCAPED_UNICODE));
    }

    public static function normalizeText(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }

    /** Desktop-compatible stable ref. */
    public static function ref(string $prefix, ?string $providerRequestId, string $query, string $retrievedAt): string
    {
        return $prefix.'-'.substr(hash('sha256', ($providerRequestId ?? '').'|'.$query.'|'.$retrievedAt), 0, 8);
    }

    /** Owner holding a ref, or null when the ref is free. */
    public function refOwner(string $ref): ?int
    {
        $v = DB::connection(self::C)->table(self::T)->where('ref', $ref)->value('owner_user_id');

        return $v !== null ? (int) $v : null;
    }

    /** @return array<string, mixed>|null newest fresh evidence for this request, or null */
    public function findFresh(int $ownerId, string $fingerprint, ?CarbonInterface $now = null): ?array
    {
        $row = DB::connection(self::C)->table(self::T)
            ->where('owner_user_id', $ownerId)->where('fingerprint', $fingerprint)
            ->where('fresh_until', '>', $now ?? now())
            ->orderByDesc('retrieved_at')->orderByDesc('id')->first();

        return $row !== null ? $this->present($row, true) : null;
    }

    /** @return array<string, mixed>|null */
    public function get(int $ownerId, string $ref, bool $withPayload = true): ?array
    {
        $row = DB::connection(self::C)->table(self::T)->where('ref', $ref)->where('owner_user_id', $ownerId)->first();

        return $row !== null ? $this->present($row, $withPayload) : null;
    }

    /**
     * @param  array{capability?: string, provider?: string, query?: string, fresh_only?: bool, refs?: list<string>, limit?: int, with_payload?: bool}  $filter
     * @return list<array<string, mixed>>
     */
    public function list(int $ownerId, array $filter = []): array
    {
        $q = DB::connection(self::C)->table(self::T)->where('owner_user_id', $ownerId);
        foreach (['capability', 'provider'] as $k) {
            if (! empty($filter[$k])) {
                $q->where($k, (string) $filter[$k]);
            }
        }
        if (! empty($filter['query'])) {
            $q->where('query', self::normalizeText((string) $filter['query']));
        }
        if (! empty($filter['refs'])) {
            $q->whereIn('ref', array_slice(array_values(array_map('strval', $filter['refs'])), 0, 100));
        }
        if (! empty($filter['fresh_only'])) {
            $q->where('fresh_until', '>', now());
        }
        $limit = max(1, min(200, (int) ($filter['limit'] ?? 50)));
        $with = (bool) ($filter['with_payload'] ?? false);

        return array_map(fn (object $r): array => $this->present($r, $with), $q->orderByDesc('retrieved_at')->orderByDesc('id')->limit($limit)->get()->all());
    }

    /**
     * Store one evidence record. Idempotent: an existing ref or provider request id returns the stored row with
     * `duplicate: true` (the stored payload wins; a different payload for the same identity is reported as conflict).
     *
     * @param  array{ref: string, capability: string, provider: string, operation: string, connection_ref?: ?string, contract: string, fingerprint: string, query?: ?string, config?: array<string, mixed>, provider_request_id?: ?string, payload: array<string, mixed>, origin: string, requests_used?: int, created_via?: ?string, consumer_ref?: ?string, created_by_user_id?: ?int, provenance_meta?: ?array<string, mixed>, retrieved_at: string, fresh_until?: ?CarbonInterface}  $e
     * @return array<string, mixed>
     */
    public function store(int $ownerId, array $e): array
    {
        if (! in_array($e['origin'], self::ORIGINS, true)) {
            throw new ApiEvidenceException('invalid_origin', 'origin không hợp lệ.', 422);
        }
        $json = json_encode($e['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new ApiEvidenceException('invalid_payload', 'Payload không phải JSON hợp lệ.', 422);
        }
        if (preg_match('/api_key=(?!\[redacted\])[^&\s"\']{6,}/i', $json) === 1) {
            throw new ApiEvidenceException('secret_in_payload', 'Payload chứa api_key; từ chối lưu.', 422);
        }
        $hash = hash('sha256', $json);
        $db = DB::connection(self::C);
        $existing = $this->existing($ownerId, $e['ref'], $e['provider'], $e['provider_request_id'] ?? null);
        if ($existing !== null) {
            return $this->duplicate($ownerId, $existing, $hash);
        }
        $retrieved = Carbon::parse($e['retrieved_at'])->utc();
        $cfg = $e['config'] ?? [];
        $now = now();
        try {
            $db->table(self::T)->insert([
                'ref' => $e['ref'],
                'owner_user_id' => $ownerId,
                'capability' => $e['capability'],
                'provider' => $e['provider'],
                'operation' => $e['operation'],
                'connection_ref' => $e['connection_ref'] ?? null,
                'contract' => $e['contract'],
                'fingerprint' => $e['fingerprint'],
                'query' => isset($e['query']) ? mb_substr(self::normalizeText((string) $e['query']), 0, 255) : null,
                'gl' => isset($cfg['gl']) ? mb_substr((string) $cfg['gl'], 0, 8) : null,
                'hl' => isset($cfg['hl']) ? mb_substr((string) $cfg['hl'], 0, 16) : null,
                'device' => isset($cfg['device']) ? mb_substr((string) $cfg['device'], 0, 16) : null,
                'location' => isset($cfg['location']) ? mb_substr((string) $cfg['location'], 0, 160) : null,
                'provider_request_id' => $e['provider_request_id'] ?? null,
                'payload' => $json,
                'payload_hash' => $hash,
                'origin' => $e['origin'],
                'requests_used' => max(0, (int) ($e['requests_used'] ?? 0)),
                'created_via' => $e['created_via'] ?? null,
                'consumer_ref' => $e['consumer_ref'] ?? null,
                'created_by_user_id' => $e['created_by_user_id'] ?? null,
                'provenance_meta' => isset($e['provenance_meta']) ? json_encode($e['provenance_meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'retrieved_at' => $retrieved,
                'fresh_until' => $e['fresh_until'] ?? $retrieved->copy()->addDays(ApiCapabilityCatalog::freshDays($e['capability'])),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $ex) {
            // Concurrent store of the same identity: the unique index decides, the first row wins.
            $existing = $this->existing($ownerId, $e['ref'], $e['provider'], $e['provider_request_id'] ?? null);
            if ($existing === null) {
                throw $ex;
            }

            return $this->duplicate($ownerId, $existing, $hash);
        }

        return ['duplicate' => false, 'conflict' => false] + (array) $this->get($ownerId, $e['ref'], false);
    }

    /**
     * Zero-cost aggregation over stored SERP evidence: competitor domains (organic) and keyword ideas (related
     * searches, People Also Ask samples, autocomplete). Counts are occurrences in the stored sample only — they are
     * not traffic, volume or market share.
     *
     * @param  list<string>|null  $refs
     * @return array<string, mixed>
     */
    public function aggregate(int $ownerId, ?array $refs = null, int $limit = 100): array
    {
        $rows = $this->list($ownerId, ['refs' => $refs ?? [], 'limit' => min(200, max(1, $limit)), 'with_payload' => true]);
        $domains = [];
        $ideas = [];
        $used = [];
        foreach ($rows as $r) {
            $p = $r['payload'] ?? [];
            if (! is_array($p)) {
                continue;
            }
            $used[] = $r['ref'];
            foreach ((array) ($p['organic'] ?? []) as $o) {
                $d = is_array($o) ? strtolower((string) ($o['domain'] ?? '')) : '';
                if ($d === '') {
                    continue;
                }
                $d = (string) preg_replace('/^www\./', '', $d);
                $domains[$d] ??= ['domain' => $d, 'appearances' => 0, 'best_position' => null, 'queries' => [], 'refs' => []];
                $domains[$d]['appearances']++;
                $pos = (int) ($o['position'] ?? 0);
                if ($pos > 0 && ($domains[$d]['best_position'] === null || $pos < $domains[$d]['best_position'])) {
                    $domains[$d]['best_position'] = $pos;
                }
                $domains[$d]['queries'][$r['query']] = true;
                $domains[$d]['refs'][$r['ref']] = true;
            }
            $add = function (string $text, string $kind) use (&$ideas, $r): void {
                $k = self::normalizeText($text);
                if ($k === '' || mb_strlen($k) > 160) {
                    return;
                }
                $ideas[$k] ??= ['keyword' => $k, 'sources' => [], 'refs' => []];
                $ideas[$k]['sources'][$kind] = true;
                $ideas[$k]['refs'][$r['ref']] = true;
            };
            foreach (['related_searches' => 'related_search', 'related_questions' => 'people_also_ask'] as $key => $kind) {
                foreach ((array) ($p['features'][$key]['sample'] ?? []) as $s) {
                    $add(trim(explode(' · ', (string) $s)[0]), $kind);
                }
            }
            foreach ((array) ($p['suggestions'] ?? []) as $s) {
                $add(is_array($s) ? (string) ($s['value'] ?? '') : (string) $s, 'autocomplete');
            }
            foreach (['top', 'rising'] as $bucket) {
                foreach ((array) ($p['related_queries'][$bucket] ?? []) as $s) {
                    $add(is_array($s) ? (string) ($s['query'] ?? '') : (string) $s, 'trends_'.$bucket);
                }
            }
        }
        $domains = array_values(array_map(static fn (array $d): array => ['queries' => array_keys($d['queries']), 'refs' => array_keys($d['refs'])] + $d, $domains));
        usort($domains, static fn (array $a, array $b): int => [$b['appearances'], $a['best_position'] ?? 99] <=> [$a['appearances'], $b['best_position'] ?? 99]);
        $ideas = array_values(array_map(static fn (array $i): array => ['sources' => array_keys($i['sources']), 'refs' => array_keys($i['refs'])] + $i, $ideas));

        return [
            'contract' => 'seo-ops.api-evidence-aggregate.v1',
            'requests_used' => 0,
            'evidence_refs' => $used,
            'competitor_domains' => array_slice($domains, 0, 100),
            'keyword_ideas' => array_slice($ideas, 0, 200),
            'limits' => 'Tổng hợp từ bằng chứng đã lưu (không gọi API). Số lần xuất hiện chỉ trong mẫu truy vấn đã lấy; không phải traffic, volume hay thị phần.',
        ];
    }

    private function existing(int $ownerId, string $ref, string $provider, ?string $providerRequestId): ?object
    {
        $db = DB::connection(self::C);
        $row = $db->table(self::T)->where('ref', $ref)->first();
        if ($row === null && $providerRequestId !== null && $providerRequestId !== '') {
            $row = $db->table(self::T)->where('owner_user_id', $ownerId)->where('provider', $provider)->where('provider_request_id', $providerRequestId)->first();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function duplicate(int $ownerId, object $row, string $hash): array
    {
        if ((int) $row->owner_user_id !== $ownerId) {
            // Same ref under another owner (practically impossible: the ref hashes the provider request id): never
            // reveal or merge it.
            throw new ApiEvidenceException('evidence_ref_conflict', 'Ref đã thuộc về chủ sở hữu khác.', 409);
        }

        return ['duplicate' => true, 'conflict' => $row->payload_hash !== $hash] + $this->present($row, false);
    }

    /** @return array<string, mixed> */
    private function present(object $r, bool $withPayload): array
    {
        $fresh = $r->fresh_until !== null ? Carbon::parse($r->fresh_until) : null;
        $out = [
            'ref' => (string) $r->ref,
            'capability' => (string) $r->capability,
            'provider' => (string) $r->provider,
            'operation' => (string) $r->operation,
            'connection_ref' => $r->connection_ref,
            'contract' => (string) $r->contract,
            'fingerprint' => (string) $r->fingerprint,
            'query' => $r->query,
            'config' => array_filter(['gl' => $r->gl, 'hl' => $r->hl, 'device' => $r->device, 'location' => $r->location], static fn ($v): bool => $v !== null && $v !== ''),
            'provider_request_id' => $r->provider_request_id,
            'origin' => (string) $r->origin,
            'requests_used' => (int) $r->requests_used,
            'created_via' => $r->created_via,
            'consumer_ref' => $r->consumer_ref,
            'retrieved_at' => Carbon::parse($r->retrieved_at)->utc()->toIso8601String(),
            'fresh_until' => $fresh?->utc()->toIso8601String(),
            'fresh' => $fresh !== null && $fresh->isFuture(),
            'payload_hash' => (string) $r->payload_hash,
        ];
        $meta = is_string($r->provenance_meta ?? null) ? json_decode($r->provenance_meta, true) : null;
        if (is_array($meta)) {
            $out['provenance_meta'] = $meta;
        }
        if ($withPayload) {
            $payload = json_decode((string) $r->payload, true);
            $out['payload'] = is_array($payload) ? $payload : null;
        }

        return $out;
    }
}
