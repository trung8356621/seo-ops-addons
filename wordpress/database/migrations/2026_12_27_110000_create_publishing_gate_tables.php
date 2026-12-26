<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publishing gate: who confirmed sending which release, and what the gate decided about every write to WordPress.
 * No foreign key on purpose: deleting an article must not take the evidence with it.
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('seo_article_publish_confirmations')) {
            $schema->create('seo_article_publish_confirmations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('site_id')->nullable()->index();
                $table->unsignedBigInteger('release_id');
                $table->unsignedBigInteger('confirmed_by');
                $table->string('via', 120)->nullable();
                $table->string('post_status', 20);
                $table->timestamp('scheduled_at')->nullable();
                $table->string('delivery', 190)->nullable();
                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('used_at')->nullable();
                $table->timestamp('cancelled_at')->nullable();
                $table->string('cancel_reason', 120)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['article_id', 'release_id'], 'seo_publish_confirmations_article_release');
            });
        }

        if (! $schema->hasTable('seo_publish_gate_decisions')) {
            $schema->create('seo_publish_gate_decisions', function (Blueprint $table): void {
                $table->id();
                $table->string('operation', 100);
                $table->string('path', 190)->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->unsignedBigInteger('article_id')->nullable()->index();
                $table->unsignedBigInteger('site_id')->nullable();
                $table->unsignedBigInteger('release_id')->nullable();
                $table->unsignedBigInteger('confirmation_id')->nullable();
                $table->string('delivery', 190)->nullable();
                $table->string('mode', 16);
                $table->boolean('allowed');
                $table->string('reason', 60)->nullable()->index();
                $table->json('detail')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    /** The evidence stays: going back means switching the gate off, not dropping what was recorded. */
    public function down(): void {}
};
