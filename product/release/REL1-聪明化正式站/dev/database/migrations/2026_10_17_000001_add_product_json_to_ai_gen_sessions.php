<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 「AI 系统设置」卡片上可编辑的产品信息（产品编辑对话框）。
 *
 * {summary: 一句话简介, cover: data URL 封面图或 null}。名称仍存在 system_name 里，
 * 没填时卡片退回蓝图里的 app.name，再退回会话标题。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->json('product_json')->nullable()->after('system_name')
                ->comment('卡片产品信息：summary / cover');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->dropColumn('product_json');
        });
    }
};
