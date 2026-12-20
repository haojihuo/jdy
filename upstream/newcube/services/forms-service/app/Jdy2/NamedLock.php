<?php

namespace App\Jdy2;

use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件：MySQL 命名锁（GET_LOCK）的薄封装，给「先查后写」的地方串行用。
 *
 * 用本服务的默认库连接：命名锁是整个 MySQL 实例范围的，和数据在哪个库无关。
 * 拿不到锁、或者库连不上，都返回 false，由调用方决定是拒绝还是不加锁继续——这里不抛异常，
 * 免得一个加固措施反过来让原本能用的接口不能用。
 */
class NamedLock
{
    /** GET_LOCK 的名字最长 64 个字符，所以统一做成「前缀 + 摘要」 */
    public static function name(string $prefix, string ...$parts): string
    {
        return substr($prefix, 0, 20).':'.sha1(implode('|', $parts));
    }

    public static function acquire(string $name, int $waitSeconds = 5): bool
    {
        try {
            $row = DB::selectOne('SELECT GET_LOCK(?, ?) AS got', [$name, max(0, $waitSeconds)], false);

            return (int) ($row->got ?? 0) === 1;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function release(string $name): void
    {
        try {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
        } catch (\Throwable) {
            // 连接断了锁自然就放了
        }
    }
}
