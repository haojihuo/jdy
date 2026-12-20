<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 同步到在用系统「要么全改，要么不改」（契约 43 · 7.3）。
 *
 *  - ai_gen_sync_steps：一趟同步每一步写平台之前先记一行，做完补「怎么撤回」，失败时据此倒着退回；重试也靠它判断哪一步做过
 *  - ai_gen_import_runs.sync_mode：atomic = 新流程；null = 老逻辑（开关关着时领的）
 *  - ai_gen_import_runs.phase_reached：走到哪一段（create / update / delete / rollback），「同步没完成」时决定重试是续退回还是续删除
 *
 * 只加表 / 加可空列；down() 删掉即可，老代码不读它们。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ai_gen_sync_steps')) {
            Schema::create('ai_gen_sync_steps', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('session_id');
                $table->unsignedBigInteger('run_id')->comment('ai_gen_import_runs.id');
                $table->unsignedInteger('seq');
                $table->string('phase', 8)->comment('create / update / delete / rollback');
                $table->string('kind', 16)->comment('app / column / definition / print / flow / data_flow / page');
                $table->string('object_key', 128)->comment('栏目 key / pattern code / 模板名');
                $table->string('action', 16)->comment('create / rename / move / save_version / publish / enable / update / replace / delete / restore');
                $table->string('platform_id', 64)->nullable()->comment('写完得到或用到的平台 id');
                $table->json('inverse_json')->nullable()->comment('撤回所需：旧名、旧父级、旧审批流 id 等；大内容只存蓝图 id + key');
                $table->string('status', 20)->default('started')->comment('started / done / failed / compensated / compensate_failed');
                $table->json('error_json')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['run_id', 'seq'], 'idx_agss_run_seq');
                $table->index(['company_id', 'session_id'], 'idx_agss_company_session');
            });
        }

        Schema::table('ai_gen_import_runs', function (Blueprint $table): void {
            if (! Schema::hasColumn('ai_gen_import_runs', 'sync_mode')) {
                $table->string('sync_mode', 8)->nullable();
            }
            if (! Schema::hasColumn('ai_gen_import_runs', 'phase_reached')) {
                $table->string('phase_reached', 8)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_gen_sync_steps');

        foreach (['sync_mode', 'phase_reached'] as $column) {
            if (Schema::hasColumn('ai_gen_import_runs', $column)) {
                Schema::table('ai_gen_import_runs', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
