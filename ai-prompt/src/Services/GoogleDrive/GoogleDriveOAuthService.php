<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;

/**
 * OAuth 2.0 (web server flow) for Google Drive. Independent from GSC OAuth and Google Login:
 * own session key, own callback route, own client credentials per connection.
 */
final class GoogleDriveOAuthService
{
    /**
     * Minimum scopes: drive.file (only files/folders this app creates or the user opens with it)
     * + userinfo.email (display the connected account). No full-Drive access.
     */
    public const SCOPES = [
        'https://www.googleapis.com/auth/drive.file',
        'https://www.googleapis.com/auth/userinfo.email',
    ];

    public const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

    public const CALLBACK_ROUTE = 'seo.google-drive.oauth.callback';

    public const REDIRECT_ROUTE = 'seo.google-drive.oauth.redirect';

    public const SESSION_KEY = 'gdrive_oauth_pending';

    public const FLASH_SUCCESS = 'gdrive_oauth_success';

    public const FLASH_ERROR = 'gdrive_oauth_error';

    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';

    private const USERINFO_URL = 'https://www.googleapis.com/oauth2/v2/userinfo';

    private const STATE_TTL_MINUTES = 15;

    public function redirectUri(): string
    {
        if (Route::has(self::CALLBACK_ROUTE)) {
            return route(self::CALLBACK_ROUTE, absolute: true);
        }

        return (string) config('services.google_drive.redirect', '');
    }

    public function scopeString(): string
    {
        return implode(' ', self::SCOPES);
    }

    public function hasOAuthApp(?GoogleDriveConnection $connection): bool
    {
        if ($connection === null) {
            return false;
        }

        return trim((string) $connection->oauth_client_id) !== ''
            && trim((string) $connection->oauth_client_secret) !== ''
            && $this->redirectUri() !== '';
    }

    /**
     * @return array{state: string, context: array<string, mixed>}
     */
    public function beginAuthorization(
        int $connectionId,
        int $userId,
        int $accountOwnerId,
        string $connectionHash,
        bool $forceConsent,
    ): array {
        $state = Str::random(64);
        $context = [
            'state' => $state,
            'connection_id' => $connectionId,
            'user_id' => $userId,
            'account_owner_id' => $accountOwnerId,
            'connection_hash' => $connectionHash,
            'force_consent' => $forceConsent,
            'created_at' => now()->toIso8601String(),
        ];

        session([self::SESSION_KEY => $context]);

        return ['state' => $state, 'context' => $context];
    }

    /**
     * One-time state check (CSRF): returns the pending context and clears it, or null when invalid/expired.
     *
     * @return array<string, mixed>|null
     */
    public function consumePendingContext(string $state): ?array
    {
        $pending = session(self::SESSION_KEY);
        if (! is_array($pending)) {
            return null;
        }

        $stored = (string) ($pending['state'] ?? '');
        if ($stored === '' || $state === '' || ! hash_equals($stored, $state)) {
            return null;
        }

        session()->forget(self::SESSION_KEY);

        try {
            $createdAt = \Carbon\Carbon::parse((string) ($pending['created_at'] ?? ''));
            if ($createdAt->lt(now()->subMinutes(self::STATE_TTL_MINUTES))) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $pending;
    }

    public function buildAuthorizationUrl(GoogleDriveConnection $connection, string $state, bool $forceConsent): string
    {
        $query = [
            'client_id' => trim((string) $connection->oauth_client_id),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => $this->scopeString(),
            'access_type' => 'offline',
            'include_granted_scopes' => 'false',
            'state' => $state,
        ];

        if ($forceConsent) {
            $query['prompt'] = 'consent';
        }

        return self::AUTH_URL.'?'.http_build_query($query);
    }

    /**
     * @return array<string, mixed>
     */
    public function exchangeAuthorizationCode(GoogleDriveConnection $connection, string $code): array
    {
        $response = Http::asForm()->timeout(25)->post(self::TOKEN_URL, [
            'code' => $code,
            'client_id' => trim((string) $connection->oauth_client_id),
            'client_secret' => trim((string) $connection->oauth_client_secret),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            throw new GoogleDriveApiException(
                GoogleDriveApiException::INVALID_REQUEST,
                GoogleDriveErrorSanitizer::clean((string) ($response->json('error_description') ?? $response->json('error') ?? 'token_exchange_failed')),
                $response->status(),
                is_string($response->json('error')) ? $response->json('error') : null,
            );
        }

        $payload = $response->json();
        if (! is_array($payload) || trim((string) ($payload['access_token'] ?? '')) === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'token_exchange_invalid_response');
        }

        return $payload;
    }

    /**
     * Refreshes the access token. invalid_grant (revoked / expired refresh token) => reauthorization_required.
     *
     * @return array<string, mixed>
     */
    public function refreshAccessToken(GoogleDriveConnection $connection): array
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $refreshToken = trim((string) ($credentials['refresh_token'] ?? ''));
        if ($refreshToken === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::REAUTHORIZATION_REQUIRED, 'missing_refresh_token');
        }

