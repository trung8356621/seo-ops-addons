<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WP Sync Exclusions — rule set chosen in WP Bridge Settings (plugin) + one row per excluded WP post.
 * Additive only: no change to articles / wordpress_article_links.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('wordpress_sync_exclusion_sets')) {
            $schema->create('wordpress_sync_exclusion_sets', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id')->unique();
                $table->string('revision', 64)->nullable();
                $table->text('category_ids')->nullable();
                $table->text('post_ids')->nullable();
                $table->unsignedInteger('excluded_count')->default(0);
                $table->text('summary')->nullable();
                $table->timestamp('applied_at')->nullable();
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('wordpress_sync_exclusions')) {
            $schema->create('wordpress_sync_exclusions', static function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('site_id');
                $table->unsignedBigInteger('wp_post_id');
                $table->string('source', 16)->default('post');
                $table->text('term_ids')->nullable();
                $table->unsignedBigInteger('article_id')->nullable();
                $table->string('outcome', 32)->nullable();
                $table->text('preserve_reasons')->nullable();
                $table->timestamp('excluded_at')->nullable();
                $table->timestamps();
                $table->unique(['site_id', 'wp_post_id'], 'wordpress_sync_exclusions_site_post_uq');
                $table->index(['site_id', 'outcome'], 'wordpress_sync_exclusions_site_outcome_idx');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('wordpress_sync_exclusions');
        $schema->dropIfExists('wordpress_sync_exclusion_sets');
    }
};
