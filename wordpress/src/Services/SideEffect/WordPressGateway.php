<?php

declare(strict_types=1);

namespace Omnichannel\Addons\WordPress\Services\SideEffect;

use App\Models\Site;
use Closure;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGate;
use Omnichannel\Addons\WordPress\Services\PublishingGate\PublishingGateBlockedException;
use Omnichannel\Addons\WordPress\Services\WpSyncLeaseHeartbeat;
use Omnichannel\Addons\WordPress\Services\WordPressWriteReadinessGuard;
use Omnichannel\Addons\Content\Models\SeoArticle;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Sole WordPress mutating HTTP boundary: every POST/PUT/PATCH/DELETE that changes something on WordPress passes
 * through here, where the publishing gate has the last word and the ledger keeps the trace.
 */
final class WordPressGateway
{
    public function __construct(
        private readonly WordPressSideEffectGuard $guard,
        private readonly WordPressSideEffectLedger $ledger,
        private readonly WordPressWriteReadinessGuard $writeReadiness,
    ) {}

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $query
     */
    public function getJson(
        ?WordPressExecutionContext $context,
        string $operation,
        string $url,
        string $bearerToken,
        int $timeoutSeconds,
        array $query = [],
        ?int $articleId = null,
        ?int $siteId = null,
    ): Response {
        $this->guard->assertAllowed($context, $operation, [
            'article_id' => $articleId ?? $context?->articleId(),
            'site_id' => $siteId ?? $context?->siteId(),
            'url_host' => parse_url($url, PHP_URL_HOST),
            'url_path' => parse_url($url, PHP_URL_PATH),
        ]);

        assert($context instanceof WordPressExecutionContext);

        $attemptId = $this->ledger->begin($operation, $context);

        try {
            $response = Http::timeout($timeoutSeconds)
                ->acceptJson()
                ->withToken($bearerToken)
                ->get($url, $query);

            WpSyncLeaseHeartbeat::touch();

            if ($response->successful()) {
                $this->ledger->complete($attemptId, null, ['http_status' => $response->status()]);
            } else {
                $this->ledger->fail($attemptId, 'HTTP '.$response->status(), ['http_status' => $response->status()]);
            }

            return $response;
        } catch (\Throwable $e) {
            WpSyncLeaseHeartbeat::touch();
            $this->ledger->fail($attemptId, $e->getMessage());
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function postJson(
        ?WordPressExecutionContext $context,
        string $operation,
        string $url,
        string $bearerToken,
        array $body,
        int $timeoutSeconds,
        ?int $articleId = null,
        ?int $siteId = null,
    ): Response {
        $this->guard->assertAllowed($context, $operation, [
            'article_id' => $articleId ?? $context?->articleId(),
            'site_id' => $siteId ?? $context?->siteId(),
            'url_host' => parse_url($url, PHP_URL_HOST),
            'url_path' => parse_url($url, PHP_URL_PATH),
        ]);

        assert($context instanceof WordPressExecutionContext);
        $articleIdForGuard = (int) ($articleId ?? $context->articleId() ?? 0);
        $articleForGuard = $articleIdForGuard > 0 ? SeoArticle::query()->find($articleIdForGuard) : null;
        if ($articleForGuard instanceof SeoArticle) {
            $this->writeReadiness->assertCanWriteToWordPress($articleForGuard, $operation);
        }
        $this->allowed($operation, $context, (int) ($siteId ?? $context->siteId() ?? $articleForGuard?->site_id) ?: null, $articleForGuard, $body);

        return $this->request($operation, $context, $body, static fn (): Response => Http::timeout($timeoutSeconds)
            ->acceptJson()
            ->withToken($bearerToken)
            ->post($url, $body));
    }

    /**
     * A write that comes without a context of its own: images, reviews, site data. Inside a delivery it belongs to it.
     *
     * @param  array<string, mixed>  $json
     * @param  array{name: string, bytes: string, mime: string, raw?: bool}|null  $file
     * @param  array<int, string|null>  $attachments  existing images this changes: id => address, when known
     */
    public function write(
        string $operation,
        Site $site,
        string $url,
        string $bearerToken,
        int $timeoutSeconds,
        array $json = [],
        ?array $file = null,
        ?SeoArticle $article = null,
        array $attachments = [],
        string $method = 'post',
    ): Response {
        $context = app(PublishingGate::class)->delivery()?->context ?? new DirectWordPressContext((int) $site->id, $article !== null ? (int) $article->id : null);
        $this->allowed($operation, $context, (int) $site->id, $article, $json, $attachments);

        return $this->request($operation, $context, $json, static function () use ($url, $bearerToken, $timeoutSeconds, $json, $file, $method): Response {
            $http = Http::timeout($timeoutSeconds)->acceptJson()->withToken($bearerToken);
            if ($file !== null && ($file['raw'] ?? false)) {
                return $http->withHeaders(['Content-Type' => $file['mime']])->withBody($file['bytes'], $file['mime'])->post($url);
            }
            if ($file !== null) {
                $http = $http->attach('file', $file['bytes'], $file['name'], ['Content-Type' => $file['mime']]);
            }

            return $method === 'delete' ? $http->delete($url) : $http->post($url, $json);
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<int, string|null>  $attachments
     *
     * @throws PublishingGateBlockedException
     */
    private function allowed(string $operation, WordPressExecutionContext $context, ?int $siteId, ?SeoArticle $article, array $body, array $attachments = []): void
    {
        try {
            app(PublishingGate::class)->assertWrite($operation, $context, $siteId, $article, $body, $attachments);
        } catch (PublishingGateBlockedException $e) {
            $this->ledger->recordBlocked($operation, $context, $e->errorCode(), $context->correlationId());
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $body  what is sent, for the ledger
     * @param  Closure(): Response  $send
     */
    private function request(string $operation, WordPressExecutionContext $context, array $body, Closure $send): Response
    {
        $attemptId = $this->ledger->begin($operation, $context);

        try {
            $response = $send();

            \Omnichannel\Addons\WordPress\Services\WpSyncLeaseHeartbeat::touch();

            if ($response->successful()) {
                $decoded = $response->json();
                $remoteId = is_array($decoded) ? (int) ($decoded['wp_post_id'] ?? 0) : 0;
                $outcome = [
                    'http_status' => $response->status(),
                    'wp_status_after' => is_array($decoded) ? (string) ($decoded['status'] ?? $decoded['post_status'] ?? '') : null,
                    'detail' => [
                        'requested_status' => isset($body['status']) ? (string) $body['status'] : null,
                        'content_sent' => array_key_exists('post_content', $body),
                        'wp_success' => is_array($decoded) ? (bool) ($decoded['success'] ?? false) : null,
                    ],
                ];
                if (is_array($decoded) && ($decoded['success'] ?? true) === false) {
                    $this->ledger->fail($attemptId, 'WP success=false: '.mb_substr((string) ($decoded['message'] ?? ''), 0, 300), $outcome);
                } else {
                    $this->ledger->complete($attemptId, $remoteId > 0 ? $remoteId : null, $outcome);
                }
            } else {
                $this->ledger->fail($attemptId, 'HTTP '.$response->status(), [
                    'http_status' => $response->status(),
                    'detail' => ['requested_status' => isset($body['status']) ? (string) $body['status'] : null],
                ]);
            }

            return $response;
        } catch (\Throwable $e) {
            \Omnichannel\Addons\WordPress\Services\WpSyncLeaseHeartbeat::touch();
            $this->ledger->fail($attemptId, $e->getMessage());
            throw $e;
        }
    }
}