        try {
            $response = Http::asForm()->timeout(25)->post(self::TOKEN_URL, [
                'client_id' => trim((string) $connection->oauth_client_id),
                'client_secret' => trim((string) $connection->oauth_client_secret),
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);
        } catch (\Throwable $e) {
            throw new GoogleDriveApiException(GoogleDriveApiException::NETWORK, GoogleDriveErrorSanitizer::clean($e->getMessage()));
        }

        if (! $response->successful()) {
            $error = (string) ($response->json('error') ?? '');
            $kind = in_array($error, ['invalid_grant', 'unauthorized_client', 'invalid_client'], true) || $response->status() === 400 || $response->status() === 401
                ? GoogleDriveApiException::REAUTHORIZATION_REQUIRED
                : ($response->status() >= 500 ? GoogleDriveApiException::SERVER_ERROR : GoogleDriveApiException::INVALID_REQUEST);

            throw new GoogleDriveApiException(
                $kind,
                GoogleDriveErrorSanitizer::clean((string) ($response->json('error_description') ?? ($error !== '' ? $error : 'token_refresh_failed'))),
                $response->status(),
                $error !== '' ? $error : null,
            );
        }

        $payload = $response->json();
        if (! is_array($payload) || trim((string) ($payload['access_token'] ?? '')) === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::SERVER_ERROR, 'token_refresh_invalid_response');
        }

        return $payload;
    }

    /**
     * Merges a token response into encrypted credentials. Keeps the stored refresh_token when Google omits it.
     *
     * @param  array<string, mixed>  $tokenResponse
     */
    public function applyTokenResponse(GoogleDriveConnection $connection, array $tokenResponse): void
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];

        $accessToken = trim((string) ($tokenResponse['access_token'] ?? ''));
        if ($accessToken !== '') {
            $credentials['access_token'] = $accessToken;
        }

        $refreshToken = trim((string) ($tokenResponse['refresh_token'] ?? ''));
        if ($refreshToken !== '') {
            $credentials['refresh_token'] = $refreshToken;
        }

        $expiresIn = (int) ($tokenResponse['expires_in'] ?? 0);
        if ($expiresIn > 0) {
            $credentials['expires_at'] = now()->addSeconds($expiresIn)->toIso8601String();
        }

        $credentials['token_type'] = trim((string) ($tokenResponse['token_type'] ?? ($credentials['token_type'] ?? 'Bearer')));

        $scope = trim((string) ($tokenResponse['scope'] ?? ''));
        if ($scope !== '') {
            $connection->granted_scopes = $scope;
        }

        $connection->credentials = $credentials;
    }

    public function grantedDriveScope(GoogleDriveConnection $connection): bool
    {
        $granted = trim((string) $connection->granted_scopes);
        if ($granted === '') {
            // Older token responses may omit scope; the API test call is the authority then.
            return true;
        }

        $scopes = preg_split('/\s+/', $granted) ?: [];

        return in_array(self::DRIVE_SCOPE, $scopes, true)
            || in_array('https://www.googleapis.com/auth/drive', $scopes, true);
    }

    public function fetchAccountEmail(string $accessToken): ?string
    {
        try {
            $response = Http::withToken($accessToken)->timeout(15)->get(self::USERINFO_URL);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $email = trim((string) $response->json('email', ''));

        return $email !== '' ? $email : null;
    }

    /**
     * Best-effort token revocation at Google. Never throws.
     */
    public function revoke(GoogleDriveConnection $connection): bool
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $token = trim((string) ($credentials['refresh_token'] ?? $credentials['access_token'] ?? ''));
        if ($token === '') {
            return false;
        }

        try {
            return Http::asForm()->timeout(15)->post(self::REVOKE_URL, ['token' => $token])->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function isAccessTokenExpired(array $credentials): bool
    {
        $expiresAt = trim((string) ($credentials['expires_at'] ?? ''));
        if ($expiresAt === '') {
            return true;
        }

        try {
            return now()->gte(\Carbon\Carbon::parse($expiresAt)->subSeconds(60));
        } catch (\Throwable) {
            return true;
        }
    }
}
