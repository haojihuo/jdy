<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 工作台输入框的「@ 某人」（E4，2026-12-23）。
 *
 * ai_gen_mentions：一个会话里艾特过谁。编号（M1、M2…）在会话里固定，给模型看的、写进修改指令的都是这个编号。
 * ai_gen_message_mentions：哪条消息的哪个位置艾特了谁（人员编号 + 当时的名字），历史消息据此显示，不靠文字匹配。
 * 只新建表，老代码不读；回退时删表即可。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_gen_mentions')) {
            Schema::create('ai_gen_mentions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('session_id');
                $table->string('token', 8);
                $table->unsignedBigInteger('user_id');       // 平台用户编号（审批流认这个）
                $table->unsignedBigInteger('iam_user_id');   // 企业成员编号
                $table->string('name', 64);                  // 艾特时的名字
                $table->string('label', 128);                // 话里写的是 @label（同名的带部门）
                $table->json('aliases')->nullable();         // 同一个人在这个会话里还被写成过什么（后来有了同名的人才带部门）
                $table->timestamps();
                $table->unique(['session_id', 'token']);
                $table->unique(['session_id', 'user_id']);
            });
        }
        if (! Schema::hasTable('ai_gen_message_mentions')) {
            Schema::create('ai_gen_message_mentions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('session_id');
                $table->unsignedBigInteger('message_id')->nullable();   // 建会话那句（还没有消息）为空
                $table->unsignedBigInteger('mention_id');
                $table->unsignedBigInteger('user_id');
                $table->string('name', 64);
                $table->unsignedInteger('at');
                $table->unsignedInteger('len');
                $table->timestamp('created_at')->nullable();
                $table->index(['session_id', 'message_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_gen_message_mentions');
        Schema::dropIfExists('ai_gen_mentions');
    }
};
