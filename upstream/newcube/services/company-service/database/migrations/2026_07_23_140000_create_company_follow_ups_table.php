<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer follow-up (platform DB): one row per company.
 * followers_json stores name snapshots: [{"id":"101","name":"..."}].
 * Comments use Unicode escapes so source stays ASCII-safe on Windows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_follow_ups', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a}ID\u{ff0c}\u{5bf9}\u{5e94} companies.id");
            $table->text('customer_portrait')->nullable()->comment("\u{5ba2}\u{6237}\u{753b}\u{50cf}");
            $table->json('followers_json')->nullable()->comment("\u{8ddf}\u{8fdb}\u{4eba}\u{5feb}\u{7167}JSON\uff1a[{\"id\":\"101\",\"name\":\"...\"}]");
            $table->unsignedBigInteger('updated_by_user_id')->nullable()->comment("\u{6700}\u{540e}\u{4fee}\u{6539}\u{4eba}\u{5e73}\u{53f0}\u{7528}\u{6237}ID");
            $table->timestamp('created_at')->nullable()->comment("\u{521b}\u{5efa}\u{65f6}\u{95f4}");
            $table->timestamp('updated_at')->nullable()->comment("\u{66f4}\u{65b0}\u{65f6}\u{95f4}");

            $table->unique(['company_id'], 'uk_company_follow_ups_company');
            $table->index(['updated_by_user_id'], 'idx_company_follow_ups_updater');

            $table->comment("\u{5ba2}\u{6237}\u{8ddf}\u{8fdb}\u{8868}\uff08\u{5e73}\u{53f0}\u{5e93}\uff1b\u{4e00}\u{4f01}\u{4e1a}\u{4e00}\u{884c}\uff1b\u{8ddf}\u{8fdb}\u{4eba}\u{59d3}\u{540d}\u{5feb}\u{7167}\uff09");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_follow_ups');
    }
};
