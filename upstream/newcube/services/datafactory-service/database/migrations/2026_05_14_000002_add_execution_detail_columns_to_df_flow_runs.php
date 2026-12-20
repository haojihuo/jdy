<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 扩展 df_flow_runs：支撑「更新日志」列表/详情（行数、SQL 快照、堆栈、企业隔离、重跑来源）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_flow_runs')) {
            return;
        }

        Schema::table('df_flow_runs', function (Blueprint $table) {
            if (! Schema::hasColumn('df_flow_runs', 'company_id')) {
                $table->unsignedBigInteger('company_id')->nullable()->after('tenant_id')->comment('企业隔离：X-Company-Id')->index();
            }
            if (! Schema::hasColumn('df_flow_runs', 'parent_run_id')) {
                $table->unsignedBigInteger('parent_run_id')->nullable()->after('flow_id')->comment('重跑时指向原运行 ID');
            }
            if (! Schema::hasColumn('df_flow_runs', 'input_row_count')) {
                $table->unsignedInteger('input_row_count')->nullable()->after('duration')->comment('输入行数（估算）');
            }
            if (! Schema::hasColumn('df_flow_runs', 'output_row_count')) {
                $table->unsignedInteger('output_row_count')->nullable()->after('input_row_count')->comment('输出行数');
            }
            if (! Schema::hasColumn('df_flow_runs', 'affected_row_count')) {
                $table->unsignedInteger('affected_row_count')->nullable()->after('output_row_count')->comment('影响行数');
            }
            if (! Schema::hasColumn('df_flow_runs', 'output_table_name')) {
                $table->string('output_table_name', 128)->nullable()->after('affected_row_count')->comment('输出物理表名');
            }
            if (! Schema::hasColumn('df_flow_runs', 'sql_snapshot')) {
                $table->mediumText('sql_snapshot')->nullable()->after('error_message')->comment('关键 SQL 或执行摘要快照');
            }
            if (! Schema::hasColumn('df_flow_runs', 'error_stack')) {
                $table->mediumText('error_stack')->nullable()->after('sql_snapshot')->comment('异常堆栈（截断存储）');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('df_flow_runs')) {
            return;
        }

        Schema::table('df_flow_runs', function (Blueprint $table) {
            foreach ([
                'company_id',
                'parent_run_id',
                'input_row_count',
                'output_row_count',
                'affected_row_count',
                'output_table_name',
                'sql_snapshot',
                'error_stack',
            ] as $col) {
                if (Schema::hasColumn('df_flow_runs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
