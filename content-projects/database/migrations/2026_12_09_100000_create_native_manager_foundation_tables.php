<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Native Manager V0.6 — Keyword Foundation & Master Strategy. Additive only (new tables; nothing existing altered).
 *
 * - seo_site_foundations: one row per website — Initialization state, current survey run, unlock (Growth Agent).
 * - seo_foundation_ledger: Coverage Ledger of one survey run, one row per keyword: retrieved → evaluated →
 *   proposed → approved | rejected → applied (| stale | failed). Proposal JSON + phrase hash snapshot (drift check).
 * - seo_master_strategies: Master Strategy revisions per website (draft | active | superseded), body JSON.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);

        if (! $schema->hasTable('seo_site_foundations')) {
            $schema->create('seo_site_foundations', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id')->unique();
                $t->string('state', 24)->default('not_started'); // not_started | surveying | review | applying | ready
                $t->string('run_ref', 40)->nullable();
                $t->unsignedInteger('inventory_total')->default(0);
                $t->text('apply_report')->nullable(); // JSON summary of the last apply / verification
                $t->unsignedBigInteger('unlocked_by')->nullable();
                $t->timestamp('unlocked_at')->nullable();
                $t->timestamp('verified_at')->nullable();
                $t->unsignedBigInteger('started_by')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('seo_foundation_ledger')) {
            $schema->create('seo_foundation_ledger', function (Blueprint $t): void {
                $t->id();
                $t->string('run_ref', 40);
                $t->unsignedBigInteger('site_id');
                $t->unsignedBigInteger('keyword_id');
                $t->string('phrase_hash', 64);
                $t->unsignedInteger('batch_no')->nullable();
                $t->string('state', 16)->default('retrieved'); // retrieved | evaluated | proposed | approved | rejected | applied | stale | failed
                $t->string('decision', 16)->nullable(); // keep | quarantine
                $t->text('proposal')->nullable(); // JSON
                $t->text('result')->nullable(); // JSON apply result
                $t->string('error', 500)->nullable();
                $t->unsignedBigInteger('decided_by')->nullable();
                $t->timestamp('evaluated_at')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamp('applied_at')->nullable();
                $t->timestamps();
                $t->unique(['run_ref', 'keyword_id'], 'seo_foundation_ledger_run_keyword');
                $t->index(['site_id', 'run_ref', 'state'], 'seo_foundation_ledger_state_idx');
            });
        }

        if (! $schema->hasTable('seo_master_strategies')) {
            $schema->create('seo_master_strategies', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->unsignedInteger('version');
                $t->string('status', 16)->default('draft'); // draft | active | superseded
                $t->text('body'); // JSON
                $t->unsignedTinyInteger('new_article_ratio')->nullable(); // % new articles; null = not configured
                $t->text('provenance')->nullable(); // JSON {source, run_ref, provider, research:[{source, at}], note}
                $t->string('change_note', 500)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->timestamps();
                $t->unique(['site_id', 'version'], 'seo_master_strategies_site_version');
                $t->index(['site_id', 'status'], 'seo_master_strategies_status_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        $schema->dropIfExists('seo_master_strategies');
        $schema->dropIfExists('seo_foundation_ledger');
        $schema->dropIfExists('seo_site_foundations');
    }
};
