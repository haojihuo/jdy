<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * 日志中心第二波（X1）的表（A3 §2.3）。时间列一律 UTC（D5）。
 *   sync_cursors   LG4 汇聚器游标（运行账号对这一张表有 UPDATE，别的表仍只追加）
 *   sys_digest     LG5 文件日志摘要：每 5 分钟一个桶，按 服务 + 级别 + 指纹 计数（root 的 log-digest 经写入口投递，source=log-digest）
 *   job_runs       LG5 定时任务结果（jdy2-cronwrap 记账；同一任务同一轮里的成功合成一行，失败逐条）
 *   health_checks  LG5 健康探测、磁盘、证书、积压、归档结果
 * 这几张表不分区：量小，过期删除由 root 的 34-log-digest.sh maint 按时间分批 DELETE（运行账号没有 DELETE）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_cursors', function (Blueprint $t) {
            $t->string('source_key', 160)->primary();
            $t->string('source', 48);
            $t->unsignedBigInteger('last_id')->default(0);
            $t->unsignedBigInteger('rows_total')->default(0);
            $t->dateTime('last_run_at')->nullable();
            $t->dateTime('last_ok_at')->nullable();
            $t->string('last_error', 255)->nullable();
            $t->dateTime('error_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        Schema::create('sys_digest', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at', 3);                       // 桶开始时间（5 分钟）
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('service', 48);                   // gateway / users / billing / nginx-front / fpm-gateway …
            $t->string('file_key', 64)->nullable();      // 来自哪类文件（laravel / nginx-access / nginx-error / fpm-error / fpm-slow）
            $t->string('level', 16);                     // error / warning / critical / slow / http5xx / guard / req …
            $t->char('signature', 40);                   // 去掉数字等变量后的消息指纹（sha1）
            $t->unsignedInteger('count');
            $t->string('sample', 500)->nullable();       // 已脱敏的一条样例
            $t->dateTime('created_at');
            $t->index('at');
            $t->index(['service', 'at']);
            $t->index(['level', 'at']);
            $t->index(['signature', 'at']);
        });

        Schema::create('job_runs', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at', 3);                       // = started_at（第一次）
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('job', 64);
            $t->string('run_user', 16)->nullable();
            $t->dateTime('started_at', 3);
            $t->dateTime('ended_at', 3)->nullable();
            $t->smallInteger('exit_code');
            $t->unsignedInteger('duration_ms')->nullable();   // 合并行 = 最长一次
            $t->unsignedInteger('runs')->default(1);
            $t->unsignedInteger('fails')->default(0);
            $t->text('error_sample')->nullable();
            $t->dateTime('created_at');
            $t->index(['job', 'at']);
            $t->index(['exit_code', 'at']);
            $t->index('at');
        });

        Schema::create('health_checks', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at', 3);
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('target', 96);                    // http:gateway:8081 / disk:/ / cert:example.com / spool:gateway-log / archive:audit_logs:p202512
            $t->string('check_kind', 16);                // http / disk / cert / spool / archive / sync / other
            $t->boolean('ok');
            $t->unsignedInteger('latency_ms')->nullable();
            $t->bigInteger('value')->nullable();         // 磁盘用量 %、证书剩余天数、积压文件数、HTTP 状态码…
            $t->string('detail', 500)->nullable();
            $t->dateTime('created_at');
            $t->index(['target', 'at']);
            $t->index(['ok', 'at']);
            $t->index('at');
        });
    }

    public function down(): void
    {
        foreach (['health_checks', 'job_runs', 'sys_digest', 'sync_cursors'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
