<?php

namespace Jdy2\LogClient;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 本地 outbox：业务请求里只做一次 INSERT（表写不进去就追加到兜底文件），投递由 flush() 做。
 *
 * flush() 一轮：
 *   1. 兜底文件里的行先搬回表（搬不进去就原样放回，下轮再来）；
 *   2. 超过 max_age_days 还没投出去的删掉（记 error，带条数）；
 *   3. 取到期的行（next_attempt_at <= 现在）按 id 顺序，每批 ≤500 条且 ≤1.5MB 发出去：
 *      - 成功：整批删掉（log-service 拒收的单条也删，记 warning：重投也不会过）；
 *      - 失败（连不上、5xx、口令错）：本批 attempts+1、按 1,2,4…60 分钟退避，停止本轮（后面的批次不用试了）。
 * 幂等靠 source_id（log-service 按 source + kind + source_id 去重），所以「发出去了但没收到回包」重投没关系。
 */
final class Outbox
{
    private const MAX_BATCH_BYTES = 1_500_000;

    public function __construct(private readonly Sender $sender)
    {
    }

    /** @param array<string, mixed> $record  已由 LogClient::build 组装、脱敏 */
    public function push(array $record): bool
    {
        $payload = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($payload === false) {
            return false;
        }
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        try {
            $this->db()->table($this->table())->insertOrIgnore([
                'kind' => (string) $record['kind'],
                'source_id' => (string) $record['source_id'],
                'payload' => $payload,
                'attempts' => 0,
                'next_attempt_at' => $now,
                'created_at' => $now,
            ]);

            return true;
        } catch (Throwable $e) {
            return $this->fallback($payload, $e);
        }
    }

    /** @return array{sent: int, rejected: int, failed: int, expired: int, restored: int, error: ?string} */
    public function flush(?int $limit = null): array
    {
        $stats = ['sent' => 0, 'rejected' => 0, 'failed' => 0, 'expired' => 0, 'restored' => 0, 'error' => null];
        $limit ??= (int) config('jdy_log.flush_limit', 5000);
        $stats['restored'] = $this->restoreFallback();

        $now = CarbonImmutable::now('UTC');
        $maxAge = max(1, (int) config('jdy_log.max_age_days', 7));
        $expired = $this->db()->table($this->table())->where('created_at', '<', $now->subDays($maxAge)->format('Y-m-d H:i:s'))->delete();
        if ($expired > 0) {
            $stats['expired'] = $expired;
            Log::error('jdy_log.outbox_expired_dropped', ['rows' => $expired, 'max_age_days' => $maxAge]);
        }

        $batchMax = max(1, min(500, (int) config('jdy_log.batch', 500)));
        $lastId = 0;
        while ($stats['sent'] + $stats['rejected'] < $limit) {
            $rows = $this->db()->table($this->table())
                ->where('next_attempt_at', '<=', $now->format('Y-m-d H:i:s'))
                ->where('id', '>', $lastId)
                ->orderBy('id')->limit($batchMax)->get(['id', 'payload', 'attempts']);
            if ($rows->isEmpty()) {
                break;
            }
            // 按字节再切一次（每条的 diff 最多 8KB，500 条可能超过 log-service 的请求体上限）
            $batch = [];
            $bytes = 0;
            foreach ($rows as $row) {
                $len = strlen((string) $row->payload);
                if ($batch !== [] && $bytes + $len > self::MAX_BATCH_BYTES) {
                    break;
                }
                $batch[] = $row;
                $bytes += $len;
            }
            $lastId = (int) end($batch)->id;
            $records = [];
            foreach ($batch as $row) {
                $records[] = json_decode((string) $row->payload, true);
            }
            $res = $this->sender->send($records);
            $ids = array_map(static fn ($r) => (int) $r->id, $batch);
            if ($res['ok']) {
                $this->db()->table($this->table())->whereIn('id', $ids)->delete();
                $rej = count($res['rejected']);
                $stats['sent'] += count($ids) - $rej;
                $stats['rejected'] += $rej;
                if ($rej > 0) {
                    Log::warning('jdy_log.records_rejected', ['count' => $rej, 'reasons' => array_slice(array_count_values(array_column($res['rejected'], 'reason')), 0, 10)]);
                }

                continue;
            }
            // 失败：退避，停本轮
            $stats['failed'] += count($ids);
            $stats['error'] = $res['error'];
            foreach ($batch as $row) {
                $attempts = (int) $row->attempts + 1;
                $this->db()->table($this->table())->where('id', (int) $row->id)->update([
                    'attempts' => $attempts,
                    'next_attempt_at' => $now->addMinutes(min(60, 2 ** min(6, $attempts - 1)))->format('Y-m-d H:i:s'),
                    'last_error' => mb_substr((string) $res['error'], 0, 255),
                ]);
            }
            break;
        }

        return $stats;
    }

    public function pending(): int
    {
        return $this->db()->table($this->table())->count();
    }

    private function db(): ConnectionInterface
    {
        return DB::connection(config('jdy_log.connection'));
    }

    private function table(): string
    {
        return (string) config('jdy_log.table', 'jdy_log_outbox');
    }

    private function fallbackFile(): string
    {
        $f = (string) (config('jdy_log.fallback_file') ?? '');

        return $f !== '' ? $f : storage_path('logs/jdy-log-outbox-fallback.jsonl');
    }

    private function fallback(string $payload, Throwable $why): bool
    {
        try {
            $file = $this->fallbackFile();
            $old = umask(0027);
            try {
                $ok = @file_put_contents($file, $payload."\n", FILE_APPEND | LOCK_EX);
            } finally {
                umask($old);
            }
            Log::warning('jdy_log.outbox_unavailable_fallback_file', ['error' => (new \ReflectionClass($why))->getShortName(), 'written' => $ok !== false]);

            return $ok !== false;
        } catch (Throwable) {
            return false;
        }
    }

    /** 兜底文件 → 表：先改名再读，读完插表；插不进去就把行追加回兜底文件 */
    private function restoreFallback(): int
    {
        $file = $this->fallbackFile();
        if (! is_file($file) || filesize($file) === 0) {
            return 0;
        }
        $work = $file.'.processing-'.getmypid();
        if (! @rename($file, $work)) {
            return 0;
        }
        $lines = (array) @file($work, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $n = 0;
        $left = [];
        foreach ($lines as $line) {
            $rec = json_decode((string) $line, true);
            if (! is_array($rec) || ! isset($rec['kind'], $rec['source_id'])) {
                continue;
            }
            try {
                $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
                $this->db()->table($this->table())->insertOrIgnore([
                    'kind' => (string) $rec['kind'], 'source_id' => (string) $rec['source_id'], 'payload' => (string) $line,
                    'attempts' => 0, 'next_attempt_at' => $now, 'created_at' => $now,
                ]);
                $n++;
            } catch (Throwable) {
                $left[] = $line;
            }
        }
        if ($left !== []) {
            @file_put_contents($file, implode("\n", $left)."\n", FILE_APPEND | LOCK_EX);
        }
        @unlink($work);

        return $n;
    }
}
