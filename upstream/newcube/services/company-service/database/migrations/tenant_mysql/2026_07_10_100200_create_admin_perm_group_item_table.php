<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：分组勾选的权限项（perm_key + access_level）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_perm_group_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->unsignedBigInteger('group_id')->comment('admin_perm_group.id');
            $table->string('perm_key', 64)->comment('对齐 platform_menu_template.perm_key');
            $table->string('access_level', 16)->default('none')->comment('none / view / edit');
            $table->timestamps();

            $table->unique(['group_id', 'perm_key'], 'uk_admin_perm_group_item');
            $table->index(['company_id', 'perm_key'], 'idx_admin_perm_group_item_perm');
            $table->comment('管理员权限分组权限项');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_perm_group_item');
    }
};
