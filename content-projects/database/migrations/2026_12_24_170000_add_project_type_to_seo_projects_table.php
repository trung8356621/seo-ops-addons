<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * project_type: monthly = handed over from the overview plan, standalone = every other project.
 * Label only: no task, article, writer, month or status is touched. A project of unknown source stays standalone;
 * it is monthly only when every one of its tasks is recorded as handed over from a Planning Session plan.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('seo_projects') || $schema->hasColumn('seo_projects', 'project_type')) {
            return;
        }
        $schema->table('seo_projects', function (Blueprint $table): void {
            $table->string('project_type', 16)->default('standalone')->index();
        });

        if (! $schema->hasTable('seo_planning_execution_records') || ! $schema->hasTable('seo_content_plans')
            || ! $schema->hasTable('seo_project_tasks') || ! $schema->hasColumn('seo_content_plans', 'planning_session_id')) {
            return;
        }
        $db = DB::connection($this->connection);
        $fromSession = static fn () => $db->table('seo_planning_execution_records as r')
            ->join('seo_content_plans as c', 'c.id', '=', 'r.plan_id')
            ->whereNotNull('c.planning_session_id');
        $ids = $fromSession()->whereNotNull('r.project_id')->distinct()->pluck('r.project_id')->all();
        foreach ($ids as $id) {
            $tasks = $db->table('seo_project_tasks')->where('project_id', $id)->pluck('id')->all();
            if ($tasks === [] || $fromSession()->whereIn('r.task_id', $tasks)->distinct()->count('r.task_id') !== count($tasks)) {
                continue;
            }
            $db->table('seo_projects')->where('id', $id)->update(['project_type' => 'monthly']);
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('seo_projects') || ! $schema->hasColumn('seo_projects', 'project_type')) {
            return;
        }
        $schema->table('seo_projects', function (Blueprint $table): void {
            $table->dropIndex(['project_type']);
            $table->dropColumn('project_type');
        });
    }
};
