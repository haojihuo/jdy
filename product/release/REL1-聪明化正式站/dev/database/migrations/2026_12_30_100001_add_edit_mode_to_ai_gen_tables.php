<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 计划模式（契约 43 · 2.1）：「直接改 / 先看方案」开关。
 *
 *  - ai_gen_sessions.edit_mode：null = 客户没选过（按是否已发布取默认）；direct / plan = 客户选过，按系统记住
 *  - ai_gen_messages.edit_mode：这条 AI 回复是在哪种模式下出的；老消息 null 不显示
 *
 * 不放 prefs_json：StudioSender::open() 每次发送都整体重写 prefs_json，会被冲掉。
 * 只加可空列，老数据不用回填；回退时删掉两列即可（老代码不读它们）。
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_gen_sessions', 'ai_gen_messages'] as $table) {
            if (Schema::hasColumn($table, 'edit_mode')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) {
                $t->string('edit_mode', 8)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['ai_gen_sessions', 'ai_gen_messages'] as $table) {
            if (! Schema::hasColumn($table, 'edit_mode')) {
                continue;
            }
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('edit_mode');
            });
        }
    }
};
