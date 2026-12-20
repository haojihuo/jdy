<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant DB: WeChat OA articles (message / publish content drafts).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weixin_article', function (Blueprint $table) {
            $table->id()->comment("\u{4e3b}\u{952e}");
            $table->string('biz_type', 16)->comment("\u{4e1a}\u{52a1}\u{7c7b}\u{578b} message/publish");
            $table->string('title', 64)->comment("\u{6807}\u{9898}");
            $table->string('description', 255)->nullable()->comment("\u{63cf}\u{8ff0}");
            $table->string('link_url', 512)->nullable()->comment("\u{94fe}\u{63a5}\u{5730}\u{5740}");
            $table->string('image_url', 512)->nullable()->comment("\u{56fe}\u{7247} URL");
            $table->mediumText('content')->nullable()->comment("\u{6d88}\u{606f}\u{5185}\u{5bb9}");
            $table->boolean('enabled')->default(true)->comment("\u{662f}\u{5426}\u{542f}\u{7528}");
            $table->integer('sort_no')->default(0)->comment("\u{6392}\u{5e8f}");
            $table->timestamps();

            $table->index(['biz_type', 'updated_at'], 'idx_weixin_article_biz_updated');
            $table->index(['biz_type', 'title'], 'idx_weixin_article_biz_title');

            $table->comment("\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{53f7}\u{6587}\u{7ae0}");
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weixin_article');
    }
};
