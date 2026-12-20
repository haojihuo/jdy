<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 回合事件流。
 *
 * 用户按下「理解需求 / 规划目录 / 发送」之后，真正干活的是队列 worker；浏览器看到的
 * 状态行、深度思考、目录 JSON 的逐字打印、每张表单完成的提示，都是 worker 往这张表里
 * 追加的一行行事件，再由 HTTP 端点尾随着推成 SSE。事件落了库，刷新页面、换标签页都能
 * 从断掉的那一行接着看。
 *
 * - ai_gen_turn_events：一回合内按 seq 递增的事件；delta 类事件在回合结束后清掉。
 * - ai_gen_sessions.turn_json：当前回合（id / kind / status / started_at / last_seq）。
 * - ai_gen_messages.kind / payload_json：对话流里除了「说的话」还要能回放状态行和深度思考。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_gen_turn_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('session_id');
            $table->string('turn_id', 32);
            $table->unsignedInteger('seq');
            $table->string('event', 32)->comment('begin|status|thinking_delta|json_start|json_delta|json_end|item_done|progress|say|card|done|failed');
            $table->json('payload_json')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['session_id', 'id'], 'ai_gen_turn_events_session_idx');
            $table->unique(['turn_id', 'seq'], 'ai_gen_turn_events_turn_seq_unique');
        });

        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->json('turn_json')->nullable()->after('progress_json')
                ->comment('{id, kind, status, stage, started_at, finished_at, last_seq, meta}');
        });

        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->string('kind', 24)->default('say')->after('role')
                ->comment('say|thinking|status');
            $table->json('payload_json')->nullable()->after('ops_json')
                ->comment('status: {lines[]}；thinking: {scopes[]}');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_messages', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'payload_json']);
        });

        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->dropColumn('turn_json');
        });

        Schema::dropIfExists('ai_gen_turn_events');
    }
};
