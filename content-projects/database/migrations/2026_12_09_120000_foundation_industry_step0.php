<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V0.6 Step 0 — Industry Context gate before Strategy orientations.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);
        if ($schema->hasTable('seo_site_foundations')) {
            $schema->table('seo_site_foundations', function (Blueprint $t) use ($schema): void {
                if (! $schema->hasColumn('seo_site_foundations', 'industry_init_state')) {
                    $t->string('industry_init_state', 32)->nullable()->after('growth_opportunities');
                }
                if (! $schema->hasColumn('seo_site_foundations', 'industry_context_key')) {
                    $t->string('industry_context_key', 255)->nullable()->after('industry_init_state');
                }
                if (! $schema->hasColumn('seo_site_foundations', 'industry_core_revision_id')) {
                    $t->unsignedBigInteger('industry_core_revision_id')->nullable()->after('industry_context_key');
                }
                if (! $schema->hasColumn('seo_site_foundations', 'industry_confirmed_at')) {
                    $t->timestampTz('industry_confirmed_at')->nullable()->after('industry_core_revision_id');
                }
            });
        }

        if (! $schema->hasTable('seo_industry_group_proposals')) {
            $schema->create('seo_industry_group_proposals', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('actor_id');
                $t->string('status', 32)->default('draft');
                $t->json('proposal_json');
                $t->timestampTz('confirmed_at')->nullable();
                $t->timestampsTz();
                $t->index(['status', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        if ($schema->hasTable('seo_site_foundations')) {
            $schema->table('seo_site_foundations', function (Blueprint $t) use ($schema): void {
                foreach ([
                    'industry_init_state',
                    'industry_context_key',
                    'industry_core_revision_id',
                    'industry_confirmed_at',
                ] as $col) {
                    if ($schema->hasColumn('seo_site_foundations', $col)) {
                        $t->dropColumn($col);
                    }
                }
            });
        }
        $schema->dropIfExists('seo_industry_group_proposals');
    }
};
