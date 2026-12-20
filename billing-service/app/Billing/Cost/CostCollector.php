<?php

namespace App\Billing\Cost;

use App\Billing\Cost\Sources\AiLedgerSource;
use App\Billing\Cost\Sources\PointsLedgerSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动采集：把各账本里新增的记录搬成成本明细（cost_entries），再按「一次动作」汇总（cost_runs）。
 * 每个来源一个游标（存在 cost_settings），只往后读，重复跑不会重复记（明细按 来源 + 来源编号 唯一）。
 *
 *   ai       ai-service 的 ai_usage_ledger：模型、词元 → 词元 × 单价
 *   usage    billing 的 usage_ledger：文字识别、语音、短信、在线文档按次 × 单价；自家服务器的动作成本 0（在固定成本里摊）
 *   storage  billing 的 stock_report_values（各服务每天报的存储 MB）：每天记一笔 G × 单价 ÷ 当月天数
 *   event    别的服务直接报的成本（POST /api/v1/internal/billing/cost-events，用来给没有计量的地方补埋点）
 *   points   统一点数的扣点流水（上线后）：实际扣了几点
 */
final class CostCollector
{
    /** @var array<string, array{0: string, 1: Carbon}> run_base => [最近一次的 run_key, 时间] */
    private array $lastRun = [];

    /** @var array<string, true> */
    private array $touched = [];

    public function __construct(
        private readonly CostSettings $settings,
        private readonly AiLedgerSource $ai,
        private readonly PointsLedgerSource $points,
    ) {}

