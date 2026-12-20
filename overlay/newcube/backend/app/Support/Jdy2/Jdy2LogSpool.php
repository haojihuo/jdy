<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * jdy2 平台后台 W1（overlay 新增文件）：网关日志 spool —— 登录日志、操作审计、安全事件先追加到本地 JSON 行文件，
 * 命令 jdy2:log-flush 每分钟批量投给 log-service（POST /api/v1/internal/log/ingest，契约 D2）。
 * 做法照委托审计（Jdy2DelegationAuditSpool），区别：这里 **fail-open** —— 写不进去只记 error 日志，请求照常（A3 §2.2）。
 *
 * 文件：<dir>/log-YYYYMMDDHHmm.jsonl（每分钟一个，目录 0750、文件 0640，只给网关运行用户）；每行一条 ingest 记录。
 * flush 只处理「已经过去的分钟」的文件（--all 连当前分钟），一个文件全部投出去才删；失败整文件留着下一分钟再来（幂等靠 source_id）。
 * 积压超过 spool_max_mb / spool_max_age_days：从最老的文件丢，并补一条安全事件 audit_spool_dropped。
 * 整批被 log-service 判格式不对（422 / 413）的文件改名 bad-*.jsonl 隔离，不再挡后面的。
 *
 * 别的网关代码（W2 Custops 桥、W4 ops-config）记更细的审计用 record()：自动补 source_id / at / request_id / ip / ua。
 */
final class Jdy2LogSpool
{
    public const PREFIX = 'log';

    public static function dir(): string
    {
        $dir = (string) config('jdy2_log.spool_dir', '');

        return $dir !== '' ? rtrim($dir, '/') : storage_path('app/jdy2-log-spool');
    }

    /**
     * 给网关里的业务代码用：记一条（kind = audit / event / security / login），永不抛异常。
     *
     * @param  array<string, mixed>  $fields
     */
    public static function record(string $kind, array $fields): bool
    {
        try {
            if (! (bool) config('jdy2_log.enabled', true) || ! in_array($kind, ['login', 'audit', 'event', 'security'], true)) {
                return false;
            }
            $req = app()->bound('request') ? app('request') : null;
            $rec = ['kind' => $kind, 'source_id' => self::newId(), 'at' => self::now()];
            if ($req !== null) {
                $rid = $req->attributes->get(\App\Http\Middleware\Jdy2AuditTap::ATTR_REQUEST_ID);
                if (is_string($rid) && $rid !== '') {
                    $rec['request_id'] = $rid;
                }
                $rec['ip'] = $req->ip();
                $rec['ua'] = mb_substr((string) $req->userAgent(), 0, 255);
            }
            unset($fields['kind'], $fields['source']);

            return self::append(array_merge($rec, $fields));
        } catch (Throwable $e) {
            self::loud('record_failed', $e);

            return false;
        }
    }

    public static function newId(): string
    {
        return 'gw-'.strtolower((string) Str::ulid());
    }

    public static function now(): string
    {
        $t = microtime(true);

        return gmdate('Y-m-d\TH:i:s', (int) $t).sprintf('.%03dZ', (int) (($t - floor($t)) * 1000));
    }

