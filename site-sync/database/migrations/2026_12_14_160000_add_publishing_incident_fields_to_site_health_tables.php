<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if ($schema->hasTable('seo_site_health_incidents')) {
            $schema->table('seo_site_health_incidents', function (Blueprint $table) use ($schema): void {
                if (! $schema->hasColumn('seo_site_health_incidents', 'source')) {
                    $table->string('source', 32)->default('hosting_probe')->after('site_id')->index();
                }
                if (! $schema->hasColumn('seo_site_health_incidents', 'fingerprint')) {
                    $table->string('fingerprint', 128)->nullable()->after('error_code')->index();
                }
                if (! $schema->hasColumn('seo_site_health_incidents', 'incident_category')) {
                    $table->string('incident_category', 64)->nullable()->after('fingerprint')->index();
                }
            });
        }

        if ($schema->hasTable('seo_site_health_states')) {
            $schema->table('seo_site_health_states', function (Blueprint $table) use ($schema): void {
                if (! $schema->hasColumn('seo_site_health_states', 'source')) {
                    $table->string('source', 32)->default('hosting_probe')->after('active_incident_id')->index();
                }
                if (! $schema->hasColumn('seo_site_health_states', 'fingerprint')) {
                    $table->string('fingerprint', 128)->nullable()->after('error_code')->index();
                }
                if (! $schema->hasColumn('seo_site_health_states', 'incident_category')) {
                    $table->string('incident_category', 64)->nullable()->after('fingerprint')->index();
                }
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);

        foreach (['seo_site_health_states', 'seo_site_health_incidents'] as $tableName) {
            if (! $schema->hasTable($tableName)) {
                continue;
            }
            $schema->table($tableName, function (Blueprint $table) use ($schema, $tableName): void {
                $cols = array_values(array_filter(
                    ['source', 'fingerprint', 'incident_category'],
                    static fn (string $col): bool => $schema->hasColumn($tableName, $col),
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
