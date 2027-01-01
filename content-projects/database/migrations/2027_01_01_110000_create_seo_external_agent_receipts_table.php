<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof of every write confirmed through an Agent run (AG-02 P17B), next to the data it is about: the receipt is inserted in
 * the same transaction as the data, so "proposal X wrote records Y" is either true in full or not there. The proposals
 * themselves are in external_agent_run_actions on the core connection. Only adds a table.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('omi_seo_ai');
        if ($schema->hasTable('seo_external_agent_receipts')) {
            return;
        }
        $schema->create('seo_external_agent_receipts', function (Blueprint $t): void {
            $t->id();
            $t->string('action_ref', 40)->unique();
            $t->string('operation', 100);
            // written = the data is there · void = sealed: this action was never written and never will be
            $t->string('state', 12);
            $t->unsignedBigInteger('site_id')->nullable()->index();
            $t->string('of_action_ref', 40)->nullable()->index();
            $t->unsignedBigInteger('actor_user_id');
            $t->unsignedBigInteger('connection_id');
            $t->json('result')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('omi_seo_ai')->dropIfExists('seo_external_agent_receipts');
    }
};
