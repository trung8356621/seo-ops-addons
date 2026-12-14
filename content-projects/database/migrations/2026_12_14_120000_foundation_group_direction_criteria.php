<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
            if (! $schema->hasColumn('seo_site_foundations', 'group_direction_criteria_draft')) {
                $t->text('group_direction_criteria_draft')->nullable();
            }
            if (! $schema->hasColumn('seo_site_foundations', 'group_direction_criteria')) {
                $t->text('group_direction_criteria')->nullable();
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
            foreach (['group_direction_criteria_draft', 'group_direction_criteria'] as $col) {
                if ($schema->hasColumn('seo_site_foundations', $col)) {
                    $t->dropColumn($col);
                }
            }
        });
    }
};
