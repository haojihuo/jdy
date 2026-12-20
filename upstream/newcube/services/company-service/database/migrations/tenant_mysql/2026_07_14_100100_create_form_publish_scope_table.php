<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：表单发布数据权限块（每种 data_scope 在同一发布下仅一条）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_publish_scope', function (Blueprint $table) {
            $table->id()->comment('主键');
            $table->unsignedBigInteger('company_id')->comment('企业ID');
            $table->unsignedBigInteger('publish_id')->comment('发布主表ID，对应 form_publish.id');
            $table->unsignedBigInteger('system_app_id')->comment('业务系统ID（冗余，便于按系统查询）');
            $table->unsignedBigInteger('column_id')->comment('栏目ID（冗余）');
            $table->string('data_scope', 16)->comment('数据权限：add_only=仅添加；manage_own=添加并管理本人；manage_dept=添加并管理本部门；manage_all=添加并管理全部');
            $table->string('member_scope', 8)->comment('成员范围：all=图一该系统配置的全部成员；custom=自定义指定成员');
            $table->integer('sort_order')->default(0)->comment('展示排序（权限1/2/3…）');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->unique(['publish_id', 'data_scope'], 'uk_form_publish_scope');
            $table->index(['company_id', 'system_app_id'], 'idx_form_publish_scope_app');
            $table->index(['publish_id'], 'idx_form_publish_scope_publish');

            $table->comment('表单发布数据权限块（每种 data_scope 在同一发布下仅一条）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('form_publish_scope');
    }
};
