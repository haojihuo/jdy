<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * R3 对话上下文（2026-12-17）：每个 AI 对话的「记忆」——较早轮次整理成的要点、用户提过的要求、已经定下的事，
 * 以及「从哪一条开始算」（清空 / 新开话题）。一个对话一行，按 kind + ref_id 唯一。
 *
 * 新建表，老代码不读它；回退时删表即可。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_conversation_memories')) {
            return;
        }
        Schema::create('ai_conversation_memories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('kind', 16);                 // studio | insight | guide
            $table->unsignedBigInteger('ref_id');       // 对应会话的 id
            $table->longText('summary')->nullable();    // 较早对话的要点
            $table->json('facts_json')->nullable();     // {constraints: [], decisions: []}
            $table->unsignedBigInteger('folded_until')->default(0);   // 已经整理进要点的最后一条（消息 / 轮次 id）
            $table->unsignedInteger('folded_count')->default(0);      // 一共整理进去了多少条
            $table->unsignedBigInteger('cleared_after')->default(0);  // 清空 / 新开话题：这条及以前的都不再算
            $table->unsignedInteger('compress_count')->default(0);
            $table->decimal('points_total', 12, 4)->default(0);       // 整理一共用掉的点数
            $table->string('last_model', 64)->nullable();
            $table->timestamp('compressed_at')->nullable();
            $table->timestamp('cleared_at')->nullable();
            $table->timestamps();
            $table->unique(['kind', 'ref_id']);
            $table->index('company_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_conversation_memories');
    }
};
