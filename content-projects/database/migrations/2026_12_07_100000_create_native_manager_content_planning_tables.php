<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Native Manager Content Planning V0.3.
 *
 * - seo_content_quarantines: persistent business exclusion (website + object), independent of Project / Plan.
 *   Existing project-scoped SEO Audit Article dismissals are COPIED here (one row per website + article; the
 *   oldest decision wins for actor/time). The old rows stay untouched so a code rollback still finds them;
 *   accepted decisions and new-content fingerprints are not touched at all.
 * - seo_content_plans / seo_content_plan_items: Agent Content Plan (Step 1..4). `reservation_key` is set while
 *   the plan is active and cleared on completion/cancel; the unique index makes concurrent reservation of the
 *   same object by two active plans impossible.
 * - seo_internal_link_requirements: website-scoped Internal Link Pool. `active_key` (waiting/matched) is unique,
 *   so a target cannot be in the pool twice while it is being handled.
 * - seo_project_tasks.embed_links: Embed Links carried from the Idea into the existing generation input.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);

        if (! $schema->hasTable('seo_content_quarantines')) {
            $schema->create('seo_content_quarantines', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->string('object_type', 16); // article | keyword
                $t->unsignedBigInteger('object_id');
                $t->string('reason', 1000)->nullable();
                $t->string('source', 32)->default('content_plan'); // seo_audit | content_plan | migration
                $t->unsignedBigInteger('content_plan_id')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->unique(['site_id', 'object_type', 'object_id'], 'seo_content_quarantines_object_unique');
                $t->index(['site_id', 'object_type'], 'seo_content_quarantines_site_type_idx');
            });
            $this->copyLegacyArticleDismissals();
        }

        if (! $schema->hasTable('seo_content_plans')) {
            $schema->create('seo_content_plans', function (Blueprint $t): void {
                $t->id();
                $t->string('plan_ref', 40)->unique();
                $t->unsignedBigInteger('site_id')->index();
                $t->string('language', 16)->nullable();
                $t->string('status', 24)->default('candidates'); // candidates|ideas|publishing|completed|cancelled
                $t->string('source', 16)->default('agent');
                $t->unsignedInteger('requested_count')->default(0);
                $t->unsignedTinyInteger('rewrite_percent')->default(50);
                $t->string('article_scope', 24)->default('outside_projects');
                $t->string('title', 300)->nullable();
                $t->unsignedBigInteger('draft_project_id')->nullable();
                $t->json('skill_versions')->nullable();
                $t->json('meta')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamp('publish_started_at')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->timestamp('cancelled_at')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('seo_content_plan_items')) {
            $schema->create('seo_content_plan_items', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('plan_id')->index();
                $t->unsignedBigInteger('site_id');
                $t->string('kind', 16); // rewrite | new
                $t->string('object_type', 16); // article | keyword
                $t->unsignedBigInteger('object_id');
                $t->string('reservation_key', 80)->nullable()->unique();
                $t->string('state', 16)->default('candidate'); // candidate|idea|excluded|quarantined|transferred|failed
                $t->json('original')->nullable();
                $t->json('proposal')->nullable();
                $t->text('instruction')->nullable();
                $t->unsignedTinyInteger('urgency')->nullable();
                $t->json('embed_links')->nullable();
                $t->unsignedInteger('regen_count')->default(0);
                $t->unsignedBigInteger('task_id')->nullable()->index();
                $t->string('transfer_error', 500)->nullable();
                $t->timestamps();
                $t->unique(['plan_id', 'object_type', 'object_id'], 'seo_content_plan_items_object_unique');
            });
        }

        if (! $schema->hasTable('seo_internal_link_requirements')) {
            $schema->create('seo_internal_link_requirements', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id')->index();
                $t->string('language', 16)->nullable();
                $t->unsignedBigInteger('target_article_id');
                $t->string('target_url', 2000);
                $t->string('active_key', 80)->nullable()->unique();
                $t->string('status', 16)->default('waiting'); // waiting|matched|fulfilled|dropped
                $t->string('reason', 1000)->nullable();
                $t->json('evidence')->nullable();
                $t->string('anchor_hint', 200)->nullable();
                $t->string('batch_ref', 40)->nullable();
                $t->unsignedBigInteger('matched_plan_item_id')->nullable();
                $t->unsignedBigInteger('matched_task_id')->nullable()->index();
                $t->string('match_source', 16)->nullable(); // agent_plan | manual_plan
                $t->timestamp('matched_at')->nullable();
                $t->unsignedBigInteger('fulfilled_article_id')->nullable();
                $t->timestamp('fulfilled_at')->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamps();
                $t->index(['site_id', 'status'], 'seo_ilr_site_status_idx');
            });
        }

        if ($schema->hasTable('seo_project_tasks') && ! $schema->hasColumn('seo_project_tasks', 'embed_links')) {
            $schema->table('seo_project_tasks', function (Blueprint $t): void {
                $t->json('embed_links')->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        if ($schema->hasTable('seo_project_tasks') && $schema->hasColumn('seo_project_tasks', 'embed_links')) {
            $schema->table('seo_project_tasks', function (Blueprint $t): void {
                $t->dropColumn('embed_links');
            });
        }
        $schema->dropIfExists('seo_internal_link_requirements');
        $schema->dropIfExists('seo_content_plan_items');
        $schema->dropIfExists('seo_content_plans');
        // Legacy dismissals were copied, never moved: dropping the new table loses only post-deploy quarantines.
        $schema->dropIfExists('seo_content_quarantines');
    }

    private function copyLegacyArticleDismissals(): void
    {
        $db = DB::connection($this->c);
        $schema = Schema::connection($this->c);
        if (! $schema->hasTable('seo_content_project_suggestion_decisions')) {
            return;
        }
        $hasArticles = $schema->hasTable('articles');
        $seen = [];
        $db->table('seo_content_project_suggestion_decisions')
            ->where('source_type', 'seo_audit')
            ->where('decision', 'dismissed')
            ->whereNotNull('article_id')
            ->orderBy('id')
            ->chunk(500, function ($rows) use ($db, $hasArticles, &$seen): void {
                $articleSites = [];
                if ($hasArticles) {
                    $ids = $rows->pluck('article_id')->map(static fn ($v): int => (int) $v)->all();
                    foreach ($db->table('articles')->whereIn('id', $ids)->get(['id', 'site_id']) as $a) {
                        $articleSites[(int) $a->id] = (int) $a->site_id;
                    }
                }
                foreach ($rows as $row) {
                    $articleId = (int) $row->article_id;
                    // The article's own website is authoritative; the decision's site_id is the fallback.
                    $siteId = $articleSites[$articleId] ?? (int) ($row->site_id ?? 0);
                    if ($articleId <= 0 || $siteId <= 0 || isset($seen[$siteId.':'.$articleId])) {
                        continue;
                    }
                    $seen[$siteId.':'.$articleId] = true;
                    $db->table('seo_content_quarantines')->insertOrIgnore([
                        'site_id' => $siteId,
                        'object_type' => 'article',
                        'object_id' => $articleId,
                        'reason' => 'Migrated from SEO Audit quarantine (project #'.(int) $row->project_id.')',
                        'source' => 'migration',
                        'created_by' => $row->created_by !== null ? (int) $row->created_by : null,
                        'created_at' => $row->created_at,
                        'updated_at' => $row->updated_at ?? $row->created_at,
                    ]);
                }
            });
    }
};
