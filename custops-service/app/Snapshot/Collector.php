<?php

namespace App\Snapshot;

use App\Scoring\HealthStore;
use App\Scoring\RuleRepository;
use App\Sources\CircuitBreaker;
use App\Sources\Fanout;
use App\Sources\SourceRegistry;
use App\Support\Times;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 夜间快照（C1）：
 *   1. 名单：company `customer-stats/companies?after_id=&limit=200` 游标分页；company 不通时退回快照表里已有的企业（记 note）。
 *   2. 每一批（≤200 家）对列表要用的 8 个源（RowBuilder::SOURCES_FOR_LIST）并发调 `customer-stats?company_ids=`，单源 2s 超时，
 *      熔断打开的源直接跳过；某源这一批失败 → 这一批企业沿用上次快照里该源的条目，并在 data_gaps 里记上。
 *   3. 全部批次合完后按全平台分布、用当前生效的规则版本评分（Scorer + cs_score_rules），upsert cs_customer_snapshot，
 *      写 cs_metric_daily 与 cs_health_daily（X3：评分日快照，记规则版本）。
 * 单家刷新（refreshOne）走同一套，只是名单只有一家、分布用库里现有快照。
 */
final class Collector
{
    public function __construct(
        private readonly Fanout $fanout,
        private readonly SourceRegistry $sources,
        private readonly CircuitBreaker $breaker,
        private readonly RowBuilder $builder,
        private readonly Scorer $scorer,
        private readonly RuleRepository $rules,
        private readonly HealthStore $health,
    ) {
    }

