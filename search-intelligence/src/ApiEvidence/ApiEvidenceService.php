<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\ApiEvidence;

use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Omnichannel\Addons\AiPrompt\Services\SeoExtendedProviderConnectionService;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Omnichannel\Addons\Content\DataTransfer\SerpRankRequest;
use Omnichannel\Addons\Content\DataTransfer\SerpRankResult;
use Omnichannel\Addons\SearchIntelligence\Models\SeoSerpProviderConnection;
use Omnichannel\Addons\SearchIntelligence\Providers\Serp\SerpApiProvider;
use Omnichannel\Addons\SearchIntelligence\Providers\Serp\SerpRankProviderRegistry;
use Omnichannel\Addons\SearchIntelligence\Services\DataForSeoConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\GoogleSearchConsoleConnectionService;
use Omnichannel\Addons\SearchIntelligence\Services\SeoSerpProviderConnectionService;

/**
 * Shared API Capability and Evidence service (SEO-OPS wide). Consumers ask for a capability and get normalized,
 * persisted evidence; they do not pick or call providers themselves.
 *
 * Request discipline, in order, for every live operation:
 *  1. dedupe the requested items; 2. reuse fresh stored evidence (0 requests) unless force_refresh;
 *  3. quota guard (daily cap + provider credits) for the remaining items only — refuse before any request;
 *  4. one request per remaining item, under an owner+provider lock; 5. persist evidence, ledger and capability check.
 * dry_run performs steps 1–3 (without recording a refusal) and returns the plan.
 */
final class ApiEvidenceService
{
    public const MAX_ITEMS = 3;

    /** Longest live run: 3 items x 15 s request timeout + the account check, with margin. */
    public const LOCK_TTL_SECONDS = 180;

    private const TRANSIENT = [SerpRankResult::STATUS_RATE_LIMITED, SerpRankResult::STATUS_PROVIDER_UNAVAILABLE, SerpRankResult::STATUS_TIMEOUT, SerpRankResult::STATUS_QUOTA_EXHAUSTED];

    public function __construct(
        private readonly ApiCapabilityStore $capabilities,
        private readonly ApiEvidenceStore $evidence,
        private readonly ApiQuotaLedger $ledger,
        private readonly SeoSerpProviderConnectionService $serp,
        private readonly SerpRankProviderRegistry $registry,
    ) {}

    /**
     * The owner's SEO API Connections as capability holders (no secrets). Declarations are synced lazily.
     *
     * @return list<array{connection_ref: string, provider: string, configured: bool, active: bool, status: string, updated_at: ?string}>
     */
    public function connections(int $ownerId): array
    {
        $out = [];
        foreach ([ApiConnectionProviders::SERPAPI, ApiConnectionProviders::SERPER, ApiConnectionProviders::SEARCHAPI] as $p) {
            $this->collect($out, fn () => $this->serp->resolveForUser($ownerId, $p), 'serp', $p, static fn ($c): bool => $c->isConfigured(), static fn ($c): bool => $c->isActive());
        }
        $this->collect($out, fn () => app(DataForSeoConnectionService::class)->resolveForUser($ownerId), 'dfs', ApiConnectionProviders::DATAFORSEO, static fn ($c): bool => filled($c->login ?? null), static fn ($c): bool => filled($c->login ?? null));
        foreach ([ApiConnectionProviders::KEYWORDS_EVERYWHERE, ApiConnectionProviders::SE_RANKING] as $p) {
            $this->collect($out, fn () => app(SeoExtendedProviderConnectionService::class)->resolveForUser($ownerId, $p), 'ext', $p, static fn ($c): bool => filled($c->api_key ?? null), static fn ($c): bool => in_array((string) ($c->status ?? ''), ['active', 'connected'], true));
        }
        $this->collect($out, fn () => app(GoogleSearchConsoleConnectionService::class)->resolveForUser($ownerId), 'gsc', ApiConnectionProviders::GOOGLE_SEARCH_CONSOLE, static fn ($c): bool => true, static fn ($c): bool => true);
        try {
            $this->capabilities->syncDeclared($ownerId, array_map(static fn (array $c): array => ['connection_ref' => $c['connection_ref'], 'provider' => $c['provider']], array_filter($out, static fn (array $c): bool => $c['configured'])));
        } catch (\Throwable $e) {
            Log::warning('api_evidence.sync_declared_failed', ['owner_id' => $ownerId, 'error' => ApiEvidenceRedactor::redact($e->getMessage())]);
        }

        return $out;
    }

