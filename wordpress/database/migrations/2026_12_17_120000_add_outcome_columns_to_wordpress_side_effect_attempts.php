<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit Log: every WordPress write must be traceable — HTTP result, WP status before/after,
 * skip reason / detail. Additive, nullable columns only.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('wordpress_side_effect_attempts')) {
            return;
        }

        $schema->table('wordpress_side_effect_attempts', function (Blueprint $table) use ($schema): void {
            if (! $schema->hasColumn('wordpress_side_effect_attempts', 'http_status')) {
                $table->unsignedSmallInteger('http_status')->nullable();
            }
            if (! $schema->hasColumn('wordpress_side_effect_attempts', 'wp_status_before')) {
                $table->string('wp_status_before', 32)->nullable();
            }
            if (! $schema->hasColumn('wordpress_side_effect_attempts', 'wp_status_after')) {
                $table->string('wp_status_after', 32)->nullable();
            }
            if (! $schema->hasColumn('wordpress_side_effect_attempts', 'detail')) {
                $table->text('detail')->nullable();
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('wordpress_side_effect_attempts')) {
            return;
        }

        foreach (['http_status', 'wp_status_before', 'wp_status_after', 'detail'] as $column) {
            if ($schema->hasColumn('wordpress_side_effect_attempts', $column)) {
                $schema->table('wordpress_side_effect_attempts', static function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
