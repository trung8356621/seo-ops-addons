<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Semantic Behavioral Learning V1 — compact feedback statistics (no event warehouse).
 *
 * - seo_semantic_feedback_stats: one row per (site, language, kind, context, subject, object). Aggregates only.
 *   Identity is normalized text (tag label key / phrase key / target article id), so negative feedback never
 *   needs a Keyword or Semantic Tag row (no foreign keys, nothing is created in keywords / seo_semantic_tags).
 * - seo_semantic_feedback_evidence: the CURRENT contribution of one article to one stat row. A new signal
 *   replaces the article's contribution (never adds), which caps the influence of one article / repeated
 *   clicks to a single vote and makes retries idempotent. Stats are always recomputable from this table.
 * - seo_semantic_feedback_batches: client batch ids for idempotency + observability (retries, rejected events).
 *   Pruned by `semantic-feedback:prune`.
 *
 * Nothing here references shared knowledge tables; archiving / deleting an article never deletes Keywords,
 * Tags or memberships.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('seo_semantic_feedback_stats')) {
            $schema->create('seo_semantic_feedback_stats', function (Blueprint $table): void {
                $table->id();
                $table->char('identity_hash', 40);
                $table->unsignedBigInteger('site_id');
                $table->string('language', 16)->default('');
                $table->string('kind', 24);            // tag_context | tag_phrase | anchor_target
                $table->string('context_key', 191);    // a:<article> | f:<focus key> | g:<group id> | tag | *
                $table->string('subject_key', 191);    // tag label key | anchor phrase key
                $table->string('object_key', 191)->default(''); // '' | phrase key | target article id
                $table->string('subject_label', 191)->default('');
                $table->string('object_label', 191)->default('');
                $table->decimal('positive', 10, 3)->default(0);
                $table->decimal('negative', 10, 3)->default(0);
                $table->unsignedInteger('evidence_articles')->default(0);
                $table->unsignedInteger('events')->default(0);
                $table->timestamp('last_signal_at')->nullable();
                $table->timestamps();

                $table->unique(['identity_hash'], 'seo_sem_fb_stats_identity_uq');
                $table->index(['site_id', 'language', 'kind', 'context_key'], 'seo_sem_fb_stats_scope_idx');
            });
        }

        if (! $schema->hasTable('seo_semantic_feedback_evidence')) {
            $schema->create('seo_semantic_feedback_evidence', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('stat_id');
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('state', 16);           // dismissed | custom | linked | pos | neg | replaced | removed | none
                $table->decimal('positive', 6, 3)->default(0);
                $table->decimal('negative', 6, 3)->default(0);
                $table->timestamps();

                $table->unique(['stat_id', 'article_id'], 'seo_sem_fb_evidence_stat_article_uq');
                $table->index(['article_id'], 'seo_sem_fb_evidence_article_idx');
                $table->foreign('stat_id', 'seo_sem_fb_evidence_stat_fk')
                    ->references('id')->on('seo_semantic_feedback_stats')->cascadeOnDelete();
            });
        }

        if (! $schema->hasTable('seo_semantic_feedback_batches')) {
            $schema->create('seo_semantic_feedback_batches', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->string('batch_id', 64);
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedSmallInteger('events_total')->default(0);
                $table->unsignedSmallInteger('events_applied')->default(0);
                $table->unsignedSmallInteger('events_unchanged')->default(0);
                $table->unsignedSmallInteger('events_rejected')->default(0);
                $table->unsignedSmallInteger('client_attempt')->default(1);
                $table->unsignedInteger('replays')->default(0);
                $table->string('rejected_reasons', 191)->default('');
                $table->timestamps();

                $table->unique(['site_id', 'batch_id'], 'seo_sem_fb_batches_site_batch_uq');
                $table->index(['created_at'], 'seo_sem_fb_batches_created_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('seo_semantic_feedback_batches');
        $schema->dropIfExists('seo_semantic_feedback_evidence');
        $schema->dropIfExists('seo_semantic_feedback_stats');
    }
};
