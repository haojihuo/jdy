<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\S;
use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 评分计算（P4 §1、§8.2）。
 *   - daily()：每天按 ACTIVE 模型重算「指标 → 维度 → base」，套衰减重算 B、P，写快照 / current / 变动流水 / 百分位；同日可重跑（覆盖写）。
 *   - refresh()：奖惩事件写入或撤销时即时刷新 current（base 用最近一次日结的值）。
 *   - compute()：纯计算，不落库（试算、伙伴端拆解都用它）。
 * 评分单位是「身份」（伙伴 × 角色），主体级事件（scope = PARTNER）写到该主体的所有身份。
 */
class ScoreEngine
{
    /** 参与评分的身份状态（Z14）：终态与申请中不算 */
    public const LIVE = ['ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING'];

    public function __construct(
        private readonly Models $models,
        private readonly Settings $settings,
        private readonly Relations $relations,
    ) {}

    /** @return list<object> 参与评分的身份 */
    public function liveMemberships(?string $roleCode = null): array
    {
        return DB::table('pt_memberships')->whereIn('status', self::LIVE)->whereNotNull('activated_at')
            ->when($roleCode !== null, fn ($q) => $q->where('role_type_code', $roleCode))
            ->orderBy('id')->get()->all();
    }

    public function membershipRow(int $mid): ?object
    {
        return DB::table('pt_memberships')->where('id', $mid)->first();
    }

    /** 新入驻：建 current = 初始分 70，保护期起点 = activated_at */
    public function init(object $m): void
    {
        if (DB::table('ps_score_current')->where('membership_id', $m->id)->exists()) {
            return;
        }
        $cfg = $this->models->config($this->models->active((string) $m->role_type_code));
        $init = (float) ($cfg['initial'] ?? 70);
        $activated = S::parse($m->activated_at) ?? S::now();
        DB::table('ps_score_current')->insertOrIgnore([
            'membership_id' => $m->id, 'subject_id' => $m->subject_id, 'role_code' => $m->role_type_code,
            'base' => $init, 'bonus' => 0, 'penalty' => 0, 'total' => $init, 'band' => Formula::band($init, $cfg['bands']),
            'protected' => true, 'protection_until' => $activated->addDays((int) ($cfg['protect_days'] ?? 90)),
            'model_version' => (int) $this->models->active((string) $m->role_type_code)->version, 'last_reason' => 'INIT', 'updated_at' => now(),
        ]);
        DB::table('ps_score_changes')->insert(['membership_id' => $m->id, 'before' => null, 'after' => $init, 'cause' => 'INIT', 'ref_id' => null, 'created_at' => now()]);
    }

    // ================================================================ 计算

