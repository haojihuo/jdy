<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：委托请求审计的本地 spool。
 *
 * 为什么不直接同步写 partner-service：委托 token 的每个请求（含读）都要记，同步写会把 partner-service 的可用性
 * 绑到全部委托操作上；P5 §7 定的是「本地追加 JSON 行 + 每分钟批量投递，partner 不在线时积压不丢」。
 * （数据维护的前后镜像不走这里，那是同步写、fail-closed，见 Jdy2DelegationGuard。）
 *
 * 文件：<dir>/audit-YYYYMMDDHHmm.jsonl，每分钟一个；flush 只处理「已经过去的那些分钟」的文件，避免和正在追加的进程抢。
 * 另有 retry-*.jsonl：写后镜像补登失败时放进去，flush 时重试 PUT data-changes/{id}。
 *
 * W2（F §5 第 16 条）：审计写不进去时，委托请求不再照常放行。Jdy2DelegationGuard 在转发委托请求之前先调 writable()
 * 探一次（目录可建可写、当前分钟的文件能以追加方式打开、剩余空间不低于 spool_min_free_mb），不行就回 503
 * DELEGATION_AUDIT_UNAVAILABLE —— 留不下痕迹就不让伙伴动客户的东西。普通（非委托）请求不经过这里，不受影响。
 * 探针通过后、请求执行完再追加那一行仍可能失败（极小的窗口：恰好这一瞬间磁盘写满），这时只能大声记错误日志。
 */
final class Jdy2DelegationAuditSpool
{
    public static function dir(): string
    {
        $dir = (string) config('jdy2_delegation.spool_dir', '');

        return $dir !== '' ? rtrim($dir, '/') : storage_path('app/jdy2-delegation-audit');
    }

    /** @param array<string, mixed> $entry  写成功返回 true */
    public static function append(array $entry): bool
    {
        return self::write('audit-'.date('YmdHi').'.jsonl', $entry);
    }

    /**
     * 委托请求转发前的探针：现在能不能写审计。只做打开 / 统计，不写内容（不产生空行）。
     */
    public static function writable(): bool
    {
        try {
            $dir = self::dir();
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                Log::error('jdy2.delegation.spool_unwritable', ['reason' => 'mkdir', 'dir' => $dir]);

                return false;
            }
            $fh = @fopen($dir.'/audit-'.date('YmdHi').'.jsonl', 'ab');
            if ($fh === false) {
                Log::error('jdy2.delegation.spool_unwritable', ['reason' => 'open', 'dir' => $dir]);

                return false;
            }
            fclose($fh);
            $minMb = (int) config('jdy2_delegation.spool_min_free_mb', 20);
            if ($minMb > 0) {
                $free = @disk_free_space($dir);
                if ($free !== false && $free < $minMb * 1024 * 1024) {
                    Log::error('jdy2.delegation.spool_unwritable', ['reason' => 'disk_low', 'free_bytes' => (int) $free]);

                    return false;
                }
            }

            return true;
        } catch (Throwable $e) {
            Log::error('jdy2.delegation.spool_unwritable', ['reason' => 'exception', 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** @param array<string, mixed> $body */
    public static function retryChange(int $changeId, array $body): void
    {
        self::write('retry-'.date('YmdHi').'.jsonl', ['change_id' => $changeId, 'body' => $body]);
    }

    private static function write(string $file, array $entry): bool
    {
        try {
            $dir = self::dir();
            if (! is_dir($dir)) {
                @mkdir($dir, 0750, true);
            }
            $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($line === false) {
                return false;
            }
            if (@file_put_contents($dir.'/'.$file, $line."\n", FILE_APPEND | LOCK_EX) === false) {
                Log::error('jdy2.delegation.spool_write_failed', ['file' => $file]);

                return false;
            }

            return true;
        } catch (Throwable $e) {
            // 要大声记（运维据此发现磁盘满 / 权限错）；委托请求在转发前已用 writable() 探过，见类注释
            Log::error('jdy2.delegation.spool_write_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * 可以投递的文件（不含当前这一分钟的）。
     *
     * @return list<string>
     */
    public static function readyFiles(string $prefix, bool $includeCurrent = false): array
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            return [];
        }
        $current = $prefix.'-'.date('YmdHi').'.jsonl';
        $files = glob($dir.'/'.$prefix.'-*.jsonl') ?: [];
        sort($files);
        $out = [];
        foreach ($files as $f) {
            if (! $includeCurrent && basename($f) === $current) {
                continue;
            }
            $out[] = $f;
        }

        return $out;
    }
}
