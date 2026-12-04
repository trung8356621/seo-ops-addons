<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ClientTransfer import ledger (SEO business database). Written in the same business
 * transaction as each imported SEO record so retries are exactly-once even if
 * the worker dies before the SQLite refmap is updated (F14/F18).
 */
return new class extends Migration
{
    /**
     * Business connections of transfer datasets: SEO records (omi_seo_ai) and core
     * records (users, sites). The ledger must live next to the rows it guards, so it
     * is created on both (once when they resolve to the same database).
     *
     * @return list<string>
     */
    private function connections(): array
    {
        return array_values(array_unique(['omi_seo_ai', (string) config('database.core_connection', config('database.default'))]));
    }

    public function up(): void
    {
        foreach ($this->connections() as $connection) {
            if (Schema::connection($connection)->hasTable('client_transfer_ledger')) {
                continue;
            }
            Schema::connection($connection)->create('client_transfer_ledger', function (Blueprint $table): void {
                $table->id();
                $table->string('run_id', 64);
                $table->string('dataset', 64);
                $table->string('source_ref', 191);
                $table->unsignedBigInteger('target_id')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['run_id', 'source_ref'], 'client_transfer_ledger_run_ref_unique');
            });
        }
    }

    public function down(): void
    {
        foreach ($this->connections() as $connection) {
            Schema::connection($connection)->dropIfExists('client_transfer_ledger');
        }
    }
};
