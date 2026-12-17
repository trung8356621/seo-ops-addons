<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Planning V2 idea generation history. Additive. Does not touch Shared Draft.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if ($schema->hasTable('seo_planning_idea_runs')) {
            return;
        }
        $schema->create('seo_planning_idea_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('run_ref', 40)->unique();
            $t->unsignedBigInteger('owner_user_id')->index();
            $t->unsignedBigInteger('site_id')->index();
            $t->unsignedBigInteger('plan_id')->nullable()->index();
            $t->string('status', 24)->default('proposed');
            $t->json('source_ideas')->nullable();
            $t->json('proposals')->nullable();
            $t->json('warnings')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('omi_seo_ai')->dropIfExists('seo_planning_idea_runs');
    }
};
