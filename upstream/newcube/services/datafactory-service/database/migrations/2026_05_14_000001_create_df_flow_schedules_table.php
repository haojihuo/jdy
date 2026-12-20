<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 数据流自动更新规则（调度中心配置）。
 * 与 df_flows 一对一：同一 app 下每个 flow 最多一条调度配置。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('df_flow_schedules')) {
            return;
        }

        Schema::create('df_flow_schedules', function (Blueprint $table) {
            $table->id()->comment('主键');
            $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户（预留）')->index();
            $table->unsignedBigInteger('company_id')->nullable()->comment('企业/组织隔离：来自 X-Company-Id')->index();
            $table->unsignedBigInteger('app_id')->comment('应用 ID');
            $table->unsignedBigInteger('flow_id')->comment('数据流 ID');
            $table->tinyInteger('is_enabled')->default(0)->comment('是否启用自动运行：0 否 1 是');
            $table->string('preset_key', 64)->nullable()->comment('快捷频率：every_5m/every_10m 等；空表示仅自定义');
            $table->string('cron_expression', 128)->nullable()->comment('自定义 Cron（启用自动时与 preset 二选一或补充）');
            $table->unsignedTinyInteger('max_retry')->default(0)->comment('失败最大重试次数');
            $table->tinyInteger('retry_on_fail')->default(0)->comment('是否失败自动重试：0 否 1 是');
            $table->unsignedSmallInteger('log_retention_days')->default(30)->comment('运行日志建议保留天数（清理任务用）');
            $table->dateTime('last_scheduled_at')->nullable()->comment('上次由调度触发的执行时间');
            $table->dateTime('next_run_at')->nullable()->comment('预计下次调度时间')->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->unique(['app_id', 'flow_id'], 'uk_df_flow_schedules_app_flow');
            $table->index(['app_id', 'is_enabled', 'next_run_at'], 'idx_df_flow_schedules_app_enabled_next');
            $table->foreign('flow_id', 'fk_df_flow_schedules_flow')->references('id')->on('df_flows');
            $table->comment('数据工厂-数据流调度规则');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('df_flow_schedules');
    }
};
