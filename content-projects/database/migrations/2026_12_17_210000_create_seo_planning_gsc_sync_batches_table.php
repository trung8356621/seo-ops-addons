<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planning GSC cluster sync runs. Additive. Does not rewrite daily facts.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if ($schema->hasTable('seo_planning_gsc_sync_batches')) {
            return;
        }
        $schema->create('seo_planning_gsc_sync_batches', function (Blueprint $t): void {
            $t->id();
            $t->string('run_ref', 40)->unique();
            $t->unsignedBigInteger('owner_user_id')->index();
            $t->string('status', 24)->default('queued');
            $t->boolean('retry_failed_only')->default(false);
            $t->json('site_ids')->nullable();
            $t->json('progress')->nullable();
            $t->string('error', 1000)->nullable();
            $t->string('technical_error', 1000)->nullable();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->timestamp('heartbeat_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['owner_user_id', 'status'], 'seo_planning_gsc_batch_owner_status_idx');
        });
    }

    public function down(): void
    {
        Schema::connection('omi_seo_ai')->dropIfExists('seo_planning_gsc_sync_batches');
    }
};
