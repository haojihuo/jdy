<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 服务商推广通知（attach-user / bind）的本地 spool（overlay 新增文件，PR2 包）。
 *
 * 为什么要有：注册、建企业成功之后才通知 partner-service；partner 不在线 / 口令配错时，通知不能丢，
 * 也绝不能让注册、建企业因此失败（方案 18 §2.2）。所以失败就追加一行 JSON 到本地文件，cron 每分钟重投。
 *
 * 文件：<dir>/pending-YYYYMMDDHHmm.jsonl（每分钟一个，0640）；每行 {op, body, attempts, first_at, last_error}。
 *   - flush 只处理「已经过去的那些分钟」的文件（--all 连当前分钟也处理），避免和正在追加的请求抢；
 *   - 一个文件处理完就删；没投出去的行追加到当前分钟的文件里，下一轮再来；
 *   - partner 连续不通时本轮后面的行不再逐条试（每条都要等超时），原样带到下一轮；
 *   - 超过 spool_max_age_days 的行丢弃并记 error（partner 侧每 10 分钟的对账会按「已挂用户的票据」补绑，
 *     丢的主要是 attach-user：那张票据就挂不上，这个用户的企业不会被归属——宁可漏绑，不误绑）。
 * 文件里有票据原文（attach-user 必须带），目录 0750、文件 0640，只给网关运行用户。
 * partner 侧两个接口都幂等（同一用户 / 同一企业重复调结果相同），所以「投出去了但没收到回包」重投也没问题。
 */
final class Jdy2ReferralSpool
{
    public static function dir(): string
    {
        $dir = (string) config('jdy2_referral.spool_dir', '');

        return $dir !== '' ? rtrim($dir, '/') : storage_path('app/jdy2-referral-spool');
    }

    /**
     * 通知一次；失败写 spool。永不抛异常。
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|false|null 同 Jdy2ReferralClient::notify
     */
    public static function deliver(string $op, array $body): array|false|null
    {
        try {
            $res = Jdy2ReferralClient::notify($op, $body);
        } catch (Throwable) {
            $res = false;
        }
        if ($res === false) {
            self::append(['op' => $op, 'body' => $body, 'attempts' => 1, 'first_at' => time(), 'last_error' => 'deliver_failed']);
        } elseif (is_array($res)) {
            Log::info('jdy2_referral.notified', [
                'op' => $op,
                'user_id' => $body['user_id'] ?? null,
                'company_id' => $body['company_id'] ?? null,
                'result' => $res['result'] ?? null,
                'reason' => $res['reason'] ?? null,
            ]);
        }

        return $res;
    }

    /** @param array<string, mixed> $entry */
    public static function append(array $entry): bool
    {
        try {
            $dir = self::dir();
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                Log::error('jdy2_referral.spool_unwritable', ['reason' => 'mkdir']);

                return false;
            }
            $file = $dir.'/pending-'.date('YmdHi').'.jsonl';
            $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($line === false) {
                return false;
            }
            $new = ! is_file($file);
            $old = umask(0027); // 新文件一建出来就是 0640，不留 0644 的窗口（文件含票据原文，RP R-14）
            try {
                $ok = @file_put_contents($file, $line."\n", FILE_APPEND | LOCK_EX);
            } finally {
                umask($old);
            }
            if ($ok === false) {
                Log::error('jdy2_referral.spool_write_failed', ['file' => basename($file)]);

                return false;
            }
            if ($new) {
                @chmod($file, 0640);
            }

            return true;
        } catch (Throwable $e) {
            Log::error('jdy2_referral.spool_write_failed', ['error' => (new \ReflectionClass($e))->getShortName()]);

            return false;
        }
    }

    /** @return list<string> 可以处理的文件（按时间顺序） */
    public static function readyFiles(bool $includeCurrent = false): array
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            return [];
        }
        $current = 'pending-'.date('YmdHi').'.jsonl';
        $files = glob($dir.'/pending-*.jsonl') ?: [];
        sort($files);

        return array_values(array_filter($files, static fn (string $f): bool => $includeCurrent || basename($f) !== $current));
    }

    /**
     * 重投一轮。
     *
     * @return array{sent: int, retried: int, dropped: int, files: int}
     */
    public static function flush(bool $includeCurrent = false): array
    {
        $maxAge = 86400 * max(1, (int) config('jdy2_referral.spool_max_age_days', 7));
        $stats = ['sent' => 0, 'retried' => 0, 'dropped' => 0, 'files' => 0];
        $down = false;
        $budget = max(1, (int) config('jdy2_referral.spool_batch', 200));

        foreach (self::readyFiles($includeCurrent) as $file) {
            $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                continue;
            }
            // 先删再处理：处理中途进程被杀，最多丢这一个文件里还没投的行（另有 partner 对账兜底）；
            // 反过来（处理完再删）则可能和下一轮重复投——两个接口都幂等，但删除失败会无限重投，所以删不掉就跳过这个文件。
            if (! @unlink($file)) {
                Log::error('jdy2_referral.spool_unlink_failed', ['file' => basename($file)]);
                continue;
            }
            $stats['files']++;
            foreach ($lines as $line) {
                $row = json_decode((string) $line, true);
                if (! is_array($row) || ! is_string($row['op'] ?? null) || ! is_array($row['body'] ?? null)) {
                    continue;
                }
                $age = time() - (int) ($row['first_at'] ?? time());
                if ($age > $maxAge) {
                    $stats['dropped']++;
                    Log::error('jdy2_referral.spool_dropped', [
                        'op' => $row['op'], 'attempts' => (int) ($row['attempts'] ?? 0),
                        'user_id' => $row['body']['user_id'] ?? null, 'company_id' => $row['body']['company_id'] ?? null,
                    ]);

                    continue;
                }
                $res = ($down || $budget <= 0) ? false : Jdy2ReferralClient::notify($row['op'], $row['body']);
                if ($res === false) {
                    if (! $down && $budget > 0) {
                        $down = true; // 这一条没送到：本轮后面的不再逐条等超时
                    }
                    $row['attempts'] = (int) ($row['attempts'] ?? 0) + 1;
                    $row['last_error'] = 'retry_failed';
                    self::append($row);
                    $stats['retried']++;

                    continue;
                }
                $budget--;
                if ($res === null) {
                    // 口令被清空 / 没配置：留着等配好（到期自然丢弃）
                    self::append($row);
                    $stats['retried']++;

                    continue;
                }
                $stats['sent']++;
                Log::info('jdy2_referral.spool_sent', [
                    'op' => $row['op'], 'attempts' => (int) ($row['attempts'] ?? 0),
                    'result' => $res['result'] ?? null, 'reason' => $res['reason'] ?? null,
                ]);
            }
        }

        return $stats;
    }
}
