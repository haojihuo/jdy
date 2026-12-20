<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_file_import_jobs')) {
            Schema::create('df_file_import_jobs', function (Blueprint $table) {
                $table->id()->comment('主键ID');
                $table->unsignedBigInteger('tenant_id')->nullable()->comment('租户ID（共享库扩展预留）')->index();
                $table->unsignedBigInteger('app_id')->comment('所属应用ID')->index();
                $table->unsignedBigInteger('data_source_id')->comment('文件数据源ID')->index();
                $table->string('job_no', 64)->comment('导入任务号（全局唯一）');
                $table->string('import_type', 16)->comment('导入类型：excel/csv');
                $table->string('file_name', 255)->comment('原始文件名');
                $table->string('file_ext', 16)->nullable()->comment('文件扩展名');
                $table->string('mime_type', 128)->nullable()->comment('MIME类型');
                $table->unsignedBigInteger('file_size')->default(0)->comment('文件大小（字节）');
                $table->string('storage_disk', 32)->default('local')->comment('存储磁盘：local/oss');
                $table->string('storage_path', 500)->comment('存储路径');
                $table->string('storage_url', 500)->nullable()->comment('访问URL');
                $table->string('sheet_name', 128)->nullable()->comment('Excel工作表名');
                $table->string('delimiter', 8)->nullable()->comment('CSV分隔符');
                $table->tinyInteger('header_mode')->default(1)->comment('表头模式：1有表头 0无表头');
                $table->string('encoding', 32)->nullable()->comment('文件编码，如utf-8/gbk');
                $table->string('parse_status', 16)->default('uploaded')->comment('解析状态：uploaded/parsing/success/failed')->index();
                $table->unsignedBigInteger('parsed_rows')->default(0)->comment('解析行数');
                $table->json('sample_rows_json')->nullable()->comment('样本行JSON（用于预览）');
                $table->json('preview_layout_json')->nullable()->comment('预览布局JSON（双层表头/rowspan，仅展示）');
                $table->string('error_code', 64)->nullable()->comment('错误码');
                $table->string('error_message', 1000)->nullable()->comment('错误消息');
                $table->dateTime('parsed_at')->nullable()->comment('解析完成时间');
                $table->unsignedBigInteger('created_by')->nullable()->comment('创建人ID');
                $table->unsignedBigInteger('updated_by')->nullable()->comment('更新人ID');
                $table->dateTime('created_at')->useCurrent()->comment('创建时间');
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate()->comment('更新时间');

                $table->unique(['job_no'], 'uk_df_file_import_jobs_job_no');
                $table->index(['app_id', 'parse_status'], 'idx_df_file_import_jobs_app_status');
                $table->index(['data_source_id', 'created_at'], 'idx_df_file_import_jobs_source_created');
                $table->foreign('data_source_id', 'fk_df_file_import_jobs_source_id')->references('id')->on('df_data_sources');
                $table->comment('数据工厂-文件导入任务表');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('df_file_import_jobs');
    }
};

