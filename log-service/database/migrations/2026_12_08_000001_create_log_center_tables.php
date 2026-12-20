<?php

use App\Log\Partitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * 日志中心第一波的表（A3 §2.3；W1 = LG1 / LG3）。时间列一律 UTC（D5）。
 * login_logs / audit_logs / event_index 按月分区（MySQL）：主键改成 (id, at)，分区由 Partitions::ensure 建。
 * 幂等不靠正文表的唯一键，靠 ingest_keys（见 App\Log\Ingestor）。
 * sys_digest / job_runs / health_checks（LG5）、sync_cursors（LG4）、log_export_jobs（导出）第二波再建。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ingest_keys', function (Blueprint $t) {
            $t->string('source', 48);
            $t->string('kind', 16);
            $t->string('source_id', 128);
            $t->dateTime('created_at');
            $t->primary(['source', 'kind', 'source_id']);
            $t->index('created_at');
        });

        Schema::create('login_logs', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true);
            $t->dateTime('at', 3);
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('request_id', 64)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('account_masked', 64)->nullable();
            $t->char('account_hash', 64)->nullable();
            $t->string('event', 24);
            $t->string('method', 16);
            $t->string('client', 16)->nullable();
            $t->string('result', 8);
            $t->string('fail_reason', 48)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('ip_region', 64)->nullable();
            $t->string('ua', 255)->nullable();
            $t->string('device', 32)->nullable();
            $t->dateTime('created_at');
            $t->index(['company_id', 'at']);
            $t->index(['user_id', 'at']);
            $t->index(['ip', 'at']);
            $t->index(['account_hash', 'at']);
            $t->index(['result', 'at']);
            $t->index('at');
            $t->index('request_id');
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true);
            $t->dateTime('at', 3);
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('request_id', 64)->nullable();
            $t->string('side', 16);
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('actor_user_id')->nullable();
            $t->string('actor_name', 64)->nullable();
            $t->unsignedBigInteger('actor_company_id')->nullable();
            $t->string('acting_as', 32)->nullable();
            $t->string('module', 48);
            $t->string('action', 96);
            $t->string('target_type', 48)->nullable();
            $t->string('target_id', 64)->nullable();
            $t->string('target_name', 128)->nullable();
            $t->string('method', 8)->nullable();
            $t->string('route', 255)->nullable();
            $t->unsignedSmallInteger('status')->nullable();
            $t->string('result', 8);
            $t->string('error_code', 64)->nullable();
            $t->unsignedTinyInteger('level')->default(1);
            $t->string('reason', 255)->nullable();
            $t->string('approval_id', 64)->nullable();
            $t->text('diff_json')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('ua', 255)->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->dateTime('created_at');
            $t->index(['company_id', 'at']);
            $t->index(['actor_user_id', 'at']);
            $t->index(['module', 'action', 'at']);
            $t->index(['side', 'at']);
            $t->index(['ip', 'at']);
            $t->index('at');
            $t->index('request_id');
        });

        Schema::create('event_index', function (Blueprint $t) {
            $t->unsignedBigInteger('id', true);
            $t->dateTime('at', 3);
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('request_id', 64)->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('type', 64);
            $t->string('ref_service', 48)->nullable();
            $t->string('ref_table', 64)->nullable();
            $t->string('ref_id', 64)->nullable();
            $t->string('summary', 200)->nullable();
            $t->bigInteger('amount')->nullable();
            $t->bigInteger('qty')->nullable();
            $t->dateTime('created_at');
            $t->index(['company_id', 'at']);
            $t->index(['user_id', 'at']);
            $t->index(['type', 'at']);
            $t->index('at');
        });

        Schema::create('security_events', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at', 3);
            $t->string('source', 48);
            $t->string('source_id', 128);
            $t->string('request_id', 64)->nullable();
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('type', 48);
            $t->string('severity', 8);
            $t->string('ip', 45)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->text('detail_json')->nullable();
            // 第二波（LG6 处置）才会写；运行账号没有 UPDATE，到时候单独授权这两列
            $t->unsignedBigInteger('handled_by')->nullable();
            $t->dateTime('handled_at')->nullable();
            $t->dateTime('created_at');
            $t->index(['type', 'at']);
            $t->index(['ip', 'at']);
            $t->index(['company_id', 'at']);
            $t->index('at');
        });

        // 访问日志本身的审计：谁、何时、按什么条件查了哪类日志、返回多少行（A3 §2.5；只追加）
        Schema::create('log_access_audit', function (Blueprint $t) {
            $t->id();
            $t->dateTime('at', 3);
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('company_id')->nullable();
            $t->string('endpoint', 32);
            $t->text('filters_json')->nullable();
            $t->unsignedInteger('rows')->default(0);
            $t->unsignedInteger('total')->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('request_id', 64)->nullable();
            $t->index(['user_id', 'at']);
            $t->index('at');
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            foreach (Partitions::TABLES as $table) {
                // 分区表的每个唯一键（含主键）都必须包含分区列
                DB::statement("ALTER TABLE `{$table}` DROP PRIMARY KEY, ADD PRIMARY KEY (`id`, `at`)");
            }
            Partitions::ensure((int) config('logcenter.partition_months_ahead', 3));
        }
    }

    public function down(): void
    {
        foreach (['log_access_audit', 'security_events', 'event_index', 'audit_logs', 'login_logs', 'ingest_keys'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
