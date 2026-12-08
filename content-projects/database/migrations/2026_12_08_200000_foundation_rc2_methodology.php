<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V0.6 RC2 — additive methodology / inventory / synthesis columns on seo_site_foundations.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);
        if (! $schema->hasTable('seo_site_foundations')) {
            return;
        }
        $schema->table('seo_site_foundations', function (Blueprint $t) use ($schema): void {
            if (! $schema->hasColumn('seo_site_foundations', 'methodology_version')) {
                $t->string('methodology_version', 40)->nullable()->after('run_ref');
            }
            if (! $schema->hasColumn('seo_site_foundations', 'inventory_breakdown')) {
                $t->text('inventory_breakdown')->nullable();
            }
            if (! $schema->hasColumn('seo_site_foundations', 'synthesis_report')) {
                $t->text('synthesis_report')->nullable();
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        if (! $schema->hasTable('seo_site_foundations')) {
            return;
        }
        $schema->table('seo_site_foundations', function (Blueprint $t) use ($schema): void {
            foreach (['methodology_version', 'inventory_breakdown', 'synthesis_report'] as $col) {
                if ($schema->hasColumn('seo_site_foundations', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
