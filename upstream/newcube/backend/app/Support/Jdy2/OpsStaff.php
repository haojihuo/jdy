<?php

namespace App\Support\Jdy2;

use Throwable;

/**
 * 网关内的「是不是同一员工」（overlay 新增文件，平台后台 Y1；语义同 packages/jdy-ops-client 的 SameStaff，网关不走 composer 引包）。
 * 读 ops-service 写的映射文件 {"v":1,"users":{"<user_id>":<staff_id>}}（config jdy2_ops.staff_map），同一进程内按 mtime 缓存。
 * 映射取不到 → 按 user_id 比（= 原判断）。0 与任何人都不算同一人。永不抛异常。
 */
final class OpsStaff
{
    /** @var array{path: string, mtime: int, users: array<int, int>}|null */
    private static ?array $cache = null;

    public static function staffOf(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $sid = self::map()[$userId] ?? null;

        return is_int($sid) && $sid > 0 ? $sid : null;
    }

    public static function sameStaff(int $userA, int $userB): bool
    {
        if ($userA <= 0 || $userB <= 0) {
            return false;
        }
        if ($userA === $userB) {
            return true;
        }
        $a = self::staffOf($userA);

        return $a !== null && $a === self::staffOf($userB);
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /** @return array<int, int> */
    private static function map(): array
    {
        try {
            $path = (string) config('jdy2_ops.staff_map', '/opt/jdy2/run/ops/staff-map.json');
            clearstatcache(true, $path);
            $mtime = $path === '' ? false : @filemtime($path);
            if ($mtime === false) {
                return [];
            }
            if (self::$cache !== null && self::$cache['path'] === $path && self::$cache['mtime'] === $mtime) {
                return self::$cache['users'];
            }
            $j = json_decode((string) @file_get_contents($path, false, null, 0, 4 * 1024 * 1024), true);
            $users = [];
            if (is_array($j) && ($j['v'] ?? null) === 1 && is_array($j['users'] ?? null)) {
                foreach ($j['users'] as $u => $s) {
                    if ((is_int($u) || ctype_digit((string) $u)) && is_int($s) && (int) $u > 0 && $s > 0) {
                        $users[(int) $u] = $s;
                    }
                }
            }
            self::$cache = ['path' => $path, 'mtime' => $mtime, 'users' => $users];

            return $users;
        } catch (Throwable) {
            return [];
        }
    }
}
