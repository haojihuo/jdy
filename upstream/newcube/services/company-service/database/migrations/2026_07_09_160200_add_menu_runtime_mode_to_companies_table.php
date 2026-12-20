<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 企业菜单运行时模式：共享读平台模板 / 独立部署物化后读租户 auth_menu。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('menu_runtime_mode', 32)
                ->default('shared_ref')
                ->after('provisioned_at')
                ->comment('shared_ref=读平台模板；local_materialized=读租户 auth_menu');
            $table->timestamp('menu_materialized_at')
                ->nullable()
                ->after('menu_runtime_mode')
                ->comment('独立部署物化完成时间');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['menu_runtime_mode', 'menu_materialized_at']);
        });
    }
};
