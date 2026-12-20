<?php

use Database\Support\CompaniesTableSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 公司级微信公众号配置（AppID / AppSecret / Token），供 OAuth 与服务器验签等场景。
     *
     * 若已由 {@see 2025_03_27_000001_create_companies_table} 一次性建表包含本字段，则跳过。
     */
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'wechat_appid')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) {
            $after = Schema::hasColumn('companies', 'provisioned_at')
                ? 'provisioned_at'
                : (Schema::hasColumn('companies', 'registered_at') ? 'registered_at' : null);

            CompaniesTableSchema::addWechatConfigColumns($table, $after);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('companies', 'wechat_appid')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn([
                'wechat_appid',
                'wechat_appsecret',
                'wechat_token',
            ]);
        });
    }
};
