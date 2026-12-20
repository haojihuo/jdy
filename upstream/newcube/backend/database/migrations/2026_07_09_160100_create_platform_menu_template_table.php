<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台主库 newcube：云平台菜单结构全量模板。
 *
 * seed 与 GET /api/v1/users/menu（MenuTreeService）routeKey 一一对应。
 * 共享部署运行时读本表；租户仅存启用/授权（阶段 1+）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_menu_template', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->nullable()->comment('父节点 id；NULL=顶级');
            $table->string('route_key', 128)->comment('与前端 routeKey 一致');
            $table->string('title', 64)->comment('默认中文标题');
            $table->string('i18n_key', 128)->nullable()->comment('i18n key');
            $table->string('icon', 64)->nullable()->comment('图标（mdi:xxx）');
            $table->integer('sort_order')->default(0)->comment('同级排序');
            $table->string('menu_type', 16)->default('sidebar')->comment('sidebar / header / cube_parent');
            $table->string('perm_key', 64)->nullable()->comment('管理员权限勾选键；NULL=不进勾选');
            $table->string('domain', 32)->nullable()->comment('权限域 cloud/basic；有 perm_key 时填写');
            $table->string('visibility_rule', 32)->default('by_admin_perm')
                ->comment('all_login / super_admin_only / by_admin_perm / by_sys_access');
            $table->string('ui_placement', 32)->default('sidebar')->comment('sidebar / header_dropdown');
            $table->unsignedTinyInteger('assignable_to_employee')->default(0)->comment('1=可授给员工');
            $table->string('audience', 32)->default('all')->comment('all / platform_operator');
            $table->unsignedTinyInteger('status')->default(1)->comment('1=启用 0=停用');
            $table->timestamps();

            $table->unique('route_key', 'uk_platform_menu_template_route_key');
            $table->index(['parent_id', 'sort_order'], 'idx_platform_menu_template_parent_sort');
            $table->index(['domain', 'perm_key'], 'idx_platform_menu_template_domain_perm');
            $table->index('status', 'idx_platform_menu_template_status');

            $table->comment('平台菜单模板（与 /users/menu 全量对应）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_menu_template');
    }
};
