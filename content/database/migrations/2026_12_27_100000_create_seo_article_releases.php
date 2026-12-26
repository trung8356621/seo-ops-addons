<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Releases: what an article was at each milestone, and who or what made it. Only added to, never pruned.
 * No foreign key on purpose: cleaning a workspace or deleting an article must not take the evidence with it.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('seo_article_releases')) {
            $schema->create('seo_article_releases', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('article_id');
                $table->unsignedInteger('number');
                $table->unsignedBigInteger('site_id')->nullable()->index();
                $table->unsignedBigInteger('project_id')->nullable()->index();
                $table->unsignedBigInteger('task_id')->nullable()->index();
                $table->string('kind', 32)->index();
                $table->string('actor_type', 16);
                $table->unsignedBigInteger('actor_id')->nullable();
                $table->string('body_hash', 64);
                $table->string('rest_hash', 64);
                $table->unsignedBigInteger('document_version')->nullable();
                $table->string('title', 500)->nullable();
                $table->longText('body')->nullable();
                $table->json('snapshot');
                $table->json('provenance')->nullable();
                $table->json('gaps')->nullable();
                $table->longText('raw_output')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->unique(['article_id', 'number']);
            });
        }

        if (! $schema->hasTable('seo_article_release_events')) {
            $schema->create('seo_article_release_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('release_id')->nullable()->index();
                $table->string('type', 32)->index();
                $table->string('body_hash', 64)->nullable();
                $table->string('rest_hash', 64)->nullable();
                $table->json('detail')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['article_id', 'type']);
            });
        }

        $schema->table('seo_article_reviews', function (Blueprint $table) use ($schema): void {
            if (! $schema->hasColumn('seo_article_reviews', 'release_id')) {
                $table->unsignedBigInteger('release_id')->nullable()->index();
            }
            if (! $schema->hasColumn('seo_article_reviews', 'cycle_closed_at')) {
                $table->timestamp('cycle_closed_at')->nullable();
            }
        });
    }

    /** The evidence stays: going back means turning recording off, not dropping what was recorded. */
    public function down(): void {}
};
