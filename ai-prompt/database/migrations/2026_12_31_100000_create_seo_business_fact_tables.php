<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business facts: what a company may say about itself, confirmed by a person. Additive only, nothing is filled in.
 *
 * seo_business_fact_versions : one row per save, never changed afterwards except for its status. facts holds the list,
 *                              site_ids the websites of that version (for the history).
 * seo_business_fact_sites    : which business a website uses now. The website is the key, so the database itself refuses
 *                              a second business for it, also when two people save at the same moment.
 *
 * Run on production with: migrate --path=…/2026_12_31_100000_create_seo_business_fact_tables.php --force
 * (never seo-ops:pg-migrate, never --pretend).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_business_fact_versions')) {
            $schema->create('seo_business_fact_versions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('account_owner_id');
                $t->string('business_key', 80);
                $t->string('name', 160);
                $t->unsignedInteger('version');
                $t->string('status', 16)->default('active'); // active | superseded
                $t->json('facts');
                $t->json('site_ids');
                $t->string('change_note', 1000)->nullable();
                $t->unsignedBigInteger('confirmed_by');
                $t->timestamp('confirmed_at');
                $t->timestamp('superseded_at')->nullable();
                $t->timestamps();
                $t->unique(['account_owner_id', 'business_key', 'version'], 'seo_bf_versions_owner_key_version_unique');
                $t->index(['account_owner_id', 'status'], 'seo_bf_versions_owner_status_idx');
            });
        }
        if (! $schema->hasTable('seo_business_fact_sites')) {
            $schema->create('seo_business_fact_sites', function (Blueprint $t): void {
                $t->unsignedBigInteger('site_id')->primary();
                $t->unsignedBigInteger('account_owner_id');
                $t->string('business_key', 80);
                $t->timestamps();
                $t->index(['account_owner_id', 'business_key'], 'seo_bf_sites_owner_key_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::connection('omi_seo_ai')->dropIfExists('seo_business_fact_sites');
        Schema::connection('omi_seo_ai')->dropIfExists('seo_business_fact_versions');
    }
};
