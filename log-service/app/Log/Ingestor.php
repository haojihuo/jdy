<?php

namespace App\Log;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 写入（契约 D2）：一批 ≤500 条，按 source + kind + source_id 幂等。
 *
 * 幂等靠一张不分区的小表 ingest_keys（主键 source, kind, source_id）：先插键，插进去了才写正文表；插不进去 = 重复，计 duplicates。
 * 为什么不在正文表上建唯一键：正文表按月分区，MySQL 要求唯一键包含分区列 at，同一条记录重投时 at 万一不同就去不了重。
 * 同一批在一个事务里：中途失败整批回滚，调用方重投即可（幂等）。被链住的表（audit / login / security）在同一事务里追加哈希链（Y5，LogChain）。
 * 不合格的记录单条拒收（rejected[]，带下标和原因码），同批其他照收；调用方应当丢弃被拒的条目，不要重投。
 *
 * 失败登录爆破（LG3）：本批新增的失败登录涉及的 IP / 账号，窗口内失败数达到阈值就写一条 security_events
 * （source=log-service，source_id 按窗口编号，同一窗口只写一次）。
 */
final class Ingestor
{
    public const SELF_SOURCE = 'log-service';

    /**
     * @param  list<mixed>  $records
     * @return array{accepted: int, duplicates: int, rejected: list<array{index: int, reason: string}>}
     */
    public function ingest(string $source, array $records): array
    {
        $now = CarbonImmutable::now('UTC');
        $rejected = [];
        $valid = [];
        foreach (array_values($records) as $i => $rec) {
            if (! is_array($rec)) {
                $rejected[] = ['index' => $i, 'reason' => 'not_object'];

                continue;
            }
            // X1：系统运行类（文件日志摘要 / 任务结果 / 健康）只收系统来源（root 的 log-digest，口令与来源绑定）
            if (in_array($rec['kind'] ?? null, RecordNormalizer::SYSTEM_KINDS, true) && ! in_array($source, (array) config('logcenter.system_sources', []), true)) {
                $rejected[] = ['index' => $i, 'reason' => 'kind_not_allowed'];

                continue;
            }
            try {
                $n = RecordNormalizer::normalize($rec, $now);
            } catch (InvalidRecord $e) {
                $rejected[] = ['index' => $i, 'reason' => $e->getMessage()];

                continue;
            }
            $n['kind'] = (string) $rec['kind'];
            $valid[] = $n;
        }

        [$accepted, $duplicates, $failedLogins] = $this->store($source, $valid, $now);

        if ($failedLogins !== []) {
            try {
                $this->detectBruteforce($failedLogins, $now);
            } catch (Throwable $e) {
                // 检测失败不影响写入结果
                Log::warning('log.bruteforce_check_failed', ['error' => (new \ReflectionClass($e))->getShortName()]);
            }
        }

        return ['accepted' => $accepted, 'duplicates' => $duplicates, 'rejected' => $rejected];
    }

    /**
     * @param  list<array{table: string, source_id: string, row: array<string, mixed>, kind: string}>  $valid
     * @return array{0: int, 1: int, 2: list<array<string, mixed>>}
     */
    private function store(string $source, array $valid, CarbonImmutable $now): array
    {
        if ($valid === []) {
            return [0, 0, []];
        }
        $created = $now->format('Y-m-d H:i:s');

        // Y5 / F6：被链住的表（audit / login / security）同一事务里追加哈希链；整批串行化在链锁里（见 LogChain）
        return LogChain::withLock(fn (): array => DB::transaction(function () use ($source, $valid, $created): array {
            $accepted = 0;
            $duplicates = 0;
            $failedLogins = [];
            $chain = [];
            foreach ($valid as $n) {
                $fresh = DB::table('ingest_keys')->insertOrIgnore([
                    'source' => $source,
                    'kind' => $n['kind'],
                    'source_id' => $n['source_id'],
                    'created_at' => $created,
                ]);
                if ($fresh === 0) {
                    $duplicates++;

                    continue;
                }
                if (LogChain::chained($n['table'])) {
                    $chain[] = [$n['table'], (int) DB::table($n['table'])->insertGetId($n['row'] + ['source' => $source, 'created_at' => $created])];
                } else {
                    DB::table($n['table'])->insert($n['row'] + ['source' => $source, 'created_at' => $created]);
                }
                $accepted++;
                if ($n['kind'] === 'login' && $n['row']['result'] === 'fail' && in_array($n['row']['event'], ['login', 'verify'], true)) {
                    $failedLogins[] = $n['row'];
                }
            }

            LogChain::append($chain);

            return [$accepted, $duplicates, $failedLogins];
        }, 3));
    }

