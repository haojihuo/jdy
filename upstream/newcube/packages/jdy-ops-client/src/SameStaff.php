<?php

namespace Jdy2\OpsClient;

use Throwable;

/**
 * 「不能自审」按员工判断（契约 product/24 F2；用法见 product/admin-handoff/Y1-权限点.md §6）。
 *
 *   SameStaff::same(int $userA, int $userB): bool
 *     user_id 相同 → true；否则两人在员工映射里属于同一个 staff_id → true；映射取不到 → 按 user_id 比（= 原判断，兼容）。
 *     0 / 负数与任何人都不算同一人。
 *   SameStaff::staffOf(int $userId): ?int
 *   SameStaff::sameStaffIds(?int $a, ?int $b): bool   已拿到网关 X-Ops-Staff-Id 时直接比
 *
 * 映射：ops-service 写的 JSON 文件 {"v":1,"users":{"<user_id>":<staff_id>}}（只有 id），路径按顺序取
 *   useMapFile() 设的 → 环境变量 JDY2_OPS_STAFF_MAP → /opt/jdy2/run/ops/staff-map.json。
 * 同一进程里按文件 mtime 缓存（最多 10 秒复查一次）。不依赖 Laravel、不发网络请求、永不抛异常。
 */
final class SameStaff
{
    public const DEFAULT_PATH = '/opt/jdy2/run/ops/staff-map.json';

    /** @var array<int, int>|null 测试注入 */
    private static ?array $injected = null;

    private static ?string $path = null;

    /** @var array{path: string, mtime: int, checked: int, users: array<int, int>}|null */
    private static ?array $cache = null;

    public static function same(int $userA, int $userB): bool
    {
        if ($userA <= 0 || $userB <= 0) {
            return false;
        }
        if ($userA === $userB) {
            return true;
        }
        $a = self::staffOf($userA);
        $b = self::staffOf($userB);

        return $a !== null && $a === $b;
    }

    public static function sameStaffIds(?int $a, ?int $b): bool
    {
        return $a !== null && $b !== null && $a > 0 && $a === $b;
    }

    public static function staffOf(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $map = self::map();
        $sid = $map[$userId] ?? null;

        return is_int($sid) && $sid > 0 ? $sid : null;
    }

    /** 测试用：直接给映射（user_id => staff_id）；null = 恢复读文件 @param array<int|string, int>|null $map */
    public static function useMap(?array $map): void
    {
        self::$injected = $map === null ? null : self::normalize($map);
        self::$cache = null;
    }

    /** 改映射文件路径（null = 恢复缺省） */
    public static function useMapFile(?string $path): void
    {
        self::$path = $path;
        self::$injected = null;
        self::$cache = null;
    }

    /** @return array<int, int> */
    private static function map(): array
    {
        if (self::$injected !== null) {
            return self::$injected;
        }
        try {
            $path = self::$path ?? ((string) (getenv('JDY2_OPS_STAFF_MAP') ?: '') ?: self::DEFAULT_PATH);
            $now = time();
            if (self::$cache !== null && self::$cache['path'] === $path && $now - self::$cache['checked'] < 10) {
                return self::$cache['users'];
            }
            clearstatcache(true, $path);
            $mtime = @filemtime($path);
            if ($mtime === false) {
                self::$cache = ['path' => $path, 'mtime' => 0, 'checked' => $now, 'users' => []];

                return [];
            }
            if (self::$cache !== null && self::$cache['path'] === $path && self::$cache['mtime'] === $mtime) {
                self::$cache['checked'] = $now;

                return self::$cache['users'];
            }
            $raw = @file_get_contents($path, false, null, 0, 4 * 1024 * 1024);
            $j = is_string($raw) ? json_decode($raw, true) : null;
            $users = is_array($j) && ($j['v'] ?? null) === 1 && is_array($j['users'] ?? null) ? self::normalize($j['users']) : [];
            self::$cache = ['path' => $path, 'mtime' => $mtime, 'checked' => $now, 'users' => $users];

            return $users;
        } catch (Throwable) {
            return [];
        }
    }

    /** @param array<int|string, mixed> $m @return array<int, int> */
    private static function normalize(array $m): array
    {
        $out = [];
        foreach ($m as $u => $s) {
            if ((is_int($u) || (is_string($u) && ctype_digit($u))) && is_int($s) && (int) $u > 0 && $s > 0) {
                $out[(int) $u] = $s;
            }
        }

        return $out;
    }
}
