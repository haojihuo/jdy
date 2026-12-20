<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：仪表盘定义版本。
 *
 * - 企业租户库一套表，不按系统分表。
 * - 一个栏目一份仪表盘；每次保存 insert 一版 definition。
 * - 编辑器 / 系统设置预览读最新 definition。
 * - 发布复用 form_publish（按栏目 id），definition_id 钉住本表版本；可见性走 form_publish 成员。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dashboard_definitions', function (Blueprint $table) {
            $table->id()->comment('主键，发布时写入 form_publish.definition_id');
            $table->unsignedBigInteger('system_app_id')->comment('业务系统ID，对应 system_apps.id');
            $table->unsignedBigInteger('column_id')->comment('栏目ID，对应 system_columns.id');
            $table->unsignedInteger('version')->comment('同一栏目内从 1 递增，每次保存 +1');
            $table->json('schema_json')->comment('完整仪表盘 schema JSON');
            $table->unsignedBigInteger('created_by')->comment('创建人用户ID');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->unique(['system_app_id', 'column_id', 'version'], 'uk_dashboard_def_app_col_ver');
            $table->index(['system_app_id', 'column_id', 'id'], 'idx_dashboard_def_app_col_id');
            $table->comment('仪表盘定义版本（每次保存新增一行）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_definitions');
    }
};
