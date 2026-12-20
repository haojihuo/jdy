<?php

namespace App\Billing\Support;

/**
 * 单号：前缀 + 北京时间到秒 + 8 位随机数。所有单号列都有唯一索引，撞了数据库会拒绝，不会重复入账。
 */
final class Ids
{
    public static function make(string $prefix): string
    {
        return $prefix.now()->format('YmdHis').str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
    }
}
