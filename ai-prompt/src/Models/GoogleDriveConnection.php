<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Owner-scoped Google Drive OAuth connection. Secrets are encrypted at rest (APP_KEY).
 *
 * @property int $id
 * @property int|null $user_id
 * @property int $account_owner_id
 * @property string $name
 * @property string $status
 * @property string|null $oauth_client_id
 * @property string|null $oauth_client_secret
 * @property array<string, mixed>|null $credentials
 * @property string|null $account_email
 * @property string|null $granted_scopes
 * @property string|null $root_folder_id
 * @property string|null $root_folder_name
 * @property string|null $changes_page_token
 * @property string|null $last_error
 * @property array<string, mixed>|null $metadata
 */
final class GoogleDriveConnection extends Model
{
    protected $connection = 'mysql';

    protected $table = 'google_drive_connections';

    protected $guarded = [];

    protected $hidden = ['oauth_client_secret', 'credentials', 'changes_page_token'];

    protected $casts = [
        'user_id' => 'integer',
        'account_owner_id' => 'integer',
        'credentials' => 'encrypted:array',
        'oauth_client_secret' => 'encrypted',
        'changes_page_token' => 'encrypted',
        'metadata' => 'array',
        'last_checked_at' => 'datetime',
        'last_synced_at' => 'datetime',
    ];

    public function files(): HasMany
    {
        return $this->hasMany(GoogleDriveFile::class, 'connection_id');
    }
}