    /** @param list<array<string, mixed>> $fails */
    private function detectBruteforce(array $fails, CarbonImmutable $now): void
    {
        $cfg = (array) config('logcenter.bruteforce', []);
        $window = max(1, (int) ($cfg['window_minutes'] ?? 10));
        $ipMax = max(2, (int) ($cfg['ip_threshold'] ?? 20));
        $acctMax = max(2, (int) ($cfg['account_threshold'] ?? 5));
        $since = $now->subMinutes($window)->format('Y-m-d H:i:s.v');
        $bucket = intdiv($now->getTimestamp(), $window * 60);

        $ips = array_unique(array_filter(array_column($fails, 'ip')));
        foreach ($ips as $ip) {
            $n = DB::table('login_logs')->where('ip', $ip)->where('result', 'fail')->whereIn('event', ['login', 'verify'])->where('at', '>=', $since)->count();
            if ($n >= $ipMax) {
                $this->raise('login_bruteforce_ip', "bf-ip:{$ip}:{$bucket}", $n >= $ipMax * 5 ? 'high' : 'medium', $ip, null, [
                    'scope' => 'ip', 'failures' => $n, 'window_minutes' => $window, 'threshold' => $ipMax,
                ]);
            }
        }
        $accounts = array_unique(array_filter(array_column($fails, 'account_hash')));
        foreach ($accounts as $hash) {
            $q = DB::table('login_logs')->where('account_hash', $hash)->where('result', 'fail')->whereIn('event', ['login', 'verify'])->where('at', '>=', $since);
            $n = (clone $q)->count();
            if ($n >= $acctMax) {
                $last = $q->orderByDesc('at')->first(['account_masked', 'ip', 'company_id', 'user_id']);
                $this->raise('login_bruteforce_account', 'bf-acct:'.substr($hash, 0, 32).":{$bucket}", $n >= $acctMax * 4 ? 'high' : 'medium', $last->ip ?? null, $last->user_id ?? null, [
                    'scope' => 'account', 'account_masked' => $last->account_masked ?? null, 'failures' => $n, 'window_minutes' => $window, 'threshold' => $acctMax,
                ], $last->company_id ?? null);
            }
        }
    }

    /** 本服务自己产生的安全事件：同样走 ingest_keys 去重（同一窗口只一条） */
    private function raise(string $type, string $sourceId, string $severity, ?string $ip, ?int $userId, array $detail, ?int $companyId = null): void
    {
        $now = CarbonImmutable::now('UTC');
        LogChain::withLock(fn () => DB::transaction(function () use ($type, $sourceId, $severity, $ip, $userId, $detail, $companyId, $now): void {
            $fresh = DB::table('ingest_keys')->insertOrIgnore([
                'source' => self::SELF_SOURCE, 'kind' => 'security', 'source_id' => $sourceId, 'created_at' => $now->format('Y-m-d H:i:s'),
            ]);
            if ($fresh === 0) {
                return;
            }
            $id = (int) DB::table('security_events')->insertGetId([
                'at' => $now->format('Y-m-d H:i:s.v'),
                'source' => self::SELF_SOURCE,
                'source_id' => $sourceId,
                'request_id' => null,
                'company_id' => $companyId,
                'type' => $type,
                'severity' => $severity,
                'ip' => $ip,
                'user_id' => $userId,
                'detail_json' => Sanitizer::json($detail),
                'created_at' => $now->format('Y-m-d H:i:s'),
            ]);
            LogChain::append([['security_events', $id]]);
        }));
    }
}
