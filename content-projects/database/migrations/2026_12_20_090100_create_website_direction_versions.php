<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepare decision lifecycle, phase 3 — Website Direction version history. Additive only.
 *
 * seo_site_foundations.group_direction* stays the cache of the version in effect (no consumer read changes).
 * Each Owner confirmation that changes a website's direction appends version N+1 here and supersedes N.
 *  - direction / criteria : durable website positioning (what the website is and stands for).
 *  - period_priorities    : current-period priorities drawn from the research the version was based on.
 *  - based_on_snapshot_ref: the Market Research snapshot the Owner confirmed it on (null: no research).
 *  - depends_on_gaps      : evidence-gap ids (section/key) of that snapshot the direction directly relies on.
 *  - layer                : reserved for a later core/period split (null today).
 *
 * Backfill: v1 for every site with a confirmed direction, based_on = the latest website_direction link snapshot.
 * Run on production with: migrate --path=…/2026_12_20_090100_create_website_direction_versions.php --force
 * (never seo-ops:pg-migrate, never --pretend).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_website_direction_versions')) {
            $schema->create('seo_website_direction_versions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->string('industry_context_key', 191)->nullable();
                $t->unsignedInteger('version');
                $t->string('layer', 16)->nullable();
                $t->text('direction');
                $t->json('criteria')->nullable();
                $t->json('period_priorities')->nullable();
                $t->string('status', 16)->default('active'); // active | superseded
                $t->string('origin', 16)->default('confirmed'); // confirmed | backfill
                $t->string('based_on_snapshot_ref', 40)->nullable();
                $t->json('depends_on_gaps')->nullable();
                $t->string('change_note', 1000)->nullable();
                $t->unsignedBigInteger('confirmed_by')->nullable();
                $t->timestamp('confirmed_at')->nullable();
                $t->timestamp('superseded_at')->nullable();
                $t->timestamps();
                $t->unique(['site_id', 'version'], 'seo_wd_versions_site_version_unique');
                $t->index(['site_id', 'status'], 'seo_wd_versions_site_status_idx');
            });
        }
        if (! $schema->hasTable('seo_site_foundations') || ! $schema->hasColumn('seo_site_foundations', 'group_direction')) {
            return;
        }
        $db = DB::connection('omi_seo_ai');
        $hasCriteria = $schema->hasColumn('seo_site_foundations', 'group_direction_criteria');
        $hasLinks = $schema->hasTable('seo_market_research_links');
        $rows = $db->table('seo_site_foundations')->whereNotNull('group_direction_confirmed_at')->whereNotNull('group_direction')->orderBy('site_id')->get();
        foreach ($rows as $row) {
            if (trim((string) $row->group_direction) === '' || $db->table('seo_website_direction_versions')->where('site_id', $row->site_id)->exists()) {
                continue;
            }
            $link = $hasLinks ? $db->table('seo_market_research_links')->where('consumer', 'website_direction')->where('site_id', $row->site_id)->orderByDesc('id')->first() : null;
            $db->table('seo_website_direction_versions')->insert([
                'site_id' => $row->site_id,
                'industry_context_key' => $row->industry_context_key ?? null,
                'version' => 1,
                'direction' => (string) $row->group_direction,
                'criteria' => $hasCriteria ? $row->group_direction_criteria : null,
                'status' => 'active',
                'origin' => 'backfill',
                'based_on_snapshot_ref' => $link?->snapshot_ref,
                'confirmed_by' => $row->group_direction_confirmed_by ?? null,
                'confirmed_at' => $row->group_direction_confirmed_at,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::connection('omi_seo_ai')->dropIfExists('seo_website_direction_versions');
    }
};
