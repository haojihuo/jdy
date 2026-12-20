<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 回滚误放在 newcube_users 的平台菜单表。
 *
 * 平台主库为 newcube，表由 backend 服务迁移创建：
 * - platform_perm_domain
 * - platform_menu_template
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('platform_menu_template');
        Schema::dropIfExists('platform_perm_domain');
    }

    public function down(): void
    {
        // 不在 users-service 重建；请在 backend 执行 migrate + menu:seed-platform
    }
};
