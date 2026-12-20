<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P0：平台账号层扩展字段。
     *
     * - status          : 1=正常 2=全平台冻结 3=待激活
     * - wechat_*        : 平台级微信绑定（扫码登录、绑微信双写预留）
     * - last_login_at   : 最近一次成功登录时间
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('status')
                ->default(1)
                ->after('password')
                ->comment('账号状态：1=正常 2=全平台冻结 3=待激活');
            $table->string('wechat_unionid', 64)
                ->nullable()
                ->after('status')
                ->comment('微信 UnionID（平台级唯一标识，用于扫码登录）');
            $table->string('wechat_openid', 128)
                ->nullable()
                ->after('wechat_unionid')
                ->comment('微信 OpenID（应用级标识）');
            $table->timestamp('wechat_bound_at')
                ->nullable()
                ->after('wechat_openid')
                ->comment('微信绑定完成时间');
            $table->timestamp('last_login_at')
                ->nullable()
                ->after('wechat_bound_at')
                ->comment('最近一次成功登录时间');

            $table->unique('wechat_unionid');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['wechat_unionid']);
            $table->dropIndex(['status']);
            $table->dropColumn([
                'status',
                'wechat_unionid',
                'wechat_openid',
                'wechat_bound_at',
                'last_login_at',
            ]);
        });
    }
};
