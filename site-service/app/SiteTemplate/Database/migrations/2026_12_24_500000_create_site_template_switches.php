<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 换模板记录（契约 74 §6）：before 只记样子（主题、颜色字体、导航页脚和区块的变体），不记文字图片 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_template_switches', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('site_id');
            $t->unsignedBigInteger('company_id');
            $t->string('from_theme', 64);          // 空 = 用示例内容开通
            $t->string('to_theme', 64);
            $t->json('before')->nullable();
            $t->string('actor_type', 16)->default('tenant');
            $t->unsignedBigInteger('created_by')->default(0);
            $t->timestamp('undone_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_template_switches');
    }
};
