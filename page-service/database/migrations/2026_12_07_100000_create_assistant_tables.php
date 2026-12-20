<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 页面助手（AI 生成页面）的六张表。都带 company_id，模型用 BelongsToCompany。
 *   pg_assist_threads   一个页面一行：事件编到第几号、助手累计用了多少。
 *   pg_assist_runs      一轮任务（用户说一句话到助手交活）。等人回答、等确认方案期间还是同一轮。
 *   pg_assist_messages  一轮任务里发给模型的对话记录，按收到的 JSON 原样存（含思考内容、工具调用），换厂商时原样带。
 *   pg_assist_events    给界面看的事件（说的话、步骤、问题、方案、编译结果、截图……）。事件会变（话会变长、步骤会结束），
 *                       每变一次 rev 换成页面里最新的号，界面按 rev 取「新加的和变了的」。
 *   pg_assist_calls     每一次模型请求一行：型号、token、用时、成没成、是不是备用、记了多少点。
 *   pg_assist_shots     截图：文件在页面服务自己的目录里，只有能设计这个页面的人取得到。
 * 不加指向 pg_pages / pg_versions 的外键：删页面时由程序一起删。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pg_assist_threads', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('page_id');
            $t->unsignedInteger('last_seq')->default(0);
            $t->unsignedBigInteger('last_rev')->default(0);
            $t->unsignedInteger('calls')->default(0);
            $t->unsignedBigInteger('input_tokens')->default(0);
            $t->unsignedBigInteger('output_tokens')->default(0);
            $t->decimal('points', 14, 3)->default(0);
            $t->timestamps();

            $t->unique('page_id', 'uq_pg_assist_threads_page');
            $t->index('company_id', 'idx_pg_assist_threads_company');
        });

        Schema::create('pg_assist_runs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('page_id');
            $t->unsignedBigInteger('system_id');
            $t->unsignedBigInteger('column_id');
            $t->unsignedBigInteger('user_id');
            // queued 排队等后台进程 / running 在干活 / waiting_user 等回答 / waiting_plan 等确认方案 / done / failed / stopped
            $t->string('status', 16);
            // 一个页面同时只有一轮没结束的任务：没结束时 = page_id，结束了是 null（唯一索引拦住第二轮）
            $t->unsignedBigInteger('active_page_id')->nullable();
            $t->string('model', 64)->nullable();
            $t->unsignedTinyInteger('model_index')->default(0);
            $t->boolean('fallback_in_use')->default(false);
            $t->unsignedInteger('rounds')->default(0);
            $t->unsignedInteger('calls')->default(0);
            $t->unsignedBigInteger('input_tokens')->default(0);
            $t->unsignedBigInteger('output_tokens')->default(0);
            $t->decimal('points', 14, 3)->default(0);
            // 累计干活的毫秒数（等人回答的时间不算）
            $t->unsignedBigInteger('work_ms')->default(0);
            $t->unsignedTinyInteger('screenshots')->default(0);
            $t->boolean('stop_requested')->default(false);
            // 后台进程：谁接的、最后一次报平安、接过几次（进程被杀以后别人接着做，接太多次就算失败）
            $t->string('worker', 64)->nullable();
            $t->timestamp('heartbeat_at')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            // 现在正在干什么（给界面显示）
            $t->json('activity')->nullable();
            // 助手手上的活：清单草稿、源码草稿、方案定没定、哪些工具调用在等人……
            $t->json('state')->nullable();
            $t->string('error_code', 32)->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();

            $t->unique('active_page_id', 'uq_pg_assist_runs_active');
            $t->index(['company_id', 'page_id'], 'idx_pg_assist_runs_page');
            $t->index(['status', 'id'], 'idx_pg_assist_runs_status');
        });

        Schema::create('pg_assist_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedInteger('seq');
            $t->string('role', 16);
            // 发给模型的那条消息，原样
            $t->longText('payload');
            $t->string('model', 64)->nullable();
            $t->timestamp('created_at')->nullable();

            $t->unique(['run_id', 'seq'], 'uq_pg_assist_messages_seq');
            $t->index('company_id', 'idx_pg_assist_messages_company');
        });

        Schema::create('pg_assist_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('page_id');
            $t->unsignedBigInteger('run_id')->nullable();
            $t->unsignedInteger('seq');
            $t->unsignedBigInteger('rev');
            $t->string('type', 24);
            // 事件自己的号（t-3-1、s-3-2、q-3-1……），回答问题、确认方案时用
            $t->string('ref', 40)->nullable();
            $t->longText('payload');
            $t->timestamps();

            $t->unique(['page_id', 'seq'], 'uq_pg_assist_events_seq');
            $t->index(['page_id', 'rev'], 'idx_pg_assist_events_rev');
            $t->index(['page_id', 'ref'], 'idx_pg_assist_events_ref');
            $t->index('company_id', 'idx_pg_assist_events_company');
        });

        Schema::create('pg_assist_calls', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('page_id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('user_id');
            $t->string('provider', 16);
            $t->string('model', 64);
            $t->unsignedInteger('round');
            $t->unsignedTinyInteger('attempt');
            $t->boolean('fallback')->default(false);
            // ok / error
            $t->string('status', 8);
            $t->string('error_kind', 16)->nullable();
            $t->string('error_code', 64)->nullable();
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->string('error', 300)->nullable();
            $t->unsignedInteger('prompt_tokens')->default(0);
            // 输出 token 已经含思考，reasoning_tokens 是其中的一部分
            $t->unsignedInteger('completion_tokens')->default(0);
            $t->unsignedInteger('reasoning_tokens')->default(0);
            $t->unsignedInteger('cached_tokens')->default(0);
            $t->unsignedInteger('first_chunk_ms')->nullable();
            $t->unsignedInteger('duration_ms')->default(0);
            $t->string('finish_reason', 16)->nullable();
            $t->decimal('points', 12, 3)->nullable();
            $t->timestamp('billed_at')->nullable();
            $t->timestamp('created_at')->nullable();

            $t->index(['company_id', 'page_id'], 'idx_pg_assist_calls_page');
            $t->index('run_id', 'idx_pg_assist_calls_run');
        });

        Schema::create('pg_assist_shots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('page_id');
            $t->unsignedBigInteger('run_id');
            $t->unsignedBigInteger('version_id');
            // 猜不出来的文件名（<shot_dir>/<file>.png）
            $t->string('file', 64);
            $t->unsignedSmallInteger('width');
            $t->unsignedSmallInteger('height');
            $t->unsignedInteger('bytes');
            $t->json('findings')->nullable();
            // real 用的企业真数据 / sample 用的假数据（企业没开外部 AI 授权）
            $t->string('data_mode', 8);
            $t->timestamp('created_at')->nullable();

            $t->unique('file', 'uq_pg_assist_shots_file');
            $t->index(['company_id', 'page_id'], 'idx_pg_assist_shots_page');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pg_assist_shots');
        Schema::dropIfExists('pg_assist_calls');
        Schema::dropIfExists('pg_assist_events');
        Schema::dropIfExists('pg_assist_messages');
        Schema::dropIfExists('pg_assist_runs');
        Schema::dropIfExists('pg_assist_threads');
    }
};
