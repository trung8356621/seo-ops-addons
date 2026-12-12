<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KF Architecture Revision P3 (QĐ-1) — Canonical (Range) Tags, minimal: three tables, no Skill Node column.
 *
 * seo_range_tags          one Tag per (Industry, account owner, normalized label); state active|review (QĐ-2 Review).
 * seo_range_tag_topics    Tag ↔ Catalog Topic (stable catalog id) or website Topic (site-isolated); topic_key is the
 *                         NULL-free identity used for uniqueness on MySQL and PostgreSQL alike.
 * seo_keyword_range_tags  Keyword ↔ Tag per website.
 *
 * Distinct from seo_semantic_tags (Internal Link / Article Editor) and seo_topic_tags (user labels). LOCAL ONLY until
 * the Owner approves a production migration; pg-baseline must be regenerated with it.
 */
return new class extends Migration
{
    private string $c = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->c);
        if (! $schema->hasTable('seo_range_tags')) {
            $schema->create('seo_range_tags', function (Blueprint $t): void {
                $t->id();
                $t->string('industry_context_key', 255);
                $t->unsignedBigInteger('account_owner_id');
                $t->string('label', 160);
                $t->string('label_key', 160);
                $t->string('state', 16)->default('active');
                $t->text('review_note')->nullable();
                $t->timestamps();
                $t->unique(['industry_context_key', 'account_owner_id', 'label_key'], 'seo_range_tags_scope_label_uq');
            });
        }
        if (! $schema->hasTable('seo_range_tag_topics')) {
            $schema->create('seo_range_tag_topics', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('tag_id');
                $t->string('topic_key', 160);
                $t->string('topic_kind', 16);
                $t->string('catalog_topic_id', 120)->nullable();
                $t->unsignedBigInteger('site_id')->nullable();
                $t->unsignedBigInteger('topic_id')->nullable();
                $t->string('source', 24)->default('generate');
                $t->timestamps();
                $t->unique(['tag_id', 'topic_key'], 'seo_range_tag_topics_uq');
                $t->index(['site_id', 'topic_id'], 'seo_range_tag_topics_site_topic_idx');
                $t->index(['catalog_topic_id'], 'seo_range_tag_topics_catalog_idx');
            });
        }
        if (! $schema->hasTable('seo_keyword_range_tags')) {
            $schema->create('seo_keyword_range_tags', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->unsignedBigInteger('keyword_id');
                $t->unsignedBigInteger('tag_id');
                $t->string('source', 24)->default('audit');
                $t->string('run_ref', 40)->nullable();
                $t->timestamps();
                $t->unique(['site_id', 'keyword_id', 'tag_id'], 'seo_keyword_range_tags_uq');
                $t->index(['site_id', 'tag_id'], 'seo_keyword_range_tags_site_tag_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->c);
        $schema->dropIfExists('seo_keyword_range_tags');
        $schema->dropIfExists('seo_range_tag_topics');
        $schema->dropIfExists('seo_range_tags');
    }
};
