<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GSC safe pagination — additive tables only (omi_seo_ai).
 *
 * - seo_gsc_site_daily_performance: Website Performance dataset. One row per property/day from a
 *   dimensions=[date] request, so totals include anonymized queries. Never derived from query rows.
 * - seo_gsc_collection_checkpoints: resume point per site, dataset, day: next startRow, pages, rows, status.
 *
 * Existing seo_gsc_daily_metrics (Query & Page Intelligence) is not altered.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('seo_gsc_site_daily_performance')) {
            $schema->create('seo_gsc_site_daily_performance', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('property_id');
                $table->date('metric_date');
                $table->string('search_type', 32)->default('web');
                $table->unsignedBigInteger('clicks')->default(0);
                $table->unsignedBigInteger('impressions')->default(0);
                $table->decimal('ctr', 10, 8)->nullable();
                $table->decimal('position', 10, 4)->nullable();
                $table->string('source', 32)->default('gsc_api');
                $table->string('source_ref', 128)->nullable();
                $table->timestamps();

                $table->unique(['property_id', 'metric_date', 'search_type'], 'seo_gsc_site_perf_property_date_unique');
                $table->index(['site_id', 'metric_date'], 'seo_gsc_site_perf_site_date_idx');
            });
        }

        if (! $schema->hasTable('seo_gsc_collection_checkpoints')) {
            $schema->create('seo_gsc_collection_checkpoints', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('property_id');
                $table->string('dataset', 32);
                $table->date('metric_date');
                $table->string('search_type', 32)->default('web');
                $table->string('status', 24)->default('pending');
                $table->unsignedInteger('row_limit')->default(5000);
                $table->unsignedBigInteger('next_start_row')->default(0);
                $table->unsignedInteger('pages_fetched')->default(0);
                $table->unsignedBigInteger('rows_fetched')->default(0);
                $table->unsignedInteger('last_page_rows')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->string('last_error_code', 32)->nullable();
                $table->string('last_error', 500)->nullable();
                $table->string('run_ref', 64)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->unique(['site_id', 'dataset', 'metric_date', 'search_type'], 'seo_gsc_checkpoint_site_dataset_date_unique');
                $table->index(['site_id', 'dataset', 'status'], 'seo_gsc_checkpoint_site_dataset_status_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('seo_gsc_collection_checkpoints');
        $schema->dropIfExists('seo_gsc_site_daily_performance');
    }
};
