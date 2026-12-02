<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 2A — confirmed Semantic Tags (per site + language) and their Keyword memberships.
 *
 * Only data confirmed after a saved internal link is stored here. Unconfirmed discovery candidates are never
 * persisted. Phrases live in `keywords` (reused, never deleted by tag edits); target/anchor history stays in
 * `seo_link_maps`. No phrase-boundary, article-phrase or click-event table.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        // label_key must be diacritic-sensitive: under utf8mb4_unicode_ci "vải" and "vai" would collide on the
        // unique key. Binary collation on MySQL; SQLite/others already compare bytes.
        $binary = in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        if (! $schema->hasTable('seo_semantic_tags')) {
            $schema->create('seo_semantic_tags', function (Blueprint $table) use ($binary): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->string('language', 16)->default('');
                $table->string('label', 191);
                $labelKey = $table->string('label_key', 191);
                if ($binary) {
                    $labelKey->charset('utf8mb4')->collation('utf8mb4_bin');
                }
                $table->unsignedBigInteger('label_keyword_id')->nullable();
                $table->string('source', 16)->default('confirmed');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('last_confirmed_at')->nullable();
                $table->timestamps();

                $table->unique(['site_id', 'language', 'label_key'], 'seo_semantic_tags_site_lang_label_uq');
                $table->index(['label_keyword_id'], 'seo_semantic_tags_label_kw_idx');
            });
        }

        if (! $schema->hasTable('seo_semantic_tag_keywords')) {
            $schema->create('seo_semantic_tag_keywords', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('tag_id');
                $table->unsignedBigInteger('keyword_id');
                $table->string('source', 16)->default('discovered');
                $table->unsignedBigInteger('first_article_id')->nullable();
                $table->timestamp('last_confirmed_at')->nullable();
                $table->timestamps();

                $table->unique(['tag_id', 'keyword_id'], 'seo_semantic_tag_keywords_tag_kw_uq');
                $table->index(['site_id', 'keyword_id'], 'seo_semantic_tag_keywords_site_kw_idx');
                $table->foreign('tag_id', 'seo_semantic_tag_keywords_tag_fk')
                    ->references('id')->on('seo_semantic_tags')->cascadeOnDelete();
                $table->foreign('keyword_id', 'seo_semantic_tag_keywords_kw_fk')
                    ->references('id')->on('keywords')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('seo_semantic_tag_keywords');
        $schema->dropIfExists('seo_semantic_tags');
    }
};
