<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库：企业启用的平台菜单（按 route_key 对齐 platform_menu_template）。
 *
 * 只存启用差异；菜单结构在平台主库 newcube.platform_menu_template。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_menu_enable', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->comment('企业 ID');
            $table->string('route_key', 128)->comment('对齐 platform_menu_template.route_key');
            $table->unsignedTinyInteger('is_enabled')->default(1)->comment('1=启用 0=停用');
            $table->unsignedBigInteger('updated_by')->nullable()->comment('最后操作人 platform user_id');
            $table->timestamp('updated_at')->nullable();

            $table->unique(['company_id', 'route_key'], 'uk_company_menu_enable_route');
            $table->index(['company_id', 'is_enabled'], 'idx_company_menu_enable_enabled');

            $table->comment('企业菜单启用表');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_menu_enable');
    }
};
