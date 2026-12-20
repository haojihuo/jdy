<?php

namespace App\Sync;

use App\Log\Ingestor;
use App\Log\Sanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * LG4 汇聚器：按游标（主键）增量读白名单源表 → 映射成 ingest 记录 → 走 Ingestor（同一套校验、脱敏、幂等）。
 *
 * - 游标存 sync_cursors（运行账号只对这一张表有 UPDATE）；先写日志再推游标：中途崩了下一轮重读，ingest_keys 去重，不重不漏。
 * - settle：只取「已经稳定」的行（time 列早于 30 秒前 / day 早于今天），遇到第一条不稳定的就停在它前面，下一轮再来。
 * - 单个来源出错（表没了、没授权、列变了）只记在它自己的游标行上，不影响别的来源。
 * - 每轮有总时长预算（cron 每分钟一轮）；没轮到的来源下一轮接着来。
 */
final class Syncer
{
    public function __construct(private readonly Ingestor $ingestor)
    {
    }

    public static function reader(): ConnectionInterface
    {
        return DB::connection((string) config('logsync.connection', 'log_reader'));
    }

    /**
     * @param  list<string>|null  $only
     * @return array{sources: int, rows: int, accepted: int, duplicates: int, rejected: int, errors: int, deferred: int, skipped: list<array{key: string, reason: string}>, per: array<string, array<string, int|string>>}
     */
    public function run(?array $only = null, ?int $budgetSeconds = null): array
    {
        $reader = self::reader();
        [$defs, $skipped] = SourceRegistry::resolve($reader, $only);
        $deadline = microtime(true) + max(1, $budgetSeconds ?? (int) config('logsync.budget_seconds', 45));
        $sum = ['sources' => count($defs), 'rows' => 0, 'accepted' => 0, 'duplicates' => 0, 'rejected' => 0, 'errors' => 0, 'deferred' => 0, 'skipped' => $skipped, 'per' => []];
        // 先跑最久没跑的：预算不够时轮流来，谁都不会一直饿着
        $lastRun = DB::table('sync_cursors')->pluck('last_run_at', 'source_key')->all();
        usort($defs, static fn (SourceDef $a, SourceDef $b) => strcmp((string) ($lastRun[$a->cursorKey] ?? ''), (string) ($lastRun[$b->cursorKey] ?? '')));
        foreach ($defs as $d) {
            if (microtime(true) >= $deadline) {
                $sum['deferred']++;

                continue;
            }
            try {
                $r = $this->syncOne($reader, $d, $deadline);
            } catch (Throwable $e) {
                $sum['errors']++;
                $this->saveCursor($d, null, 0, $e);
                $r = ['error' => (new \ReflectionClass($e))->getShortName()];
            }
            $sum['per'][$d->cursorKey] = $r;
            foreach (['rows', 'accepted', 'duplicates', 'rejected'] as $k) {
                $sum[$k] += (int) ($r[$k] ?? 0);
            }
        }

        return $sum;
    }

