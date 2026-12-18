<?php

declare(strict_types=1);

namespace Omnichannel\Addons\AiPrompt\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Local index of Drive files/folders known to a connection (IDs preserved; used for incremental sync).
 */
final class GoogleDriveFile extends Model
{
    protected $connection = 'mysql';

    protected $table = 'google_drive_files';

    protected $guarded = [];

    protected $casts = [
        'connection_id' => 'integer',
        'is_folder' => 'boolean',
        'trashed' => 'boolean',
        'removed' => 'boolean',
        'size_bytes' => 'integer',
        'drive_version' => 'integer',
        'modified_time' => 'datetime',
        'last_seen_at' => 'datetime',
        'changed_at' => 'datetime',
    ];

    public function connection(): BelongsTo
    {
        return $this->belongsTo(GoogleDriveConnection::class, 'connection_id');
    }
}
