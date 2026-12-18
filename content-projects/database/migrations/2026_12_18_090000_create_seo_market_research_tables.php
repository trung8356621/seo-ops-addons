<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prepare Step 1.5 — Market Research. Additive only: new tables, no change to existing tables or rows.
 *
 * Operational state, references and approval records live here. Documents (evidence bodies, Markdown/JSON exports,
 * historical archives) live in the Owner's Google Drive through the GoogleDriveStorage capability; this database
 * keeps only their file IDs/versions.
 *
 * Snapshots are immutable: content/content_hash are written once at approval. Supersession is tracked by
 * superseded_at/superseded_by_snapshot_id (metadata), never by rewriting or deleting the snapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');

        if (! $schema->hasTable('seo_market_research_sessions')) {
            $schema->create('seo_market_research_sessions', function (Blueprint $t): void {
                $t->id();
                $t->string('ref', 40)->unique();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->string('industry_context_key', 191);
                $t->string('cluster_name', 255)->nullable();
                $t->json('site_ids');
                $t->string('status', 24)->default('awaiting_agent');
                // sha256(owner|key) while the session is open, NULL once closed: one open session per cluster even
                // under concurrent starts (unique index; MySQL allows many NULLs).
                $t->char('open_lock', 64)->nullable()->unique('seo_mr_sessions_open_lock_unique');
                $t->string('trigger', 16)->default('start');
                $t->unsignedBigInteger('parent_snapshot_id')->nullable();
                $t->unsignedInteger('attempt')->default(0);
                $t->string('research_language', 16)->nullable();
                $t->string('research_market', 64)->nullable();
                $t->longText('input_snapshot')->nullable();
                $t->char('input_hash', 64)->nullable();
                $t->unsignedBigInteger('industry_core_revision_id')->nullable();
                $t->json('capabilities')->nullable();
                $t->longText('agent_output')->nullable();
                $t->json('validation')->nullable();
                $t->json('agent_meta')->nullable();
                $t->string('lease_token', 64)->nullable();
                $t->timestamp('lease_expires_at')->nullable();
                $t->string('review_note', 2000)->nullable();
                $t->json('acknowledged_gaps')->nullable();
                $t->unsignedInteger('acknowledged_attempt')->nullable();
                $t->string('error', 1000)->nullable();
                $t->unsignedBigInteger('requested_by')->nullable();
                $t->unsignedBigInteger('decided_by')->nullable();
                $t->timestamp('collected_at')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->index(['owner_user_id', 'industry_context_key', 'status'], 'seo_mr_sessions_cluster_status_idx');
            });
        }

        if (! $schema->hasTable('seo_market_research_sources')) {
            $schema->create('seo_market_research_sources', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('session_id')->index();
                $t->string('ref', 64);
                $t->string('origin', 16)->default('agent'); // agent | import | system
                $t->string('source_type', 32);
                $t->string('tool', 64)->nullable();
                $t->string('capability', 40)->nullable();
                $t->string('market', 64)->nullable();
                $t->string('url', 2048)->nullable();
                $t->string('title', 500)->nullable();
                $t->string('publisher', 255)->nullable();
                $t->date('research_date')->nullable();
                $t->timestamp('retrieved_at')->nullable();
                $t->text('excerpt')->nullable();
                $t->char('checksum', 64)->nullable();
                $t->longText('payload')->nullable();
                $t->string('import_ref', 40)->nullable()->index();
                $t->string('drive_file_id', 191)->nullable();
                $t->timestamps();
                $t->unique(['session_id', 'ref'], 'seo_mr_sources_session_ref_unique');
            });
        }

        if (! $schema->hasTable('seo_market_research_findings')) {
            $schema->create('seo_market_research_findings', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('session_id')->index();
                $t->string('section', 40);
                $t->string('finding_key', 120);
                $t->string('claim_type', 24);
                $t->string('evidence_basis', 16)->nullable(); // external | internal | mixed | findings | none
                $t->string('confidence', 12)->nullable();
                $t->text('statement');
                $t->json('evidence_refs')->nullable();
                $t->json('site_ids')->nullable();
                $t->json('data')->nullable();
                $t->unsignedInteger('position')->default(0);
                $t->timestamps();
                $t->unique(['session_id', 'section', 'finding_key'], 'seo_mr_findings_session_key_unique');
                $t->index(['session_id', 'claim_type'], 'seo_mr_findings_claim_idx');
            });
        }

        if (! $schema->hasTable('seo_market_research_imports')) {
            // One Desktop SEO data dataset (seo-data.dataset.v1) attached to a session. No server-side parsing.
            $schema->create('seo_market_research_imports', function (Blueprint $t): void {
                $t->id();
                $t->string('ref', 40)->unique();
                $t->unsignedBigInteger('session_id')->index();
                $t->string('format', 16)->default('dataset');
                $t->string('dataset_id', 64)->nullable();
                $t->string('vendor', 32)->nullable();
                $t->string('dataset_type', 32)->nullable();
                $t->string('subject', 16)->nullable();
                $t->string('tool', 64)->nullable();
                $t->string('label', 255)->nullable();
                $t->json('capabilities')->nullable();
                $t->unsignedInteger('row_count')->default(0);
                $t->unsignedInteger('rows_stored')->default(0);
                $t->char('checksum', 64);
                $t->string('file_hash', 64)->nullable();
                $t->date('research_date')->nullable();
                $t->unsignedBigInteger('imported_by')->nullable();
                $t->timestamps();
            });
        }

        if (! $schema->hasTable('seo_market_research_snapshots')) {
            $schema->create('seo_market_research_snapshots', function (Blueprint $t): void {
                $t->id();
                $t->string('ref', 40)->unique();
                $t->unsignedBigInteger('session_id')->unique();
                $t->unsignedBigInteger('owner_user_id');
                $t->string('industry_context_key', 191);
                $t->unsignedInteger('version');
                $t->json('site_ids');
                $t->unsignedBigInteger('industry_core_revision_id')->nullable();
                $t->date('research_date')->nullable();
                $t->string('schema_version', 40);
                $t->longText('content');
                $t->char('content_hash', 64);
                $t->unsignedBigInteger('approved_by');
                $t->timestamp('approved_at');
                $t->timestamp('superseded_at')->nullable();
                $t->unsignedBigInteger('superseded_by_snapshot_id')->nullable();
                $t->timestamps();
                $t->unique(['owner_user_id', 'industry_context_key', 'version'], 'seo_mr_snapshots_cluster_version_unique');
                $t->index(['owner_user_id', 'industry_context_key', 'superseded_at'], 'seo_mr_snapshots_current_idx');
            });
        }

        if (! $schema->hasTable('seo_market_research_decisions')) {
            // Append-only approval record (approve / reject / request_changes / cancel).
            $schema->create('seo_market_research_decisions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('session_id')->index();
                $t->unsignedBigInteger('snapshot_id')->nullable();
                $t->string('decision', 24);
                $t->unsignedBigInteger('actor_id');
                $t->string('note', 2000)->nullable();
                $t->json('acknowledged_gaps')->nullable();
                $t->json('context')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }

        if (! $schema->hasTable('seo_market_research_links')) {
            // Insert-only provenance: which approved snapshot a downstream decision was made on.
            $schema->create('seo_market_research_links', function (Blueprint $t): void {
                $t->id();
                $t->string('consumer', 32); // website_direction | master_strategy | planning_session
                $t->unsignedBigInteger('site_id')->nullable();
                $t->string('consumer_ref', 120)->nullable();
                $t->unsignedBigInteger('snapshot_id')->nullable();
                $t->string('snapshot_ref', 40)->nullable();
                $t->string('gate_mode', 16)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->index(['consumer', 'site_id'], 'seo_mr_links_consumer_site_idx');
            });
        }

        if (! $schema->hasTable('seo_market_research_notices')) {
            $schema->create('seo_market_research_notices', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id');
                $t->string('industry_context_key', 191);
                $t->string('kind', 40);
                $t->char('dedupe_key', 64)->unique('seo_mr_notices_dedupe_unique');
                $t->string('severity', 16)->default('info');
                $t->string('message', 1000);
                $t->json('context')->nullable();
                $t->string('status', 16)->default('open'); // open | dismissed | resolved
                $t->unsignedBigInteger('dismissed_by')->nullable();
                $t->timestamp('resolved_at')->nullable();
                $t->timestamps();
                $t->index(['owner_user_id', 'status'], 'seo_mr_notices_owner_status_idx');
            });
        }

        if (! $schema->hasTable('seo_market_research_exports')) {
            $schema->create('seo_market_research_exports', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id')->index();
                $t->unsignedBigInteger('session_id')->nullable()->index();
                $t->unsignedBigInteger('snapshot_id')->nullable()->index();
                $t->string('kind', 24); // session | snapshot
                $t->string('status', 24)->default('pending'); // pending | exported | failed | drive_unavailable
                $t->string('drive_folder_id', 191)->nullable();
                $t->string('drive_path', 1000)->nullable();
                $t->json('files')->nullable();
                $t->string('error', 1000)->nullable();
                $t->unsignedInteger('attempts')->default(0);
                $t->timestamp('exported_at')->nullable();
                $t->timestamps();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        foreach ([
            'seo_market_research_notices', 'seo_market_research_links',
            'seo_market_research_exports', 'seo_market_research_decisions', 'seo_market_research_snapshots',
            'seo_market_research_imports', 'seo_market_research_findings', 'seo_market_research_sources',
            'seo_market_research_sessions',
        ] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
