<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（委托第二批 W3，F §5 第 21 条）：委托会话上报的重试队列（users-service 主库）。
 *
 * 换取 / 退出委托会话时要告诉 partner-service（会话列表、首次进入时间）。以前 partner 不在线就只记一行日志，会话列表会缺条。
 * 现在报不上的事件存进这张表，由 jdy2:delegation-session-flush 按 id 顺序补报（同一人同一张委托单的事件严格保序），
 * 下一次上报成功时也会顺手补几条。超过保留期（默认 7 天）还报不上的删掉并记 error（此时网关审计日志里仍有完整记录）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jdy2_delegate_session_outbox')) {
            return;
        }
        Schema::create('jdy2_delegate_session_outbox', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('delegation_id');
            $table->unsignedBigInteger('user_id');
            $table->string('event', 16);
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();
            $table->index(['delegation_id', 'user_id', 'id'], 'idx_jdy2_dso_key');
            $table->index(['next_attempt_at'], 'idx_jdy2_dso_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jdy2_delegate_session_outbox');
    }
};
