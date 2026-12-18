<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Drive Web API connection (owner-scoped) + incremental-sync file index.
 * Core connection: credentials are account-level, never per SEO workspace database.
 * Independent from GSC (seo_gsc_master_connections) and Google Login.
 */
return new class extends Migration
{
    protected $connection = 'mysql';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('google_drive_connections')) {
            $schema->create('google_drive_connections', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('account_owner_id');
                $table->string('name', 120)->default('Google Drive');
                $table->string('status', 40)->default('not_configured');
                $table->string('oauth_client_id')->nullable();
                $table->text('oauth_client_secret')->nullable();
                $table->text('credentials')->nullable();
                $table->string('account_email')->nullable();
                $table->text('granted_scopes')->nullable();
                $table->string('root_folder_id', 128)->nullable();
                $table->string('root_folder_name')->nullable();
                $table->text('changes_page_token')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamp('last_checked_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index('account_owner_id');
                $table->index('user_id');
                $table->index('status');
            });
        }

        if (! $schema->hasTable('google_drive_files')) {
            $schema->create('google_drive_files', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('connection_id');
                $table->string('drive_file_id', 128);
                $table->string('parent_drive_id', 128)->nullable();
                $table->string('name', 512);
                $table->string('mime_type', 160)->nullable();
                $table->boolean('is_folder')->default(false);
                $table->string('md5_checksum', 64)->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->unsignedBigInteger('drive_version')->nullable();
                $table->timestamp('modified_time')->nullable();
                $table->boolean('trashed')->default(false);
                $table->boolean('removed')->default(false);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('changed_at')->nullable();
                $table->timestamps();

                $table->unique(['connection_id', 'drive_file_id'], 'gdrive_files_conn_file_unique');
                $table->index(['connection_id', 'parent_drive_id'], 'gdrive_files_conn_parent_idx');
                $table->index(['connection_id', 'changed_at'], 'gdrive_files_conn_changed_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('google_drive_files');
        $schema->dropIfExists('google_drive_connections');
    }
};
