<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enterprise WeChat Official Account config (platform DB), 1:1 with companies.
 * Comments use Unicode escapes so source stays ASCII-safe on Windows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_weixin_config')) {
            return;
        }

        Schema::create('company_weixin_config', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->unsignedBigInteger('company_id')->comment("\u{4f01}\u{4e1a} ID\uff0c\u{5173}\u{8054} companies.id");
            $table->string('appid', 64)->nullable()->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7} AppID");
            $table->string('appsecret', 128)->nullable()->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7} AppSecret");
            $table->string('token', 128)->nullable()->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{5668}\u{914d}\u{7f6e} Token\uff08\u{56de}\u{8c03}\u{9a8c}\u{7b7e}\uff09");
            $table->string('msg_template_id', 128)->nullable()->comment("\u{6d88}\u{606f}\u{6a21}\u{677f} ID\uff08\u{9700}\u{5728}\u{516c}\u{4f17}\u{53f7}\u{540e}\u{53f0}\u{7533}\u{8bf7}\uff09");
            $table->boolean('enable_visitor')->default(false)->comment("\u{662f}\u{5426}\u{5f00}\u{542f}\u{8bbf}\u{5ba2}\u{670d}\u{52a1}\uff1a0\u{5426} 1\u{662f}");
            $table->boolean('enable_cube')->default(false)->comment("\u{662f}\u{5426}\u{5f00}\u{542f}\u{9b54}\u{65b9}\u{670d}\u{52a1}\uff1a0\u{5426} 1\u{662f}");
            $table->string('address', 255)->nullable()->comment("\u{4f01}\u{4e1a}\u{5730}\u{5740}\uff08\u{5c55}\u{793a}\u{7528}\uff09");
            $table->decimal('lng', 10, 6)->nullable()->comment("\u{7ecf}\u{5ea6}");
            $table->decimal('lat', 10, 6)->nullable()->comment("\u{7eac}\u{5ea6}");
            $table->timestamp('created_at')->nullable()->comment("\u{521b}\u{5efa}\u{65f6}\u{95f4}");
            $table->timestamp('updated_at')->nullable()->comment("\u{66f4}\u{65b0}\u{65f6}\u{95f4}");

            $table->unique(['company_id'], 'uk_company_weixin_config_company');
            $table->comment("\u{4f01}\u{4e1a}\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{914d}\u{7f6e}\u{8868}\uff08\u{63a7}\u{5236}\u{5e93}\uff1b\u{4e00}\u{4f01}\u{4e1a}\u{4e00}\u{884c}\uff09");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_weixin_config');
    }
};
