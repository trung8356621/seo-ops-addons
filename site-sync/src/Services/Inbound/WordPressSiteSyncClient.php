<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SiteSync\Services\Inbound;

use App\Models\Site;
use App\Support\RuntimeLogger;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\SiteSync\Services\Contracts\CapabilityManifestData;
use Omnichannel\Addons\SiteSync\Services\Contracts\SiteSyncBatchData;
use Omnichannel\Addons\SiteSync\Services\Contracts\SiteSyncSchema;
use Throwable;

/**
 * Pulls site_sync.v1 payloads from WordPress bridge.
 */
final class WordPressSiteSyncClient
{
    /** @return array{base: string, error: ?string} */
    public function healthContext(Site $site): array
    {
        $base = $this->baseUrl($site);

        return ['base' => $base ?? '', 'error' => $base === null ? 'Invalid site domain.' : null];
    }

    /**
     * Sanitized low-level probe for Site Health. It intentionally reuses this
     * client's canonical auth and WordPress REST fallback behavior.
     *
     * @return array{ok: bool, status: int, payload: array<string, mixed>, message: string, auth_error: bool, base: string}
     */
    public function healthProbe(Site $site, string $route, int $timeout = 5): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['ok' => false, 'status' => 0, 'payload' => [], 'message' => $auth['error'], 'auth_error' => true, 'base' => $auth['base']];
        }

        try {
            $response = $this->getWpRest($auth['base'], $auth['token'], $route, $timeout);
            $json = $response->json();

            return [
                'ok' => $response->successful(),
                'status' => $response->status(),
                'payload' => is_array($json) ? $json : [],
                'message' => $response->successful() ? 'ok' : 'HTTP '.$response->status(),
                'auth_error' => in_array($response->status(), [401, 403], true),
                'base' => $auth['base'],
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'payload' => [], 'message' => $e->getMessage(), 'auth_error' => false, 'base' => $auth['base']];
        }
    }

    /**
     * Read-only >16 KB JSON body-size probe for WP_REQUEST_BODY_LOST incidents.
     * Uses /attachments/usage (read-only) and never writes data to WordPress.
     *
     * @return array{ok: bool, status: int, body_lost: bool, auth_error: bool, message: string}
     */
    public function probeRequestBodyLimit(Site $site, int $paddingBytes = 17408, int $timeout = 10): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['ok' => false, 'status' => 0, 'body_lost' => false, 'auth_error' => true, 'message' => $auth['error']];
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withToken($auth['token'])
                ->post($auth['base'].'/wp-json/omi-seo-ai/v1/attachments/usage', [
                    'attachment_id' => 1,
                    'probe_padding' => str_repeat('p', max(16385, $paddingBytes)),
                ]);

            $status = $response->status();
            $json = $response->json();
            $bodyText = strtolower((string) $response->body());

            $parsedAttachmentEcho = $status === 404 && is_array($json) && (int) ($json['attachment_id'] ?? 0) === 1;
            if ($response->successful() || $parsedAttachmentEcho) {
                return ['ok' => true, 'status' => $status, 'body_lost' => false, 'auth_error' => false, 'message' => 'ok (>16 KB accepted, HTTP '.$status.')'];
            }

            $bodyLost = in_array($status, [400, 413, 422], true)
                || str_contains($bodyText, 'attachment_id')
                || str_contains($bodyText, 'missing parameter')
                || str_contains($bodyText, 'invalid json');

            return [
                'ok' => false,
                'status' => $status,
                'body_lost' => $bodyLost,
                'auth_error' => in_array($status, [401, 403], true),
                'message' => 'HTTP '.$status,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'body_lost' => false, 'auth_error' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, message: string, manifest?: CapabilityManifestData}
     */
    public function fetchCapabilities(Site $site): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = $this->getWpRest($auth['base'], $auth['token'], '/omi-seo-ai/v1/capabilities', 30);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => 'capabilities HTTP '.$response->status(),
                ];
            }

            $json = $response->json();
            $payload = is_array($json['manifest'] ?? null)
                ? $json['manifest']
                : (is_array($json) ? $json : []);

            if (! ($json['success'] ?? true) && isset($json['manifest']) === false && ! isset($payload['schema'])) {
                return ['success' => false, 'message' => 'capabilities payload invalid'];
            }

            if (! isset($payload['schema'])) {
                $payload['schema'] = SiteSyncSchema::VERSION;
            }

            return [
                'success' => true,
                'message' => 'ok',
                'manifest' => CapabilityManifestData::fromArray($payload),
            ];
        } catch (Throwable $e) {
            RuntimeLogger::warning('site_sync.capabilities_failed', [
                'site_id' => $site->id,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Lightweight liveness — no analysis.
     *
     * @return array{success: bool, message: string, heartbeat?: array<string, mixed>}
     */
    public function fetchHeartbeat(Site $site): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = $this->getWpRest($auth['base'], $auth['token'], '/omi-seo-ai/v1/heartbeat', 8);

            if (! $response->successful()) {
                return ['success' => false, 'message' => 'heartbeat HTTP '.$response->status()];
            }

            $json = $response->json();
            if (! is_array($json) || ($json['status'] ?? '') !== 'ok') {
                return ['success' => false, 'message' => 'heartbeat payload invalid'];
            }

            return ['success' => true, 'message' => 'ok', 'heartbeat' => $json];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, message: string, batch?: array<string, mixed>}
     */
    public function fetchLinkHealthBatch(Site $site, int $cursor, int $limit = 8): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = Http::timeout(45)
                ->acceptJson()
                ->withToken($auth['token'])
                ->post($auth['base'].'/wp-json/omi-seo-ai/v1/link-health/batch', [
                    'cursor' => max(0, $cursor),
                    'limit' => max(1, min(25, $limit)),
                ]);

            if (! $response->successful()) {
                return ['success' => false, 'message' => 'link-health HTTP '.$response->status()];
            }

            $json = $response->json();
            $batch = is_array($json['batch'] ?? null) ? $json['batch'] : [];

            return ['success' => true, 'message' => 'ok', 'batch' => $batch];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, message: string, batch?: array<string, mixed>}
     */
    public function fetchLinkAnalysisBatch(Site $site, int $cursor, int $limit = 12): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = Http::timeout(45)
                ->acceptJson()
                ->withToken($auth['token'])
                ->post($auth['base'].'/wp-json/omi-seo-ai/v1/link-analysis/batch', [
                    'cursor' => max(0, $cursor),
                    'limit' => max(1, min(50, $limit)),
                ]);

            if (! $response->successful()) {
                return ['success' => false, 'message' => 'link-analysis HTTP '.$response->status()];
            }

            $json = $response->json();
            $batch = is_array($json['batch'] ?? null) ? $json['batch'] : null;
            if (! is_array($batch)) {
                return ['success' => false, 'message' => 'link-analysis payload invalid'];
            }

            return ['success' => true, 'message' => 'ok', 'batch' => $batch];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{success: bool, message: string, batch?: SiteSyncBatchData}
     */
    public function fetchDelta(Site $site, array $query = []): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = Http::timeout(60)
                ->acceptJson()
                ->withToken($auth['token'])
                ->get($auth['base'].'/wp-json/omi-seo-ai/v1/sync/v2/delta', $query);

            return $this->decodeBatchResponse($response->successful(), $response->status(), $response->json());
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{success: bool, message: string, batch?: SiteSyncBatchData}
     */
    public function fetchBatches(Site $site, array $body): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = Http::timeout(90)
                ->acceptJson()
                ->withToken($auth['token'])
                ->post($auth['base'].'/wp-json/omi-seo-ai/v1/sync/v2/batches', $body);

            return $this->decodeBatchResponse($response->successful(), $response->status(), $response->json());
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, message: string, profile?: array<string, mixed>}
     */
    public function fetchProfile(Site $site): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $response = $this->getWpRest($auth['base'], $auth['token'], '/omi-seo-ai/v1/sync/v2/profile', 30);

            if (! $response->successful()) {
                return ['success' => false, 'message' => 'profile HTTP '.$response->status()];
            }

            $json = $response->json();
            $profile = is_array($json['profile'] ?? null) ? $json['profile'] : [];

            return ['success' => true, 'message' => 'ok', 'profile' => $profile];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{success: bool, message: string, entries?: list<array<string, mixed>>, totals?: array<string, int>, by_type?: array<string, int>, summary?: bool}
     */
    public function fetchLightweightManifest(Site $site, bool $summaryOnly = false): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        try {
            $url = $auth['base'].'/wp-json/omi-seo-ai/v1/sync/v2/manifest';
            if ($summaryOnly) {
                $url .= '?summary=1';
            }
            $response = Http::timeout($summaryOnly ? 20 : 90)
                ->acceptJson()
                ->withToken($auth['token'])
                ->get($url);
            if (! $response->successful()) {
                return ['success' => false, 'message' => 'manifest HTTP '.$response->status()];
            }
            $json = $response->json();
            $manifest = is_array($json['manifest'] ?? null) ? $json['manifest'] : [];
            $entries = is_array($manifest['entries'] ?? null)
                ? $manifest['entries']
                : (is_array($json['entries'] ?? null) ? $json['entries'] : []);
            $totals = is_array($manifest['totals'] ?? null) ? $manifest['totals'] : [];
            $byType = is_array($manifest['by_type'] ?? null) ? $manifest['by_type'] : [];

            return [
                'success' => true,
                'message' => 'ok',
                'entries' => $entries,
                'totals' => $totals,
                'by_type' => $byType,
                'summary' => (bool) ($manifest['summary'] ?? $summaryOnly),
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Canonical taxonomy term list from WordPress bridge.
     *
     * @return array{success: bool, message: string, terms?: list<array<string, mixed>>}
     */
    public function fetchTaxonomyTerms(Site $site, string $taxonomy, bool $hideEmpty = false): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        $taxonomy = trim($taxonomy);
        if ($taxonomy === '') {
            return ['success' => false, 'message' => 'taxonomy empty'];
        }

        try {
            $response = Http::timeout(45)
                ->acceptJson()
                ->withToken($auth['token'])
                ->get($auth['base'].'/wp-json/omi-seo-ai/v1/taxonomies/'.$taxonomy.'/terms', [
                    'hide_empty' => $hideEmpty ? 1 : 0,
                ]);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => 'taxonomy terms HTTP '.$response->status(),
                ];
            }

            $json = $response->json();
            $terms = is_array($json['terms'] ?? null) ? $json['terms'] : [];

            return [
                'success' => (bool) ($json['success'] ?? true),
                'message' => (string) ($json['message'] ?? 'ok'),
                'terms' => array_values(array_filter(
                    $terms,
                    static fn (mixed $row): bool => is_array($row),
                )),
            ];
        } catch (Throwable $e) {
            RuntimeLogger::warning('site_sync.taxonomy_terms_failed', [
                'site_id' => (int) $site->id,
                'taxonomy' => $taxonomy,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Single taxonomy term (older bridges already expose parent_id on this route).
     *
     * @return array{success: bool, message: string, term?: array<string, mixed>}
     */
    public function fetchTerm(Site $site, string $taxonomy, int $termId): array
    {
        $auth = $this->authContext($site);
        if ($auth['error'] !== null) {
            return ['success' => false, 'message' => $auth['error']];
        }

        if ($termId <= 0 || trim($taxonomy) === '') {
            return ['success' => false, 'message' => 'invalid term'];
        }

        try {
            $response = Http::timeout(20)
                ->acceptJson()
                ->withToken($auth['token'])
                ->get($auth['base'].'/wp-json/omi-seo-ai/v1/terms/'.$taxonomy.'/'.$termId);

            if (! $response->successful()) {
                return [
                    'success' => false,
                    'message' => 'term HTTP '.$response->status(),
                ];
            }

            $json = $response->json();
            $term = is_array($json['post'] ?? null)
                ? $json['post']
                : (is_array($json['term'] ?? null) ? $json['term'] : null);
            if (! is_array($term)) {
                return ['success' => false, 'message' => 'term payload invalid'];
            }

            return [
                'success' => (bool) ($json['success'] ?? true),
                'message' => (string) ($json['message'] ?? 'ok'),
                'term' => $term,
            ];
        } catch (Throwable $e) {
            RuntimeLogger::warning('site_sync.term_failed', [
                'site_id' => (int) $site->id,
                'taxonomy' => $taxonomy,
                'term_id' => $termId,
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @return array{success: bool, message: string, batch?: SiteSyncBatchData}
     */
    private function decodeBatchResponse(bool $ok, int $status, mixed $json): array
    {
        if (! $ok) {
            $detail = '';
            if (is_array($json)) {
                $detail = trim((string) ($json['message'] ?? $json['error'] ?? ''));
            }

            return [
                'success' => false,
                'message' => $detail !== ''
                    ? 'batch HTTP '.$status.': '.$detail
                    : 'batch HTTP '.$status,
            ];
        }

        if (! is_array($json)) {
            return ['success' => false, 'message' => 'batch json invalid'];
        }

        $payload = is_array($json['batch'] ?? null) ? $json['batch'] : $json;
        if (! isset($payload['schema'])) {
            $payload['schema'] = SiteSyncSchema::VERSION;
        }

        try {
            return [
                'success' => true,
                'message' => 'ok',
                'batch' => SiteSyncBatchData::fromArray($payload),
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Pretty permalinks first; on 404 retry index.php?rest_route= (hosts without /wp-json rewrite).
     *
     * @return \Illuminate\Http\Client\Response
     */
    private function getWpRest(string $base, string $token, string $route, int $timeout): mixed
    {
        $http = Http::timeout($timeout)->acceptJson()->withToken($token);
        $response = $http->get($base.'/wp-json'.$route);
        if ($response->status() !== 404) {
            return $response;
        }

        return Http::timeout($timeout)
            ->acceptJson()
            ->withToken($token)
            ->get($base.'/', ['rest_route' => $route]);
    }

    /**
     * @return array{token: string, base: string, error: ?string}
     */
    private function authContext(Site $site): array
    {
        $site->loadMissing('metas');
        $token = trim((string) ($site->getMeta('seo_read_token') ?? ''));
        if ($token === '') {
            return ['token' => '', 'base' => '', 'error' => 'Thiếu SEO Read Token.'];
        }

        $base = $this->baseUrl($site);
        if ($base === null) {
            return ['token' => '', 'base' => '', 'error' => 'Domain site không hợp lệ.'];
        }

        return ['token' => $token, 'base' => rtrim($base, '/'), 'error' => null];
    }

    private function baseUrl(Site $site): ?string
    {
        $domain = trim((string) $site->domain);
        if ($domain === '') {
            return null;
        }

        return preg_match('#^https?://#i', $domain) === 1
            ? rtrim($domain, '/')
            : 'https://'.ltrim($domain, '/');
    }
}
