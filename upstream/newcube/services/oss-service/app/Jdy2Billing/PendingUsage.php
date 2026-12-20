<?php

namespace App\Jdy2Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：billing 不可用时放行的用量，先记在本地文件里，能连上时补交（契约 D11「放行并记待补账」）。
 *
 * 为什么是文件而不是表：这几个上游服务的库结构由上游迁移管，往里加表要多一处迁移；量很小（只有 billing 停机期间的那几笔），
 * 一行一笔 JSON 足够。每笔都带幂等键，补交重复了 billing 也只记一次。
 * 补交时机：每次 commit 成功后顺手补一批（最多每分钟一次），另有命令 `php artisan jdy2:billing-flush` 可以手动 / 定时跑。
 */
final class PendingUsage
{
    /** 超过这么多天还没补上的直接丢弃（写日志），免得文件无限长 */
    private const MAX_AGE_DAYS = 30;

    public static function path(): string
    {
        return storage_path('app/jdy2-billing-pending.jsonl');
    }

    /**
     * @param  array<string, mixed>  $payload  /commit 的请求体
     */
    public static function push(int $companyId, int $userId, array $payload): void
    {
        $line = json_encode([
            'at' => time(),
            'company_id' => $companyId,
            'user_id' => $userId,
            'payload' => $payload,
        ], JSON_UNESCAPED_UNICODE);
        if ($line === false) {
            return;
        }
        try {
            $dir = dirname(self::path());
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            if (@file_put_contents(self::path(), $line."\n", FILE_APPEND | LOCK_EX) === false) {
                Log::warning('jdy2_billing.pending_write_failed', ['company_id' => $companyId, 'payload' => $payload]);
            }
        } catch (Throwable $e) {
            // 写不进文件也不能影响业务：至少留一条日志，对账时能从日志里捞回来
            Log::warning('jdy2_billing.pending_write_failed', ['company_id' => $companyId, 'payload' => $payload, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 非 2xx、又不是 §5.1 拒绝的回包里，哪些值得留着重试：口令 / 路由 / 限流这类配置或暂时性问题。
     * 400、409、422 这类请求本身的问题重试也不会成功，调用方丢掉并记日志。
     */
    public static function retryable(int $status): bool
    {
        return in_array($status, [401, 403, 404, 408, 425, 429], true);
    }

    /** 最多每分钟补交一次（同一服务的多个进程之间靠缓存去重） */
    public static function flushSometimes(): void
    {
        $file = self::path();
        if (! is_file($file) || (int) @filesize($file) === 0) {
            return;
        }
        try {
            if (! Cache::add('jdy2_billing:flush', true, 60)) {
                return;
            }
        } catch (Throwable) {
            return;
        }
        self::flush(50);
    }

    /**
     * 补交最多 $max 笔。billing 又不可用就停下，剩下的留着。
     *
     * @return array{sent: int, dropped: int, left: int}
     */
    public static function flush(int $max = 200): array
    {
        $file = self::path();
        $result = ['sent' => 0, 'dropped' => 0, 'left' => 0];
        if (! is_file($file)) {
            return $result;
        }
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return $result;
        }
        try {
            if (! flock($fh, LOCK_EX | LOCK_NB)) {
                return $result; // 别的进程正在补
            }
            $raw = stream_get_contents($fh);
            $lines = array_values(array_filter(explode("\n", (string) $raw), static fn ($l) => trim($l) !== ''));
            $keep = [];
            $stopped = false;
            foreach ($lines as $i => $line) {
                if ($stopped || $i >= $max) {
                    $keep[] = $line;

                    continue;
                }
                $row = json_decode($line, true);
                if (! is_array($row) || ! is_array($row['payload'] ?? null)) {
                    $result['dropped']++;

                    continue;
                }
                if ((int) ($row['at'] ?? 0) < time() - self::MAX_AGE_DAYS * 86400) {
                    Log::warning('jdy2_billing.pending_expired', $row);
                    $result['dropped']++;

                    continue;
                }
                $res = BillingClient::post('/commit', (int) $row['company_id'], (int) ($row['user_id'] ?? 0), $row['payload']);
                if ($res === null) {
                    $stopped = true;
                    $keep[] = $line;

                    continue;
                }
                if ($res['status'] >= 200 && $res['status'] < 300) {
                    $result['sent']++;
                } elseif (! BillingClient::isDenial($res['status'], $res['body']) && self::retryable($res['status'])) {
                    // 口令 / 路由 / 限流问题：留着，这一轮先停，别把剩下的也打一遍
                    Log::warning('jdy2_billing.pending_deferred', ['company_id' => $row['company_id'] ?? null, 'status' => $res['status']]);
                    $stopped = true;
                    $keep[] = $line;
                } else {
                    // billing 明确不收（超额且不能续用、参数不对）：事已经做了，只能留日志给对账
                    Log::error('jdy2_billing.pending_refused', $row + ['status' => $res['status'], 'body' => $res['body']]);
                    $result['dropped']++;
                }
            }
            ftruncate($fh, 0);
            rewind($fh);
            if ($keep !== []) {
                fwrite($fh, implode("\n", $keep)."\n");
            }
            fflush($fh);
            $result['left'] = count($keep);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        return $result;
    }
}
