<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Tests\Unit;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Omnichannel\Addons\AiPrompt\Filament\Resources\AiConnectionResource\Pages\EditGoogleDriveApiConnection;
use Omnichannel\Addons\AiPrompt\Models\GoogleDriveConnection;
use Omnichannel\Addons\AiPrompt\Services\GoogleDrive\GoogleDriveConnectionService;
use Tests\TestCase;

/**
 * Connect on the Drive edit page must follow the persisted (encrypted) OAuth app,
 * not a header-action snapshot taken in booted() before save() ran.
 */
final class GoogleDriveConnectActionTest extends TestCase
{
    private const HASH = 'abcdefabcdefabcdefabcdefabcdef1234567890';

    private User $user;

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

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->string('role')->default('owner');
                $table->unsignedBigInteger('parent_id')->nullable();
                $table->softDeletes();
                $table->timestamps();
            });
        }

        $this->user = User::create([
            'name' => 'Drive Owner', 'email' => 'drive-owner@example.com',
            'password' => bcrypt('secret'), 'role' => 'owner',
        ]);
        $this->actingAs($this->user);
        session(['seo_current_connection_hash' => self::HASH]);
    }

    private function connection(array $payload): GoogleDriveConnection
    {
        $service = app(GoogleDriveConnectionService::class);

        return $service->createForOwner($service->ownerIdForUser($this->user), (int) $this->user->id, $payload);
    }

    private function connectUrl(GoogleDriveConnection $connection): string
    {
        return route('seo.google-drive.oauth.redirect', [
            'connection_hash' => self::HASH, 'record' => $connection->id, 'reconnect' => 0,
        ]);
    }

    public function test_stored_encrypted_secret_enables_connect_and_starts_oauth(): void
    {
        $connection = $this->connection(['oauth_client_id' => 'cid.apps.googleusercontent.com', 'oauth_client_secret' => 'stored-secret']);
        $this->assertNotSame('stored-secret', GoogleDriveConnection::query()->toBase()->value('oauth_client_secret'));

        Livewire::test(EditGoogleDriveApiConnection::class, ['record' => $connection->id])
            ->assertSet('data.oauth_client_secret', '')
            ->assertActionEnabled('connect')
            ->assertSeeHtml('wire:click="startAuthorization"')
            ->call('startAuthorization')
            ->assertRedirect($this->connectUrl($connection));

        $this->assertSame('stored-secret', $connection->fresh()->oauth_client_secret);
    }

    public function test_connect_is_live_right_after_save_without_reload(): void
    {
        $connection = $this->connection([]);

        Livewire::test(EditGoogleDriveApiConnection::class, ['record' => $connection->id])
            ->set('data.oauth_client_id', 'cid.apps.googleusercontent.com')
            ->set('data.oauth_client_secret', 'typed-secret')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('data.oauth_client_secret', '')
            ->assertActionEnabled('connect')
            ->assertSeeHtml('wire:click="startAuthorization"')
            ->call('startAuthorization')
            ->assertRedirect($this->connectUrl($connection));

        $this->assertSame('typed-secret', $connection->fresh()->oauth_client_secret);
    }

    public function test_connect_persists_typed_but_unsaved_credentials_first(): void
    {
        $connection = $this->connection([]);

        Livewire::test(EditGoogleDriveApiConnection::class, ['record' => $connection->id])
            ->set('data.oauth_client_id', 'cid.apps.googleusercontent.com')
            ->set('data.oauth_client_secret', 'typed-secret')
            ->call('startAuthorization')
            ->assertRedirect($this->connectUrl($connection));

        $fresh = $connection->fresh();
        $this->assertSame('cid.apps.googleusercontent.com', $fresh->oauth_client_id);
        $this->assertSame('typed-secret', $fresh->oauth_client_secret);
    }

    public function test_connect_without_any_oauth_app_notifies_and_does_not_redirect(): void
    {
        $connection = $this->connection([]);

        Livewire::test(EditGoogleDriveApiConnection::class, ['record' => $connection->id])
            ->call('startAuthorization')
            ->assertNoRedirect()
            ->assertNotified(__('seo-content-ai::google_drive.oauth_app_required'));
    }
}
