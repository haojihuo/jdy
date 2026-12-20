<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 委托第二批 W2（overlay 新增文件）：「这家企业有生效委托」标记的持久化存储（F §5 第 14 条）。
 *
 * 为什么要持久化：设计锁在 partner-service 不可用、又没有锁清单副本时，靠这个标记决定对这家企业 fail-closed。
 * 第一批只把标记放在网关缓存里（CACHE_STORE=file，`cache:clear`、部署清缓存都会清掉），缓存一空、partner 又恰好不可用，
 * 普通员工的设计写就会被放行。现在标记落盘在 storage/app 下（cache:clear 不碰），来源有两个：
 *   1. partner-service 主动推送（POST /api/v1/internal/jdy2/delegation/notify，见 Jdy2DelegationNotifyController）：
 *      委托进入干活 / 锁定状态时推 active，结束时推 inactive —— 这是权威来源；
 *   2. 网关自己观察到的（拿到过非空锁清单，或放行过一个生产委托请求）：记一条 24 小时的 observed，作为推送丢失时的兜底。
 *
 * 为什么不用库 / redis：服务器上没有 redis；网关库要加迁移就得改部署脚本的 migrate 顺序，且库不可用时这里也会跟着失效。
 * 单机单网关，一个企业一个 JSON 小文件、flock 读改写足够；多实例部署时把 JDY2_DELEGATION_ACTIVE_DIR 指到共享盘即可。
 *
 * 文件：<dir>/c<company_id>.json = {"delegations": {"<delegation_id>|observed": <到期 unix 秒>}}
 *
 * XB2（RB2 P2-7）：读写分开加锁 + 原子写——
 *   锁文件 <dir>/c<company_id>.lock：写方 LOCK_EX（读改写整段串行），读方 LOCK_SH（不会读到写了一半的内容）；
 *   写方先写同目录临时文件再 rename 覆盖数据文件（同一文件系统原子替换），读方任何时刻看到的都是完整的旧文件或新文件。
 *   原来是在数据文件上 ftruncate + fwrite，读方不加锁，正好碰上截断时读到空文件 → 当成「没有生效委托」（设计锁 fail-open）。
 */
final class Jdy2DelegationActiveStore
{
    /** 推送没给到期时间时，active 记多久（partner 每次状态变化 / 定时同步都会续期） */
    private const DEFAULT_ACTIVE_SECONDS = 30 * 86400;

    /** 单条 active 最长记多久，防止推送方给一个离谱的到期时间 */
    private const MAX_ACTIVE_SECONDS = 180 * 86400;

    public static function dir(): string
    {
        $dir = (string) config('jdy2_delegation.active_store_dir', '');

        return $dir !== '' ? rtrim($dir, '/') : storage_path('app/jdy2-delegation-active');
    }

    /** partner 推送：某委托对这家企业生效 */
    public static function activate(int $companyId, int $delegationId, ?int $untilTs = null): bool
    {
        if ($companyId <= 0 || $delegationId <= 0) {
            return false;
        }
        $now = time();
        $until = $untilTs !== null && $untilTs > $now ? min($untilTs, $now + self::MAX_ACTIVE_SECONDS) : $now + self::DEFAULT_ACTIVE_SECONDS;

        return self::mutate($companyId, static function (array $d) use ($delegationId, $until): array {
            $d[(string) $delegationId] = $until;

            return $d;
        });
    }

    /** partner 推送：某委托对这家企业不再生效（结束 / 终止 / 发布完解锁）。observed 不动，按自己的 24 小时到期 */
    public static function deactivate(int $companyId, int $delegationId): bool
    {
        if ($companyId <= 0 || $delegationId <= 0) {
            return false;
        }

        return self::mutate($companyId, static function (array $d) use ($delegationId): array {
            unset($d[(string) $delegationId]);

            return $d;
        });
    }

    /** 网关自己观察到的生效委托（兜底，默认 24 小时） */
    public static function observe(int $companyId, int $seconds): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        $until = time() + max(60, $seconds);

        return self::mutate($companyId, static function (array $d) use ($until): array {
            $d['observed'] = max((int) ($d['observed'] ?? 0), $until);

            return $d;
        });
    }

    /** 有没有任何没到期的标记（读不到文件 = 没有） */
    public static function has(int $companyId): bool
    {
        if ($companyId <= 0) {
            return false;
        }
        $now = time();
        foreach (self::read($companyId) as $until) {
            if ((int) $until > $now) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> 没到期的条目（排障 / 测试用） */
    public static function entries(int $companyId): array
    {
        $now = time();

        return array_filter(self::read($companyId), static fn ($until) => (int) $until > $now);
    }

    /** @return array<string, int> */
    private static function read(int $companyId): array
    {
        $file = self::file($companyId);
        $lock = null;
        try {
            if (! is_file($file)) {
                return [];
            }
            // 共享锁：等写方整段写完。锁文件打不开（目录只读等）时照样读——数据文件是 rename 原子替换的，读不到半截
            $lock = @fopen(self::lockFile($companyId), 'c');
            if ($lock !== false) {
                flock($lock, LOCK_SH);
            }

            return self::decode((string) @file_get_contents($file));
        } catch (Throwable) {
            return [];
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** @return array<string, int> */
    private static function decode(string $raw): array
    {
        $json = $raw !== '' ? json_decode($raw, true) : null;

        return is_array($json['delegations'] ?? null) ? array_map('intval', $json['delegations']) : [];
    }

    /** @param callable(array<string, int>): array<string, int> $fn */
    private static function mutate(int $companyId, callable $fn): bool
    {
        $dir = self::dir();
        $fh = null;
        try {
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                Log::error('jdy2.delegation.active_store_unwritable', ['dir' => $dir]);

                return false;
            }
            $fh = @fopen(self::lockFile($companyId), 'c');
            if ($fh === false || ! flock($fh, LOCK_EX)) {
                Log::error('jdy2.delegation.active_store_unwritable', ['company_id' => $companyId]);

                return false;
            }
            $file = self::file($companyId);
            $d = $fn(is_file($file) ? self::decode((string) @file_get_contents($file)) : []);
            $now = time();
            $d = array_filter($d, static fn ($until) => (int) $until > $now);
            $out = (string) json_encode(['delegations' => (object) $d, 'updated_at' => $now], JSON_UNESCAPED_SLASHES);
            $tmp = $file.'.tmp.'.getmypid().'.'.bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $out) !== strlen($out) || ! @rename($tmp, $file)) {
                @unlink($tmp);
                Log::error('jdy2.delegation.active_store_unwritable', ['company_id' => $companyId, 'error' => 'write/rename failed']);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            Log::error('jdy2.delegation.active_store_unwritable', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return false;
        } finally {
            if (is_resource($fh)) {
                flock($fh, LOCK_UN);
                fclose($fh);
            }
        }
    }

    private static function file(int $companyId): string
    {
        return self::dir().'/c'.$companyId.'.json';
    }

    private static function lockFile(int $companyId): string
    {
        return self::dir().'/c'.$companyId.'.lock';
    }
}