    /** @param array<string, mixed> $entry */
    public static function append(array $entry): bool
    {
        try {
            $dir = self::dir();
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                self::loud('mkdir_failed');

                return false;
            }
            $minMb = (int) config('jdy2_log.spool_min_free_mb', 50);
            if ($minMb > 0) {
                $free = @disk_free_space($dir);
                if ($free !== false && $free < $minMb * 1024 * 1024) {
                    self::loud('disk_low');

                    return false;
                }
            }
            $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if ($line === false) {
                return false;
            }
            $file = $dir.'/'.self::PREFIX.'-'.gmdate('YmdHi').'.jsonl';
            $old = umask(0027);
            try {
                $ok = @file_put_contents($file, $line."\n", FILE_APPEND | LOCK_EX);
            } finally {
                umask($old);
            }
            if ($ok === false) {
                self::loud('write_failed');

                return false;
            }

            return true;
        } catch (Throwable $e) {
            self::loud('write_failed', $e);

            return false;
        }
    }

    /** @return list<string> */
    public static function readyFiles(bool $includeCurrent = false): array
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            return [];
        }
        $current = self::PREFIX.'-'.gmdate('YmdHi').'.jsonl';
        $files = glob($dir.'/'.self::PREFIX.'-*.jsonl') ?: [];
        sort($files);

        return array_values(array_filter($files, static fn (string $f): bool => $includeCurrent || basename($f) !== $current));
    }

    /**
     * 投递一轮。
     *
     * @return array{sent: int, rejected: int, files: int, failed_files: int, dropped_files: int, quarantined: int, error: ?string}
     */
    public static function flush(bool $includeCurrent = false): array
    {
        $s = ['sent' => 0, 'rejected' => 0, 'files' => 0, 'failed_files' => 0, 'dropped_files' => 0, 'quarantined' => 0, 'error' => null];
        $s['dropped_files'] = self::enforceLimits();
        $token = (string) config('jdy2_log.internal_token', '');
        if ($token === '') {
            $s['error'] = 'token_not_configured';

            return $s;
        }
        $batch = max(1, min(500, (int) config('jdy2_log.flush_batch', 500)));
        foreach (self::readyFiles($includeCurrent) as $file) {
            $s['files']++;
            $records = [];
            foreach ((array) @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $row = json_decode((string) $line, true);
                if (is_array($row) && isset($row['kind'], $row['source_id'])) {
                    $records[] = $row;
                }
            }
            $ok = true;
            foreach (array_chunk($records, $batch) as $chunk) {
                $r = self::send($chunk, $token);
                if ($r['status'] === 'ok') {
                    $s['sent'] += count($chunk) - $r['rejected'];
                    $s['rejected'] += $r['rejected'];

                    continue;
                }
                if ($r['status'] === 'poison') {
                    // 整批格式不对：隔离这个文件，不挡后面的
                    @rename($file, dirname($file).'/bad-'.basename($file));
                    $s['quarantined']++;
                    Log::error('jdy2_log.spool_file_quarantined', ['file' => basename($file), 'error' => $r['error']]);
                    $ok = null;
                    break;
                }
                $ok = false;
                $s['error'] = $r['error'];
                break;
            }
            if ($ok === true) {
                @unlink($file);
            } elseif ($ok === false) {
                $s['failed_files']++;
                break; // log-service 不在线：后面的文件也不用试了，下一分钟再来
            }
        }

        return $s;
    }

    /** @return array{status: string, rejected: int, error: ?string}  status: ok | fail | poison */
    private static function send(array $records, string $token): array
    {
        try {
            $res = Http::timeout((int) config('jdy2_log.http_timeout', 5))->connectTimeout(2)->acceptJson()
                ->withHeaders(['X-Log-Internal-Token' => $token, 'X-Service-Name' => (string) config('jdy2_log.service_name', 'gateway')])
                ->post((string) config('jdy2_log.url', 'http://127.0.0.1:9231').'/api/v1/internal/log/ingest', ['records' => $records]);
        } catch (Throwable $e) {
            return ['status' => 'fail', 'rejected' => 0, 'error' => 'connect: '.(new \ReflectionClass($e))->getShortName()];
        }
        if ($res->status() === 200 && $res->json('code') === 'OK') {
            $rej = $res->json('data.rejected');
            if (is_array($rej) && $rej !== []) {
                Log::warning('jdy2_log.records_rejected', ['count' => count($rej), 'reasons' => array_count_values(array_map(static fn ($x) => (string) ($x['reason'] ?? '?'), $rej))]);
            }

            return ['status' => 'ok', 'rejected' => is_array($rej) ? count($rej) : 0, 'error' => null];
        }
        $code = (string) $res->json('code', '');
        if (in_array($res->status(), [413, 422], true) && $code !== 'LOG_SERVICE_NAME_REQUIRED') {
            return ['status' => 'poison', 'rejected' => 0, 'error' => 'http '.$res->status().' '.$code];
        }

        return ['status' => 'fail', 'rejected' => 0, 'error' => 'http '.$res->status().' '.mb_substr($code, 0, 48)];
    }

    /** 积压太多 / 太老：从最老的开始丢，丢了就补一条安全事件。返回丢掉的文件数 */
    private static function enforceLimits(): int
    {
        $files = self::readyFiles(true);
        if ($files === []) {
            return 0;
        }
        $maxBytes = (int) config('jdy2_log.spool_max_mb', 512) * 1024 * 1024;
        $minTime = time() - 86400 * (int) config('jdy2_log.spool_max_age_days', 14);
        $total = 0;
        $sizes = [];
        foreach ($files as $f) {
            $sizes[$f] = (int) @filesize($f);
            $total += $sizes[$f];
        }
        $dropped = 0;
        $lines = 0;
        foreach ($files as $f) {
            $tooOld = (int) @filemtime($f) < $minTime;
            if (! $tooOld && $total <= $maxBytes) {
                break;
            }
            $lines += count((array) @file($f, FILE_SKIP_EMPTY_LINES));
            $total -= $sizes[$f];
            @unlink($f);
            $dropped++;
        }
        if ($dropped > 0) {
            Log::error('jdy2_log.spool_dropped', ['files' => $dropped, 'lines' => $lines]);
            self::append(['kind' => 'security', 'source_id' => self::newId(), 'at' => self::now(), 'type' => 'audit_spool_dropped', 'severity' => 'high',
                'detail' => ['files' => $dropped, 'lines' => $lines, 'reason' => 'spool over limit or too old']]);
        }

        return $dropped;
    }

    /** 写失败要大声记（运维据此发现磁盘满 / 权限错），但每分钟最多一条，免得把日志写爆 */
    private static function loud(string $reason, ?Throwable $e = null): void
    {
        try {
            if (Cache::add('jdy2_log:spool_loud:'.$reason, 1, 60)) {
                Log::error('jdy2_log.spool_'.$reason, $e ? ['error' => (new \ReflectionClass($e))->getShortName()] : []);
            }
        } catch (Throwable) {
            // 缓存也坏了：不再追究
        }
    }
}