    /**
     * 纯计算。$cfg 为空用该角色生效模型。
     *
     * @return array{base:float, bonus:float, penalty:float, total:float, band:string, dims:list<array>, counts:array, protected:bool, protection_until:?string, model_version:int, metrics:array}
     */
    public function compute(object $m, ?array $cfg = null, ?int $modelVersion = null): array
    {
        $model = $this->models->active((string) $m->role_type_code);
        $cfg ??= $this->models->config($model);
        $modelVersion ??= (int) $model->version;
        $prior = (float) ($cfg['prior'] ?? 70);
        $now = S::now();
        $activated = S::parse($m->activated_at) ?? $now;
        $partnerCompany = $m->company_id !== null ? (int) $m->company_id : null;
        $related = $partnerCompany ? $this->relations->relatedWeights($partnerCompany) : [];

        $counts = $this->counts($m, $related, $now);
        $dims = [];
        $metrics = [];
        foreach ((array) $cfg['dims'] as $d) {
            $applicable = ! empty($d['enabled']) && (float) $d['weight'] > 0;
            $sv = 0.0;
            $s = 0.0;
            $inds = [];
            foreach ((array) ($d['indicators'] ?? []) as $ind) {
                if (empty($ind['enabled']) || (float) $ind['weight'] <= 0) {
                    continue;
                }
                $window = (int) ($ind['window_days'] ?? 0) ?: (int) ($d['window_days'] ?? 90);
                [$raw, $n] = $this->indicatorRaw($m, $ind, $now->subDays($window), $now, $related, $counts, $activated);
                $uRaw = $this->normalize($ind, $raw);
                // 防「秒拒刷答复率」：近 90 天拒绝率 > 80% 且样本 ≥ 10 → r1 封顶 70（P4 §6.2）
                if ($ind['code'] === 'r1' && $uRaw > 70) {
                    [$rejRate, $rejN] = $this->avgFact((int) $m->subject_id, (int) $m->id, 'RESP_REJECT', $now->subDays(90), $now);
                    if ($rejN >= 10 && $rejRate > 80) {
                        $uRaw = 70;
                    }
                }
                $u = $raw === null ? $prior : Formula::shrink($uRaw, $n, (int) ($ind['n_min'] ?? 0), $prior);
                $sv += (float) $ind['weight'];
                $s += (float) $ind['weight'] * $u;
                $row = ['code' => $ind['code'], 'name' => $ind['name'], 'weight' => (float) $ind['weight'], 'raw' => $raw === null ? null : round($raw, 4), 'unit' => $ind['unit'] ?? null,
                    'sample_n' => $n, 'norm' => round($u, 2), 'good' => $ind['good'] ?? null, 'bad' => $ind['bad'] ?? null, 'x_good' => $ind['x_good'] ?? null,
                    'shrunk' => $raw !== null && (int) ($ind['n_min'] ?? 0) > 0 && $n < (int) $ind['n_min'] * 3, 'u_raw' => round($uRaw, 2)];
                $inds[] = $row;
                $metrics[$ind['code']] = $row;
            }
            $score = $sv > 0 ? $s / $sv : $prior;
            $dims[] = ['code' => $d['code'], 'name' => $d['name'], 'weight' => (float) $d['weight'], 'applicable' => $applicable, 'score' => round($score, 2), 'indicators' => $inds];
        }
        $base = round(Formula::base($dims, $prior), 2);
        $sumW = array_sum(array_map(fn ($d) => $d['applicable'] ? $d['weight'] : 0, $dims)) ?: 1;
        foreach ($dims as &$d) {
            $d['contribution'] = $d['applicable'] ? round($d['weight'] * $d['score'] / $sumW, 2) : 0.0;
        }
        unset($d);
        [$bonus, $penalty] = $this->eventSums($m);
        $total = Formula::total($base, $bonus, $penalty, (float) ($cfg['b_max'] ?? 10));

        $protectUntil = $activated->addDays((int) ($cfg['protect_days'] ?? 90));
        $exit = (array) ($cfg['protect_exit'] ?? ['clients' => 5, 'reviews' => 3]);
        $protected = $now < $protectUntil && ! ($counts['effective_clients'] >= (int) ($exit['clients'] ?? 5) && $counts['reviews'] >= (int) ($exit['reviews'] ?? 3));

        return [
            'base' => $base, 'bonus' => round(min($bonus, (float) ($cfg['b_max'] ?? 10)), 2), 'penalty' => round($penalty, 2), 'total' => $total,
            'band' => Formula::band($total, (array) $cfg['bands']), 'dims' => $dims, 'counts' => $counts, 'protected' => $protected,
            'protection_until' => $protected ? $protectUntil->toIso8601String() : null, 'model_version' => $modelVersion, 'metrics' => $metrics,
        ];
    }

    private function normalize(array $ind, ?float $raw): float
    {
        if ($raw === null) {
            return 0.0;
        }

        return match ($ind['scale'] ?? 'LINEAR') {
            'LOG' => Formula::log($raw, (float) ($ind['x_good'] ?? 1)),
            'RAW' => Formula::clamp($raw, 0, 100),
            default => Formula::linear($raw, (float) ($ind['good'] ?? 100), (float) ($ind['bad'] ?? 0)),
        };
    }

