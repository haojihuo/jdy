<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 流水线搬到队列里跑之后，浏览器看到的进度不再来自那条 HTTP 长连接，而是来自这两列。
 *
 * progress_json 记「跑到哪一格、每格的结果」；heartbeat_at 由跑着的那个进程定期刷新，
 * 心跳停了很久而相位还是「生成中」，就是进程死了，读接口据此把会话放出来。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->json('progress_json')->nullable()->after('last_error')
                ->comment('{status, stage, stage_label, stages[], message, started_at, finished_at, stop_requested}');
            $table->timestamp('heartbeat_at')->nullable()->after('progress_json')
                ->comment('后台生成进程最近一次报平安的时间');
        });
    }

    public function down(): void
    {
        Schema::table('ai_gen_sessions', function (Blueprint $table): void {
            $table->dropColumn(['progress_json', 'heartbeat_at']);
        });
    }
};
