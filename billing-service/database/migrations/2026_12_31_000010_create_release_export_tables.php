<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* 客户整包导出（契约 product/67 §18.5）。只加表，不改已有的。 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rel_exports', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id')->index();
            $t->unsignedBigInteger('active_key')->nullable()->unique(); // 排队、进行中 = 企业号；其他 = null。保证一家同时只有一个
            $t->unsignedBigInteger('requested_by');
            $t->string('idem_key', 80);
            $t->string('ip', 64)->nullable();
            $t->string('dir', 80)->unique();                // 导出目录下的子目录名，带随机串
            $t->string('status', 12)->default('QUEUED');    // QUEUED / RUNNING / READY / FAILED / CANCELLED / EXPIRED
            $t->string('step', 16)->default('');
            $t->unsignedTinyInteger('progress')->default(0);
            $t->json('cursor')->nullable();
            $t->dateTime('cutoff_at')->nullable();
            $t->unsignedBigInteger('total_bytes')->default(0);
            $t->json('counts')->nullable();
            $t->json('excludes')->nullable();               // 这一次不包含哪些：以后名单变了，旧包仍显示当时的
            $t->unsignedTinyInteger('tries')->default(0);
            $t->string('error', 64)->nullable();            // 只放代码，不放异常文字
            $t->dateTime('finished_at')->nullable();
            $t->dateTime('expires_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'requested_by', 'idem_key'], 'rel_exports_idem');
            $t->index(['status', 'id']);
        });
        Schema::create('rel_export_parts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('export_id');
            $t->unsignedInteger('no');
            $t->string('path', 120);
            $t->unsignedBigInteger('bytes');
            $t->string('sha256', 64);
            $t->longText('chunks');
            $t->unsignedInteger('downloads')->default(0);
            $t->dateTime('last_download_at')->nullable();
            $t->unique(['export_id', 'no']);
        });
        Schema::create('rel_export_downloads', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('export_id');
            $t->unsignedInteger('no');
            $t->unsignedBigInteger('user_id');
            $t->string('ip', 64)->nullable();
            $t->unsignedBigInteger('bytes')->default(0);
            $t->unsignedInteger('requests')->default(0);
            $t->dateTime('started_at');
            $t->dateTime('last_at');
            $t->index(['export_id', 'no', 'user_id']);
        });
        Schema::table('rel_runtime', function (Blueprint $t): void {
            $t->dateTime('export_seen_at')->nullable();     // 导出程序最近一次在跑
        });
    }

    public function down(): void
    {
        Schema::table('rel_runtime', fn (Blueprint $t) => $t->dropColumn('export_seen_at'));
        foreach (['rel_export_downloads', 'rel_export_parts', 'rel_exports'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
