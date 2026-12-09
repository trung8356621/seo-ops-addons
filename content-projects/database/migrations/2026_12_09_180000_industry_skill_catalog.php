<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V0.6 WP2 — Industry Skill Node Catalog (derived knowledge; does not overwrite Core/Discovery/Breakout/Match).
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);
        if ($schema->hasTable('seo_industry_skill_catalogs')) {
            return;
        }
        $schema->create('seo_industry_skill_catalogs', function (Blueprint $t): void {
            $t->id();
            $t->string('industry_context_key', 255);
            $t->unsignedBigInteger('account_owner_id');
            $t->unsignedInteger('catalog_revision');
            $t->string('schema_version', 32)->default('skill_catalog.v1');
            $t->string('status', 32)->default('draft'); // draft|active|superseded|retired
            $t->json('nodes_json');
            $t->json('provenance_json')->nullable();
            $t->unsignedBigInteger('source_core_revision_id')->nullable();
            $t->unsignedBigInteger('source_discovery_revision_id')->nullable();
            $t->unsignedBigInteger('source_breakout_revision_id')->nullable();
            $t->unsignedBigInteger('source_match_revision_id')->nullable();
            $t->string('industry_revision_fingerprint', 64)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('activated_by')->nullable();
            $t->timestampTz('activated_at')->nullable();
            $t->timestampsTz();
            $t->unique(['industry_context_key', 'account_owner_id', 'catalog_revision'], 'skill_catalog_rev_uq');
            $t->index(['industry_context_key', 'account_owner_id', 'status'], 'skill_catalog_status_idx');
        });
    }

    public function down(): void
    {
        Schema::connection($this->c)->dropIfExists('seo_industry_skill_catalogs');
    }
};
