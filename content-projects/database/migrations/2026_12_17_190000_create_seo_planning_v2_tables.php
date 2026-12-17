<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planning V2 — Owner-level sessions, GSC planning state, quota ledger, direct execution archive.
 * Additive only. Does not drop Shared Draft, Content Plan, Hub, or Idea Manager tables.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);

        if (! $schema->hasTable('seo_planning_settings')) {
            $schema->create('seo_planning_settings', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id')->unique();
                $t->unsignedTinyInteger('projects_per_writer_month')->default(1);
                $t->unsignedTinyInteger('new_percent')->default(80);
                $t->unsignedTinyInteger('rewrite_percent')->default(20);
                $t->json('site_weights')->nullable();
                $t->json('meta')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('seo_planning_sessions')) {
            $schema->create('seo_planning_sessions', function (Blueprint $t): void {
                $t->id();
                $t->string('session_ref', 40)->unique();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->string('title', 300)->nullable();
                $t->string('period_start', 7);
                $t->string('period_end', 7);
                $t->string('status', 24)->default('draft'); // draft|approved|superseded|cancelled
                $t->unsignedInteger('current_revision')->default(1);
                $t->unsignedBigInteger('previous_session_id')->nullable();
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->string('approve_reason', 1000)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->json('meta')->nullable();
                $t->timestamps();
                $t->index(['owner_user_id', 'status'], 'seo_planning_sessions_owner_status_idx');
            });
        }

        if (! $schema->hasTable('seo_planning_session_revisions')) {
            $schema->create('seo_planning_session_revisions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('session_id')->index();
                $t->unsignedInteger('revision');
                $t->string('status', 24)->default('draft');
                $t->json('allocations')->nullable();
                $t->json('capacity_snapshot')->nullable();
                $t->json('gsc_snapshot')->nullable();
                $t->json('agent_proposal')->nullable();
                $t->string('change_reason', 1000)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->unique(['session_id', 'revision'], 'seo_planning_revisions_unique');
            });
        }

        if (! $schema->hasTable('seo_planning_gsc_site_states')) {
            $schema->create('seo_planning_gsc_site_states', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->unsignedBigInteger('site_id');
                $t->boolean('blank')->default(false);
                $t->string('blank_reason', 1000)->nullable();
                $t->unsignedBigInteger('blank_by')->nullable();
                $t->timestamp('blank_at')->nullable();
                $t->string('last_sync_status', 32)->nullable();
                $t->string('last_sync_error', 1000)->nullable();
                $t->timestamp('last_sync_at')->nullable();
                $t->json('coverage')->nullable();
                $t->timestamps();
                $t->unique(['owner_user_id', 'site_id'], 'seo_planning_gsc_site_unique');
            });
        }

        if (! $schema->hasTable('seo_planning_gsc_sync_runs')) {
            $schema->create('seo_planning_gsc_sync_runs', function (Blueprint $t): void {
                $t->id();
                $t->string('run_ref', 40)->unique();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->unsignedBigInteger('site_id')->index();
                $t->string('range_start', 10);
                $t->string('range_end', 10);
                $t->string('status', 24)->default('queued');
                $t->json('periods')->nullable();
                $t->string('error', 1000)->nullable();
                $t->unsignedBigInteger('requested_by')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->timestamps();
                $t->index(['site_id', 'status'], 'seo_planning_gsc_sync_site_status_idx');
            });
        }

        if (! $schema->hasTable('seo_planning_quota_ledger')) {
            $schema->create('seo_planning_quota_ledger', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->unsignedBigInteger('session_id')->index();
                $t->unsignedBigInteger('site_id');
                $t->string('month', 7);
                $t->string('kind', 16); // new|rewrite
                $t->unsignedInteger('target')->default(0);
                $t->unsignedInteger('reserved')->default(0);
                $t->unsignedInteger('assigned')->default(0);
                $t->unsignedInteger('completed')->default(0);
                $t->timestamps();
                $t->unique(['session_id', 'site_id', 'month', 'kind'], 'seo_planning_quota_unique');
            });
        }

        if (! $schema->hasTable('seo_planning_execution_records')) {
            $schema->create('seo_planning_execution_records', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->unsignedBigInteger('plan_id')->index();
                $t->unsignedBigInteger('plan_item_id')->unique();
                $t->unsignedBigInteger('task_id')->nullable()->index();
                $t->unsignedBigInteger('project_id')->nullable()->index();
                $t->unsignedBigInteger('article_id')->nullable();
                $t->unsignedBigInteger('site_id');
                $t->string('kind', 16);
                $t->string('month', 7)->nullable();
                $t->string('status', 24)->default('assigned');
                $t->string('status_before_archive', 24)->nullable();
                $t->string('confirm_hash', 64)->nullable()->index();
                $t->json('meta')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('seo_planning_execution_confirms')) {
            $schema->create('seo_planning_execution_confirms', function (Blueprint $t): void {
                $t->id();
                $t->string('confirm_hash', 64)->unique();
                $t->unsignedBigInteger('owner_user_id');
                $t->unsignedBigInteger('plan_id');
                $t->json('result')->nullable();
                $t->timestamps();
            });
        }

        if ($schema->hasTable('seo_content_plans')) {
            $schema->table('seo_content_plans', function (Blueprint $t) use ($schema): void {
                if (! $schema->hasColumn('seo_content_plans', 'owner_user_id')) {
                    $t->unsignedBigInteger('owner_user_id')->nullable()->index();
                }
                if (! $schema->hasColumn('seo_content_plans', 'planning_session_id')) {
                    $t->unsignedBigInteger('planning_session_id')->nullable()->index();
                }
                if (! $schema->hasColumn('seo_content_plans', 'planning_revision')) {
                    $t->unsignedInteger('planning_revision')->nullable();
                }
                if (! $schema->hasColumn('seo_content_plans', 'plan_group')) {
                    $t->string('plan_group', 16)->nullable(); // new|rewrite|mixed
                }
            });
        }

        if ($schema->hasTable('seo_content_plan_items')) {
            $schema->table('seo_content_plan_items', function (Blueprint $t) use ($schema): void {
                if (! $schema->hasColumn('seo_content_plan_items', 'approved_at')) {
                    $t->timestamp('approved_at')->nullable();
                }
                if (! $schema->hasColumn('seo_content_plan_items', 'approved_by')) {
                    $t->unsignedBigInteger('approved_by')->nullable();
                }
                if (! $schema->hasColumn('seo_content_plan_items', 'required_links')) {
                    $t->json('required_links')->nullable();
                }
                if (! $schema->hasColumn('seo_content_plan_items', 'evidence')) {
                    $t->json('evidence')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        $schema->dropIfExists('seo_planning_execution_confirms');
        $schema->dropIfExists('seo_planning_execution_records');
        $schema->dropIfExists('seo_planning_quota_ledger');
        $schema->dropIfExists('seo_planning_gsc_sync_runs');
        $schema->dropIfExists('seo_planning_gsc_site_states');
        $schema->dropIfExists('seo_planning_session_revisions');
        $schema->dropIfExists('seo_planning_sessions');
        $schema->dropIfExists('seo_planning_settings');
    }
};
