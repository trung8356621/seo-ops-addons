<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);

        if (! $schema->hasTable('seo_article_language_repair_batches')) {
            $schema->create('seo_article_language_repair_batches', function (Blueprint $table): void {
                $table->id();
                $table->string('target_language', 16);
                $table->string('routing_owner_type', 32)->default('site');
                $table->unsignedBigInteger('routing_owner_id')->nullable();
                $table->string('security_scope', 64)->default('default');
                $table->string('status', 32)->default('pending');
                $table->unsignedInteger('issue_count')->default(0);
                $table->boolean('forced')->default(false);
                $table->unsignedBigInteger('prompt_result_id')->nullable();
                $table->unsignedInteger('lock_version')->default(0);
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->text('failure_message')->nullable();
                $table->timestamps();

                $table->index(
                    ['status', 'target_language', 'routing_owner_type', 'routing_owner_id'],
                    'language_repair_batches_pending_group_index',
                );
            });
        }

        if (! $schema->hasTable('seo_article_language_issues')) {
            $schema->create('seo_article_language_issues', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('article_id');
                $table->unsignedBigInteger('site_id')->nullable();
                $table->string('target_language', 16);
                $table->string('routing_owner_type', 32)->default('site');
                $table->unsignedBigInteger('routing_owner_id')->nullable();
                $table->string('security_scope', 64)->default('default');
                $table->string('block_type', 24);
                $table->string('block_locator', 255);
                $table->longText('source_text');
                $table->json('detected_scripts');
                $table->json('foreign_tokens');
                $table->string('confidence', 16)->default('high');
                $table->char('content_fingerprint', 64);
                $table->char('issue_fingerprint', 64)->unique();
                $table->uuid('last_scan_uuid');
                $table->unsignedBigInteger('generation_run_id')->nullable();
                $table->unsignedBigInteger('prompt_result_id')->nullable();
                $table->foreignId('repair_batch_id')->nullable()
                    ->constrained('seo_article_language_repair_batches')->nullOnDelete();
                $table->string('status', 32)->default('pending');
                $table->longText('repair_output')->nullable();
                $table->unsignedInteger('attempt_count')->default(0);
                $table->unsignedInteger('lock_version')->default(0);
                $table->timestamp('last_detected_at');
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();

                $table->index(['status', 'target_language', 'site_id'], 'language_issues_pending_group_index');
                $table->index(['article_id', 'status'], 'language_issues_article_status_index');
                $table->index(['generation_run_id', 'prompt_result_id'], 'language_issues_generation_index');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('seo_article_language_issues');
        $schema->dropIfExists('seo_article_language_repair_batches');
    }
};