    /** @return array<string, int> */
    private function syncOne(ConnectionInterface $reader, SourceDef $d, float $deadline): array
    {
        $batch = max(1, min(2000, (int) config('logsync.batch', 500)));
        $maxBatches = max(1, (int) config('logsync.max_batches', 10));
        $cur = DB::table('sync_cursors')->where('source_key', $d->cursorKey)->first();
        $last = $cur !== null ? (int) $cur->last_id : 0;
        $now = CarbonImmutable::now('UTC');
        $out = ['rows' => 0, 'accepted' => 0, 'duplicates' => 0, 'rejected' => 0, 'last_id' => $last];
        $touched = false;
        for ($i = 0; $i < $maxBatches && microtime(true) < $deadline; $i++) {
            $rows = $reader->table($d->qualified())->select($d->columns)
                ->where($d->idCol, '>', $last)->orderBy($d->idCol)->limit($batch)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $settled = [];
            $stopped = false;
            foreach ($rows as $row) {
                $a = (array) $row;
                if (! $this->settled($a, $d, $now)) {
                    $stopped = true;
                    break;
                }
                $settled[] = $a;
            }
            if ($settled === []) {
                break;
            }
            $lookup = $this->lookup($reader, $d, $settled);
            $records = [];
            foreach ($settled as $a) {
                $rec = Mappers::{$d->mapper}($a, $d, $lookup);
                if (is_array($rec)) {
                    $records[] = $rec;
                }
            }
            foreach (array_chunk($records, 500) as $chunk) {
                $res = $this->ingestor->ingest($d->source, $chunk);
                $out['accepted'] += $res['accepted'];
                $out['duplicates'] += $res['duplicates'];
                $out['rejected'] += count($res['rejected']);
                if ($res['rejected'] !== []) {
                    Log::warning('log.sync_rejected', ['source' => $d->cursorKey, 'reasons' => array_values(array_unique(array_column($res['rejected'], 'reason')))]);
                }
            }
            $last = (int) $settled[count($settled) - 1][$d->idCol];
            $out['rows'] += count($settled);
            $this->saveCursor($d, $last, count($settled), null);
            $touched = true;
            if ($stopped || $rows->count() < $batch) {
                break;
            }
        }
        if (! $touched) {
            $this->saveCursor($d, null, 0, null);
        }
        $out['last_id'] = $last;

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function settled(array $row, SourceDef $d, CarbonImmutable $now): bool
    {
        if ($d->settle === 'none' || $d->timeCol === null) {
            return true;
        }
        $v = $row[$d->timeCol] ?? null;
        if (! is_string($v) || $v === '') {
            return true;
        }
        try {
            $t = CarbonImmutable::parse($v, $d->tz);
        } catch (Throwable) {
            return true;
        }
        if ($d->settle === 'day') {
            return $t->format('Y-m-d') < $now->setTimezone($d->tz)->format('Y-m-d');
        }

        return $t->lessThanOrEqualTo($now->subSeconds(max(0, (int) config('logsync.settle_seconds', 30))));
    }

    /**
     * 附表查询（如 installer_task_logs → installer_tasks 取企业）：按主键批量查一次。查不了就当没有（不影响主表汇聚）。
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function lookup(ConnectionInterface $reader, SourceDef $d, array $rows): array
    {
        $lk = $d->spec['lookup'] ?? null;
        if (! is_array($lk) || ! is_string($lk['table'] ?? null) || ! preg_match('/^[a-z0-9_]{1,64}$/', $lk['table']) || ! is_array($lk['columns'] ?? null)) {
            return [];
        }
        $cols = array_values(array_filter($lk['columns'], static fn ($c) => is_string($c) && preg_match('/^[a-z0-9_]{1,64}$/', $c)));
        if (! in_array('id', $cols, true)) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn ($r) => $r['task_id'] ?? null, $rows), static fn ($v) => is_numeric($v))));
        if ($ids === []) {
            return [];
        }
        try {
            $out = [];
            foreach ($reader->table($d->db.'.'.$lk['table'])->whereIn('id', $ids)->get($cols) as $row) {
                $out[(string) $row->id] = (array) $row;
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    private function saveCursor(SourceDef $d, ?int $lastId, int $rows, ?Throwable $error): void
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        $err = $error !== null ? Sanitizer::text((new \ReflectionClass($error))->getShortName().': '.self::shortMessage($error), 255) : null;
        $exists = DB::table('sync_cursors')->where('source_key', $d->cursorKey)->exists();
        $set = ['source' => $d->source, 'last_run_at' => $now, 'updated_at' => $now];
        if ($lastId !== null) {
            $set['last_id'] = $lastId;
        }
        if ($error !== null) {
            $set['last_error'] = $err;
            $set['error_at'] = $now;
        } else {
            $set['last_ok_at'] = $now;
            $set['last_error'] = null;
        }
        if (! $exists) {
            DB::table('sync_cursors')->insert($set + ['source_key' => $d->cursorKey, 'last_id' => $lastId ?? 0, 'rows_total' => $rows, 'created_at' => $now]);

            return;
        }
        $q = DB::table('sync_cursors')->where('source_key', $d->cursorKey);
        if ($rows > 0) {
            $set['rows_total'] = DB::raw('rows_total + '.(int) $rows);
        }
        $q->update($set);
    }

    /** 异常消息里可能带 SQL 和库名：只留前 160 字，SQLSTATE 码保留 */
    private static function shortMessage(Throwable $e): string
    {
        $m = $e->getMessage();
        if (preg_match('/SQLSTATE\[[0-9A-Z]+\][^:]*:\s*[0-9]*\s*[^(]{0,120}/', $m, $mm)) {
            return trim($mm[0]);
        }

        return mb_substr($m, 0, 160);
    }
}
