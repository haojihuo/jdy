<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 远程数据库连接与数据库类型数据集（「从数据库」引入）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('df_external_connections')) {
            Schema::create('df_external_connections', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->unsignedBigInteger('company_id')->nullable()->index()->comment('企业隔离，来自 X-Company-Id');
                $table->unsignedBigInteger('app_id')->comment('应用 ID')->index();
                $table->string('connection_name', 128)->comment('连接显示名');
                $table->string('db_type', 32)->default('mysql')->comment('数据库类型，一期仅 mysql');
                $table->string('host', 255);
                $table->unsignedInteger('port')->default(3306);
                $table->string('default_database', 128)->nullable()->comment('默认库名（可选）');
                $table->string('username', 128);
                $table->text('password_encrypted')->comment('Laravel Crypt 加密，接口不回显');
                $table->json('extra_json')->nullable()->comment('扩展：charset 等');
                $table->tinyInteger('status')->default(1)->comment('0 停用 1 启用');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->unique(['app_id', 'connection_name'], 'uk_df_ext_conn_app_name');
                $table->comment('数据工厂-远程数据库连接');
            });
        }

        if (! Schema::hasTable('df_datasets')) {
            Schema::create('df_datasets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('tenant_id')->nullable()->index();
                $table->unsignedBigInteger('company_id')->nullable()->index();
                $table->unsignedBigInteger('app_id')->index();
                $table->string('dataset_code', 64)->comment('数据集编码（应用内唯一）');
                $table->string('dataset_name', 128)->comment('数据集名称');
                $table->string('source_type', 32)->default('database')->comment('来源类型：database');
                $table->unsignedBigInteger('connection_id')->comment('df_external_connections.id');
                $table->string('database_name', 128);
                $table->string('table_name', 128);
                $table->string('sync_mode', 32)->default('full')->comment('同步模式：full 等');
                $table->unsignedBigInteger('data_source_id')->nullable()->comment('关联 df_data_sources，供输入节点');
                $table->tinyInteger('status')->default(1);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->unique(['app_id', 'dataset_code'], 'uk_df_datasets_app_code');
                $table->index(['app_id', 'connection_id'], 'idx_df_datasets_app_conn');
                $table->foreign('connection_id', 'fk_df_datasets_conn')->references('id')->on('df_external_connections');
                $table->comment('数据工厂-数据库类型数据集');
            });
        }

        if (! Schema::hasTable('df_dataset_fields')) {
            Schema::create('df_dataset_fields', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('dataset_id')->index();
                $table->string('field_code', 64)->comment('字段编码（列名或规范化编码）');
                $table->string('field_name', 128)->comment('显示名/别名');
                $table->string('source_column_name', 128)->comment('远程表原始列名');
                $table->string('field_type', 64)->default('string');
                $table->integer('sort_no')->default(0);
                $table->tinyInteger('is_selected')->default(1);
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->unique(['dataset_id', 'field_code'], 'uk_df_dataset_fields_ds_code');
                $table->foreign('dataset_id', 'fk_df_dataset_fields_ds')->references('id')->on('df_datasets');
                $table->comment('数据工厂-数据集字段');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('df_dataset_fields');
        Schema::dropIfExists('df_datasets');
        Schema::dropIfExists('df_external_connections');
    }
};
