<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/**
 * 同一个来源拿很多账号各试一两次（overlay 新增文件，XG）。按账号的失败锁看不见这种：每个账号都没错几次。
 *
 * 数的是「不同账号的个数」，不是次数，同一个人反复登录只算一个：
 *   initial  用初始密码试过的账号（初始密码是约定好的，人人都知道，撞的就是这个；不管试没试中都算）
 *   failed   密码输错过的账号
 *   all      登录过的账号，不分对错
 * 每一类按 IP、按网段（IPv4 /24、IPv6 /64）各数一遍，窗口和上限在 config/jdy2_guard.php 的 spray_limits。
 *
 * 超了以后只挡「这个来源没见过的账号」的密码登录，并提示改用短信验证码登录（仓库里没有图形验证码，短信登录就是现成的验证）。
 * 下面两种人不受影响，公司里多人共用一个出口 IP 靠这个不被误伤：
 *   - 窗口内已经数过的账号（接着输、重新登录）；
 *   - 30 天内在这个网段用自己的密码（不是初始密码）登录成功过的账号。
 * 全平台合计另设一条告警线，只记日志（安全日志里可见），不拦人。
 * 缓存键里只有账号的哈希。缓存坏了就不限，不能让所有人登不上。
 */
final class LoginSpray
{
    private const PREFIX = 'jdy2:spray:';

    private const TRUST_SECONDS = 2592000;

    /** @return int|null 要拦时返回多少秒后再试 */
    public static function check(string $ip, string $account, string $password): ?int
    {
        $net = self::net($ip);
        try {
            if (Cache::has(self::trustKey($net, $account)) && ! self::isInitial($password)) {
                return null;
            }
            foreach (self::kindsBefore($password) as $kind) {
                foreach (self::limits($kind) as $i => [$window, $ipMax, $netMax]) {
                    foreach ([["ip:$ip", $ipMax], ["net:$net", $netMax]] as [$scope, $max]) {
                        $key = self::PREFIX."$kind:$i:$scope";
                        if ($max > 0 && RateLimiter::attempts($key) >= $max && ! Cache::has("$key:$account")) {
                            Log::warning('jdy2_guard.login_spray_blocked', ['kind' => $kind, 'ip' => $ip, 'scope' => $scope, 'accounts' => RateLimiter::attempts($key), 'window' => $window]);

                            return max(1, RateLimiter::availableIn($key));
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.login_spray_unavailable', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /** @param bool|null $ok 登录成没成；null = 没验到密码（参数不全、服务出错） */
    public static function record(string $ip, string $account, string $password, ?bool $ok): void
    {
        if ($ok === null) {
            return;
        }
        $net = self::net($ip);
        $initial = self::isInitial($password);
        try {
            if ($ok && ! $initial) {
                Cache::put(self::trustKey($net, $account), 1, self::TRUST_SECONDS);
            }
            $kinds = array_keys(array_filter(['all' => true, 'initial' => $initial, 'failed' => ! $ok]));
            foreach ($kinds as $kind) {
                foreach (self::limits($kind) as $i => [$window]) {
                    foreach (["ip:$ip", "net:$net"] as $scope) {
                        self::hit(self::PREFIX."$kind:$i:$scope", $account, $window);
                    }
                }
                self::alert($kind, $account);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2_guard.login_spray_unavailable', ['error' => $e->getMessage()]);
        }
    }

    private static function alert(string $kind, string $account): void
    {
        $line = (int) (((array) config('jdy2_guard.spray_alert_per_hour', []))[$kind] ?? 0);
        if ($line <= 0) {
            return;
        }
        $n = self::hit(self::PREFIX."$kind:global", $account, 3600);
        if ($n >= $line && Cache::add(self::PREFIX."$kind:alerted", 1, 3600)) {
            Log::critical('jdy2_guard.login_spray_alert', ['kind' => $kind, 'accounts' => $n, 'window' => 3600, 'hint' => '一小时内有很多不同账号在试登录，可能有人在批量撞库；到安全日志看来源 IP']);
        }
    }

    /** 同一个账号在窗口里只算一次 */
    private static function hit(string $key, string $account, int $window): int
    {
        return Cache::add("$key:$account", 1, $window) ? RateLimiter::hit($key, $window) : RateLimiter::attempts($key);
    }

    /** 还没验密码，不知道会不会输错：输错类的额度用完了，没见过的账号一律先拦 @return list<string> */
    private static function kindsBefore(string $password): array
    {
        return self::isInitial($password) ? ['initial', 'failed', 'all'] : ['failed', 'all'];
    }

    /** @return list<array{0: int, 1: int, 2: int}> */
    private static function limits(string $kind): array
    {
        return array_values((array) (((array) config('jdy2_guard.spray_limits', []))[$kind] ?? []));
    }

    private static function isInitial(string $password): bool
    {
        $initial = (string) config('jdy2_guard.initial_password', '123456');

        return $initial !== '' && hash_equals($initial, $password);
    }

    private static function trustKey(string $net, string $account): string
    {
        return self::PREFIX."trust:$net:$account";
    }

    private static function net(string $ip): string
    {
        return IpUtils::anonymize($ip);
    }
}