    /** @return array<string, mixed> 这一轮搬了多少 */
    public function sync(int $maxBatches = 20): array
    {
        CostDefaults::ensure();
        $book = new RateBook;
        $this->touched = [];
        $this->lastRun = [];
        $stats = ['ai' => 0, 'usage' => 0, 'storage' => 0, 'points' => 0, 'runs' => 0, 'ai_ok' => true, 'ai_error' => null];
        $batch = max(100, (int) config('cost.sync_batch', 5000));

        // 1. 模型账本
        for ($i = 0; $i < $maxBatches; $i++) {
            $cursor = (int) $this->settings->get('cursor.ai', 0);
            $rows = $this->ai->after($cursor, $batch);
            if ($rows === null) {
                $stats['ai_ok'] = false;
                $stats['ai_error'] = $this->ai->lastError();
                break;
            }
            if ($rows === []) {
                break;
            }
            DB::transaction(function () use ($rows, $book, &$stats): void {
                foreach ($rows as $r) {
                    $stats['ai'] += $this->ingestAi($r, $book) ? 1 : 0;
                }
                $this->settings->put('cursor.ai', (int) end($rows)->id);
            });
            if (count($rows) < $batch) {
                break;
            }
        }

        // 2. billing 计量账本
        for ($i = 0; $i < $maxBatches; $i++) {
            $cursor = (int) $this->settings->get('cursor.usage', 0);
            $rows = DB::table('usage_ledger')->where('id', '>', $cursor)->orderBy('id')->limit($batch)
                ->get(['id', 'company_id', 'user_id', 'meter_key', 'qty', 'qty_input', 'service', 'ref_type', 'ref_id', 'exempt', 'created_at'])->all();
            if ($rows === []) {
                break;
            }
            DB::transaction(function () use ($rows, $book, &$stats): void {
                foreach ($rows as $r) {
                    $stats['usage'] += $this->ingestUsage($r, $book) ? 1 : 0;
                }
                $this->settings->put('cursor.usage', (int) end($rows)->id);
            });
            if (count($rows) < $batch) {
                break;
            }
        }

        // 2b. 源头账本里删掉的行（测试数据清理、作废），这边的明细跟着删 / 改（最近 40 天）
        if ($stats['ai_ok']) {
            $stats['removed'] = $this->reconcileDeleted();
        }

        // 3. 存储：每天一笔（同一天重跑就用最新的值覆盖）
        $stats['storage'] = $this->ingestStorage($book, now());

        // 4. 扣点流水（统一点数上线后才有）
        if ($this->points->available()) {
            for ($i = 0; $i < $maxBatches; $i++) {
                $rows = $this->points->after((int) $this->settings->get('cursor.points', 0), $batch);
                if ($rows === []) {
                    break;
                }
                DB::transaction(function () use ($rows, &$stats): void {
                    $now = now();
                    foreach ($rows as $p) {
                        $at = Carbon::parse($p['at']);
                        $stats['points'] += DB::table('cost_points_facts')->insertOrIgnore([
                            'source_id' => $p['source_id'], 'company_id' => $p['company_id'], 'action_key' => mb_substr($p['action'], 0, 48),
                            'service' => mb_substr($p['service'], 0, 48), 'request_id' => $p['request_id'] !== null ? mb_substr($p['request_id'], 0, 128) : null,
                            'day' => $at->format('Y-m-d'), 'month' => $at->format('Ym'), 'points' => $p['points'], 'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                    $this->settings->put('cursor.points', (int) end($rows)['id']);
                });
                if (count($rows) < $batch) {
                    break;
                }
            }
        }

        // 4b. 流水被统一点数那边删掉的（测试数据清理），这边的事实也删掉
        if ($this->points->available()) {
            $stats['points_pruned'] = $this->pruneFacts();
        }

        // 5. 汇总成「动作」；有扣点流水时把真实成本回填过去
        $stats['runs'] = $this->rebuildRuns(array_keys($this->touched));
        $stats['backfilled'] = $this->points->backfillCosts();

        $this->settings->put('sync.last', ['at' => now()->toDateTimeString()] + $stats);

        return $stats;
    }

    public function ingestAi(object $r, RateBook $book): bool
    {
        $c = Classifier::aiRow($r);
        $at = Carbon::parse((string) $r->created_at);
        $hit = (int) $r->cache_hit_tokens;
        $in = (int) $r->prompt_tokens;
        $out = (int) $r->completion_tokens;
        $miss = max(0, $in - $hit);
        if ($c['unit_rate'] !== null) {
            [$key, $priced] = [$c['unit_rate'], $book->has($c['unit_rate'])];
        } else {
            [$key, $priced] = $book->modelKey((string) $r->model);
        }
        $rate = $book->resolve($key, $at);
        $calc = $rate !== null ? RateBook::costOf($rate, $at, $miss, $hit, $out, 1.0) : ['cost' => 0, 'peak' => false];

        return $this->insertEntry([
            'source' => 'ai', 'source_id' => (string) $r->id, 'company_id' => (int) $r->company_id, 'user_id' => (int) ($r->user_id ?? 0),
            'at' => $at, 'service' => 'ai-service', 'action_key' => $c['action'], 'run_base' => $c['run_base'], 'gap' => $c['gap'],
            'model' => (string) $r->model, 'rate_key' => $key, 'rate_id' => $rate?->id, 'qty' => 1, 'cost_units' => 1,
            'tokens_in' => $in, 'tokens_hit' => $hit, 'tokens_out' => $out, 'cost_micros' => $calc['cost'], 'peak' => $calc['peak'],
            'priced' => $priced && $rate !== null, 'ref_type' => $r->ref_type, 'ref_id' => $r->ref_id !== null ? (string) $r->ref_id : null,
            'detail' => ['scene' => (string) $r->scene, 'points_old' => (float) $r->points],
        ]);
    }

    public function ingestUsage(object $r, RateBook $book): bool
    {
        $meter = (string) $r->meter_key;
        if (array_key_exists($meter, Classifier::METERS) && Classifier::METERS[$meter] === null) {
            return false; // 成本在模型账本里
        }
        $map = Classifier::METERS[$meter] ?? ['action' => 'other_meter', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true];
        $at = Carbon::parse((string) $r->created_at);
        $qty = (float) $r->qty_input > 0 ? (float) $r->qty_input : (float) $r->qty;
        $units = $map['cost_qty'] === 'one' ? 1.0 : $qty;
        $rate = $book->resolve($map['rate'], $at);
        $cost = $rate !== null ? RateBook::costOf($rate, $at, 0, 0, 0, $units)['cost'] : 0;
        $cid = (int) $r->company_id;
        $day = $at->format('Y-m-d');
        $refType = (string) ($r->ref_type ?? '');
        $refId = (string) ($r->ref_id ?? '');
        $base = Classifier::meterRunBase($map['action'], $cid, $day, $refType, $refId, $map['agg']);

        if ($map['agg']) {
            // 不扣点的动作：每家每天一行，数量累加
            $sid = 'agg:'.$meter.':'.$cid.':'.$day;
            $existing = DB::table('cost_entries')->where('source', 'usage')->where('source_id', $sid)->lockForUpdate()->first();
            if ($existing !== null) {
                DB::table('cost_entries')->where('id', $existing->id)->update([
                    'qty' => (float) $existing->qty + $qty, 'cost_units' => (float) $existing->cost_units + $units,
                    'cost_micros' => (int) $existing->cost_micros + $cost, 'occurred_at' => max((string) $existing->occurred_at, $at->toDateTimeString()),
                    'updated_at' => now(),
                ]);
                $this->touched[$existing->run_key] = true;

                return true;
            }

            return $this->insertEntry([
                'source' => 'usage', 'source_id' => $sid, 'company_id' => $cid, 'user_id' => (int) $r->user_id, 'at' => $at,
                'service' => (string) $r->service, 'action_key' => $map['action'], 'run_base' => $base, 'gap' => null, 'model' => null,
                'rate_key' => $map['rate'], 'rate_id' => $rate?->id, 'qty' => $qty, 'cost_units' => $units, 'cost_micros' => $cost,
                'priced' => $rate !== null, 'ref_type' => $meter, 'ref_id' => null, 'detail' => ['meter' => $meter],
            ]);
        }

        return $this->insertEntry([
            'source' => 'usage', 'source_id' => (string) $r->id, 'company_id' => $cid, 'user_id' => (int) $r->user_id, 'at' => $at,
            'service' => (string) $r->service, 'action_key' => $map['action'], 'run_base' => $base, 'gap' => null, 'model' => null,
            'rate_key' => $map['rate'], 'rate_id' => $rate?->id, 'qty' => $qty, 'cost_units' => $units, 'cost_micros' => $cost,
            'priced' => $rate !== null, 'ref_type' => $refType !== '' ? $refType : null, 'ref_id' => $refId !== '' ? $refId : null,
            'detail' => ['meter' => $meter, 'exempt' => (bool) $r->exempt],
        ]);
    }

    /** 存储：各服务每天 1 点报一次存量（MB），这里按当天的值记「这一天占的 G × 单价 ÷ 当月天数」 */
    public function ingestStorage(RateBook $book, Carbon $now): int
    {
        $day = $now->format('Y-m-d');
        $rate = $book->resolve('storage:disk', $now);
        $perCompany = [];
        foreach (DB::table('stock_report_values')->where('meter_key', 'storage_mb')->get(['company_id', 'value']) as $v) {
            $perCompany[(int) $v->company_id] = ($perCompany[(int) $v->company_id] ?? 0) + (int) $v->value;
        }
        $n = 0;
        foreach ($perCompany as $cid => $mb) {
            if ($cid <= 0 || $mb <= 0) {
                continue;
            }
            $gb = round($mb / 1024, 4);
            $units = round($gb / $now->daysInMonth, 6);
            $cost = $rate !== null ? (int) round($units * (int) $rate->unit_micros) : 0;
            $sid = 'storage:'.$cid.':'.$day;
            $base = 'storage:c'.$cid.':'.$day;
            $row = [
                'company_id' => $cid, 'user_id' => 0, 'occurred_at' => $now->toDateTimeString(), 'day' => $day, 'month' => $now->format('Ym'),
                'service' => 'storage', 'action_key' => 'storage', 'run_base' => $base, 'run_key' => $base, 'model' => null,
                'rate_key' => 'storage:disk', 'rate_id' => $rate?->id, 'qty' => $gb, 'cost_units' => $units, 'cost_micros' => $cost,
                'priced' => $rate !== null, 'ref_type' => 'storage_mb', 'ref_id' => null, 'detail' => json_encode(['mb' => $mb]), 'updated_at' => now(),
            ];
            if (DB::table('cost_entries')->where('source', 'storage')->where('source_id', $sid)->update($row) === 0
                && ! DB::table('cost_entries')->where('source', 'storage')->where('source_id', $sid)->exists()) {
                DB::table('cost_entries')->insert($row + ['source' => 'storage', 'source_id' => $sid, 'created_at' => now()]);
            }
            $this->touched[$base] = true;
            $n++;
        }

        return $n;
    }

    /**
     * 埋点上报的一笔成本（内部接口）。按 来源服务 + 幂等键 去重。
     *
     * @param  array<string, mixed>  $e
     */
    public function ingestEvent(array $e): bool
    {
        CostDefaults::ensure();
        $book = new RateBook;
        $at = isset($e['occurred_at']) ? Carbon::parse((string) $e['occurred_at']) : now();
        $rateKey = (string) $e['rate_key'];
        $rate = $book->resolve($rateKey, $at);
        $qty = (float) ($e['qty'] ?? 1);
        $cost = $rate !== null ? RateBook::costOf($rate, $at, 0, 0, 0, $qty)['cost'] : 0;
        $action = (string) ($e['action_key'] ?? '') !== '' ? (string) $e['action_key'] : ($rateKey === 'api:sms' ? 'sms_platform' : 'other_meter');
        $cid = (int) ($e['company_id'] ?? 0);
        $ok = DB::transaction(function () use ($e, $at, $rateKey, $rate, $qty, $cost, $action, $cid): bool {
            return $this->insertEntry([
                'source' => 'event', 'source_id' => mb_substr('evt:'.(string) $e['idempotency_key'], 0, 96), 'company_id' => $cid, // 幂等键全局唯一，不带服务名
                'user_id' => (int) ($e['user_id'] ?? 0), 'at' => $at, 'service' => (string) $e['service'], 'action_key' => $action,
                'run_base' => "{$action}:c{$cid}:".$at->format('Y-m-d'), 'gap' => null, 'model' => null, 'rate_key' => $rateKey, 'rate_id' => $rate?->id,
                'qty' => $qty, 'cost_units' => $qty, 'cost_micros' => $cost, 'priced' => $rate !== null,
                'ref_type' => isset($e['ref_type']) ? (string) $e['ref_type'] : null, 'ref_id' => isset($e['ref_id']) ? (string) $e['ref_id'] : null,
                'detail' => null,
            ]);
        });
        if ($ok) {
            $this->rebuildRuns(array_keys($this->touched));
            $this->touched = [];
        }

        return $ok;
    }

    /** @param array<string, mixed> $e */
    private function insertEntry(array $e): bool
    {
        /** @var Carbon $at */
        $at = $e['at'];
        $runKey = $this->runKeyFor($e['run_base'], $e['gap'], $at, (string) $e['source_id']);
        $now = now();
        $n = DB::table('cost_entries')->insertOrIgnore([
            'source' => $e['source'], 'source_id' => $e['source_id'], 'company_id' => $e['company_id'], 'user_id' => $e['user_id'],
            'occurred_at' => $at->toDateTimeString(), 'day' => $at->format('Y-m-d'), 'month' => $at->format('Ym'),
            'service' => mb_substr((string) $e['service'], 0, 48), 'action_key' => $e['action_key'], 'run_base' => mb_substr($e['run_base'], 0, 160),
            'run_key' => mb_substr($runKey, 0, 160), 'model' => $e['model'] !== null ? mb_substr((string) $e['model'], 0, 64) : null,
            'rate_key' => $e['rate_key'], 'rate_id' => $e['rate_id'], 'qty' => $e['qty'], 'cost_units' => $e['cost_units'],
            'tokens_in' => $e['tokens_in'] ?? 0, 'tokens_hit' => $e['tokens_hit'] ?? 0, 'tokens_out' => $e['tokens_out'] ?? 0,
            'cost_micros' => $e['cost_micros'], 'peak' => $e['peak'] ?? false, 'priced' => $e['priced'],
            'ref_type' => $e['ref_type'] !== null ? mb_substr((string) $e['ref_type'], 0, 48) : null,
            'ref_id' => $e['ref_id'] !== null ? mb_substr((string) $e['ref_id'], 0, 128) : null,
            'detail' => $e['detail'] !== null ? json_encode($e['detail'], JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($n > 0) {
            $this->touched[mb_substr($runKey, 0, 160)] = true;
        }

        return $n > 0;
    }

    /** 同一个 run_base 下，离上一笔不超过 gap 分钟的算同一次；gap 为 null 时整个 run_base 是一次 */
    private function runKeyFor(string $base, ?int $gap, Carbon $at, string $sourceId): string
    {
        if ($gap === null) {
            return $base;
        }
        $last = $this->lastRun[$base] ?? null;
        if ($last === null) {
            $row = DB::table('cost_entries')->where('run_base', $base)->orderByDesc('occurred_at')->first(['run_key', 'occurred_at']);
            $last = $row !== null ? [(string) $row->run_key, Carbon::parse((string) $row->occurred_at)] : null;
        }
        $key = ($last !== null && abs($at->diffInSeconds($last[1])) <= $gap * 60) ? $last[0] : $base.'#'.$sourceId;
        $this->lastRun[$base] = [$key, $at];

        return $key;
    }

    /**
     * 源头删行对账（最近 40 天）：AI 账本、计量账本里已经没有的行，明细删掉；按天合并的计量行按账本重新加总。
     * 只看游标以内（还没搬过来的不算）。返回删掉 / 改过的明细数。
     */
    public function reconcileDeleted(): int
    {
        $from = now()->subDays(40)->format('Y-m-d');
        $n = 0;
        // AI
        DB::table('cost_entries')->where('source', 'ai')->where('day', '>=', $from)->orderBy('id')->select(['id', 'source_id', 'run_key'])
            ->chunkById(1000, function ($rows) use (&$n): bool {
                $ids = [];
                foreach ($rows as $r) {
                    $ids[(int) $r->source_id] = $r;
                }
                $alive = $this->ai->existingIds(array_keys($ids));
                if ($alive === null) {
                    return false;
                }
                foreach (array_diff_key($ids, array_flip($alive)) as $gone) {
                    DB::table('cost_entries')->where('id', $gone->id)->delete();
                    $this->touched[$gone->run_key] = true;
                    $n++;
                }

                return true;
            });
        // 计量账本：逐行的
        $cursor = (int) $this->settings->get('cursor.usage', 0);
        DB::table('cost_entries')->where('source', 'usage')->where('day', '>=', $from)->where('source_id', 'not like', 'agg:%')->orderBy('id')
            ->select(['id', 'source_id', 'run_key'])->chunkById(1000, function ($rows) use (&$n): void {
                $ids = [];
                foreach ($rows as $r) {
                    $ids[(int) $r->source_id] = $r;
                }
                $alive = DB::table('usage_ledger')->whereIn('id', array_keys($ids))->pluck('id')->map(fn ($v) => (int) $v)->all();
                foreach (array_diff_key($ids, array_flip($alive)) as $gone) {
                    DB::table('cost_entries')->where('id', $gone->id)->delete();
                    $this->touched[$gone->run_key] = true;
                    $n++;
                }
            });
        // 计量账本：按天合并的，按账本重新加总（只加游标以内的行）
        $book = new RateBook;
        foreach (DB::table('cost_entries')->where('source', 'usage')->where('day', '>=', $from)->where('source_id', 'like', 'agg:%')
            ->get(['id', 'source_id', 'run_key', 'qty', 'company_id', 'day', 'rate_key', 'occurred_at']) as $e) {
            $parts = explode(':', (string) $e->source_id);
            if (count($parts) !== 4) {
                continue;
            }
            [, $meter, $cid, $day] = $parts;
            $sum = (float) DB::table('usage_ledger')->where('id', '<=', $cursor)->where('meter_key', $meter)->where('company_id', (int) $cid)
                ->where('created_at', '>=', $day.' 00:00:00')->where('created_at', '<=', $day.' 23:59:59')
                ->sum(DB::raw('CASE WHEN qty_input > 0 THEN qty_input ELSE qty END'));
            if (abs($sum - (float) $e->qty) < 0.0001) {
                continue;
            }
            if ($sum <= 0) {
                DB::table('cost_entries')->where('id', $e->id)->delete();
            } else {
                $at = Carbon::parse((string) $e->occurred_at);
                $rate = $book->resolve((string) $e->rate_key, $at);
                $cost = $rate !== null ? RateBook::costOf($rate, $at, 0, 0, 0, $sum)['cost'] : 0;
                DB::table('cost_entries')->where('id', $e->id)->update(['qty' => $sum, 'cost_units' => $sum, 'cost_micros' => $cost, 'updated_at' => now()]);
            }
            $this->touched[$e->run_key] = true;
            $n++;
        }

        return $n;
    }

    /** 最近 40 天里，point_events 已经没有了的扣点事实删掉 */
    private function pruneFacts(): int
    {
        $from = now()->subDays(40)->format('Y-m-d');
        $n = 0;
        DB::table('cost_points_facts')->where('day', '>=', $from)->where('source_id', 'like', 'pe:%')->orderBy('id')
            ->chunkById(1000, function ($rows) use (&$n): void {
                $ids = [];
                foreach ($rows as $r) {
                    $ids[(int) substr((string) $r->source_id, 3)] = (int) $r->id;
                }
                $alive = DB::table('point_events')->whereIn('id', array_keys($ids))->pluck('id')->map(fn ($v) => (int) $v)->all();
                $gone = array_values(array_diff_key($ids, array_flip($alive)));
                if ($gone !== []) {
                    $n += DB::table('cost_points_facts')->whereIn('id', $gone)->delete();
                }
            });

        return $n;
    }

    /**
     * 按明细重算这些动作的成本、数量和估算点数。
     *
     * @param  list<string>  $runKeys
     */
    public function rebuildRuns(array $runKeys): int
    {
        $runKeys = array_values(array_unique(array_filter($runKeys)));
        if ($runKeys === []) {
            return 0;
        }
        $actions = (new PriceCatalog)->all();
        $n = 0;
        foreach (array_chunk($runKeys, 300) as $chunk) {
            $aggs = DB::table('cost_entries')->whereIn('run_key', $chunk)->groupBy('run_key')
                ->selectRaw('run_key, MIN(company_id) as company_id, MIN(action_key) as action_key, MIN(service) as service, MIN(occurred_at) as started_at, MAX(occurred_at) as ended_at,
                    COUNT(*) as entries, SUM(qty) as qty, SUM(CAST(tokens_in AS SIGNED) - CAST(tokens_hit AS SIGNED) + CAST(tokens_out AS SIGNED)) as tokens, SUM(cost_micros) as cost, MIN(ref_type) as ref_type, MIN(ref_id) as ref_id')
                ->get();
            $forms = [];
            $buildSessions = [];
            foreach ($aggs as $a) {
                if ($a->action_key === 'ai_build' && $a->ref_type === 'gen_session') {
                    $buildSessions[] = (int) $a->ref_id;
                }
            }
            if ($buildSessions !== []) {
                $forms = $this->ai->formsBySession($buildSessions);
            }
            $now = now();
            foreach ($aggs as $a) {
                [$points, $basis] = self::estimatePoints($actions[$a->action_key] ?? null, (float) $a->qty, (int) $a->tokens, $a->action_key === 'ai_build' ? ($forms[(int) $a->ref_id] ?? null) : null);
                $start = Carbon::parse((string) $a->started_at);
                $row = [
                    'company_id' => (int) $a->company_id, 'action_key' => (string) $a->action_key, 'service' => (string) $a->service,
                    'month' => $start->format('Ym'), 'day' => $start->format('Y-m-d'), 'started_at' => (string) $a->started_at, 'ended_at' => (string) $a->ended_at,
                    'entries' => (int) $a->entries, 'qty' => (float) $a->qty, 'tokens' => max(0, (int) $a->tokens), 'cost_micros' => (int) $a->cost,
                    'points' => $points, 'points_basis' => mb_substr($basis, 0, 255), 'ref_type' => $a->ref_type, 'ref_id' => $a->ref_id, 'updated_at' => $now,
                ];
                if (DB::table('cost_runs')->where('run_key', $a->run_key)->update($row) === 0 && ! DB::table('cost_runs')->where('run_key', $a->run_key)->exists()) {
                    DB::table('cost_runs')->insert($row + ['run_key' => $a->run_key, 'created_at' => $now]);
                }
                $n++;
            }
            // 明细都删光了的「动作」也删掉
            $empty = array_values(array_diff($chunk, $aggs->pluck('run_key')->all()));
            if ($empty !== []) {
                DB::table('cost_runs')->whereIn('run_key', $empty)->delete();
            }
        }

        return $n;
    }

    /**
     * 按参考价目表估这一次该扣几点。
     *
     * @return array{0: float, 1: string}
     */
    public static function estimatePoints(?object $action, float $qty, int $tokens, ?int $forms): array
    {
        if ($action === null) {
            return [0.0, '价目表里没有这个动作'];
        }
        $p = (float) $action->points;

        return match ($action->basis) {
            'run' => (function () use ($action, $p, $tokens): array {
                $per = (int) ($action->extra_per ?? 0);
                $extra = 0.0;
                if ($per > 0 && $tokens > $per) {
                    $extra = ceil(($tokens - $per) / $per) * (float) $action->extra_points;
                    if ((float) $action->extra_max > 0) {
                        $extra = min($extra, (float) $action->extra_max);
                    }
                }

                return [$p + $extra, $extra > 0 ? "{$p} 点 + 超长 {$extra} 点（".number_format($tokens).' 词元）' : "{$p} 点/次"];
            })(),
            'form' => (function () use ($action, $p, $forms): array {
                $min = (float) $action->min_points;
                if ($forms === null || $forms <= 0) {
                    return [$min, "没读到表单数，按起步 {$min} 点"];
                }

                return [max($min, $p * $forms), "{$forms} 张表单 × {$p} 点（起步 {$min}）"];
            })(),
            'qty' => [round(max((float) $action->min_points, $p * $qty), 2), round($qty, 2).' '.$action->unit_label." × {$p} 点"],
            default => [0.0, '不扣点'],
        };
    }

    /**
     * 单价改了：从生效日起重算用到它的明细（模型兜底价的明细也会换成新加的模型价），再重算这些动作。
     *
     * @return array{entries: int, runs: int}
     */
    public function recomputeRate(string $rateKey, string $fromDay): array
    {
        $book = new RateBook;
        $model = str_starts_with($rateKey, 'model:') ? substr($rateKey, 6) : null;
        $q = DB::table('cost_entries')->where('day', '>=', $fromDay)->where(function ($w) use ($rateKey, $model): void {
            $w->where('rate_key', $rateKey);
            if ($model !== null && $model !== '_unknown') {
                $w->orWhere(fn ($x) => $x->where('model', $model)->where('rate_key', 'model:_unknown'));
            }
        });
        $n = 0;
        $runs = [];
        $q->orderBy('id')->chunkById(1000, function ($rows) use ($book, &$n, &$runs): void {
            foreach ($rows as $e) {
                $at = Carbon::parse((string) $e->occurred_at);
                $key = (string) $e->rate_key;
                $modelPriced = true;
                if ($e->source === 'ai' && str_starts_with($key, 'model:') && $e->model !== 'kimi-web-search') {
                    [$key, $modelPriced] = $book->modelKey((string) $e->model);
                }
                $rate = $book->resolve($key, $at);
                // 重新判定：AI 看模型有没有自己的单价（没有就用兜底价）；别的来源看这个单价键在那天有没有生效的价
                $priced = $modelPriced && $rate !== null;
                $miss = max(0, (int) $e->tokens_in - (int) $e->tokens_hit);
                $calc = $rate !== null ? RateBook::costOf($rate, $at, $miss, (int) $e->tokens_hit, (int) $e->tokens_out, (float) $e->cost_units) : ['cost' => 0, 'peak' => false];
                DB::table('cost_entries')->where('id', $e->id)->update([
                    'rate_key' => $key, 'rate_id' => $rate?->id, 'cost_micros' => $calc['cost'], 'peak' => $calc['peak'],
                    'priced' => $priced, 'updated_at' => now(),
                ]);
                $runs[$e->run_key] = true;
                $n++;
            }
        });
        $r = $this->rebuildRuns(array_keys($runs));
        Log::info('cost.recompute', ['rate_key' => $rateKey, 'from' => $fromDay, 'entries' => $n, 'runs' => $r]);

        return ['entries' => $n, 'runs' => $r];
    }

    /** 价目表改了某个动作的点数：重算这个动作从某天起的估算点数 */
    public function repriceAction(string $actionKey, string $fromDay): int
    {
        $keys = DB::table('cost_runs')->where('action_key', $actionKey)->where('day', '>=', $fromDay)->pluck('run_key')->all();

        return $this->rebuildRuns($keys);
    }

    /** 同步失败不影响别的：命令里用 */
    public function safeSync(): array
    {
        try {
            return $this->sync();
        } catch (Throwable $e) {
            Log::error('cost.sync_failed', ['error' => mb_substr($e->getMessage(), 0, 500)]);

            return ['error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }
}
