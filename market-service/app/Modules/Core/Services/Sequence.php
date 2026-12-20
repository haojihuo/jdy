<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 单号：前缀 + 北京日期 + 6 位日内序号（契约 §4.3：市场订单号 MO + 日期 + 序号）。
 * 行锁取号（mkt_sequences 一个名字一行），跨日自动归零；必须在事务里或单独调用都安全。
 */
final class Sequence
{
    public function next(string $prefix): string
    {
        $day = Clock::now()->format('Ymd');

        return DB::transaction(function () use ($prefix, $day) {
            // 先保证有这一行，并直接拿到它的写锁（已存在时什么都不改）。
            // 不能先锁着查、查不到再插：几个人同时第一次用某种单号会互相等，MySQL 判死锁报 500
            DB::table('mkt_sequences')->upsert([['name' => $prefix, 'day' => $day, 'value' => 0]], ['name'], ['name']);
            $row = DB::table('mkt_sequences')->where('name', $prefix)->lockForUpdate()->first();
            $value = $row->day === $day ? (int) $row->value + 1 : 1;
            DB::table('mkt_sequences')->where('name', $prefix)->update(['day' => $day, 'value' => $value]);

            return $prefix.$day.str_pad((string) $value, 6, '0', STR_PAD_LEFT);
        });
    }
}
