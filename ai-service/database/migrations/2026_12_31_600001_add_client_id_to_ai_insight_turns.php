<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 前端给每一问起的编号，同一会话内唯一：流式没收到字又换普通方式再问时靠它认出是同一次（老记录都是 null，唯一索引不拦） */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_insight_turns', 'client_id')) {
            return;
        }
        Schema::table('ai_insight_turns', function (Blueprint $table) {
            $table->string('client_id', 64)->nullable();
            $table->unique(['session_id', 'client_id'], 'uniq_ait_session_client');
        });
    }

    /** 退回时这一栏留着：旧程序不认它也不受影响，已有编号的记录不丢 */
    public function down(): void {}
};
