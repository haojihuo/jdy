<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 平台主库 newcube：管理员权限配置页签域。
 *
 * 一期仅 seed 两行（cloud / basic），无「新增页签」接口。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_perm_domain', function (Blueprint $table) {
            $table->id();
            $table->string('domain_key', 32)->comment('稳定编码：cloud / basic');
            $table->string('name', 64)->comment('显示名：云平台系统 / 基础设置');
            $table->string('icon', 64)->nullable()->comment('图标标识');
            $table->integer('sort_order')->default(0)->comment('页签排序');
            $table->unsignedTinyInteger('status')->default(1)->comment('1=启用 0=停用');
            $table->timestamps();

            $table->unique('domain_key', 'uk_platform_perm_domain_key');
            $table->index(['status', 'sort_order'], 'idx_platform_perm_domain_status_sort');

            $table->comment('平台权限域（管理员权限配置页签）');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_perm_domain');
    }
};
