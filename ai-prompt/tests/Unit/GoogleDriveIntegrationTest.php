<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Omnichannel\Addons\AiPrompt\Contracts\GoogleDriveStorage;
use Omnichannel\Addons\AiPrompt\Enums\ApiConnectionType;
use Omnichannel\Addons\AiPrompt\Exceptions\GoogleDriveApiException;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveFile;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveClient;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveConnectionService;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveFileService;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveOAuthService;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDrivePaths;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveSyncService;
use Omnichannel\Addons\AiPrompt\Support\ApiConnectionProviders;
use Tests\TestCase;

final class GoogleDriveIntegrationTest extends TestCase
{
    private const OWNER = 700;

    /** @var array<string, array<string, mixed>> fake Drive: id => file */
    private array $files = [];

    /** @var list<array<string, mixed>> */
    private array $changeLog = [];

    private int $seq = 0;

    private int $tokenCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'services.google_drive.redirect' => 'https://example.test/seo/oauth/google-drive/callback',
            'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge('mysql');

        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_17_230000_create_google_drive_connection_tables.php';
        $migration->up();

        $client = app(GoogleDriveClient::class);
        $client->setSleeper(static function (int $ms): void {});
        $this->app->instance(GoogleDriveClient::class, $client);
    }

    public function test_settings_are_encrypted_and_owner_scoped(): void
    {
        $service = app(GoogleDriveConnectionService::class);
        $connection = $service->createForOwner(self::OWNER, 1, [
            'oauth_client_id' => 'cid.apps.googleusercontent.com',
            'oauth_client_secret' => 'super-secret',
        ]);

        $raw = (array) DB::connection('mysql')->table('google_drive_connections')->first();
        $this->assertStringNotContainsString('super-secret', (string) $raw['oauth_client_secret']);
        $this->assertSame('not_connected', $service->resolveEffectiveStatus($connection));
        $this->assertNotNull($service->resolveByIdForOwner(self::OWNER, (int) $connection->id));
        $this->assertNull($service->resolveByIdForOwner(self::OWNER + 1, (int) $connection->id));
        $this->assertCount(0, $service->allForOwner(self::OWNER + 1));

        $service->saveSettings($connection, ['oauth_client_secret' => '']);
        $this->assertSame('super-secret', $connection->fresh()->oauth_client_secret);
    }

    public function test_oauth_url_uses_minimum_scopes_and_state_is_single_use(): void
    {
        $connection = $this->connected(withRoot: false);
        $oauth = app(GoogleDriveOAuthService::class);

        $pending = $oauth->beginAuthorization((int) $connection->id, 1, self::OWNER, str_repeat('a', 32), true);
        $url = $oauth->buildAuthorizationUrl($connection, $pending['state'], true);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/userinfo.email', $query['scope']);
        $this->assertSame('offline', $query['access_type']);
        $this->assertSame('consent', $query['prompt']);
        $this->assertStringNotContainsString('auth/drive ', $query['scope'].' ');

        $this->assertNull($oauth->consumePendingContext('wrong'));
        $this->assertNotNull($oauth->consumePendingContext($pending['state']));
        $this->assertNull($oauth->consumePendingContext($pending['state']));
    }

    public function test_complete_authorization_stores_encrypted_tokens_and_resets_on_account_change(): void
    {
        $connection = $this->connected();
        $service = app(GoogleDriveConnectionService::class);
        $this->assertSame('root-1', $connection->root_folder_id);

        $raw = (string) DB::connection('mysql')->table('google_drive_connections')->value('credentials');
        $this->assertStringNotContainsString('refresh-1', $raw);

        $service->completeAuthorization($connection, [
            'access_token' => 'ya29.other', 'refresh_token' => 'refresh-2', 'expires_in' => 3600,
            'scope' => GoogleDriveOAuthService::DRIVE_SCOPE,
        ], 'someone-else@example.com');

        $fresh = $connection->fresh();
        $this->assertNull($fresh->root_folder_id);
        $this->assertSame('root_folder_required', $service->uiStatus($fresh));
    }

    public function test_missing_drive_scope_requires_reauthorization(): void
    {
        $service = app(GoogleDriveConnectionService::class);
        $connection = $service->createForOwner(self::OWNER, 1, ['oauth_client_id' => 'cid', 'oauth_client_secret' => 's']);
        $service->completeAuthorization($connection, [
            'access_token' => 'ya29.a', 'refresh_token' => 'r', 'expires_in' => 3600,
            'scope' => 'https://www.googleapis.com/auth/userinfo.email',
        ], 'a@example.com');

        $this->assertSame('reauthorization_required', $service->resolveEffectiveStatus($connection->fresh()));
    }

    public function test_expired_token_is_refreshed_before_api_call(): void
    {
        $connection = $this->connected();
        $connection->credentials = array_merge($connection->credentials, ['expires_at' => now()->subMinute()->toIso8601String()]);
        $connection->save();
        $this->fakeDrive();

        $result = app(GoogleDriveConnectionService::class)->testConnection($connection);

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame(1, $this->tokenCalls);
        $this->assertSame('ya29.refreshed', $connection->fresh()->credentials['access_token']);
        $this->assertSame('refresh-1', $connection->fresh()->credentials['refresh_token']);
    }

    public function test_revoked_refresh_token_marks_reauthorization_required(): void
    {
        $connection = $this->connected();
        $connection->credentials = array_merge($connection->credentials, ['expires_at' => now()->subMinute()->toIso8601String()]);
        $connection->save();
        $this->fakeDrive(refreshFails: true);

        $result = app(GoogleDriveConnectionService::class)->testConnection($connection);

        $this->assertFalse($result['ok']);
        $this->assertSame(GoogleDriveApiException::REAUTHORIZATION_REQUIRED, $result['error_kind']);
        $this->assertSame('reauthorization_required', $connection->fresh()->status);

        $this->expectException(GoogleDriveApiException::class);
        app(GoogleDriveStorage::class)->listFolder(self::OWNER);
    }

    public function test_rate_limit_is_retried_and_404_is_normalized(): void
    {
        $connection = $this->connected();
        $calls = 0;
        Http::fake([
            'www.googleapis.com/drive/v3/about*' => function () use (&$calls) {
                $calls++;

                return $calls < 2
                    ? Http::response(['error' => ['message' => 'slow down', 'errors' => [['reason' => 'userRateLimitExceeded']]]], 403)
                    : Http::response(['user' => ['emailAddress' => 'owner@example.com']]);
            },
            'www.googleapis.com/drive/v3/files/*' => Http::response(['error' => ['message' => 'File not found']], 404),
        ]);

        $about = app(GoogleDriveClient::class)->about($connection);
        $this->assertSame('owner@example.com', $about['user']['emailAddress']);
        $this->assertSame(2, $calls);

        try {
            app(GoogleDriveClient::class)->getFile($connection, 'missing-file');
            $this->fail('expected exception');
        } catch (GoogleDriveApiException $e) {
            $this->assertSame(GoogleDriveApiException::NOT_FOUND, $e->kind);
        }
    }

    public function test_unauthorized_response_refreshes_once_and_retries(): void
    {
        $connection = $this->connected();
        $aboutCalls = 0;
        Http::fake([
            'oauth2.googleapis.com/token' => function () {
                $this->tokenCalls++;

                return Http::response(['access_token' => 'ya29.new', 'expires_in' => 3600, 'token_type' => 'Bearer']);
            },
            'www.googleapis.com/drive/v3/about*' => function (Request $request) use (&$aboutCalls) {
                $aboutCalls++;

                return $request->hasHeader('Authorization', 'Bearer ya29.new')
                    ? Http::response(['user' => ['emailAddress' => 'owner@example.com']])
                    : Http::response(['error' => ['message' => 'Invalid Credentials']], 401);
            },
        ]);

        app(GoogleDriveClient::class)->about($connection);

        $this->assertSame(2, $aboutCalls);
        $this->assertSame(1, $this->tokenCalls);
    }

    public function test_folder_path_and_documents_preserve_ids(): void
    {
        $connection = $this->connected();
        $this->fakeDrive();
        $files = app(GoogleDriveFileService::class);

        $first = $files->ensureFolderPath($connection, 'Market Research/fashion/session-1');
        $this->assertCount(3, $first['created']);
        $again = $files->ensureFolderPath($connection, ['Market Research', 'fashion', 'session-1']);
        $this->assertSame($first['folder_id'], $again['folder_id']);
        $this->assertSame([], $again['created']);

        $created = $files->putDocument($connection, $first['folder_id'], 'CHECKPOINT.md', "# v1\n");
        $this->assertSame('created', $created['operation']);
        $this->assertSame('text/markdown', $created['mime_type']);
        $this->assertSame('Market Research/fashion/session-1/CHECKPOINT.md', $created['path']);

        $updated = $files->putDocument($connection, $first['folder_id'], 'CHECKPOINT.md', "# v2\n");
        $this->assertSame('updated', $updated['operation']);
        $this->assertSame($created['id'], $updated['id']);
        $this->assertGreaterThan($created['version'], $updated['version']);

        $same = $files->putDocument($connection, $first['folder_id'], 'CHECKPOINT.md', "# v2\n");
        $this->assertSame('unchanged', $same['operation']);

        $json = $files->putDocument($connection, $first['folder_id'], 'manifest.json', '{"a":1}');
        $this->assertSame('application/json', $json['mime_type']);
        $this->assertSame('{"a":1}', $files->readText($connection, $json['id'])['content']);

        $detect = $files->detectUpdate($connection, $created['id'], $created['version']);
        $this->assertTrue($detect['changed']);
    }

    public function test_document_validation_and_root_confinement(): void
    {
        $connection = $this->connected();
        $this->fakeDrive();
        $files = app(GoogleDriveFileService::class);
        $this->files['outside-1'] = ['id' => 'outside-1', 'name' => 'private.md', 'mimeType' => 'text/markdown', 'parents' => ['my-drive-root'], 'version' => '1', 'content' => 'x'];

        foreach ([
            fn () => $files->putDocument($connection, null, 'image.png', 'x'),
            fn () => $files->putDocument($connection, null, 'data.json', '{bad json'),
            fn () => $files->putDocument($connection, null, 'a.md', 'x', 'application/pdf'),
            fn () => $files->readText($connection, 'outside-1'),
            fn () => $files->ensureFolderPath($connection, '../escape'),
        ] as $i => $call) {
            try {
                $call();
                $this->fail('expected rejection #'.$i);
            } catch (GoogleDriveApiException $e) {
                $this->assertTrue(true);
            }
        }

        try {
            $files->readText($connection, 'outside-1');
        } catch (GoogleDriveApiException $e) {
            $this->assertSame(GoogleDriveApiException::OUTSIDE_ROOT, $e->kind);
        }
    }

    public function test_incremental_sync_detects_changes_and_ignores_outside_root(): void
    {
        $connection = $this->connected();
        $this->fakeDrive();
        $files = app(GoogleDriveFileService::class);
        $sync = app(GoogleDriveSyncService::class);

        $folder = $files->ensureFolderPath($connection, 'Market Research/x');
        $doc = $files->putDocument($connection, $folder['folder_id'], 'notes.txt', 'one');

        $full = $sync->sync($connection->fresh());
        $this->assertSame('full', $full['mode']);
        $this->assertNotEmpty($connection->fresh()->changes_page_token);

        // Remote edit of an indexed file, a new file in the tree, an outside file, and a deletion.
        $this->remoteEdit($doc['id'], 'two');
        $new = $this->remoteCreate('fresh.md', $folder['folder_id'], 'hello');
        $this->remoteCreate('elsewhere.md', 'my-drive-root', 'nope');
        $this->remoteTrash($new);

        $inc = $sync->sync($connection->fresh());
        $this->assertSame('incremental', $inc['mode']);
        $changedIds = array_column($inc['changed'], 'id');
        $this->assertContains($doc['id'], $changedIds);
        $this->assertContains($new, $inc['removed']);
        $this->assertFalse(GoogleDriveFile::query()->where('name', 'elsewhere.md')->exists());

        $noop = $sync->sync($connection->fresh());
        $this->assertSame([], $noop['changed']);
    }

    public function test_provider_registry_treats_drive_as_storage_not_ai(): void
    {
        $this->assertSame(ApiConnectionType::Storage, ApiConnectionProviders::connectionType(ApiConnectionProviders::GOOGLE_DRIVE));
        $this->assertFalse(ApiConnectionProviders::isAi(ApiConnectionProviders::GOOGLE_DRIVE));
        $this->assertTrue(ApiConnectionProviders::isGoogleDrive('google_drive'));
        $this->assertSame('text/plain', GoogleDrivePaths::documentMimeType('a.txt'));
    }

    public function test_gateway_reports_unavailable_without_connection(): void
    {
        $status = app(GoogleDriveStorage::class)->status(9999);
        $this->assertFalse($status['available']);
        $this->assertSame('not_configured', $status['status']);

        $this->expectException(GoogleDriveApiException::class);
        app(GoogleDriveStorage::class)->ensureFolderPath(9999, 'A');
    }

    private function connected(bool $withRoot = true): GoogleDriveConnection
    {
        $service = app(GoogleDriveConnectionService::class);
        $connection = $service->createForOwner(self::OWNER, 1, [
            'oauth_client_id' => 'cid.apps.googleusercontent.com',
            'oauth_client_secret' => 'secret',
        ]);
        $service->completeAuthorization($connection, [
            'access_token' => 'ya29.initial',
            'refresh_token' => 'refresh-1',
            'expires_in' => 3600,
            'scope' => GoogleDriveOAuthService::DRIVE_SCOPE.' https://www.googleapis.com/auth/userinfo.email',
        ], 'owner@example.com');

        if ($withRoot) {
            $this->files['root-1'] = ['id' => 'root-1', 'name' => 'SEO-OPS', 'mimeType' => GoogleDriveClient::FOLDER_MIME, 'parents' => ['my-drive-root'], 'version' => '1'];
            $connection->root_folder_id = 'root-1';
            $connection->root_folder_name = 'SEO-OPS';
            $connection->save();
        }

        return $connection->fresh();
    }

    private function fakeDrive(bool $refreshFails = false): void
    {
        Http::fake(function (Request $request) use ($refreshFails) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $method = $request->method();

            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                $this->tokenCalls++;

                return $refreshFails
                    ? Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)
                    : Http::response(['access_token' => 'ya29.refreshed', 'expires_in' => 3600, 'token_type' => 'Bearer']);
            }
            if (str_ends_with($path, '/drive/v3/about')) {
                return Http::response(['user' => ['emailAddress' => 'owner@example.com']]);
            }
            if (str_ends_with($path, '/changes/startPageToken')) {
                return Http::response(['startPageToken' => (string) count($this->changeLog)]);
            }
            if (str_ends_with($path, '/drive/v3/changes')) {
                $from = (int) $query['pageToken'];
                $changes = array_slice($this->changeLog, $from);

                return Http::response(['changes' => $changes, 'newStartPageToken' => (string) count($this->changeLog)]);
            }
            if (str_contains($path, '/upload/drive/v3/files')) {
                [$meta, $content] = $this->parseMultipart($request->body());
                if ($method === 'PATCH') {
                    $id = basename($path);
                    $this->remoteEdit($id, $content, log: false);

                    return Http::response($this->publicFile($id));
                }
                $id = $this->remoteCreate((string) $meta['name'], (string) $meta['parents'][0], $content, (string) $meta['mimeType'], log: false);

                return Http::response($this->publicFile($id));
            }
            if ($method === 'POST' && str_ends_with($path, '/drive/v3/files')) {
                $meta = $request->data();
                $id = $this->remoteCreate((string) $meta['name'], (string) ($meta['parents'][0] ?? 'my-drive-root'), null, GoogleDriveClient::FOLDER_MIME, log: false);

                return Http::response($this->publicFile($id));
            }
            if (str_ends_with($path, '/drive/v3/files')) {
                return Http::response(['files' => $this->query((string) $query['q'])]);
            }
            if (preg_match('#/drive/v3/files/([^/]+)$#', $path, $m)) {
                $id = rawurldecode($m[1]);
                if (! isset($this->files[$id])) {
                    return Http::response(['error' => ['message' => 'File not found']], 404);
                }

                return ($query['alt'] ?? '') === 'media'
                    ? Http::response((string) ($this->files[$id]['content'] ?? ''))
                    : Http::response($this->publicFile($id));
            }

            return Http::response(['error' => ['message' => 'unexpected '.$url]], 500);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function query(string $q): array
    {
        preg_match("/'([^']+)' in parents/", $q, $parent);
        preg_match("/name = '((?:\\\\'|[^'])*)'/", $q, $name);
        $out = [];
        foreach ($this->files as $id => $file) {
            if (($file['trashed'] ?? false) === true) {
                continue;
            }
            if (isset($parent[1]) && ($file['parents'][0] ?? '') !== $parent[1]) {
                continue;
            }
            if (isset($name[1]) && $file['name'] !== stripslashes($name[1])) {
                continue;
            }
            $isFolder = $file['mimeType'] === GoogleDriveClient::FOLDER_MIME;
            if (str_contains($q, "mimeType = '".GoogleDriveClient::FOLDER_MIME."'") && ! $isFolder) {
                continue;
            }
            if (str_contains($q, "mimeType != '".GoogleDriveClient::FOLDER_MIME."'") && $isFolder) {
                continue;
            }
            $out[] = $this->publicFile($id);
        }

        return $out;
    }

    private function remoteCreate(string $name, string $parent, ?string $content, string $mime = 'text/markdown', bool $log = true): string
    {
        $id = 'f'.(++$this->seq).'xyz';
        $this->files[$id] = ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'parents' => [$parent], 'version' => '1', 'content' => $content];
        $this->changeLog[] = ['fileId' => $id, 'removed' => false, 'file' => $this->publicFile($id)];

        return $id;
    }

    private function remoteEdit(string $id, string $content, bool $log = true): void
    {
        $this->files[$id]['content'] = $content;
        $this->files[$id]['version'] = (string) ((int) $this->files[$id]['version'] + 1);
        $this->changeLog[] = ['fileId' => $id, 'removed' => false, 'file' => $this->publicFile($id)];
    }

    private function remoteTrash(string $id): void
    {
        $this->files[$id]['trashed'] = true;
        $this->changeLog[] = ['fileId' => $id, 'removed' => false, 'file' => $this->publicFile($id)];
    }

    /**
     * @return array<string, mixed>
     */
    private function publicFile(string $id): array
    {
        $file = $this->files[$id];
        $out = [
            'id' => $id,
            'name' => $file['name'],
            'mimeType' => $file['mimeType'],
            'parents' => $file['parents'],
            'version' => $file['version'],
            'trashed' => (bool) ($file['trashed'] ?? false),
            'modifiedTime' => now()->toIso8601String(),
        ];
        if (($file['content'] ?? null) !== null) {
            $out['md5Checksum'] = md5((string) $file['content']);
            $out['size'] = (string) strlen((string) $file['content']);
        }

        return $out;
    }

    /**
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function parseMultipart(string $body): array
    {
        $parts = preg_split('/--seoops_[A-Za-z0-9]+(--)?(\r\n)?/', $body) ?: [];
        $parts = array_values(array_filter($parts, static fn ($p) => trim((string) $p) !== ''));
        $meta = json_decode(trim(explode("\r\n\r\n", $parts[0], 2)[1]), true);
        $content = explode("\r\n\r\n", $parts[1], 2)[1];
        $content = (string) preg_replace("/\r\n$/", '', $content);

        return [$meta, $content];
    }
}
