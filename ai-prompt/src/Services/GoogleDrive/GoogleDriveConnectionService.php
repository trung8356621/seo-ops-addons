<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Services\GoogleDrive;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveFile;

/**
 * Owner-scoped lifecycle of Google Drive connections: settings, OAuth completion, status, test,
 * root folder, disconnect/delete. Every lookup is filtered by account_owner_id.
 */
class GoogleDriveConnectionService
{
    public const DEFAULT_ROOT_FOLDER_NAME = 'SEO-OPS';

    private ?bool $tableExists = null;

    public function __construct(
        private readonly GoogleDriveOAuthService $oauth,
        private readonly GoogleDriveClient $client,
    ) {}

    public function ownerIdForUser(User|int|null $user): int
    {
        if (is_int($user)) {
            $authUser = auth()->user();
            $user = $authUser instanceof User && (int) $authUser->id === $user
                ? $authUser
                : ($user > 0 ? User::query()->find($user) : null);
        }

        if (! $user instanceof User) {
            return 0;
        }

        return (int) ($user->accountOwnerId() ?? $user->id);
    }

    /**
     * @return Collection<int, GoogleDriveConnection>
     */
    public function allForOwner(int $ownerId): Collection
    {
        if ($ownerId <= 0 || ! $this->hasTable()) {
            return new Collection();
        }

        return GoogleDriveConnection::query()
            ->where('account_owner_id', $ownerId)
            ->orderBy('id')
            ->get();
    }

    /**
     * Connections visible to a user (their account owner's). Never throws: listing must not break the page.
     *
     * @return Collection<int, GoogleDriveConnection>
     */
    public function allForUser(int $userId): Collection
    {
        if ($userId <= 0 || ! $this->hasTable()) {
            return new Collection();
        }

        try {
            return $this->allForOwner($this->ownerIdForUser($userId));
        } catch (\Throwable) {
            return new Collection();
        }
    }

    /**
     * Default connection for an owner (consumers: first connected, else first).
     */
    public function resolveForOwner(int $ownerId): ?GoogleDriveConnection
    {
        $all = $this->allForOwner($ownerId);

        return $all->first(fn (GoogleDriveConnection $c): bool => $this->isConnected($c)) ?? $all->first();
    }

    public function resolveByIdForOwner(int $ownerId, int $connectionId): ?GoogleDriveConnection
    {
        if ($ownerId <= 0 || $connectionId <= 0 || ! $this->hasTable()) {
            return null;
        }

        return GoogleDriveConnection::query()
            ->where('id', $connectionId)
            ->where('account_owner_id', $ownerId)
            ->first();
    }

    /**
     * @param  array{name?: string|null, oauth_client_id?: string|null, oauth_client_secret?: string|null}  $payload
     */
    public function createForOwner(int $ownerId, int $userId, array $payload = []): GoogleDriveConnection
    {
        if ($ownerId <= 0) {
            throw new \InvalidArgumentException('google_drive_owner_required');
        }

        $connection = new GoogleDriveConnection([
            'user_id' => $userId > 0 ? $userId : null,
            'account_owner_id' => $ownerId,
            'name' => 'Google Drive',
            'status' => 'not_configured',
        ]);

        return $this->saveSettings($connection, $payload);
    }

    /**
     * Blank client secret keeps the stored one (same contract as GSC).
     *
     * @param  array{name?: string|null, oauth_client_id?: string|null, oauth_client_secret?: string|null}  $payload
     */
    public function saveSettings(GoogleDriveConnection $connection, array $payload): GoogleDriveConnection
    {
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name !== '') {
            $connection->name = mb_substr($name, 0, 120);
        }

        $clientId = trim((string) ($payload['oauth_client_id'] ?? ''));
        $clientChanged = false;
        if ($clientId !== '') {
            $clientChanged = $connection->exists && $clientId !== (string) $connection->oauth_client_id;
            $connection->oauth_client_id = $clientId;
        }

        $secret = trim((string) ($payload['oauth_client_secret'] ?? ''));
        if ($secret !== '') {
            $connection->oauth_client_secret = $secret;
        }

        // Tokens are bound to the OAuth client that issued them.
        if ($clientChanged && $this->hasTokens($connection)) {
            $connection->credentials = null;
            $connection->status = 'reauthorization_required';
        }

        $connection->status = $this->resolveEffectiveStatus($connection);
        $connection->save();

