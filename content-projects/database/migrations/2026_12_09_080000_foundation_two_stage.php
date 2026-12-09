<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * V0.6 two-stage Initialization — Step 1 strategy orientation gate before Keyword Audit.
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
            if (! $schema->hasColumn('seo_site_foundations', 'strategy_init_state')) {
                $t->string('strategy_init_state', 32)->nullable()->after('methodology_version');
            }
            if (! $schema->hasColumn('seo_site_foundations', 'strategy_confirmed_version')) {
                $t->unsignedInteger('strategy_confirmed_version')->nullable()->after('strategy_init_state');
            }
            if (! $schema->hasColumn('seo_site_foundations', 'strategy_confirmed_at')) {
                $t->timestampTz('strategy_confirmed_at')->nullable()->after('strategy_confirmed_version');
            }
            if (! $schema->hasColumn('seo_site_foundations', 'orientation_draft')) {
                $t->text('orientation_draft')->nullable()->after('strategy_confirmed_at');
            }
            if (! $schema->hasColumn('seo_site_foundations', 'audit_strategy_version')) {
                $t->unsignedInteger('audit_strategy_version')->nullable()->after('orientation_draft');
            }
            if (! $schema->hasColumn('seo_site_foundations', 'growth_opportunities')) {
                $t->text('growth_opportunities')->nullable()->after('synthesis_report');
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
            foreach ([
                'strategy_init_state',
                'strategy_confirmed_version',
                'strategy_confirmed_at',
                'orientation_draft',
                'audit_strategy_version',
                'growth_opportunities',
            ] as $col) {
                if ($schema->hasColumn('seo_site_foundations', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
