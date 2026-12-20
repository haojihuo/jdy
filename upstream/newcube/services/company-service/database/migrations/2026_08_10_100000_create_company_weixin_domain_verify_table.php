<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WeChat domain-verify files (platform DB).
 *
 * WeChat fetches https://{platform-domain}/MP_verify_xxx.txt during JS-safe /
 * webpage-auth domain setup. The lookup only carries the filename, so it must be
 * globally unique across companies.
 * Comments use Unicode escapes so source stays ASCII-safe on Windows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_weixin_domain_verify')) {
            return;
        }

        Schema::create('company_weixin_domain_verify', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a} ID\u{ff0c}\u{5173}\u{8054} companies.id");
            $table->string('filename', 128)->comment("\u{5fae}\u{4fe1}\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{540d}\u{ff08}\u{5982} MP_verify_xxx.txt\u{ff09}");
            $table->string('content', 255)->comment("\u{5fae}\u{4fe1}\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{6b63}\u{6587}\u{5185}\u{5bb9}");
            $table->string('biz_type', 32)->default('general')->comment("\u{7528}\u{9014}\u{ff1a}js_safe/oauth/general");
            $table->timestamp('created_at')->nullable()->comment("\u{521b}\u{5efa}\u{65f6}\u{95f4}");
            $table->timestamp('updated_at')->nullable()->comment("\u{66f4}\u{65b0}\u{65f6}\u{95f4}");

            $table->unique(['filename'], 'uk_company_weixin_domain_verify_filename');
            $table->index(['company_id'], 'idx_company_weixin_domain_verify_company');

            $table->comment("\u{5fae}\u{4fe1}\u{57df}\u{540d}\u{6821}\u{9a8c}\u{6587}\u{4ef6}\u{8868}\u{ff08}\u{5e73}\u{53f0}\u{5e93}\u{ff1b}\u{6587}\u{4ef6}\u{540d}\u{5168}\u{5c40}\u{552f}\u{4e00}\u{ff09}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_weixin_domain_verify');
    }
};
