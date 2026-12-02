<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticTag;

use Omnichannel\Addons\SearchIntelligence\Services\Semantic\Exceptions\SemanticTimeoutException;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\Exceptions\SemanticTransportException;
use Omnichannel\Addons\SearchIntelligence\Services\Semantic\SemanticAnalyticsClient;
use Throwable;

/**
 * Task 2A transport for /v1/semantic-tags/{discover,targets}.
 *
 * Never throws: the Editor must keep working when the Semantic service is down, slow or rejects the payload.
 * Result: {status: ok|unavailable|disabled|invalid, data?: array, reason?: string}.
 */
final class SemanticTagClient
{
    public function __construct(
        private readonly SemanticAnalyticsClient $client,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('semantic.enabled', false) && (bool) config('semantic_tags.enabled', false);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: string, data?: array<string, mixed>, reason?: string}
     */
    public function discover(array $body, ?string $requestId = null): array
    {
        return $this->call('/v1/semantic-tags/discover', $body, $requestId);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: string, data?: array<string, mixed>, reason?: string}
     */
    public function targets(array $body, ?string $requestId = null): array
    {
        return $this->call('/v1/semantic-tags/targets', $body, $requestId);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{status: string, data?: array<string, mixed>, reason?: string}
     */
    private function call(string $path, array $body, ?string $requestId): array
    {
        if (! self::enabled()) {
            return ['status' => 'disabled', 'reason' => 'semantic_disabled'];
        }

        try {
            $data = $this->client->postJson($path, $body, $requestId, (int) config('semantic_tags.timeout_seconds', 20));
        } catch (SemanticTimeoutException) {
            return ['status' => 'unavailable', 'reason' => 'semantic_timeout'];
        } catch (SemanticTransportException $e) {
            report($e);

            return ['status' => 'invalid', 'reason' => 'semantic_rejected'];
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'unavailable', 'reason' => 'semantic_unavailable'];
        }

        return ['status' => 'ok', 'data' => $data];
    }
}