    /** @return array{0:?float, 1:int} [原始值, 样本数]；没有数据返回 [null, 0] → 取 prior */
    private function indicatorRaw(object $m, array $ind, CarbonImmutable $from, CarbonImmutable $to, array $related, array $counts, CarbonImmutable $activated): array
    {
        $sid = (int) $m->subject_id;
        $mid = (int) $m->id;
        $fact = (string) ($ind['fact'] ?? '');
        switch ($ind['agg']) {
            case 'AVG':
                [$v, $n] = $this->avgFact($sid, $mid, $fact, $from, $to);

                return $n > 0 ? [$v, $n] : [null, 0];
            case 'MEDIAN':
                $xs = $this->facts($sid, $mid, $fact, $from, $to)->pluck('value')->map(fn ($x) => (float) $x)->all();

                return $xs === [] ? [null, 0] : [Formula::median($xs), count($xs)];
            case 'COUNT':
                $q = $this->facts($sid, $mid, $fact, $from, $to);
                $n = $q->count();

                return $n === 0 ? [null, 0] : [(float) $q->pluck('ref_id')->unique()->count(), $n];
            case 'SUM':
                $q = $this->facts($sid, $mid, $fact, $from, $to);
                $n = $q->count();

                return $n === 0 ? [null, 0] : [(float) $q->sum('value'), $n];
            case 'LATEST':
                $q = $this->facts($sid, $mid, $fact, $from, $to);
                $n = $q->count();

                return $n === 0 ? [null, 0] : [(float) $q->sortByDesc('occurred_at')->first()->value, $n];
            case 'REVIEW_BAYES':
                return $counts['reviews'] === 0 ? [null, 0] : [(float) $counts['stars'], $counts['reviews']];
            case 'COMPLAINT_RATE':
                $upheld = $this->upheldComplaints($sid, $from, null);
                $clients = $counts['effective_clients'];
                if ($clients === 0 && $upheld === 0) {
                    return [null, 0];
                }

                return [100 * $upheld / max($clients, 5), max($clients, $upheld)];
            case 'VIOLATIONS':
                $general = $this->upheldComplaints($sid, $from, ['GENERAL']) + $this->eventCount($sid, 'VIOLATION_GENERAL', $from);
                $severe = $this->upheldComplaints($sid, $from, ['SEVERE']) + $this->eventCount($sid, 'VIOLATION_SEVERE', $from);
                $months = (int) floor($activated->diffInDays($to) / 30);
                $raw = $severe > 0 || $general >= 2 ? 0.0 : ($general === 1 ? 50.0 : 100.0);

                return $months === 0 && $raw === 100.0 ? [null, 0] : [$raw, max(1, $months)];
            case 'TENURE':
                $months = $activated->diffInDays($to) / 30;

                return [round($months, 2), (int) floor($months)];
            case 'ACTIVE_DAYS':
                if ($m->company_id === null || ! Schema::hasTable('pt_activity_days')) {
                    return [null, 0];
                }
                $start = $activated > $from ? $activated : $from;
                $work = S::workdaysBetween($start, $to);
                if ($work <= 0) {
                    return [null, 0];
                }
                $days = DB::table('pt_activity_days')->where('company_id', $m->company_id)->where('day', '>=', $start->toDateString())->distinct()->count('day');

                return [min(100, 100 * $days / $work), $work];
            case 'EFFECTIVE_CLIENTS':
                return $counts['effective_clients'] === 0 ? [null, 0] : [(float) $counts['effective_clients'], $counts['effective_clients']];
        }

        return [null, 0];
    }

    /** 事实查询：本身份或主体级（membership_id 为空）、只算 counted */
    private function facts(int $sid, int $mid, string $type, CarbonImmutable $from, CarbonImmutable $to)
    {
        return DB::table('ps_facts')->where('subject_id', $sid)->where('fact_type', $type)->where('counted', true)
            ->where(fn ($q) => $q->where('membership_id', $mid)->orWhereNull('membership_id'))
            ->whereBetween('occurred_at', [$from, $to])->get(['value', 'ref_id', 'occurred_at']);
    }

    /** @return array{0:float, 1:int} */
    private function avgFact(int $sid, int $mid, string $type, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->facts($sid, $mid, $type, $from, $to);

        return [$rows->count() ? (float) $rows->avg('value') : 0.0, $rows->count()];
    }

    private function upheldComplaints(int $sid, CarbonImmutable $from, ?array $severities): int
    {
        return DB::table('ps_complaints')->where('subject_id', $sid)->whereIn('ruling', ['UPHELD', 'PARTIAL'])
            ->whereNotIn('status', ['WITHDRAWN'])->where('ruled_at', '>=', $from)
            ->whereNotExists(fn ($q) => $q->from('ps_penalties')->whereColumn('ps_penalties.source_ref', 'ps_complaints.complaint_no')->where('ps_penalties.status', 'REVOKED'))
            ->when($severities !== null, fn ($q) => $q->whereIn('severity', $severities))->count();
    }

    private function eventCount(int $sid, string $type, CarbonImmutable $from): int
    {
        return DB::table('ps_score_events')->where('subject_id', $sid)->where('type_code', $type)->whereIn('status', ['ACTIVE', 'APPEALING'])->where('created_at', '>=', $from)->count();
    }

