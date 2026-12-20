<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_file_import_columns')) {
            Schema::create('df_file_import_columns', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('import_job_id')->comment('导入任务ID')->index();
                $table->unsignedBigInteger('data_source_id')->comment('文件数据源ID')->index();
                $table->integer('column_no')->default(0)->comment('列序号');
                $table->string('column_code', 64)->comment('系统列编码');
                $table->string('column_name', 128)->comment('列展示名称');
                $table->string('original_name', 255)->nullable()->comment('原始列名/表头');
                $table->string('inferred_type', 64)->comment('推断类型：string/int/decimal/date/datetime/bool');
                $table->tinyInteger('is_nullable')->default(1)->comment('是否可空：1是 0否');
                $table->json('sample_values_json')->nullable()->comment('样本值JSON');
                $table->json('stats_json')->nullable()->comment('统计信息JSON（长度/去重数等）');
                $table->integer('sort_no')->default(0)->comment('排序号');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');

                $table->unique(['import_job_id', 'column_code'], 'uk_df_file_import_cols_job_code');
                $table->index(['data_source_id', 'sort_no'], 'idx_df_file_import_cols_source_sort');
                $table->foreign('import_job_id', 'fk_df_file_import_cols_job_id')->references('id')->on('df_file_import_jobs');
                $table->foreign('data_source_id', 'fk_df_file_import_cols_source_id')->references('id')->on('df_data_sources');
                $table->comment('数据工厂-文件导入字段元数据表');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('df_file_import_columns');
    }
};

