<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive, no data is rewritten:
 * - seo_task_keyword_claims: one row per website + keyword, locked while a new-article task of that keyword is created
 *   (Web and Native choosing the same keyword at the same moment run one after the other);
 * - seo_site_foundations.survey_prompt: the survey prompt of the current Keyword Foundation run. NULL = a run started
 *   before this column (version unknown, never guessed).
 */
return new class extends Migration
{
    protected $connection = 'omi_seo_ai';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('seo_task_keyword_claims')) {
            $schema->create('seo_task_keyword_claims', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('site_id');
                $t->char('keyword_hash', 64);
                $t->unsignedBigInteger('task_id')->nullable(); // the last task created for this keyword
                $t->timestamps();
                $t->unique(['site_id', 'keyword_hash'], 'seo_task_keyword_claims_site_hash');
            });
        }
        if ($schema->hasTable('seo_site_foundations') && ! $schema->hasColumn('seo_site_foundations', 'survey_prompt')) {
            $schema->table('seo_site_foundations', function (Blueprint $t): void {
                $t->string('survey_prompt', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->dropIfExists('seo_task_keyword_claims');
        if ($schema->hasTable('seo_site_foundations') && $schema->hasColumn('seo_site_foundations', 'survey_prompt')) {
            $schema->table('seo_site_foundations', function (Blueprint $t): void {
                $t->dropColumn('survey_prompt');
            });
        }
    }
};