    /** 计数：有效客户（非关联、有真实服务记录）、有效评价份数、贝叶斯星级、投诉计数 */
    public function counts(object $m, array $related, CarbonImmutable $now): array
    {
        $sid = (int) $m->subject_id;
        $from90 = $now->subDays(90);
        $links = DB::table('ps_service_links')->where('subject_id', $sid)
            ->where(fn ($q) => $q->where('status', 'ACTIVE')->orWhere('ended_at', '>=', $from90))->get();
        $clients = [];
        foreach ($links as $l) {
            if (($related[(int) $l->client_company_id] ?? 1.0) <= 0.0) {
                continue; // 关联企业不算有效客户（P4 §6.2）
            }
            if ($l->ref_type === 'DELEGATION' ? (int) $l->submissions >= 1 : ServiceLinks::rounds($l) >= 3) {
                $clients[(int) $l->client_company_id] = true;
            }
        }
        $stars = Reviews::aggregate($sid, $related, $now);

        return [
            'effective_clients' => count($clients),
            'reviews' => $stars['shares'],
            'review_count' => $stars['count'],
            'stars' => $stars['bayes'],
            'stars_avg' => $stars['avg'],
            'complaints_upheld_90d' => $this->upheldComplaints($sid, $from90, null),
            'complaints_general_365d' => $this->upheldComplaints($sid, $now->subDays(365), ['GENERAL', 'SEVERE']),
        ];
    }

    /** @return array{0:float, 1:float} [B 加分合计（未封顶）, P 扣分合计]，含衰减 */
    public function eventSums(object $m): array
    {
        $now = S::now();
        $bonus = 0.0;
        $penalty = 0.0;
        foreach ($this->eventsFor($m) as $e) {
            $v = (float) $e->points * self::decayOf($e, $now);
            $v > 0 ? $bonus += $v : $penalty += -$v;
        }

        return [$bonus, $penalty];
    }

    /** 当前计入的事件：本身份 + 主体级（membership_id 为空）；撤销、待审批的不算 */
    public function eventsFor(object $m)
    {
        return DB::table('ps_score_events')->whereIn('status', ['ACTIVE', 'APPEALING'])
            ->where(fn ($q) => $q->where('membership_id', $m->id)->orWhere(fn ($q2) => $q2->whereNull('membership_id')->where('subject_id', $m->subject_id)))
            ->get();
    }

    public static function decayOf(object $e, CarbonImmutable $now): float
    {
        $full = S::parse($e->full_until);
        $end = S::parse($e->decay_until);
        if ($full === null || $now <= $full) {
            return 1.0;
        }
        if ($end === null || $now >= $end) {
            return 0.0;
        }
        $span = max(1, $end->getTimestamp() - $full->getTimestamp());

        return Formula::clamp(1 - ($now->getTimestamp() - $full->getTimestamp()) / $span, 0, 1);
    }

    // ================================================================ 落库

    /** 事件写入 / 撤销后即时刷新（base 沿用最近一次日结） */
    public function refresh(int $mid, string $cause, ?string $ref = null): ?array
    {
        $m = $this->membershipRow($mid);
        if ($m === null) {
            return null;
        }
        $this->init($m);
        $cur = DB::table('ps_score_current')->where('membership_id', $mid)->first();
        $cfg = $this->models->config($this->models->active((string) $m->role_type_code));
        [$bonus, $penalty] = $this->eventSums($m);
        $bMax = (float) ($cfg['b_max'] ?? 10);
        $total = Formula::total((float) $cur->base, $bonus, $penalty, $bMax);
        $band = Formula::band($total, (array) $cfg['bands']);
        DB::table('ps_score_current')->where('membership_id', $mid)->update([
            'bonus' => round(min($bonus, $bMax), 2), 'penalty' => round($penalty, 2), 'total' => $total, 'band' => $band, 'last_reason' => $cause, 'updated_at' => now(),
        ]);
        if (abs((float) $cur->total - $total) >= 0.005) {
            DB::table('ps_score_changes')->insert(['membership_id' => $mid, 'before' => $cur->total, 'after' => $total, 'cause' => $cause, 'ref_id' => $ref, 'created_at' => now()]);
            $this->emitChanged($m, (float) $cur->total, $total, (string) $cur->band, $band, $cause);
        }

        return ['total' => $total, 'band' => $band];
    }

    /** 主体级刷新（主体的所有在世身份） */
    public function refreshSubject(int $sid, string $cause, ?string $ref = null): void
    {
        foreach (DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', self::LIVE)->pluck('id') as $mid) {
            $this->refresh((int) $mid, $cause, $ref);
        }
    }

