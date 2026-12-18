<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;

/**
 * Thin Drive v3 REST client: token freshness, one refresh-and-retry on 401,
 * bounded exponential backoff on 429/5xx, normalized errors. No business logic.
 */
class GoogleDriveClient
{
    public const API = 'https://www.googleapis.com/drive/v3';

    public const UPLOAD_API = 'https://www.googleapis.com/upload/drive/v3';

    public const FOLDER_MIME = 'application/vnd.google-apps.folder';

    public const FILE_FIELDS = 'id,name,mimeType,parents,md5Checksum,size,version,modifiedTime,trashed,webViewLink';

    private const MAX_ATTEMPTS = 3;

    /** @var \Closure(int): void */
    private \Closure $sleeper;

    public function __construct(private readonly GoogleDriveOAuthService $oauth)
    {
        $this->sleeper = static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * Test hook: replace backoff sleep.
     *
     * @param  \Closure(int): void  $sleeper
     */
    public function setSleeper(\Closure $sleeper): void
    {
        $this->sleeper = $sleeper;
    }

    /**
     * @return array<string, mixed>
     */
    public function about(GoogleDriveConnection $connection): array
    {
        return $this->json($connection, 'GET', self::API.'/about', [
            'fields' => 'user(emailAddress,displayName),storageQuota(limit,usage)',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getFile(GoogleDriveConnection $connection, string $fileId): array
    {
        return $this->json($connection, 'GET', self::API.'/files/'.rawurlencode($fileId), [
            'fields' => self::FILE_FIELDS,
            'supportsAllDrives' => 'true',
        ]);
    }

    /**
     * @return array{files: list<array<string, mixed>>, nextPageToken: string|null}
     */
    public function listFiles(GoogleDriveConnection $connection, string $query, ?string $pageToken = null, int $pageSize = 100): array
    {
        $params = [
            'q' => $query,
            'fields' => 'nextPageToken,files('.self::FILE_FIELDS.')',
            'pageSize' => max(1, min(1000, $pageSize)),
            'orderBy' => 'folder,name',
            'spaces' => 'drive',
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
        ];
        if ($pageToken !== null && $pageToken !== '') {
            $params['pageToken'] = $pageToken;
        }

        $payload = $this->json($connection, 'GET', self::API.'/files', $params);

        return [
            'files' => array_values(array_filter((array) ($payload['files'] ?? []), 'is_array')),
            'nextPageToken' => isset($payload['nextPageToken']) ? (string) $payload['nextPageToken'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createFolder(GoogleDriveConnection $connection, string $name, ?string $parentId): array
    {
        $metadata = ['name' => $name, 'mimeType' => self::FOLDER_MIME];
        if ($parentId !== null && $parentId !== '') {
            $metadata['parents'] = [$parentId];
        }

        return $this->json($connection, 'POST', self::API.'/files?'.http_build_query([
            'fields' => self::FILE_FIELDS,
            'supportsAllDrives' => 'true',
        ]), $metadata);
    }

    /**
     * @return array<string, mixed>
     */
    public function uploadFile(GoogleDriveConnection $connection, string $name, string $parentId, string $mimeType, string $content): array
    {
        [$body, $contentType] = $this->multipart(['name' => $name, 'mimeType' => $mimeType, 'parents' => [$parentId]], $mimeType, $content);

        return $this->raw($connection, 'POST', self::UPLOAD_API.'/files?'.http_build_query([
            'uploadType' => 'multipart',
            'fields' => self::FILE_FIELDS,
            'supportsAllDrives' => 'true',
        ]), body: $body, contentType: $contentType)->json() ?? [];
    }

    /**
     * Replaces content of an existing file in place (file ID preserved, Drive version increments).
     *
     * @return array<string, mixed>
     */
    public function updateFileContent(GoogleDriveConnection $connection, string $fileId, string $mimeType, string $content): array
    {
        [$body, $contentType] = $this->multipart(['mimeType' => $mimeType], $mimeType, $content);

        return $this->raw($connection, 'PATCH', self::UPLOAD_API.'/files/'.rawurlencode($fileId).'?'.http_build_query([
            'uploadType' => 'multipart',
            'fields' => self::FILE_FIELDS,
            'supportsAllDrives' => 'true',
        ]), body: $body, contentType: $contentType)->json() ?? [];
    }

    public function downloadContent(GoogleDriveConnection $connection, string $fileId): string
    {
        return $this->raw($connection, 'GET', self::API.'/files/'.rawurlencode($fileId).'?'.http_build_query([
            'alt' => 'media',
            'supportsAllDrives' => 'true',
        ]))->body();
    }

    public function getStartPageToken(GoogleDriveConnection $connection): string
    {
        $payload = $this->json($connection, 'GET', self::API.'/changes/startPageToken', ['supportsAllDrives' => 'true']);
        $token = trim((string) ($payload['startPageToken'] ?? ''));
        if ($token === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::SERVER_ERROR, 'missing_start_page_token');
        }

        return $token;
    }

    /**
     * @return array{changes: list<array<string, mixed>>, nextPageToken: string|null, newStartPageToken: string|null}
     */
    public function listChanges(GoogleDriveConnection $connection, string $pageToken): array
    {
        $payload = $this->json($connection, 'GET', self::API.'/changes', [
            'pageToken' => $pageToken,
            'pageSize' => 200,
            'includeRemoved' => 'true',
            'spaces' => 'drive',
            'supportsAllDrives' => 'true',
            'includeItemsFromAllDrives' => 'true',
            'fields' => 'nextPageToken,newStartPageToken,changes(fileId,removed,time,file('.self::FILE_FIELDS.'))',
        ]);

        return [
            'changes' => array_values(array_filter((array) ($payload['changes'] ?? []), 'is_array')),
            'nextPageToken' => isset($payload['nextPageToken']) ? (string) $payload['nextPageToken'] : null,
            'newStartPageToken' => isset($payload['newStartPageToken']) ? (string) $payload['newStartPageToken'] : null,
        ];
    }

    /**
     * Returns a valid access token, refreshing (and persisting) when expired.
     */
    public function accessToken(GoogleDriveConnection $connection, bool $forceRefresh = false): string
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $token = trim((string) ($credentials['access_token'] ?? ''));
        $refresh = trim((string) ($credentials['refresh_token'] ?? ''));

        if ($token === '' && $refresh === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::NOT_CONNECTED, 'google_drive_not_connected');
        }

        if ($forceRefresh || $token === '' || $this->oauth->isAccessTokenExpired($credentials)) {
            try {
                $payload = $this->oauth->refreshAccessToken($connection);
            } catch (GoogleDriveApiException $e) {
                if ($e->requiresReauthorization()) {
                    $this->markReauthorizationRequired($connection, $e->getMessage());
                }
                throw $e;
            }

            $this->oauth->applyTokenResponse($connection, $payload);
            if ($connection->status === 'token_expired') {
                $connection->status = 'connected';
            }
            $connection->save();
            $token = trim((string) ($connection->credentials['access_token'] ?? ''));
        }

        return $token;
    }

    /**
     * @param  array<string, mixed>  $payload  query for GET, JSON body otherwise
     * @return array<string, mixed>
     */
    private function json(GoogleDriveConnection $connection, string $method, string $url, array $payload = []): array
    {
        $response = $this->raw($connection, $method, $url, $payload);
        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function raw(
        GoogleDriveConnection $connection,
        string $method,
        string $url,
        array $payload = [],
        ?string $body = null,
        ?string $contentType = null,
    ): Response {
        $refreshed = false;
        $attempt = 0;

        while (true) {
            $attempt++;
            $token = $this->accessToken($connection);

            try {
                $request = Http::withToken($token)->timeout(60)->acceptJson();
                if ($body !== null) {
                    $response = $request->withBody($body, (string) $contentType)->send($method, $url);
                } elseif (strtoupper($method) === 'GET') {
                    // An explicit empty `query` option would strip the query string already in $url.
                    $response = $payload === [] ? $request->get($url) : $request->get($url, $payload);
                } else {
                    $response = $request->send($method, $url, ['json' => $payload]);
                }
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                if ($attempt < self::MAX_ATTEMPTS) {
                    ($this->sleeper)($this->backoffMs($attempt));

                    continue;
                }

                throw new GoogleDriveApiException(GoogleDriveApiException::NETWORK, GoogleDriveErrorSanitizer::clean($e->getMessage()));
            }

            if ($response->successful()) {
                return $response;
            }

            if ($response->status() === 401 && ! $refreshed) {
                $refreshed = true;
                $this->accessToken($connection, forceRefresh: true);

                continue;
            }

            $error = $this->mapError($response);

            if ($error->isRetryable() && $attempt < self::MAX_ATTEMPTS) {
                ($this->sleeper)($this->backoffMs($attempt, $response));

                continue;
            }

            if ($error->requiresReauthorization()) {
                $this->markReauthorizationRequired($connection, $error->getMessage());
            }

            throw $error;
        }
    }

    private function mapError(Response $response): GoogleDriveApiException
    {
        $status = $response->status();
        $message = (string) ($response->json('error.message') ?? $response->json('error_description') ?? 'google_drive_http_'.$status);
        $reason = $response->json('error.errors.0.reason') ?? $response->json('error.details.0.reason') ?? $response->json('error.status');
        $reason = is_string($reason) ? $reason : null;

        $kind = match (true) {
            $status === 401 => GoogleDriveApiException::REAUTHORIZATION_REQUIRED,
            $status === 429 => GoogleDriveApiException::RATE_LIMITED,
            $status === 403 && in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'RATE_LIMIT_EXCEEDED'], true) => GoogleDriveApiException::RATE_LIMITED,
            $status === 403 && in_array($reason, ['insufficientPermissions', 'ACCESS_TOKEN_SCOPE_INSUFFICIENT', 'authError'], true) => GoogleDriveApiException::REAUTHORIZATION_REQUIRED,
            $status === 403 => GoogleDriveApiException::FORBIDDEN,
            $status === 404 => GoogleDriveApiException::NOT_FOUND,
            $status >= 500 => GoogleDriveApiException::SERVER_ERROR,
            default => GoogleDriveApiException::INVALID_REQUEST,
        };

        return new GoogleDriveApiException($kind, GoogleDriveErrorSanitizer::clean($message), $status, $reason);
    }

    private function backoffMs(int $attempt, ?Response $response = null): int
    {
        $retryAfter = $response !== null ? (int) $response->header('Retry-After') : 0;
        if ($retryAfter > 0) {
            return min(30, $retryAfter) * 1000;
        }

        return (int) (500 * (2 ** ($attempt - 1))) + random_int(0, 250);
    }

    private function markReauthorizationRequired(GoogleDriveConnection $connection, string $message): void
    {
        $connection->status = 'reauthorization_required';
        $connection->last_error = GoogleDriveErrorSanitizer::clean($message);
        $connection->last_checked_at = now();
        $connection->save();
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array{0: string, 1: string}
     */
    private function multipart(array $metadata, string $mimeType, string $content): array
    {
        $boundary = 'seoops_'.Str::random(24);
        $body = '--'.$boundary."\r\n"
            ."Content-Type: application/json; charset=UTF-8\r\n\r\n"
            .json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\r\n"
            .'--'.$boundary."\r\n"
            .'Content-Type: '.$mimeType."\r\n\r\n"
            .$content."\r\n"
            .'--'.$boundary.'--';

        return [$body, 'multipart/related; boundary='.$boundary];
    }
}
