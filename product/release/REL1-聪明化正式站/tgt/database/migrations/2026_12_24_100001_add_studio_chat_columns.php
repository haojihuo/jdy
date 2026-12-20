<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI 工作台重做 · B1 对话核心（契约 30 第 2.1–2.3 节）。只加可空 / 带默认值的列，老数据不用回填。
 *
 *  - ai_gen_sessions.name_locked：用户自己改过系统名，AI 起名不再覆盖
 *  - ai_gen_sessions.prefs_json：对话框里选的模型（对外别名）与深度思考开关；null = 老会话，按原来的方式跑
 *  - ai_gen_messages.client_id：前端给每次发送起的编号，同一会话内唯一（重复提交靠它认出来）
 *  - ai_gen_messages.turn_id：这条用户消息开出来的回合
 *  - ai_session_attachments.message_id：附件随哪条消息发出去的；null = 还没发送的草稿
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table) {
            $table->boolean('name_locked')->default(false);
            $table->json('prefs_json')->nullable();
        });

        Schema::table('ai_gen_messages', function (Blueprint $table) {
            $table->string('client_id', 64)->nullable();
            $table->string('turn_id', 32)->nullable();
            // 老消息 client_id 都是 null，唯一索引不拦 null
            $table->unique(['session_id', 'client_id'], 'uniq_agm_session_client');
        });

        Schema::table('ai_session_attachments', function (Blueprint $table) {
            $table->unsignedBigInteger('message_id')->nullable();
            $table->index('message_id', 'idx_asa_message');
        });
    }

    public function down(): void
    {
        Schema::table('ai_session_attachments', function (Blueprint $table) {
            $table->dropIndex('idx_asa_message');
            $table->dropColumn('message_id');
        });

        Schema::table('ai_gen_messages', function (Blueprint $table) {
            $table->dropUnique('uniq_agm_session_client');
            $table->dropColumn(['client_id', 'turn_id']);
        });

        Schema::table('ai_gen_sessions', function (Blueprint $table) {
            $table->dropColumn(['name_locked', 'prefs_json']);
        });
    }
};