    /**
     * Connections with their capability tags and the discovery task status.
     *
     * @return array<string, mixed>
     */
    public function overview(int $ownerId): array
    {
        $rows = [];
        foreach ($this->connections($ownerId) as $c) {
            $rows[] = $c + [
                'capabilities' => $c['configured'] ? $this->capabilities->list($ownerId, $c['connection_ref']) : [],
                'discovery' => $c['configured'] ? $this->capabilities->discoveryStatus($ownerId, $c['connection_ref'], $c['updated_at'] !== null ? Carbon::parse($c['updated_at']) : null) : null,
            ];
        }

        return [
            'contract' => 'seo-ops.api-capabilities.v1',
            'states' => [ApiCapabilityCatalog::STATE_DECLARED, ApiCapabilityCatalog::STATE_DISCOVERED, ApiCapabilityCatalog::STATE_VERIFIED, ApiCapabilityCatalog::STATE_FAILED, ApiCapabilityCatalog::STATE_STALE, ApiCapabilityCatalog::STATE_UNKNOWN],
            'taxonomy' => ApiCapabilityCatalog::CAPABILITIES,
            'connections' => $rows,
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * The fixed, lightweight discovery task for one connection: what is declared, where the agent may read, what it
     * may propose. The agent reads documentation (no API call, no quota) and posts proposals once; the result is
     * stored and reused until the connection changes or DISCOVERY_TTL_DAYS pass.
     *
     * @return array<string, mixed>
     */
    public function discoveryTask(int $ownerId, string $connectionRef): array
    {
        $conn = $this->connection($ownerId, $connectionRef);
        $decl = ApiCapabilityCatalog::declarations()[$conn['provider']] ?? [];

        return [
            'contract' => 'seo-ops.api-capability-discovery-task.v1',
            'connection_ref' => $connectionRef,
            'provider' => $conn['provider'],
            'status' => $this->capabilities->discoveryStatus($ownerId, $connectionRef, $conn['updated_at'] !== null ? Carbon::parse($conn['updated_at']) : null),
            'declared' => $decl,
            'current' => $this->capabilities->list($ownerId, $connectionRef),
            'documentation' => array_values(array_unique(array_filter(array_map(static fn (array $d): ?string => $d['doc_url'], $decl)))),
            'taxonomy' => ApiCapabilityCatalog::CAPABILITIES,
            'proposal_schema' => ['capability' => 'taxonomy key', 'operation' => 'provider engine id, e.g. google_trends:RELATED_QUERIES (no URL)', 'reason' => 'what in the documentation shows it (≤1000 chars)', 'doc_url' => 'https documentation page (optional)'],
            'rules' => [
                'Read only public documentation or metadata. Do not call the provider API: discovery spends no quota.',
                'Propose only taxonomy capabilities with a concrete operation; a proposal is "discovered", never "verified".',
                'Never include keys, tokens, account data or endpoint URLs with parameters.',
                'Post once (capability-propose), even with zero proposals, so the pass is recorded and not repeated.',
                'Plan limits are unknown until a Quick Audit succeeds; do not claim the Owner\'s plan supports an operation.',
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $proposals
     * @return array<string, mixed>
     */
    public function propose(int $ownerId, string $connectionRef, array $proposals, string $agent, ?string $summary = null): array
    {
        $conn = $this->connection($ownerId, $connectionRef);

        return $this->capabilities->propose($ownerId, $connectionRef, $conn['provider'], $proposals, $agent !== '' ? $agent : 'agent', $summary);
    }

    /**
     * Google SERP evidence through the owner's SerpApi connection.
     *
     * @param  array<string, mixed>  $input  {queries[], gl?, hl?, device?, location?, num?, dry_run?, force_refresh?}
     * @param  array{consumer?: ?string, consumer_ref?: ?string, actor_user_id?: ?int, created_via?: ?string}  $ctx
     * @return array<string, mixed>
     */
    public function serpSearch(int $ownerId, array $input, array $ctx = []): array
    {
        $queries = $this->items($input['queries'] ?? []);
        [$connection, $provider] = $this->serpApi($ownerId);
        $device = in_array($input['device'] ?? null, ['desktop', 'mobile', 'tablet'], true) ? (string) $input['device'] : null;
        $gl = isset($input['gl']) && preg_match('/^[a-z]{2}$/i', (string) $input['gl']) ? strtolower((string) $input['gl']) : null;
        $hl = isset($input['hl']) && preg_match('/^[a-z]{2}(-[A-Za-z]{2})?$/', (string) $input['hl']) ? (string) $input['hl'] : null;
        $location = isset($input['location']) ? (mb_substr(trim((string) $input['location']), 0, 120) ?: null) : null;
        $num = max(10, min(20, (int) ($input['num'] ?? 10)));
        $config = array_filter(['engine' => 'google', 'gl' => $gl ?: $connection->default_country, 'hl' => $hl ?: $connection->default_language, 'location' => $location ?: $connection->default_location, 'device' => $device ?: ($connection->default_device ?: 'desktop'), 'num' => $num], static fn ($v): bool => $v !== null && $v !== '');
        $fp = static fn (string $q): string => ApiEvidenceStore::fingerprint(ApiConnectionProviders::SERPAPI, 'google', ['q' => $q] + $config);

        return $this->run($ownerId, $connection, $provider, 'serp_snapshot', 'google', $queries, $config, $fp, $input, $ctx,
            fn (string $q): array => $provider->fetchSerpEvidence($connection, new SerpRankRequest(keyword: $q, country: $gl, language: $hl, location: $location, device: $device, depth: $num)),
            static fn (array $body, array $params): array => SerpEvidenceNormalizer::normalize($body, $params),
        );
    }

    /**
     * Google Trends (TIMESERIES | RELATED_QUERIES) or Google Autocomplete through the owner's SerpApi connection.
     *
     * @param  array<string, mixed>  $input  {operation: google_trends:TIMESERIES|google_trends:RELATED_QUERIES|google_autocomplete, queries[], geo?, date?, gl?, hl?, dry_run?, force_refresh?}
     * @param  array{consumer?: ?string, consumer_ref?: ?string, actor_user_id?: ?int, created_via?: ?string}  $ctx
     * @return array<string, mixed>
     */
    public function engineSearch(int $ownerId, array $input, array $ctx = []): array
    {
        $operation = (string) ($input['operation'] ?? '');
        $capability = match ($operation) {
            'google_trends:TIMESERIES', 'google_trends:RELATED_QUERIES' => 'trend_tool',
            'google_autocomplete' => 'keyword_ideas',
            default => throw new ApiEvidenceException('unsupported_operation', 'Chỉ hỗ trợ google_trends:TIMESERIES, google_trends:RELATED_QUERIES, google_autocomplete.', 422),
        };
        $queries = $this->items($input['queries'] ?? []);
        [$connection, $provider] = $this->serpApi($ownerId);
        $engine = explode(':', $operation)[0];
        $hl = isset($input['hl']) && preg_match('/^[a-z]{2}(-[A-Za-z]{2})?$/', (string) $input['hl']) ? (string) $input['hl'] : ($connection->default_language ?: null);
        if ($engine === 'google_trends') {
            $geo = isset($input['geo']) && preg_match('/^[A-Za-z]{2}(-[A-Za-z0-9]{1,3})?$/', (string) $input['geo']) ? strtoupper((string) $input['geo']) : strtoupper((string) ($connection->default_country ?: ''));
            $date = isset($input['date']) && preg_match('/^(now [0-9]+-[dH]|today [0-9]+-[my]|today 5-y|all|[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{4}-[0-9]{2}-[0-9]{2})$/', (string) $input['date']) ? (string) $input['date'] : 'today 12-m';
            $config = array_filter(['engine' => $engine, 'data_type' => explode(':', $operation)[1], 'geo' => $geo, 'date' => $date, 'hl' => $hl, 'tz' => '-420'], static fn ($v): bool => $v !== null && $v !== '');
            $normalize = static fn (array $body, array $params): array => SerpApiTrendsNormalizer::trends($body, $params);
        } else {
            $gl = isset($input['gl']) && preg_match('/^[a-z]{2}$/i', (string) $input['gl']) ? strtolower((string) $input['gl']) : ($connection->default_country ?: null);
            $config = array_filter(['engine' => $engine, 'gl' => $gl, 'hl' => $hl, 'client' => 'chrome'], static fn ($v): bool => $v !== null && $v !== '');
            $normalize = static fn (array $body, array $params): array => SerpApiTrendsNormalizer::autocomplete($body, $params);
        }
        $fp = static fn (string $q): string => ApiEvidenceStore::fingerprint(ApiConnectionProviders::SERPAPI, $operation, ['q' => $q] + $config);

        return $this->run($ownerId, $connection, $provider, $capability, $operation, $queries, $config, $fp, $input, $ctx,
            fn (string $q): array => $provider->fetchEngineEvidence($connection, $engine, ['q' => $q] + $config),
            $normalize,
        );
    }

    /**
     * Recover SERP evidence captured by a Desktop client (e.g. a Quick Audit whose session copy was lost) without a
     * provider request. Each record is validated: SerpApi provenance with a search id, ref recomputed from
     * search_id|query|retrieved_at, known shape, no secret, retrieved_at not in the future. Recovered rows keep their
     * original retrieved_at (freshness counts from then) and cost 0 requests.
     *
     * @param  list<array<string, mixed>>  $records  Desktop SERP evidence objects
     * @param  array{connection_ref?: ?string, created_via?: ?string, actor_user_id?: ?int, source_file_sha256?: ?string, source_label?: ?string, dry_run?: bool, mark_verified?: bool}  $opts
     * @return array{dry_run: bool, results: list<array<string, mixed>>}
     */
    public function recoverSerp(int $ownerId, array $records, array $opts = []): array
    {
        if ($records === [] || count($records) > 50) {
            throw new ApiEvidenceException('recover_records_invalid', 'Cần 1–50 bản ghi bằng chứng.', 422);
        }
        $connRef = $opts['connection_ref'] ?? null;
        if ($connRef !== null && ! ApiCapabilityCatalog::isValidConnectionRef($connRef)) {
            throw new ApiEvidenceException('connection_ref_invalid', 'connection_ref không hợp lệ.', 422);
        }
        $dry = (bool) ($opts['dry_run'] ?? false);
        $results = [];
        foreach ($records as $i => $rec) {
            $issues = $this->validateSerpRecord($rec);
            if ($issues !== []) {
                $results[] = ['index' => $i, 'ref' => is_array($rec) ? ($rec['ref'] ?? null) : null, 'ok' => false, 'issues' => $issues];

                continue;
            }
            $cfg = (array) $rec['config'];
            $payload = $this->serpPayload($rec);
            $entry = [
                'ref' => (string) $rec['ref'],
                'capability' => 'serp_snapshot',
                'provider' => ApiConnectionProviders::SERPAPI,
                'operation' => 'google',
                'connection_ref' => $connRef,
                'contract' => SerpEvidenceNormalizer::CONTRACT,
                'fingerprint' => ApiEvidenceStore::fingerprint(ApiConnectionProviders::SERPAPI, 'google', ['q' => (string) $rec['query']] + $cfg),
                'query' => (string) $rec['query'],
                'config' => $cfg,
                'provider_request_id' => (string) $rec['provenance']['search_id'],
                'payload' => $payload,
                'origin' => 'recovered',
                'requests_used' => 0,
                'created_via' => $opts['created_via'] ?? 'recovery',
                'created_by_user_id' => $opts['actor_user_id'] ?? null,
                'provenance_meta' => array_filter(['recovered_at' => now()->toIso8601String(), 'source_file_sha256' => $opts['source_file_sha256'] ?? null, 'source_label' => isset($opts['source_label']) ? mb_substr((string) $opts['source_label'], 0, 200) : null, 'quick_audit_id' => $rec['quick_audit_id'] ?? null]),
                'retrieved_at' => (string) $rec['retrieved_at'],
            ];
            if ($dry) {
                $existing = $this->evidence->get($ownerId, $entry['ref'], false);
                $results[] = ['index' => $i, 'ref' => $entry['ref'], 'ok' => true, 'would_store' => $existing === null, 'existing' => $existing !== null, 'fingerprint' => $entry['fingerprint'], 'organic' => count($payload['organic']), 'retrieved_at' => $entry['retrieved_at']];

                continue;
            }
            $stored = $this->evidence->store($ownerId, $entry);
            if ($connRef !== null && ($opts['mark_verified'] ?? true) && ! $stored['duplicate']) {
                $this->capabilities->recordCheck($ownerId, $connRef, ApiConnectionProviders::SERPAPI, 'serp_snapshot', 'google', true, $entry['ref'], null, false, 'recovery', Carbon::parse($entry['retrieved_at']));
            }
            $results[] = ['index' => $i, 'ref' => $entry['ref'], 'ok' => true, 'duplicate' => $stored['duplicate'], 'conflict' => $stored['conflict'], 'fresh' => $stored['fresh'], 'fresh_until' => $stored['fresh_until']];
        }

        return ['dry_run' => $dry, 'requests_used' => 0, 'results' => $results];
    }

    /** @return list<string> issue codes for one Desktop SERP evidence record */
    public function validateSerpRecord(mixed $rec): array
    {
        if (! is_array($rec)) {
            return ['not_an_object'];
        }
        $issues = [];
        $prov = is_array($rec['provenance'] ?? null) ? $rec['provenance'] : [];
        $query = is_string($rec['query'] ?? null) ? $rec['query'] : '';
        $at = is_string($rec['retrieved_at'] ?? null) ? $rec['retrieved_at'] : '';
        $sid = is_string($prov['search_id'] ?? null) ? $prov['search_id'] : '';
        if (($prov['provider'] ?? null) !== 'serpapi') {
            $issues[] = 'provider_not_serpapi';
        }
        if ($sid === '' || preg_match('/^[A-Za-z0-9_-]{8,120}$/', $sid) !== 1) {
            $issues[] = 'search_id_missing';
        }
        if (isset($prov['status']) && $prov['status'] !== 'Success') {
            $issues[] = 'provider_status_not_success';
        }
        if (trim($query) === '' || mb_strlen($query) > 255) {
            $issues[] = 'query_invalid';
        }
        try {
            $t = Carbon::parse($at);
            if ($at === '' || $t->isFuture()) {
                $issues[] = 'retrieved_at_invalid';
            }
        } catch (\Throwable) {
            $issues[] = 'retrieved_at_invalid';
        }
        $ref = is_string($rec['ref'] ?? null) ? $rec['ref'] : '';
        if ($ref === '' || $ref !== ApiEvidenceStore::ref('SERP', $sid, $query, $at)) {
            $issues[] = 'ref_mismatch';
        }
        $cfg = $rec['config'] ?? null;
        if (! is_array($cfg) || ($cfg['engine'] ?? null) !== 'google') {
            $issues[] = 'config_invalid';
        }
        if (! is_array($rec['organic'] ?? null) || ! is_array($rec['features'] ?? null)) {
            $issues[] = 'shape_invalid';
        } else {
            foreach ($rec['features'] as $k => $f) {
                if (! is_array($f) || ! in_array($f['status'] ?? null, ['present', 'not_observed'], true)) {
                    $issues[] = 'feature_invalid:'.$k;
                    break;
                }
            }
            foreach ($rec['organic'] as $o) {
                if (! is_array($o) || ! is_numeric($o['position'] ?? null)) {
                    $issues[] = 'organic_invalid';
                    break;
                }
            }
        }
        $json = (string) json_encode($rec, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (preg_match('/api_key=(?!\[redacted\])[^&\s"\']{6,}/i', $json) === 1 || preg_match('/"api_key"\s*:/i', $json) === 1) {
            $issues[] = 'secret_present';
        }
        if (isset($prov['json_endpoint']) && ! str_starts_with((string) $prov['json_endpoint'], 'https://serpapi.com/searches/')) {
            $issues[] = 'json_endpoint_unexpected';
        }

        return $issues;
    }

    /**
     * @return array{connection_ref: string, provider: string, configured: bool, active: bool, status: string, updated_at: ?string}
     */
    private function connection(int $ownerId, string $connectionRef): array
    {
        if (! ApiCapabilityCatalog::isValidConnectionRef($connectionRef)) {
            throw new ApiEvidenceException('connection_ref_invalid', 'connection_ref không hợp lệ.', 422);
        }
        foreach ($this->connections($ownerId) as $c) {
            if ($c['connection_ref'] === $connectionRef && $c['configured']) {
                return $c;
            }
        }
        throw new ApiEvidenceException('connection_not_found', 'Không có kết nối này trong API Connections của chủ sở hữu.', 404);
    }

    /**
     * @param  list<array<string, mixed>>  $out
     */
    private function collect(array &$out, callable $resolve, string $prefix, string $provider, callable $configured, callable $active): void
    {
        try {
            $c = $resolve();
            if ($c === null || ! isset($c->id)) {
                return;
            }
            $out[] = [
                'connection_ref' => $prefix.':'.(int) $c->id,
                'provider' => $provider,
                'configured' => (bool) $configured($c),
                'active' => (bool) $active($c),
                'status' => (string) ($c->status ?? ''),
                'updated_at' => $c->updated_at !== null ? Carbon::parse($c->updated_at)->toIso8601String() : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('api_evidence.connection_unreadable', ['provider' => $provider, 'error' => ApiEvidenceRedactor::redact($e->getMessage())]);
            $out[] = ['connection_ref' => $prefix.':0', 'provider' => $provider, 'configured' => false, 'active' => false, 'status' => ApiCapabilityCatalog::STATE_UNKNOWN, 'updated_at' => null];
        }
    }

    /** @return list<string> */
    private function items(mixed $raw): array
    {
        $items = array_values(array_unique(array_filter(array_map(static fn ($q): string => trim(mb_substr((string) $q, 0, 120)), is_array($raw) ? $raw : [$raw]), static fn (string $q): bool => $q !== '')));
        if ($items === [] || count($items) > self::MAX_ITEMS) {
            throw new ApiEvidenceException('queries_invalid', 'Cần 1–'.self::MAX_ITEMS.' truy vấn.', 422);
        }

        return $items;
    }

    /** @return array{0: SeoSerpProviderConnection, 1: SerpApiProvider} */
    private function serpApi(int $ownerId): array
    {
        $connection = $this->serp->resolveForUser($ownerId, ApiConnectionProviders::SERPAPI);
        if ($connection === null || ! $connection->isActive()) {
            throw new ApiEvidenceException('tool_not_connected', 'SerpApi chưa được kết nối hoặc đang tắt trong API Connections của SEO-OPS.', 409, ['provider' => ApiConnectionProviders::SERPAPI]);
        }
        $provider = $this->registry->get(ApiConnectionProviders::SERPAPI);
        if (! $provider instanceof SerpApiProvider) {
            throw new ApiEvidenceException('provider_unsupported', 'SerpApi provider không hỗ trợ lấy bằng chứng.', 422);
        }

        return [$connection, $provider];
    }

    /**
     * @param  list<string>  $items
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $ctx
     * @return array<string, mixed>
     */
    private function run(int $ownerId, SeoSerpProviderConnection $connection, SerpApiProvider $provider, string $capability, string $operation, array $items, array $config, callable $fingerprint, array $input, array $ctx, callable $fetch, callable $normalize): array
    {
        $connRef = 'serp:'.(int) $connection->id;
        $this->capabilities->syncDeclared($ownerId, [['connection_ref' => $connRef, 'provider' => ApiConnectionProviders::SERPAPI]]);
        $force = self::flag($input['force_refresh'] ?? false);
        $dry = self::flag($input['dry_run'] ?? false);
        $reuse = [];
        $live = [];
        $seen = [];
        foreach ($items as $q) {
            $hit = $this->evidence->findFresh($ownerId, $fingerprint($q));
            $seen[$q] = $hit['ref'] ?? null;
            if ($hit !== null && ! $force) {
                $reuse[$q] = $hit;
            } else {
                $live[] = $q;
            }
        }
        $before = $live !== [] || $dry ? $provider->getUsageOrCredits($connection) : null;
        $budgetCtx = ['connection_ref' => $connRef, 'operation' => $operation, 'consumer' => $ctx['consumer'] ?? null, 'consumer_ref' => $ctx['consumer_ref'] ?? null, 'actor_user_id' => $ctx['actor_user_id'] ?? null];
        $plan = [
            'provider' => ApiConnectionProviders::SERPAPI,
            'label' => 'SerpApi',
            'connection_id' => (int) $connection->id,
            'connection_ref' => $connRef,
            'capability' => $capability,
            'operation' => $operation,
            'queries' => $items,
            'requests' => count($live),
            'reuse' => array_values(array_map(static fn (string $q, array $e): array => ['query' => $q, 'ref' => $e['ref'], 'retrieved_at' => $e['retrieved_at'], 'fresh_until' => $e['fresh_until']], array_keys($reuse), $reuse)),
            'config' => $config,
            'credits_remaining' => $before?->creditsRemaining,
            'plan_label' => $before?->planLabel,
            'usage_checked' => (bool) $before?->available,
            'budget' => [
                'daily_cap' => $this->ledger->dailyCap(ApiConnectionProviders::SERPAPI),
                'used_today' => $this->ledger->usedToday($ownerId, ApiConnectionProviders::SERPAPI),
            ],
        ];
        if ($dry) {
            $plan['budget']['allowed'] = $plan['budget']['used_today'] + count($live) <= $plan['budget']['daily_cap'] && ($plan['credits_remaining'] === null || $plan['credits_remaining'] >= count($live));

            return ['dry_run' => true, 'plan' => $plan];
        }
        $results = [];
        $used = 0;
        $after = null;
        $secrets = [(string) $connection->api_key];
        if ($live !== []) {
            // One live run per owner+provider at a time. Waiting callers re-check reuse and budget once they hold the
            // lock, so concurrent clients asking for the same query get the first client's evidence, and concurrent
            // runs cannot together exceed the daily cap.
            $lock = $this->lockStore()->lock('api-evidence:serpapi:'.$ownerId, self::LOCK_TTL_SECONDS);
            try {
                $lock->block($this->lockWaitSeconds());
            } catch (LockTimeoutException) {
                throw new ApiEvidenceException('conflict', 'Đang chạy một yêu cầu SerpApi khác cho chủ sở hữu này; thử lại sau.', 409);
            }
            try {
                $still = [];
                foreach ($live as $q) {
                    $hit = $this->evidence->findFresh($ownerId, $fingerprint($q));
                    // force_refresh still accepts evidence another caller stored while this call waited for the lock.
                    if ($hit !== null && (! $force || $hit['ref'] !== $seen[$q])) {
                        $reuse[$q] = $hit;
                    } else {
                        $still[] = $q;
                    }
                }
                $live = $still;
                $plan['requests'] = count($live);
                $this->ledger->guard($ownerId, ApiConnectionProviders::SERPAPI, count($live), $before?->creditsRemaining, $budgetCtx);
                foreach ($live as $q) {
                    try {
                        $r = $fetch($q);
                    } catch (\Throwable $e) {
                        $r = ['ok' => false, 'status' => SerpRankResult::STATUS_PROVIDER_UNAVAILABLE, 'http_status' => 0, 'error' => $e->getMessage(), 'body' => null, 'params' => [], 'duration_ms' => 0];
                    }
                    $used++;
                    $ev = null;
                    $ref = null;
                    $err = ApiEvidenceRedactor::redact(isset($r['error']) ? (string) $r['error'] : null, $secrets);
                    if ($r['ok'] && is_array($r['body'])) {
                        $ev = $normalize($r['body'], $r['params']);
                        if (($ev['provenance']['search_id'] ?? null) === null) {
                            $err = 'Phản hồi thiếu search_metadata.id (provenance); không lưu.';
                            $ev = null;
                        }
                    }
                    $retrieved = now()->utc()->toIso8601String();
                    if ($ev !== null) {
                        $prefix = ApiCapabilityCatalog::EVIDENCE[$capability]['ref_prefix'];
                        $ref = ApiEvidenceStore::ref($prefix, (string) $ev['provenance']['search_id'], $q, $retrieved);
                        $holder = $this->evidence->refOwner($ref);
                        if ($holder !== null && $holder !== $ownerId) {
                            // Same provider search served to another owner in the same second (provider cache): keep the
                            // owners apart with an owner-salted ref instead of failing a request already paid for.
                            $ref = ApiEvidenceStore::ref($prefix, (string) $ev['provenance']['search_id'].'#'.$ownerId, $q, $retrieved);
                        }
                        $ev = ['ref' => $ref, 'retrieved_at' => $retrieved] + $ev;
                        $stored = $this->evidence->store($ownerId, [
                            'ref' => $ref, 'capability' => $capability, 'provider' => ApiConnectionProviders::SERPAPI, 'operation' => $operation, 'connection_ref' => $connRef,
                            'contract' => (string) $ev['contract'], 'fingerprint' => $fingerprint($q), 'query' => $q, 'config' => $config,
                            'provider_request_id' => (string) $ev['provenance']['search_id'], 'payload' => $ev, 'origin' => 'live', 'requests_used' => 1,
                            'created_via' => $ctx['created_via'] ?? null, 'consumer_ref' => $ctx['consumer_ref'] ?? null, 'created_by_user_id' => $ctx['actor_user_id'] ?? null,
                            'retrieved_at' => $retrieved,
                        ]);
                        if ($stored['duplicate']) {
                            // The provider returned a search it had already served (its own cache): cite the stored row.
                            $ref = (string) $stored['ref'];
                            $ev = ['ref' => $ref, 'retrieved_at' => $stored['retrieved_at']] + (array) ($this->evidence->get($ownerId, $ref)['payload'] ?? $ev);
                        }
                        $ev['fresh_until'] = $stored['fresh_until'];
                    }
                    $ok = $ev !== null;
                    $transient = ! $ok && (in_array($r['status'], self::TRANSIENT, true) || $r['http_status'] === 429 || $r['http_status'] >= 500 || $r['http_status'] === 0);
                    $this->ledger->record($ownerId, ApiConnectionProviders::SERPAPI, 1, $ok ? 'used' : 'failed', $budgetCtx + ['evidence_ref' => $ref, 'note' => $ok ? null : ApiEvidenceRedactor::redact($err, $secrets, 300)]);
                    $this->capabilities->recordCheck($ownerId, $connRef, ApiConnectionProviders::SERPAPI, $capability, $operation, $ok, $ref, $ok ? null : $err, $transient);
                    $results[$q] = ['query' => $q, 'ok' => $ok, 'reused' => false, 'status' => $ok ? $r['status'] : ($r['ok'] ? SerpRankResult::STATUS_MALFORMED_RESPONSE : $r['status']), 'http_status' => $r['http_status'], 'error' => $ok ? null : $err, 'duration_ms' => $r['duration_ms'], 'ref' => $ref, 'evidence' => $ev];
                }
                $after = $live !== [] ? $provider->getUsageOrCredits($connection) : null;
            } finally {
                $lock->release();
            }
        }
        foreach ($reuse as $q => $e) {
            $payload = $this->evidence->get($ownerId, $e['ref'])['payload'] ?? null;
            $results[$q] = ['query' => $q, 'ok' => true, 'reused' => true, 'status' => SerpRankResult::STATUS_SUCCESS_FOUND, 'http_status' => null, 'error' => null, 'duration_ms' => 0, 'ref' => $e['ref'],
                'evidence' => is_array($payload) ? ['ref' => $e['ref'], 'retrieved_at' => $e['retrieved_at'], 'fresh_until' => $e['fresh_until']] + $payload : null];
        }
        $ordered = array_values(array_map(static fn (string $q): array => $results[$q], $items));
        Log::info('api_evidence.run', ['owner_id' => $ownerId, 'connection_ref' => $connRef, 'operation' => $operation, 'items' => count($items), 'live' => $used, 'reused' => count($reuse), 'ok' => count(array_filter($ordered, static fn (array $r): bool => $r['ok']))]);

        return [
            'dry_run' => false,
            'plan' => $plan,
            'ran_at' => now()->toIso8601String(),
            'requests_used' => $used,
            'reused' => count($reuse),
            'credits_after' => $after?->creditsRemaining ?? ($live === [] ? $plan['credits_remaining'] : null),
            'results' => $ordered,
            'refs' => array_values(array_filter(array_map(static fn (array $r): ?string => $r['ref'], $ordered))),
        ];
    }

    /**
     * @param  array<string, mixed>  $rec
     * @return array<string, mixed>
     */
    private function serpPayload(array $rec): array
    {
        $keep = ['ref', 'query', 'config', 'retrieved_at', 'provenance', 'search_information', 'organic', 'organic_count', 'features', 'present_unparsed', 'limits'];
        $p = ['contract' => SerpEvidenceNormalizer::CONTRACT];
        foreach ($keep as $k) {
            if (array_key_exists($k, $rec)) {
                $p[$k] = $rec[$k];
            }
        }
        $p['organic'] = array_values(array_slice((array) ($p['organic'] ?? []), 0, 20));
        $p['present_unparsed'] = array_values((array) ($p['present_unparsed'] ?? []));
        $p['limits'] ??= 'Một truy vấn, một vị trí/thiết bị, một thời điểm. Tính năng "not_observed" chỉ là không thấy trong lần lấy này, không có nghĩa thị trường không có.';

        return $p;
    }

    /**
     * Cache store whose locks every HTTP worker shares (redis, database, memcached, dynamodb; file on a single host).
     * Config `search-intelligence.api_evidence.lock_store` picks a store; null = the default cache store. An array
     * store only locks inside one PHP process, so outside unit tests it is refused before any request is sent.
     */
    private function lockStore(): LockProvider
    {
        $name = config('search-intelligence.api_evidence.lock_store');
        $repo = Cache::store(is_string($name) && $name !== '' ? $name : null);
        $store = $repo->getStore();
        if (! $store instanceof LockProvider || ($store instanceof ArrayStore && ! app()->runningUnitTests())) {
            Log::error('api_evidence.lock_store_unsafe', ['store' => $store::class]);
            throw new ApiEvidenceException('lock_store_unsafe', 'Cache store hiện tại không khóa được giữa các worker; cấu hình search-intelligence.api_evidence.lock_store (redis/database/file).', 503, ['store' => class_basename($store)]);
        }

        return $store;
    }

    private function lockWaitSeconds(): int
    {
        $v = config('search-intelligence.api_evidence.lock_wait_seconds');

        return is_numeric($v) ? max(0, min(120, (int) $v)) : 20;
    }

    private static function flag(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'true';
    }
}
