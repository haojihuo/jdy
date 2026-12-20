<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：聚合页定义版本。
 *
 * - 与 dashboard_definitions 同构：一个栏目一份聚合页，每次保存 insert 一版，不覆盖旧稿。
 * - 编辑器 / 系统设置预览读最新一版，鉴权走设计器搭建范围。
 * - 发布沿用既有 form_publish 系列表（栏目发布配置），此处不另建发布表。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aggregate_definitions', function (Blueprint $table) {
            $table->id()->comment('主键');
            $table->unsignedBigInteger('system_app_id')->comment('业务系统ID，对应 system_apps.id');
            $table->unsignedBigInteger('column_id')->comment('栏目ID，对应 system_columns.id');
            $table->unsignedInteger('version')->comment('同一栏目内从 1 递增，每次保存 +1');
            $table->json('schema_json')->comment('完整聚合页 schema JSON');
            $table->unsignedBigInteger('created_by')->comment('创建人用户ID');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->unique(['system_app_id', 'column_id', 'version'], 'uk_aggregate_def_app_col_ver');
            $table->index(['system_app_id', 'column_id', 'id'], 'idx_aggregate_def_app_col_id');
            $table->comment('聚合页定义版本（每次保存新增一行）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aggregate_definitions');
    }
};