        return $connection;
    }

    /**
     * Persists tokens from the OAuth callback. When a different Google account is connected,
     * root folder + file index + change cursor from the previous account are reset.
     *
     * @param  array<string, mixed>  $tokenResponse
     */
    public function completeAuthorization(GoogleDriveConnection $connection, array $tokenResponse, ?string $accountEmail): GoogleDriveConnection
    {
        $previousEmail = strtolower(trim((string) $connection->account_email));
        $newEmail = strtolower(trim((string) $accountEmail));

        $this->oauth->applyTokenResponse($connection, $tokenResponse);

        if ($previousEmail !== '' && $newEmail !== '' && $previousEmail !== $newEmail) {
            $this->resetDriveState($connection);
        }

        if ($newEmail !== '') {
            $connection->account_email = $accountEmail;
        }

        if (! $this->oauth->grantedDriveScope($connection)) {
            $connection->status = 'reauthorization_required';
            $connection->last_error = 'drive_scope_not_granted';
            $connection->last_checked_at = now();
            $connection->save();

            return $connection;
        }

        $connection->status = 'connected';
        $connection->last_error = null;
        $connection->last_checked_at = now();
        $connection->status = $this->resolveEffectiveStatus($connection);
        $connection->save();

        return $connection;
    }

    public function hasOAuthApp(?GoogleDriveConnection $connection): bool
    {
        return $connection !== null
            && trim((string) $connection->oauth_client_id) !== ''
            && trim((string) $connection->oauth_client_secret) !== '';
    }

    public function hasTokens(?GoogleDriveConnection $connection): bool
    {
        if ($connection === null || ! is_array($connection->credentials)) {
            return false;
        }

        return trim((string) ($connection->credentials['refresh_token'] ?? '')) !== '';
    }

    public function isConnected(?GoogleDriveConnection $connection): bool
    {
        return $connection !== null
            && in_array($this->resolveEffectiveStatus($connection), ['connected', 'token_expired'], true);
    }

    /**
     * not_configured | not_connected | reauthorization_required | token_expired | connected
     */
    public function resolveEffectiveStatus(GoogleDriveConnection $connection): string
    {
        if (! $this->hasOAuthApp($connection)) {
            return 'not_configured';
        }

        if ((string) $connection->status === 'reauthorization_required') {
            return 'reauthorization_required';
        }

        if (! $this->hasTokens($connection)) {
            return 'not_connected';
        }

        if ($this->oauth->isAccessTokenExpired((array) $connection->credentials)) {
            return 'token_expired';
        }

        return 'connected';
    }

    /**
     * UI status: adds root_folder_required when connected without a root folder.
     */
    public function uiStatus(GoogleDriveConnection $connection): string
    {
        $status = $this->resolveEffectiveStatus($connection);
        if (in_array($status, ['connected', 'token_expired'], true) && trim((string) $connection->root_folder_id) === '') {
            return 'root_folder_required';
        }

        return $status;
    }

    /**
     * Safe (secret-free) description for UI / API consumers.
     *
     * @return array<string, mixed>
     */
    public function describe(GoogleDriveConnection $connection): array
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];

        return [
            'id' => (int) $connection->id,
            'name' => (string) $connection->name,
            'status' => $this->resolveEffectiveStatus($connection),
            'ui_status' => $this->uiStatus($connection),
            'account_email' => $connection->account_email,
            'has_oauth_app' => $this->hasOAuthApp($connection),
            'has_client_secret' => trim((string) $connection->oauth_client_secret) !== '',
            'oauth_client_id' => (string) $connection->oauth_client_id,
            'granted_scopes' => $connection->granted_scopes,
            'token_expires_at' => $credentials['expires_at'] ?? null,
            'root_folder_id' => $connection->root_folder_id,
            'root_folder_name' => $connection->root_folder_name,
            'has_change_cursor' => trim((string) $connection->changes_page_token) !== '',
            'last_error' => $connection->last_error,
            'last_checked_at' => $connection->last_checked_at?->toIso8601String(),
            'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
        ];
    }

    /**
     * Live check: token validity (refresh if needed), Drive reachability, root folder accessibility.
     *
     * @return array{ok: bool, message: string, account_email: string|null, root_folder_ok: bool|null, error_kind: string|null}
     */
    public function testConnection(GoogleDriveConnection $connection): array
    {
        if (! $this->hasOAuthApp($connection)) {
            return $this->testResult($connection, false, 'oauth_app_not_configured', null, null, GoogleDriveApiException::NOT_CONNECTED);
        }

        if (! $this->hasTokens($connection)) {
            return $this->testResult($connection, false, 'not_connected', null, null, GoogleDriveApiException::NOT_CONNECTED);
        }

        try {
            $about = $this->client->about($connection);
            $email = trim((string) ($about['user']['emailAddress'] ?? ''));
            if ($email !== '') {
                $connection->account_email = $email;
            }

            $rootOk = null;
            if (trim((string) $connection->root_folder_id) !== '') {
                $rootOk = $this->rootFolderUsable($connection);
            }

            $connection->status = 'connected';
            $connection->status = $this->resolveEffectiveStatus($connection);
            $connection->last_error = $rootOk === false ? 'root_folder_unavailable' : null;
            $connection->last_checked_at = now();
            $connection->save();

            return $this->testResult(
                $connection,
                $rootOk !== false,
                $rootOk === false ? 'root_folder_unavailable' : 'ok',
                $connection->account_email,
                $rootOk,
                null,
            );
        } catch (GoogleDriveApiException $e) {
            $fresh = $connection->fresh() ?? $connection;
            if (! $e->requiresReauthorization()) {
                $fresh->last_error = $e->getMessage();
                $fresh->last_checked_at = now();
                $fresh->save();
            }

            return $this->testResult($fresh, false, $e->getMessage(), $fresh->account_email, null, $e->kind);
        }
    }

    /**
     * Folders visible to this app (drive.file => folders created by SEO-OPS or opened with it).
     *
     * @return list<array{id: string, name: string}>
     */
    public function listSelectableRootFolders(GoogleDriveConnection $connection): array
    {
        $result = $this->client->listFiles(
            $connection,
            "mimeType = '".GoogleDriveClient::FOLDER_MIME."' and trashed = false",
            null,
            200,
        );

        $folders = [];
        foreach ($result['files'] as $file) {
            $id = (string) ($file['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $folders[] = ['id' => $id, 'name' => (string) ($file['name'] ?? $id)];
        }

        return $folders;
    }

    public function createRootFolder(GoogleDriveConnection $connection, ?string $name = null): GoogleDriveConnection
    {
        $name = trim((string) $name);
        $name = $name !== '' ? GoogleDrivePaths::sanitizeName($name) : self::DEFAULT_ROOT_FOLDER_NAME;

        $folder = $this->client->createFolder($connection, $name, null);

        return $this->applyRootFolder($connection, $folder);
    }

    public function selectRootFolder(GoogleDriveConnection $connection, string $folderId): GoogleDriveConnection
    {
        $folderId = trim($folderId);
        if ($folderId === '' || ! GoogleDrivePaths::isValidId($folderId)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'invalid_folder_id');
        }

        $file = $this->client->getFile($connection, $folderId);
        if (($file['mimeType'] ?? '') !== GoogleDriveClient::FOLDER_MIME || (bool) ($file['trashed'] ?? false)) {
            throw new GoogleDriveApiException(GoogleDriveApiException::INVALID_REQUEST, 'not_a_folder');
        }

        return $this->applyRootFolder($connection, $file);
    }

    public function disconnect(GoogleDriveConnection $connection, bool $revoke = true): void
    {
        if ($revoke) {
            $this->oauth->revoke($connection);
        }

        // Folder/file IDs and the index are kept so a reconnect of the same account resumes.
        $connection->credentials = null;
        $connection->granted_scopes = null;
        $connection->status = $this->hasOAuthApp($connection) ? 'not_connected' : 'not_configured';
        $connection->last_error = null;
        $connection->last_checked_at = now();
        $connection->save();
    }

    public function deleteForOwner(int $ownerId, int $connectionId): bool
    {
        $connection = $this->resolveByIdForOwner($ownerId, $connectionId);
        if ($connection === null) {
            return false;
        }

        $this->oauth->revoke($connection);
        GoogleDriveFile::query()->where('connection_id', $connection->id)->delete();
        $connection->delete();

        return true;
    }

    private function rootFolderUsable(GoogleDriveConnection $connection): bool
    {
        try {
            $file = $this->client->getFile($connection, (string) $connection->root_folder_id);
        } catch (GoogleDriveApiException $e) {
            if (in_array($e->kind, [GoogleDriveApiException::NOT_FOUND, GoogleDriveApiException::FORBIDDEN], true)) {
                return false;
            }
            throw $e;
        }

        return ($file['mimeType'] ?? '') === GoogleDriveClient::FOLDER_MIME && ! (bool) ($file['trashed'] ?? false);
    }

    /**
     * @param  array<string, mixed>  $folder
     */
    private function applyRootFolder(GoogleDriveConnection $connection, array $folder): GoogleDriveConnection
    {
        $id = (string) ($folder['id'] ?? '');
        if ($id === '') {
            throw new GoogleDriveApiException(GoogleDriveApiException::SERVER_ERROR, 'folder_create_failed');
        }

        if ($id !== (string) $connection->root_folder_id) {
            GoogleDriveFile::query()->where('connection_id', $connection->id)->delete();
            $connection->changes_page_token = null;
        }

        $connection->root_folder_id = $id;
        $connection->root_folder_name = (string) ($folder['name'] ?? $id);
        $connection->save();

        app(GoogleDriveFileIndex::class)->record($connection, $folder);

        return $connection;
    }

    private function resetDriveState(GoogleDriveConnection $connection): void
    {
        $connection->root_folder_id = null;
        $connection->root_folder_name = null;
        $connection->changes_page_token = null;
        if ($connection->exists) {
            GoogleDriveFile::query()->where('connection_id', $connection->id)->delete();
        }
    }

    /**
     * @return array{ok: bool, message: string, account_email: string|null, root_folder_ok: bool|null, error_kind: string|null}
     */
    private function testResult(GoogleDriveConnection $connection, bool $ok, string $message, ?string $email, ?bool $rootOk, ?string $kind): array
    {
        return [
            'ok' => $ok,
            'message' => $message,
            'account_email' => $email,
            'root_folder_ok' => $rootOk,
            'error_kind' => $kind,
        ];
    }

    private function hasTable(): bool
    {
        if ($this->tableExists !== null) {
            return $this->tableExists;
        }

        try {
            return $this->tableExists = Schema::connection('mysql')->hasTable('google_drive_connections');
        } catch (\Throwable) {
            return $this->tableExists = false;
        }
    }
}
