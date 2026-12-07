<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Native Manager V0.4 — Plan V2. Additive only (new tables; nothing existing is altered or copied).
 *
 * - seo_object_assessments: append-only, website-scoped business assessment of a keyword / topic / article
 *   (industry, product category, semantic tags, relevance, search intent, audience, planning decisions), written
 *   automatically when a Manager approves a Plan V2 group. A newer value supersedes the older one (superseded_at)
 *   instead of overwriting it, so provenance and history are kept. source = manual rows are never superseded by
 *   the Agent.
 * - seo_quick_fix_runs / seo_quick_fix_items: controlled Quick Fix batches (FAQ / Featured Snippet / CTA / Meta)
 *   with per-item status. The unique (run_id, article_id, operation) makes a duplicate item impossible; the
 *   active_key unique prevents two running batches from fixing the same article + operation at once.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);

        if (! $schema->hasTable('seo_object_assessments')) {
            $schema->create('seo_object_assessments', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->string('object_type', 24); // keyword | topic | article
                $t->unsignedBigInteger('object_id');
                $t->string('field', 40); // industry | product_category | semantic_tags | relevance | search_intent | audience | priority | decision
                $t->text('value'); // JSON-encoded value
                $t->string('data_language', 16)->nullable();
                $t->string('source', 32)->default('native_manager_plan'); // native_manager_plan | manual
                $t->string('plan_ref', 80)->nullable();
                $t->string('group_key', 120)->nullable();
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamp('superseded_at')->nullable();
                $t->timestamps();
                $t->index(['site_id', 'object_type', 'object_id'], 'seo_object_assessments_object_idx');
                $t->index(['site_id', 'field'], 'seo_object_assessments_field_idx');
            });
        }

        if (! $schema->hasTable('seo_quick_fix_runs')) {
            $schema->create('seo_quick_fix_runs', function (Blueprint $t): void {
                $t->id();
                $t->string('run_ref', 40)->unique();
                $t->unsignedBigInteger('site_id')->index();
                $t->string('plan_ref', 80)->nullable();
                $t->string('group_key', 120)->nullable();
                $t->string('status', 24)->default('queued'); // queued | running | completed | completed_with_errors | cancelled
                $t->text('operations'); // JSON list
                $t->unsignedInteger('total')->default(0);
                $t->unsignedBigInteger('created_by')->nullable();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('seo_quick_fix_items')) {
            $schema->create('seo_quick_fix_items', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('run_id')->index();
                $t->unsignedBigInteger('site_id');
                $t->unsignedBigInteger('article_id');
                $t->string('operation', 24); // faq | featured_snippet | cta | meta
                $t->string('state', 24)->default('queued'); // queued | running | succeeded | noop | failed | blocked | cancelled
                $t->text('input')->nullable(); // JSON (meta values approved by the Manager)
                $t->text('result')->nullable(); // JSON summary
                $t->string('error_code', 80)->nullable();
                $t->string('error_message', 1000)->nullable();
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->string('active_key', 120)->nullable()->unique(); // "{site}:{article}:{operation}" while queued/running
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
                $t->timestamps();
                $t->unique(['run_id', 'article_id', 'operation'], 'seo_quick_fix_items_unique');
                $t->index(['site_id', 'article_id'], 'seo_quick_fix_items_article_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        $schema->dropIfExists('seo_quick_fix_items');
        $schema->dropIfExists('seo_quick_fix_runs');
        $schema->dropIfExists('seo_object_assessments');
    }
};
