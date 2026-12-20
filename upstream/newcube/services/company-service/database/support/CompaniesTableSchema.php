<?php

namespace Database\Support;

use Illuminate\Database\Schema\Blueprint;

/**
 * companies 表结构定义（供 migrations 建表/补字段复用）。
 */
final class CompaniesTableSchema
{
    public static function addWechatConfigColumns(Blueprint $table, ?string $after = 'provisioned_at'): void
    {
        $appId = $table->string('wechat_appid', 64)
            ->nullable()
            ->comment('微信公众号 AppID');
        if ($after !== null) {
            self::placeAfter($table, $appId, $after);
        }

        $appSecret = $table->string('wechat_appsecret', 128)
            ->nullable()
            ->comment('微信公众号 AppSecret');
        self::placeAfter($table, $appSecret, 'wechat_appid');

        $token = $table->string('wechat_token', 128)
            ->nullable()
            ->comment('微信公众号服务器配置 Token');
        self::placeAfter($table, $token, 'wechat_appsecret');
    }

    /**
     * MySQL 的 CREATE TABLE 不接受列定义里的 AFTER；补字段时才需要。
     */
    private static function placeAfter(Blueprint $table, mixed $column, string $after): void
    {
        if (! $table->creating() && method_exists($column, 'after')) {
            $column->after($after);
        }
    }
}
