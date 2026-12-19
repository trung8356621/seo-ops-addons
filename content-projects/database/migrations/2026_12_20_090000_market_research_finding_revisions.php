<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepare decision lifecycle, phase 1 — Market Research finding revisions. Additive only.
 *
 *  - seo_market_research_findings: a finding row keeps its id for the life of its session draft. revision counts
 *    content changes; status active|withdrawn (withdrawn findings leave the active report but stay in history).
 *  - seo_market_research_sessions.draft_revision: increments on every change to the draft the Owner reviews, so an
 *    approval can name exactly the version it approves (draft_hash).
 *  - seo_market_research_sessions.derived_from_snapshot_id: a new draft opened from an approved snapshot (the
 *    approved snapshot itself is never edited).
 *  - seo_market_research_finding_revisions: append-only event log per finding (content after each event, plus the
 *    audit that caused it: objection, verdict, reasoning, evidence, provider/model).
 *
 * Backfill: one "created" revision row per existing finding (revision 1). Approved snapshots are not touched.
 * Run on production with: migrate --path=…/2026_12_20_090000_market_research_finding_revisions.php --force
 * (never seo-ops:pg-migrate, never --pretend: this migration targets the omi_seo_ai connection directly).
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if (! $schema->hasTable('seo_market_research_findings') || ! $schema->hasTable('seo_market_research_sessions')) {
            return;
        }

        if (! $schema->hasColumn('seo_market_research_findings', 'revision')) {
            $schema->table('seo_market_research_findings', function (Blueprint $t): void {
                $t->unsignedInteger('revision')->default(1);
                $t->string('status', 16)->default('active'); // active | withdrawn
                $t->string('last_event', 24)->nullable();
                $t->timestamp('withdrawn_at')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
            });
        }
        if (! $schema->hasColumn('seo_market_research_sessions', 'draft_revision')) {
            $schema->table('seo_market_research_sessions', function (Blueprint $t): void {
                $t->unsignedInteger('draft_revision')->default(0);
                $t->unsignedBigInteger('derived_from_snapshot_id')->nullable();
            });
        }
        if (! $schema->hasTable('seo_market_research_finding_revisions')) {
            $schema->create('seo_market_research_finding_revisions', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('finding_id');
                $t->unsignedBigInteger('session_id')->index();
                $t->unsignedInteger('revision');
                // created | agent_resubmit | agent_dropped | reaudit_revised | reaudit_withdrawn | reaudit_upheld | derived
                $t->string('event', 24);
                $t->boolean('changed')->default(true);
                $t->unsignedInteger('draft_revision')->default(0);
                $t->string('section', 40);
                $t->string('finding_key', 120);
                $t->string('status', 16)->default('active');
                $t->string('claim_type', 24);
                $t->string('evidence_basis', 16)->nullable();
                $t->string('confidence', 12)->nullable();
                $t->text('statement');
                $t->json('evidence_refs')->nullable();
                $t->json('site_ids')->nullable();
                $t->json('data')->nullable();
                $t->json('audit')->nullable();
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->index(['finding_id', 'revision'], 'seo_mr_finding_rev_idx');
            });
        }

        // Backfill revision 1 for findings that have no history yet (idempotent).
        $db = DB::connection('omi_seo_ai');
        $db->table('seo_market_research_findings')->orderBy('id')->chunkById(500, function ($rows) use ($db): void {
            $have = $db->table('seo_market_research_finding_revisions')->whereIn('finding_id', $rows->pluck('id')->all())->pluck('finding_id')->flip();
            $insert = [];
            foreach ($rows as $f) {
                if (isset($have[$f->id])) {
                    continue;
                }
                $insert[] = [
                    'finding_id' => $f->id,
                    'session_id' => $f->session_id,
                    'revision' => 1,
                    'event' => 'created',
                    'changed' => true,
                    'draft_revision' => 0,
                    'section' => $f->section,
                    'finding_key' => $f->finding_key,
                    'status' => 'active',
                    'claim_type' => $f->claim_type,
                    'evidence_basis' => $f->evidence_basis,
                    'confidence' => $f->confidence,
                    'statement' => $f->statement,
                    'evidence_refs' => $f->evidence_refs,
                    'site_ids' => $f->site_ids,
                    'data' => $f->data,
                    'audit' => null,
                    'actor_id' => null,
                    'created_at' => $f->created_at,
                ];
            }
            if ($insert !== []) {
                $db->table('seo_market_research_finding_revisions')->insert($insert);
            }
        });
    }

    public function down(): void
    {
        // Destroys revision history: back the table up first.
        $schema = Schema::connection('omi_seo_ai');
        $schema->dropIfExists('seo_market_research_finding_revisions');
        if ($schema->hasColumn('seo_market_research_sessions', 'draft_revision')) {
            $schema->table('seo_market_research_sessions', function (Blueprint $t): void {
                $t->dropColumn(['draft_revision', 'derived_from_snapshot_id']);
            });
        }
        if ($schema->hasColumn('seo_market_research_findings', 'revision')) {
            $schema->table('seo_market_research_findings', function (Blueprint $t): void {
                $t->dropColumn(['revision', 'status', 'last_event', 'withdrawn_at', 'updated_by']);
            });
        }
    }
};