    /**
     * @param list<int>|null $only 只跑这些企业（命令行 --company=）；null = 全量
     * @return array{run_id: int, companies: int, failed_sources: array<string, int>, note: ?string}
     */
    public function run(string $trigger = 'nightly', ?array $only = null): array
    {
        $now = Times::now();
        $runId = (int) DB::table('cs_snapshot_runs')->insertGetId([
            'trigger' => $trigger, 'status' => 'running', 'started_at' => Times::db($now),
            'created_at' => Times::db($now), 'updated_at' => Times::db($now),
        ]);
        $failed = [];
        $note = null;
        $rows = [];
        try {
            foreach ($this->batches($only, $note) as $metas) {
                foreach ($this->collectBatch($metas, $failed) as $cid => $row) {
                    $rows[$cid] = $row;
                }
            }
            $this->persist($rows, $this->population($rows));
            DB::table('cs_snapshot_runs')->where('id', $runId)->update([
                'status' => 'done', 'finished_at' => Times::db(Times::now()), 'companies' => count($rows),
                'failed_sources' => json_encode($failed), 'note' => $note, 'updated_at' => Times::db(Times::now()),
            ]);
        } catch (Throwable $e) {
            DB::table('cs_snapshot_runs')->where('id', $runId)->update([
                'status' => 'failed', 'finished_at' => Times::db(Times::now()), 'companies' => count($rows),
                'failed_sources' => json_encode($failed), 'note' => mb_substr('exception: '.class_basename($e), 0, 200), 'updated_at' => Times::db(Times::now()),
            ]);
            Log::error('custops.snapshot_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            throw $e;
        }

        return ['run_id' => $runId, 'companies' => count($rows), 'failed_sources' => $failed, 'note' => $note];
    }

    /**
     * 单家刷新（详情页「刷新」、没有快照时的概况）。企业在 company 名单里查不到、快照里也没有 → 返回 null。
     *
     * @return array<string, mixed>|null 刷新后的快照行（库里的形状）
     */
    public function refreshOne(int $companyId): ?array
    {
        $meta = null;
        $res = $this->fanout->fetch(['list' => ['service' => 'company', 'rel' => '/companies', 'query' => ['after_id' => $companyId - 1, 'limit' => 1]]]);
        if ($res['list']['status'] === Fanout::OK) {
            foreach ((array) ($res['list']['data']['items'] ?? []) as $it) {
                if (is_array($it) && (int) ($it['id'] ?? 0) === $companyId) {
                    $meta = $it;
                }
            }
            if ($meta === null) {
                return null;   // company 明确说没有这家
            }
        }
        $prev = DB::table('cs_customer_snapshot')->where('company_id', $companyId)->first();
        if ($meta !== null && self::isGoneSandbox($meta)) {
            $this->markGone([$companyId]);   // 已拆的沙箱：不再采集、不再记每日统计，只回库里留着的那行

            return $prev ? array_merge((array) $prev, ['company_status' => 'cancelled']) : null;
        }
        if ($meta === null) {
            if ($prev === null) {
                return null;
            }
            $meta = $this->metaFromRow((array) $prev);
        }
        $failed = [];
        $rows = $this->collectBatch([$companyId => $meta], $failed);
        // 分布：库里现有快照（不含本家）+ 本家
        $pop = ['records_30d' => [], 'ai_points_month' => []];
        $others = DB::table('cs_customer_snapshot')->where('company_id', '<>', $companyId)
            ->where(fn ($q) => $q->whereNull('hidden_kind')->orWhere('hidden_kind', '<>', 'sandbox'));   // 沙箱不参与分位
        foreach ($others->get(['records_30d', 'ai_points_month']) as $r) {
            foreach ($pop as $k => $_) {
                if ($r->{$k} !== null) {
                    $pop[$k][] = (float) $r->{$k};
                }
            }
        }
        foreach ($rows as $row) {
            if ($row['hidden_kind'] === 'sandbox') {
                continue;
            }
            foreach ($pop as $k => $_) {
                if ($row[$k] !== null) {
                    $pop[$k][] = (float) $row[$k];
                }
            }
        }
        foreach ($pop as $k => $v) {
            sort($pop[$k]);
        }
        $this->persist($rows, $pop);
        $r = DB::table('cs_customer_snapshot')->where('company_id', $companyId)->first();

        return $r ? (array) $r : null;
    }

    // ---------------------------------------------------------------------------------------------

    /**
     * @param list<int>|null $only
     * @return iterable<array<int, array<string, mixed>>> 每批：企业号 => 名单项
     */
    private function batches(?array $only, ?string &$note): iterable
    {
        $size = (int) config('custops.snapshot.batch', 200);
        $after = 0;
        $listOk = true;
        while (true) {
            $res = $this->fanout->fetch(['list' => ['service' => 'company', 'rel' => '/companies', 'query' => ['after_id' => $after, 'limit' => $size]]],
                (float) config('custops.http.snapshot_timeout', 2.0));
            if ($res['list']['status'] !== Fanout::OK) {
                $listOk = false;
                break;
            }
            $items = array_values(array_filter((array) ($res['list']['data']['items'] ?? []), fn ($it) => is_array($it) && (int) ($it['id'] ?? 0) > 0));
            $batch = [];
            $gone = [];
            foreach ($items as $it) {
                $cid = (int) $it['id'];
                if (self::isGoneSandbox($it)) {
                    $gone[] = $cid;
                    continue;
                }
                if ($only === null || in_array($cid, $only, true)) {
                    $batch[$cid] = $it;
                }
            }
            $this->markGone($gone);
            if ($batch !== []) {
                yield $batch;
            }
            $next = $res['list']['data']['next_after_id'] ?? null;
            if ($items === [] || ! is_numeric($next) || (int) $next <= $after) {
                return;
            }
            $after = (int) $next;
        }
        if (! $listOk) {
            // 名单拿不到：用快照里已有的企业（名称等沿用上次）
            $note = $after === 0 ? 'company_list_unavailable' : 'company_list_partial';
            $q = DB::table('cs_customer_snapshot')->where('company_id', '>', $after)->orderBy('company_id')
                ->where(fn ($w) => $w->whereNull('hidden_kind')->orWhere('hidden_kind', '<>', 'sandbox')->orWhere('company_status', '<>', 'cancelled'));
            if ($only !== null) {
                $q->whereIn('company_id', $only);
            }
            foreach ($q->get()->chunk($size) as $chunk) {
                $batch = [];
                foreach ($chunk as $r) {
                    $batch[(int) $r->company_id] = $this->metaFromRow((array) $r);
                }
                yield $batch;
            }
        }
    }

    /**
     * @param array<int, array<string, mixed>> $metas
     * @param array<string, int> $failed
     * @return array<int, array<string, mixed>> 企业号 => RowBuilder 行（未评分）
     */
    private function collectBatch(array $metas, array &$failed): array
    {
        $ids = array_keys($metas);
        $calls = [];
        foreach (RowBuilder::SOURCES_FOR_LIST as $svc) {
            $calls[$svc] = ['service' => $svc, 'rel' => '', 'query' => ['company_ids' => implode(',', $ids)]];
        }
        $res = $this->fanout->fetch($calls, (float) config('custops.http.snapshot_timeout', 2.0));
        $this->breaker->forget();

        $prev = [];
        foreach (DB::table('cs_customer_snapshot')->whereIn('company_id', $ids)->get(['company_id', 'raw']) as $r) {
            $prev[(int) $r->company_id] = is_string($r->raw) ? (array) json_decode($r->raw, true) : [];
        }

        $rows = [];
        foreach ($metas as $cid => $meta) {
            $raw = [];
            $gaps = [];
            foreach (RowBuilder::SOURCES_FOR_LIST as $svc) {
                $r = $res[$svc];
                $entry = null;
                if ($r['status'] === Fanout::OK) {
                    $e = $r['data']['companies'][(string) $cid] ?? ($r['data']['companies'][$cid] ?? null);
                    $entry = is_array($e) ? $e : null;
                    if ($entry === null) {
                        $gaps[] = $svc;
                    }
                } elseif ($r['status'] !== Fanout::NOT_CONFIGURED) {
                    $gaps[] = $svc;
                }
                if ($entry === null && $r['status'] !== Fanout::NOT_CONFIGURED) {
                    // 本次没取到：沿用上次的条目（列表不至于一夜之间全变「—」），data_gaps 照记
                    $old = $prev[$cid][$svc] ?? null;
                    $entry = is_array($old) ? $old : null;
                }
                $raw[$svc] = $entry;
            }
            $rows[$cid] = $this->builder->build($cid, $meta, $raw, $gaps);
        }
        foreach (RowBuilder::SOURCES_FOR_LIST as $svc) {
            if (! in_array($res[$svc]['status'], [Fanout::OK, Fanout::NOT_CONFIGURED], true)) {
                $failed[$svc] = ($failed[$svc] ?? 0) + 1;
            }
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{records_30d: list<float>, ai_points_month: list<float>}
     */
    private function population(array $rows): array
    {
        $pop = ['records_30d' => [], 'ai_points_month' => []];
        foreach ($rows as $row) {
            if ($row['hidden_kind'] === 'sandbox') {
                continue;   // 沙箱（伙伴试装、市场审核、AI 试用间）不参与真客户的分位
            }
            foreach ($pop as $k => $_) {
                if ($row[$k] !== null) {
                    $pop[$k][] = (float) $row[$k];
                }
            }
        }
        foreach ($pop as $k => $_) {
            sort($pop[$k]);
        }

        return $pop;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array{records_30d: list<float>, ai_points_month: list<float>} $pop
     */
    private function persist(array $rows, array $pop): void
    {
        $now = Times::now();
        $day = $now->toDateString();
        $active = $this->rules->active();
        foreach ($rows as $cid => $row) {
            $s = $this->scorer->score($row, $pop, $now, $active['config'], $active['version']);
            $vals = $s;
            foreach (['risk_reasons', 'follower_names', 'data_gaps', 'raw', 'score_parts'] as $k) {
                $vals[$k] = json_encode($s[$k] ?? [], JSON_UNESCAPED_UNICODE);
            }
            $vals['snapshot_date'] = $day;
            $vals['snapshot_at'] = Times::db($now);
            $vals['updated_at'] = Times::db($now);
            unset($vals['company_id']);
            DB::transaction(function () use ($cid, $vals, $s, $day, $now): void {
                if (DB::table('cs_customer_snapshot')->where('company_id', $cid)->exists()) {
                    DB::table('cs_customer_snapshot')->where('company_id', $cid)->update($vals);
                } else {
                    DB::table('cs_customer_snapshot')->insert($vals + ['company_id' => $cid, 'created_at' => Times::db($now)]);
                }
                foreach (['storage_mb', 'records_total', 'records_30d', 'ai_points_month', 'members_total', 'active_days_30d', 'health_score'] as $m) {
                    DB::table('cs_metric_daily')->updateOrInsert(
                        ['company_id' => $cid, 'metric' => $m, 'day' => $day],
                        ['value' => $s[$m], 'updated_at' => Times::db($now), 'created_at' => Times::db($now)]
                    );
                }
                $this->health->put((int) $cid, $s, $day, $now);
            });
        }
    }

    /** 已拆的沙箱：名单上标着沙箱、企业已注销。真客户注销的不算。 @param array<string, mixed> $meta */
    private static function isGoneSandbox(array $meta): bool
    {
        return ($meta['is_sandbox'] ?? false) === true && strtolower((string) ($meta['status'] ?? '')) === 'cancelled';
    }

    /** 留着的旧行标成已注销，免得名单取不到时又按旧行去采集。旧行、旧的每日统计都不删。 @param list<int> $ids */
    private function markGone(array $ids): void
    {
        if ($ids !== []) {
            DB::table('cs_customer_snapshot')->whereIn('company_id', $ids)
                ->where(fn ($q) => $q->where('company_status', '<>', 'cancelled')->orWhereNull('hidden_kind'))
                ->update(['company_status' => 'cancelled', 'hidden_kind' => 'sandbox']);
        }
    }

    /** @param array<string, mixed> $r 快照行 → 名单项的形状 */
    private function metaFromRow(array $r): array
    {
        return RowBuilder::metaFromRow($r);
    }
}
