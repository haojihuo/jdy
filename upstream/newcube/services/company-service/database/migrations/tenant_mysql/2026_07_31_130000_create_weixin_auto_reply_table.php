<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: WeChat OA keyword auto-reply rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weixin_auto_reply', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->string('keyword', 64)->comment("\u{5339}\u{914d}\u{5173}\u{952e}\u{8bcd}");
            $table->string('match_mode', 16)->default('contain')->comment("\u{5339}\u{914d}\u{6a21}\u{5f0f}\uff08exact/contain\uff09");
            $table->string('title', 64)->comment("\u{6807}\u{9898}");
            $table->string('description', 255)->nullable()->comment("\u{63cf}\u{8ff0}");
            $table->string('link_url', 512)->nullable()->comment("\u{94fe}\u{63a5}\u{5730}\u{5740}");
            $table->string('image_url', 512)->nullable()->comment("\u{56fe}\u{7247} URL");
            $table->mediumText('content')->nullable()->comment("\u{6d88}\u{606f}\u{5185}\u{5bb9}");
            $table->boolean('enabled')->default(true)->comment("\u{662f}\u{5426}\u{542f}\u{7528}");
            $table->integer('sort_no')->default(0)->comment("\u{6392}\u{5e8f}");
            $table->timestamps();

            $table->index(['enabled', 'sort_no'], 'idx_weixin_auto_reply_enabled_sort');
            $table->index('keyword', 'idx_weixin_auto_reply_keyword');

            $table->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{81ea}\u{52a8}\u{56de}\u{590d}\u{89c4}\u{5219}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_auto_reply');
    }
};
