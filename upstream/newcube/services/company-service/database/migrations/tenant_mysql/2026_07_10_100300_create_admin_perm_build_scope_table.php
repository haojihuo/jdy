<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：表单设计器搭建范围（不控制菜单显隐）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_perm_build_scope', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('group_id')->comment('admin_perm_group.id');
            $table->string('scope_mode', 16)->default('all')->comment('all / custom');
            $table->unsignedBigInteger('system_app_id')->nullable()->comment('custom 时系统');
            $table->unsignedBigInteger('column_id')->nullable()->comment('custom 时栏目');
            $table->timestamps();

            $table->index(['group_id'], 'idx_admin_perm_build_scope_group');
            $table->index(['company_id', 'group_id'], 'idx_admin_perm_build_scope_company');
            $table->comment('管理员权限-表单设计器范围');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_perm_build_scope');
    }
};
