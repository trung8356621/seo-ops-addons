<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared API Capability and Evidence infrastructure (SEO-OPS wide; Market Research is the first consumer).
 * Additive only: three new tables, no change to existing tables or rows. Credentials stay in the API Connections
 * tables on the core connection; nothing here stores a key or secret.
 *
 * - seo_api_capabilities: capability tags per API Connection (declared / discovered / verified / failed), with the
 *   source, operation, reason and the evidence that verified them. One row per owner + connection + capability +
 *   operation. A "__discovery__" row per connection records the last discovery pass so it is not repeated each turn.
 * - seo_api_evidence: normalized provider responses (SERP, Trends, ...) with provenance, freshness and a request
 *   fingerprint, shared by every Desktop client of the owner. Immutable once written; duplicates are refused by ref
 *   (global) and by provider request id (per owner: owners never share or see each other's evidence).
 * - seo_api_quota_ledger: one row per provider request attempt (or refusal), for budgets and accounting.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');

        if (! $schema->hasTable('seo_api_capabilities')) {
            $schema->create('seo_api_capabilities', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id');
                $t->string('connection_ref', 64);
                $t->string('provider', 40);
                $t->string('capability', 64);
                $t->string('operation', 80)->default('');
                $t->string('state', 16)->default('declared');
                $t->string('source', 24)->default('adapter');
                $t->string('reason', 1000)->nullable();
                $t->string('doc_url', 500)->nullable();
                $t->string('evidence_ref', 40)->nullable();
                $t->string('proposed_by', 80)->nullable();
                $t->string('last_error', 500)->nullable();
                $t->json('meta')->nullable();
                $t->timestamp('checked_at')->nullable();
                $t->timestamp('verified_at')->nullable();
                $t->timestamps();
                $t->unique(['owner_user_id', 'connection_ref', 'capability', 'operation'], 'seo_api_cap_owner_conn_cap_op_unique');
                $t->index(['owner_user_id', 'capability'], 'seo_api_cap_owner_cap_idx');
            });
        }

        if (! $schema->hasTable('seo_api_evidence')) {
            $schema->create('seo_api_evidence', function (Blueprint $t): void {
                $t->id();
                $t->string('ref', 40)->unique();
                $t->unsignedBigInteger('owner_user_id');
                $t->string('capability', 64);
                $t->string('provider', 40);
                $t->string('operation', 80)->default('');
                $t->string('connection_ref', 64)->nullable();
                $t->string('contract', 80);
                $t->char('fingerprint', 64);
                $t->string('query', 255)->nullable();
                $t->string('gl', 8)->nullable();
                $t->string('hl', 16)->nullable();
                $t->string('device', 16)->nullable();
                $t->string('location', 160)->nullable();
                $t->string('provider_request_id', 120)->nullable();
                $t->longText('payload');
                $t->char('payload_hash', 64);
                $t->string('origin', 16)->default('live');
                $t->unsignedSmallInteger('requests_used')->default(0);
                $t->string('created_via', 64)->nullable();
                $t->string('consumer_ref', 64)->nullable();
                $t->unsignedBigInteger('created_by_user_id')->nullable();
                $t->json('provenance_meta')->nullable();
                $t->timestamp('retrieved_at');
                $t->timestamp('fresh_until')->nullable();
                $t->timestamps();
                $t->unique(['owner_user_id', 'provider', 'provider_request_id'], 'seo_api_evidence_owner_request_unique');
                $t->index(['owner_user_id', 'fingerprint', 'retrieved_at'], 'seo_api_evidence_owner_fp_idx');
                $t->index(['owner_user_id', 'capability', 'retrieved_at'], 'seo_api_evidence_owner_cap_idx');
            });
        }

        if (! $schema->hasTable('seo_api_quota_ledger')) {
            $schema->create('seo_api_quota_ledger', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('owner_user_id');
                $t->string('connection_ref', 64)->nullable();
                $t->string('provider', 40);
                $t->string('operation', 80)->default('');
                $t->unsignedSmallInteger('requests')->default(0);
                $t->string('outcome', 16);
                $t->integer('credits_before')->nullable();
                $t->integer('credits_after')->nullable();
                $t->string('evidence_ref', 40)->nullable();
                $t->string('consumer', 64)->nullable();
                $t->string('consumer_ref', 64)->nullable();
                $t->unsignedBigInteger('actor_user_id')->nullable();
                $t->string('note', 500)->nullable();
                $t->timestamp('created_at')->nullable();
                $t->index(['owner_user_id', 'provider', 'created_at'], 'seo_api_quota_owner_provider_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        $schema->dropIfExists('seo_api_quota_ledger');
        $schema->dropIfExists('seo_api_evidence');
        $schema->dropIfExists('seo_api_capabilities');
    }
};