    /** 日结一个身份 */
    public function persistDaily(object $m, string $date): array
    {
        $this->init($m);
        $r = $this->compute($m);
        $cur = DB::table('ps_score_current')->where('membership_id', $m->id)->first();
        foreach ($r['metrics'] as $code => $row) {
            DB::table('ps_metric_daily')->updateOrInsert(['membership_id' => $m->id, 'stat_date' => $date, 'metric_code' => $code],
                ['raw_value' => $row['raw'], 'sample_n' => $row['sample_n'], 'norm_value' => $row['norm']]);
        }
        $dims = array_map(fn ($d) => ['code' => $d['code'], 'score' => $d['score'], 'weight' => $d['weight'], 'applicable' => $d['applicable']], $r['dims']);
        $counts = $r['counts'] + ['ind_raw' => array_map(fn ($x) => $x['raw'], $r['metrics']), 'ind_n' => array_map(fn ($x) => $x['sample_n'], $r['metrics'])];
        DB::table('ps_score_snapshots')->updateOrInsert(['membership_id' => $m->id, 'stat_date' => $date], [
            'subject_id' => $m->subject_id, 'role_code' => $m->role_type_code, 'model_version' => $r['model_version'],
            'base' => $r['base'], 'bonus' => $r['bonus'], 'penalty' => $r['penalty'], 'total' => $r['total'], 'band' => $r['band'],
            'dims' => S::json($dims), 'counts' => S::json($counts), 'protected' => $r['protected'], 'created_at' => now(),
        ]);
        DB::table('ps_score_current')->where('membership_id', $m->id)->update([
            'base' => $r['base'], 'bonus' => $r['bonus'], 'penalty' => $r['penalty'], 'total' => $r['total'], 'band' => $r['band'],
            'protected' => $r['protected'], 'protection_until' => $r['protection_until'], 'model_version' => $r['model_version'], 'last_reason' => 'DAILY', 'updated_at' => now(),
        ]);
        if ($cur !== null && abs((float) $cur->total - $r['total']) >= 0.005) {
            DB::table('ps_score_changes')->insert(['membership_id' => $m->id, 'before' => $cur->total, 'after' => $r['total'], 'cause' => 'DAILY', 'ref_id' => $date, 'created_at' => now()]);
            $this->emitChanged($m, (float) $cur->total, $r['total'], (string) $cur->band, $r['band'], 'DAILY');
        }

        return $r;
    }

    /** 全量日结（可重跑）。@return int 处理的身份数 */
    public function daily(?string $date = null, ?int $onlyMid = null): int
    {
        $date ??= Clock::today();
        $n = 0;
        $byRole = [];
        foreach ($this->liveMemberships() as $m) {
            if ($onlyMid !== null && (int) $m->id !== $onlyMid) {
                continue;
            }
            $r = $this->persistDaily($m, $date);
            $byRole[(string) $m->role_type_code][(int) $m->id] = $r['total'];
            $n++;
        }
        // 百分位：同角色里低于自己的比例
        if ($onlyMid === null) {
            foreach ($byRole as $totals) {
                $all = array_values($totals);
                $cnt = count($all);
                foreach ($totals as $mid => $t) {
                    $below = count(array_filter($all, fn ($x) => $x < $t));
                    DB::table('ps_score_snapshots')->where('membership_id', $mid)->where('stat_date', $date)->update(['percentile' => $cnt > 1 ? round(100 * $below / ($cnt - 1), 2) : 100]);
                }
            }
        }

        return $n;
    }

    private function emitChanged(object $m, float $before, float $after, string $fromBand, string $toBand, string $cause): void
    {
        $uid = 'partner.score.changed:'.$m->id.':'.microtime(true).':'.mt_rand();
        \App\Modules\Core\Events\PartnerEvents::emit('partner.score.changed', ['subject_id' => (int) $m->subject_id, 'membership_id' => (int) $m->id, 'before' => $before, 'total' => $after, 'band' => $toBand, 'cause' => $cause], $uid);
        if ($fromBand !== $toBand) {
            \App\Modules\Core\Events\PartnerEvents::emit('partner.band.changed', ['subject_id' => (int) $m->subject_id, 'membership_id' => (int) $m->id, 'from' => $fromBand, 'to' => $toBand], 'partner.band.changed:'.$m->id.':'.microtime(true).':'.mt_rand());
        }
    }
}
