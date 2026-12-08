<?php

declare(strict_types=1);

use App\Support\Database\PromptResultLinkForeignKey;
use Illuminate\Database\Migrations\Migration;

/**
 * Corrective, idempotent. `prompt_results` is a Core table; the FK
 * seo_prompt_result_links.prompt_result_id → prompt_results(id) created by
 * 2026_06_10_094500_create_seo_prompt_result_links_table points at the stale same-named table in the
 * SEO database and rejects every real Article ↔ AI History link (PostgreSQL SQLSTATE 23503).
 *
 * The Core migration that used to drop it relied on MySQL-only SQL inside a silent catch, so
 * PostgreSQL installs kept the FK. Runs after the link table is created on fresh installs too.
 * No-op when the constraint is already gone (MySQL installs, hot-fixed production).
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        PromptResultLinkForeignKey::drop($this->connection);
    }

    public function down(): void
    {
        // Intentionally irreversible: the FK is a cross-database reference and must not be restored.
    }
};
