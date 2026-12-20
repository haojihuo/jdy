<?php

namespace App\Billing\Cost;

use App\Billing\Support\Accounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 核算：成本 ↔ 点数 → 毛利，按 企业 / 套餐 / 动作 / 服务 / 模型 / 日 / 月 汇总。全部只读。
 *
 * 口径（页面上也这样写）：
 *  - 点数收入 = 扣的点数 × 每点折合（设置里，默认 0.07 元 = 最低卖价）。统一点数上线前，点数按参考价目表估；上线后用扣点流水。
 *    只算收费企业；平台企业、内部无限版、沙箱不收费，点数收入记 0。
 *  - 变动成本 = 模型 + 第三方接口（用一次花一次的钱）；存储单列；固定成本（服务器、CDN……）按分摊规则摊。
 *  - 动作毛利 = 点数收入 − 变动成本（定价看这个，目标是收入 ≥ 成本 × 3）。
 *  - 全口径 = 订单实收 − 变动成本 − 存储 − 固定成本分摊（看整体赚不赚）。
 */
final class CostReport
{
    public function __construct(
        private readonly CostSettings $settings,
        private readonly CompanyDirectory $companies,
    ) {}

    public static function month(?string $v): string
    {
        $v = str_replace('-', '', (string) $v);

        return preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $v) === 1 ? $v : now()->format('Ym');
    }

    public static function label(string $ym): string
    {
        return substr($ym, 0, 4).'-'.substr($ym, 4, 2);
    }

    private ?string $since = null;

    private bool $sinceLoaded = false;

    /**
     * 从哪天起按统一点数的实扣流水算收入：第一条扣点流水那天的**第二天**（上线当天前半天还是老路子，整天按价目表估，免得半天没收入看着像亏本）。
     * 还没有流水回 null（全部按价目表估）。
     */
    public function ledgerSince(): ?string
    {
        if (! $this->sinceLoaded) {
            $first = DB::table('cost_points_facts')->min('day');
            $this->since = $first !== null ? Carbon::parse((string) $first)->addDay()->format('Y-m-d') : null;
            $this->sinceLoaded = true;
        }

        return $this->since;
    }

    /** estimate 全按价目表估 / ledger 全按实扣 / mixed 这个月里统一点数上线前估、上线后实扣 */
    public function pointsMode(?string $ym = null): string
    {
        $since = $this->ledgerSince();
        if ($since === null) {
            return 'estimate';
        }
        $ym ??= now()->format('Ym');
        $start = Carbon::createFromFormat('Ymd', $ym.'01')->format('Y-m-d');
        $end = Carbon::createFromFormat('Ymd', $ym.'01')->endOfMonth()->format('Y-m-d');
        if ($since <= $start) {
            return 'ledger';
        }

        return $since > $end ? 'estimate' : 'mixed';
    }

    /** 当月（还没过完）按已过天数折算固定成本；过去的月份算整月 */
    public function fixedMonthMicros(string $ym): int
    {
        $total = 0;
        foreach ((array) $this->settings->get('fixed_costs', []) as $f) {
            $total += Money::micros((float) ($f['monthly_yuan'] ?? 0));
        }
        $start = Carbon::createFromFormat('Ymd', $ym.'01')->startOfDay();
        if ($ym === now()->format('Ym')) {
            return (int) round($total * now()->day / $start->daysInMonth);
        }

        return $start->isFuture() ? 0 : $total;
    }

    /**
     * 每家企业这个月的成本、点数、权重。
     *
     * @return array<int, array<string, mixed>>
     */
    public function companyFacts(string $ym): array
    {
        $out = [];
        $blank = ['runs' => 0, 'points' => 0.0, 'var_micros' => 0, 'storage_micros' => 0, 'weight_calls' => 0.0, 'users' => 0, 'cash_micros' => 0];
        foreach (DB::table('cost_entries')->where('month', $ym)->groupBy('company_id')
            ->selectRaw("company_id,
                SUM(CASE WHEN action_key = 'storage' THEN 0 ELSE cost_micros END) as var_micros,
                SUM(CASE WHEN action_key = 'storage' THEN cost_micros ELSE 0 END) as storage_micros,
                SUM(CASE WHEN action_key = 'storage' THEN 0 WHEN source = 'usage' AND source_id LIKE 'agg:%' THEN qty ELSE 1 END) as weight_calls,
                COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id END) as users")->get() as $r) {
            $out[(int) $r->company_id] = ['var_micros' => (int) $r->var_micros, 'storage_micros' => (int) $r->storage_micros,
                'weight_calls' => (float) $r->weight_calls, 'users' => (int) $r->users] + $blank;
        }
        // 点数：统一点数上线前按价目表估（cost_runs.points），上线后按实扣（cost_points_facts）
        $since = $this->ledgerSince();
        foreach (DB::table('cost_runs')->where('month', $ym)->where('action_key', '!=', 'storage')->groupBy('company_id')
            ->selectRaw('company_id, COUNT(*) as runs, SUM(CASE WHEN ? IS NULL OR day < ? THEN points ELSE 0 END) as points', [$since, $since])->get() as $r) {
            $cid = (int) $r->company_id;
            $out[$cid] = ($out[$cid] ?? $blank);
            $out[$cid]['runs'] = (int) $r->runs;
            $out[$cid]['points'] = (float) $r->points;
        }
        if ($since !== null) {
            foreach (DB::table('cost_points_facts')->where('month', $ym)->where('day', '>=', $since)->groupBy('company_id')->selectRaw('company_id, SUM(points) as points')->get() as $r) {
                $cid = (int) $r->company_id;
                $out[$cid] = ($out[$cid] ?? $blank);
                $out[$cid]['points'] += (float) $r->points;
            }
        }
        [$from, $to] = $this->monthRange($ym);
        foreach (DB::table('wallet_entries')->where('account', Accounts::REVENUE)->whereBetween('created_at', [$from, $to])->groupBy('company_id')
            ->selectRaw("company_id, SUM(CASE WHEN direction = 'C' THEN amount_cents ELSE -amount_cents END) as cents")->get() as $r) {
            $cid = (int) $r->company_id;
            $out[$cid] = ($out[$cid] ?? $blank);
            $out[$cid]['cash_micros'] = (int) $r->cents * Accounts::MICROS_PER_CENT;
        }

        return $out;
    }

    /**
     * 固定成本怎么摊：calls 按调用量 / users 按活跃用户 / even 平均（这个月有用量的企业每家一样）。
     *
     * @param  array<int, array<string, mixed>>  $facts
     * @return array<int, int> 企业 → 摊到的微元
     */
    public function allocate(string $ym, array $facts, ?string $rule = null, ?bool $includeInternal = null): array
    {
        $rule ??= (string) $this->settings->get('allocation_rule', 'calls');
        $includeInternal ??= (bool) $this->settings->get('allocate_internal', true);
        $total = $this->fixedMonthMicros($ym);
        if ($total <= 0 || $facts === []) {
            return [];
        }
        $info = $this->companies->describe(array_keys($facts));
        $weights = [];
        foreach ($facts as $cid => $f) {
            if ($cid <= 0 || (! $includeInternal && ! ($info[$cid]['charging'] ?? false))) {
                continue;
            }
            $w = match ($rule) {
                'users' => max((int) $f['users'], ($f['weight_calls'] > 0 ? 1 : 0)),
                'even' => ($f['weight_calls'] > 0 || $f['storage_micros'] > 0) ? 1 : 0,
                default => (float) $f['weight_calls'],
            };
            if ($w > 0) {
                $weights[$cid] = $w;
            }
        }
        $sum = array_sum($weights);
        if ($sum <= 0) {
            return [];
        }
        $out = [];
        foreach ($weights as $cid => $w) {
            $out[$cid] = (int) round($total * $w / $sum);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function overview(string $ym): array
    {
        $facts = $this->companyFacts($ym);
        $alloc = $this->allocate($ym, $facts);
        $info = $this->companies->describe(array_keys($facts));
        $pm = $this->settings->pointMicros();
        $t = ['points' => 0.0, 'revenue' => 0, 'var' => 0, 'storage' => 0, 'cash' => 0, 'runs' => 0, 'companies' => 0, 'internal_var' => 0];
        foreach ($facts as $cid => $f) {
            $charging = $info[$cid]['charging'] ?? false;
            $t['var'] += $f['var_micros'];
            $t['storage'] += $f['storage_micros'];
            $t['cash'] += $f['cash_micros'];
            $t['runs'] += $f['runs'];
            $t['companies'] += ($f['var_micros'] > 0 || $f['runs'] > 0) ? 1 : 0;
            if ($charging) {
                $t['points'] += $f['points'];
                $t['revenue'] += (int) round($f['points'] * $pm);
            } else {
                $t['internal_var'] += $f['var_micros'];
            }
        }
        $fixed = array_sum($alloc);
        $chargingVar = $t['var'] - $t['internal_var'];
        $trend = $this->trend($ym, 6);
        $daily = $this->daily($ym);
        $last = $this->settings->get('sync.last');

        return [
            'month' => self::label($ym),
            'points_mode' => $this->pointsMode($ym),
            'ledger_since' => $this->ledgerSince(),
            'settings' => ['point_yuan' => (float) $this->settings->get('point_yuan'), 'target_multiple' => $this->settings->targetMultiple()],
            'cards' => [
                'points' => round($t['points'], 2),
                'revenue_yuan' => Money::yuan($t['revenue'], 2),
                'variable_cost_yuan' => Money::yuan($t['var'], 4),
                'charging_cost_yuan' => Money::yuan($chargingVar, 4),
                'internal_cost_yuan' => Money::yuan($t['internal_var'], 4),
                'margin_yuan' => Money::yuan($t['revenue'] - $chargingVar, 4),
                'margin_rate' => Money::marginRate($t['revenue'], $chargingVar),
                'multiple' => Money::multiple($t['revenue'], $chargingVar),
                'storage_cost_yuan' => Money::yuan($t['storage'], 4),
                'fixed_cost_yuan' => Money::yuan($this->fixedMonthMicros($ym), 2),
                'fixed_allocated_yuan' => Money::yuan($fixed, 2),
                'cash_yuan' => Money::yuan($t['cash'], 2),
                'all_in_profit_yuan' => Money::yuan($t['cash'] - $t['var'] - $t['storage'] - $this->fixedMonthMicros($ym), 2),
                'runs' => $t['runs'],
                'companies' => $t['companies'],
            ],
            'trend' => $trend,
            'daily' => $daily,
            'low_actions' => array_slice(array_values(array_filter($this->actions($ym)['items'], fn (array $a): bool => $a['status'] === 'low' || $a['status'] === 'loss')), 0, 5),
            // 收费企业和不收费企业（平台自己、内部无限版、沙箱）分开列，免得内部用量看着像亏本
            'top_companies' => array_slice(array_values(array_filter($allCompanies = $this->companies($ym)['items'], fn (array $c): bool => $c['charging'])), 0, 10),
            'top_internal' => array_slice(array_values(array_filter($allCompanies, fn (array $c): bool => ! $c['charging'])), 0, 10),
            'open_alerts' => DB::table('cost_alerts')->where('status', 'open')->count(),
            'last_sync' => is_array($last) ? $last : null,
        ];
    }

    /** @return list<array<string, mixed>> 最近 n 个月：收入、成本、毛利率 */
    public function trend(string $ym, int $n): array
    {
        $pm = $this->settings->pointMicros();
        $out = [];
        $cur = Carbon::createFromFormat('Ymd', $ym.'01');
        for ($i = $n - 1; $i >= 0; $i--) {
            $m = $cur->copy()->subMonthsNoOverflow($i)->format('Ym');
            $facts = $this->companyFacts($m);
            $info = $this->companies->describe(array_keys($facts));
            $rev = 0;
            $cost = 0;
            $all = 0;
            foreach ($facts as $cid => $f) {
                $all += $f['var_micros'];
                if ($info[$cid]['charging'] ?? false) {
                    $rev += (int) round($f['points'] * $pm);
                    $cost += $f['var_micros'];
                }
            }
            $out[] = ['month' => self::label($m), 'revenue_yuan' => Money::yuan($rev, 2), 'cost_yuan' => Money::yuan($cost, 4),
                'all_cost_yuan' => Money::yuan($all, 4), 'margin_yuan' => Money::yuan($rev - $cost, 4), 'margin_rate' => Money::marginRate($rev, $cost)];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function daily(string $ym, ?int $companyId = null): array
    {
        $q = DB::table('cost_entries')->where('month', $ym)->where('action_key', '!=', 'storage');
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }
        $cost = $q->groupBy('day')->selectRaw('day, SUM(cost_micros) as c, COUNT(*) as n')->pluck('c', 'day')->all();
        $rq = DB::table('cost_runs')->where('month', $ym);
        if ($companyId !== null) {
            $rq->where('company_id', $companyId);
        }
        $points = $rq->groupBy('day')->selectRaw('day, SUM(points) as p')->pluck('p', 'day')->all();
        $start = Carbon::createFromFormat('Ymd', $ym.'01');
        $end = $ym === now()->format('Ym') ? now() : $start->copy()->endOfMonth();
        $pm = $this->settings->pointMicros();
        $out = [];
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $k = $d->format('Y-m-d');
            $out[] = ['day' => $k, 'cost_yuan' => Money::yuan((int) ($cost[$k] ?? 0), 4), 'points' => round((float) ($points[$k] ?? 0), 2),
                'points_yuan' => Money::yuan((int) round((float) ($points[$k] ?? 0) * $pm), 2)];
        }

        return $out;
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function companies(string $ym, string $sort = 'cost'): array
    {
        $facts = $this->companyFacts($ym);
        $alloc = $this->allocate($ym, $facts);
        $info = $this->companies->describe(array_keys($facts));
        $pm = $this->settings->pointMicros();
        $target = $this->settings->targetMultiple();
        $items = [];
        foreach ($facts as $cid => $f) {
            $i = $info[$cid] ?? ['name' => '企业 #'.$cid, 'edition' => '', 'edition_name' => '', 'charging' => false, 'platform' => false];
            $rev = $i['charging'] ? (int) round($f['points'] * $pm) : 0;
            $allCost = $f['var_micros'] + $f['storage_micros'] + ($alloc[$cid] ?? 0);
            $mult = Money::multiple($rev, $f['var_micros']);
            $items[] = [
                'company_id' => $cid, 'name' => $i['name'], 'edition' => $i['edition'], 'edition_name' => $i['edition_name'], 'charging' => $i['charging'],
                'runs' => $f['runs'], 'points' => round($f['points'], 2), 'revenue_yuan' => Money::yuan($rev, 2),
                'variable_cost_yuan' => Money::yuan($f['var_micros'], 4), 'storage_cost_yuan' => Money::yuan($f['storage_micros'], 4),
                'fixed_alloc_yuan' => Money::yuan($alloc[$cid] ?? 0, 2), 'total_cost_yuan' => Money::yuan($allCost, 2),
                'margin_yuan' => Money::yuan($rev - $f['var_micros'], 2), 'margin_rate' => Money::marginRate($rev, $f['var_micros']), 'multiple' => $mult,
                'cash_yuan' => Money::yuan($f['cash_micros'], 2), 'all_in_yuan' => Money::yuan($f['cash_micros'] - $allCost, 2),
                'status' => ! $i['charging'] ? 'internal' : ($f['var_micros'] <= 0 ? 'ok' : ($mult === null || $mult < 1 ? 'loss' : ($mult < $target ? 'low' : 'ok'))),
            ];
        }
        usort($items, fn (array $a, array $b): int => match ($sort) {
            'revenue' => $b['revenue_yuan'] <=> $a['revenue_yuan'],
            'margin' => $a['margin_yuan'] <=> $b['margin_yuan'],
            default => $b['variable_cost_yuan'] <=> $a['variable_cost_yuan'],
        });

        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array<string, mixed> 一家企业：按动作、按模型、按天 */
    public function company(string $ym, int $cid): array
    {
        $row = null;
        foreach ($this->companies($ym)['items'] as $it) {
            if ($it['company_id'] === $cid) {
                $row = $it;
            }
        }

        return [
            'company' => $row ?? ['company_id' => $cid, 'name' => $this->companies->describe([$cid])[$cid]['name'] ?? ('企业 #'.$cid)],
            'actions' => $this->actions($ym, $cid)['items'],
            'models' => $this->models($ym, $cid)['items'],
            'daily' => $this->daily($ym, $cid),
        ];
    }

    /**
     * 按动作：如果都按价目表收点，收入够不够覆盖成本（内部企业的用量也算进来，看的是「这个价对不对」）。
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function actions(string $ym, ?int $companyId = null): array
    {
        $pm = $this->settings->pointMicros();
        $target = $this->settings->targetMultiple();
        $catalog = (new PriceCatalog)->all();
        $q = DB::table('cost_runs')->where('month', $ym);
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }
        $rows = $q->groupBy('action_key')->selectRaw('action_key, COUNT(*) as runs, SUM(points) as points, SUM(cost_micros) as cost, SUM(qty) as qty, COUNT(DISTINCT company_id) as companies')->get()->keyBy('action_key');
        // 按动作看的是「价定得对不对」：一律用价目表估的点数（内部企业、免扣的也照价算）；实扣点数另给一列参考
        $ledger = [];
        if ($this->ledgerSince() !== null) {
            $pq = DB::table('cost_points_facts')->where('month', $ym);
            if ($companyId !== null) {
                $pq->where('company_id', $companyId);
            }
            $ledger = $pq->groupBy('action_key')->selectRaw('action_key, SUM(points) as points')->pluck('points', 'action_key')->all();
        }
        $items = [];
        foreach ($rows as $key => $r) {
            $a = $catalog[$key] ?? null;
            $points = (float) $r->points;
            $rev = (int) round($points * $pm);
            $cost = (int) $r->cost;
            $mult = Money::multiple($rev, $cost);
            $free = $a === null || $a->basis === 'free';
            $status = $free ? 'free' : ($cost <= 0 ? 'ok' : ($mult === null || $mult < 1 ? 'loss' : ($mult < $target ? 'low' : 'ok')));
            $current = $a !== null ? (float) $a->points : 0.0;
            $suggest = null;
            $suggestNote = null;
            if (! $free && $cost > 0 && $current > 0 && $rev <= 0 && (int) $r->runs > 0 && $pm > 0) {
                // 这个月一个点都没收到（都是内部企业、或统一点数记了 0）：按每次成本直接推
                $suggest = max(1, (int) ceil($cost / (int) $r->runs * $target / $pm));
                $suggestNote = "按每次成本 × {$target} 估，大约要 {$suggest} 点一次（现在 {$current} 点）";
            } elseif (! $free && $mult !== null && $mult > 0 && $current > 0) {
                if ($mult < $target) {
                    $suggest = max(1, (int) ceil($current * $target * $cost / max(1, $rev)));
                    $suggestNote = "按成本 × {$target} 取整，建议从 {$current} 点调到 {$suggest} 点";
                } elseif ($mult >= $target * 3) {
                    $down = max(1, (int) ceil($current * $target * $cost / max(1, $rev)));
                    if ($down < $current) {
                        $suggest = $down;
                        $suggestNote = "毛利很高（{$mult} 倍），想做活动可以降到 {$down} 点，仍有 {$target} 倍";
                    }
                }
            }
            $items[] = [
                'action_key' => $key, 'name' => $a->name ?? $key, 'category' => $a->category ?? '', 'basis' => $a->basis ?? 'free', 'price_source' => $a->price_source ?? null,
                'unit_label' => $a->unit_label ?? '次', 'current_points' => $current, 'min_points' => (float) ($a->min_points ?? 0),
                'runs' => (int) $r->runs, 'qty' => round((float) $r->qty, 2), 'companies' => (int) $r->companies, 'points' => round($points, 2),
                'revenue_yuan' => Money::yuan($rev, 2), 'cost_yuan' => Money::yuan($cost, 4),
                'avg_cost_yuan' => Money::yuan($r->runs > 0 ? $cost / (int) $r->runs : 0, 4),
                'avg_points' => $r->runs > 0 ? round($points / (int) $r->runs, 2) : 0,
                'margin_yuan' => Money::yuan($rev - $cost, 2), 'margin_rate' => Money::marginRate($rev, $cost), 'multiple' => $mult,
                'status' => $status, 'suggested_points' => $suggest, 'suggestion' => $suggestNote, 'note' => $a->note ?? null,
                'in_catalog' => $a !== null, 'ledger_points' => isset($ledger[$key]) ? round((float) $ledger[$key], 2) : null,
            ];
        }
        $order = ['loss' => 0, 'low' => 1, 'ok' => 2, 'free' => 3];
        usort($items, fn (array $x, array $y): int => [$order[$x['status']], -$x['cost_yuan']] <=> [$order[$y['status']], -$y['cost_yuan']]);

        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * 按模型：调了几次、多少词元、花了多少；收入按每次动作里各模型花的钱占比分过来。
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function models(string $ym, ?int $companyId = null): array
    {
        $pm = $this->settings->pointMicros();
        $q = DB::table('cost_entries')->where('month', $ym)->where('source', 'ai');
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }
        $byModelRun = (clone $q)->groupBy('model', 'run_key')->selectRaw('model, run_key, SUM(cost_micros) as cost')->get();
        $runKeys = $byModelRun->pluck('run_key')->unique()->values()->all();
        $runs = [];
        foreach (array_chunk($runKeys, 500) as $chunk) {
            foreach (DB::table('cost_runs')->whereIn('run_key', $chunk)->get(['run_key', 'points', 'cost_micros']) as $r) {
                $runs[$r->run_key] = $r;
            }
        }
        $revByModel = [];
        foreach ($byModelRun as $mr) {
            $run = $runs[$mr->run_key] ?? null;
            if ($run !== null && (int) $run->cost_micros > 0) {
                $revByModel[$mr->model] = ($revByModel[$mr->model] ?? 0) + (float) $run->points * $pm * ((int) $mr->cost / (int) $run->cost_micros);
            }
        }
        $actionsByModel = [];
        foreach ((clone $q)->groupBy('model', 'action_key')->selectRaw('model, action_key, COUNT(*) as n')->get() as $r) {
            $actionsByModel[$r->model][] = ['action_key' => $r->action_key, 'calls' => (int) $r->n];
        }
        $names = array_map(fn ($a) => $a->name, (new PriceCatalog)->all());
        $book = new RateBook;
        $items = [];
        foreach ((clone $q)->groupBy('model')->selectRaw('model, COUNT(*) as calls, SUM(tokens_in) as tin, SUM(tokens_hit) as hit, SUM(tokens_out) as tout, SUM(cost_micros) as cost,
            SUM(CASE WHEN peak THEN 1 ELSE 0 END) as peak_calls, MIN(CASE WHEN priced THEN 1 ELSE 0 END) as priced, MAX(rate_key) as rate_key')->get() as $r) {
            $rate = $book->resolve((string) $r->rate_key, now());
            $cost = (int) $r->cost;
            $rev = (int) round($revByModel[$r->model] ?? 0);
            $tokens = (int) $r->tin + (int) $r->tout;
            $acts = $actionsByModel[$r->model] ?? [];
            usort($acts, fn ($a, $b) => $b['calls'] <=> $a['calls']);
            $items[] = [
                'model' => (string) $r->model, 'rate_name' => $rate->name ?? '', 'rate_key' => (string) $r->rate_key, 'priced' => (bool) $r->priced,
                'is_estimate' => (bool) ($rate->is_estimate ?? true), 'calls' => (int) $r->calls, 'peak_calls' => (int) $r->peak_calls,
                'tokens_in' => (int) $r->tin, 'tokens_hit' => (int) $r->hit, 'tokens_out' => (int) $r->tout,
                'hit_rate' => (int) $r->tin > 0 ? round((int) $r->hit / (int) $r->tin, 4) : null,
                'cost_yuan' => Money::yuan($cost, 4), 'avg_call_yuan' => Money::yuan((int) $r->calls > 0 ? $cost / (int) $r->calls : 0, 4),
                'per_10k_tokens_yuan' => $tokens > 0 ? Money::yuan($cost / $tokens * 10000, 4) : null,
                'revenue_yuan' => Money::yuan($rev, 2), 'multiple' => Money::multiple($rev, $cost),
                'actions' => array_map(fn ($a) => ['action_key' => $a['action_key'], 'name' => $names[$a['action_key']] ?? $a['action_key'], 'calls' => $a['calls']], $acts),
            ];
        }
        usort($items, fn (array $a, array $b): int => $b['cost_yuan'] <=> $a['cost_yuan']);

        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} 按服务来源 */
    public function services(string $ym): array
    {
        $pm = $this->settings->pointMicros();
        $points = DB::table('cost_runs')->where('month', $ym)->groupBy('service')->selectRaw('service, SUM(points) as p, COUNT(*) as n')->get()->keyBy('service');
        $items = [];
        foreach (DB::table('cost_entries')->where('month', $ym)->groupBy('service')->selectRaw('service, COUNT(*) as entries, SUM(cost_micros) as cost')->get() as $r) {
            $p = (float) ($points[$r->service]->p ?? 0);
            $rev = (int) round($p * $pm);
            $items[] = ['service' => (string) $r->service, 'entries' => (int) $r->entries, 'runs' => (int) ($points[$r->service]->n ?? 0),
                'points' => round($p, 2), 'revenue_yuan' => Money::yuan($rev, 2), 'cost_yuan' => Money::yuan((int) $r->cost, 4),
                'multiple' => Money::multiple($rev, (int) $r->cost)];
        }
        usort($items, fn (array $a, array $b): int => $b['cost_yuan'] <=> $a['cost_yuan']);

        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} 按套餐（企业现在的套餐） */
    public function plans(string $ym): array
    {
        $by = [];
        foreach ($this->companies($ym)['items'] as $c) {
            $k = $c['edition_name'] !== '' ? $c['edition_name'] : '没有套餐';
            $by[$k] ??= ['plan' => $k, 'companies' => 0, 'runs' => 0, 'points' => 0.0, 'revenue_yuan' => 0.0, 'variable_cost_yuan' => 0.0, 'storage_cost_yuan' => 0.0, 'fixed_alloc_yuan' => 0.0, 'cash_yuan' => 0.0, 'charging' => $c['charging']];
            $by[$k]['companies']++;
            foreach (['runs', 'points', 'revenue_yuan', 'variable_cost_yuan', 'storage_cost_yuan', 'fixed_alloc_yuan', 'cash_yuan'] as $f) {
                $by[$k][$f] += $c[$f];
            }
        }
        $items = array_values(array_map(function (array $p): array {
            foreach (['revenue_yuan', 'variable_cost_yuan', 'storage_cost_yuan', 'fixed_alloc_yuan', 'cash_yuan', 'points'] as $f) {
                $p[$f] = round($p[$f], 4);
            }
            $p['multiple'] = $p['variable_cost_yuan'] > 0 ? round($p['revenue_yuan'] / $p['variable_cost_yuan'], 2) : null;

            return $p;
        }, $by));
        usort($items, fn (array $a, array $b): int => $b['variable_cost_yuan'] <=> $a['variable_cost_yuan']);

        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array<string, mixed> 分摊预览 */
    public function allocationPreview(string $ym, ?string $rule = null, ?bool $includeInternal = null): array
    {
        $facts = $this->companyFacts($ym);
        $alloc = $this->allocate($ym, $facts, $rule, $includeInternal);
        $info = $this->companies->describe(array_keys($alloc));
        $items = [];
        foreach ($alloc as $cid => $m) {
            $items[] = ['company_id' => $cid, 'name' => $info[$cid]['name'] ?? ('企业 #'.$cid), 'charging' => $info[$cid]['charging'] ?? false,
                'calls' => $facts[$cid]['weight_calls'] ?? 0, 'users' => $facts[$cid]['users'] ?? 0, 'alloc_yuan' => Money::yuan($m, 2)];
        }
        usort($items, fn (array $a, array $b): int => $b['alloc_yuan'] <=> $a['alloc_yuan']);

        return ['month' => self::label($ym), 'fixed_month_yuan' => Money::yuan($this->fixedMonthMicros($ym), 2), 'items' => $items];
    }

    /** @return array{0: string, 1: string} */
    private function monthRange(string $ym): array
    {
        $s = Carbon::createFromFormat('Ymd', $ym.'01')->startOfDay();

        return [$s->toDateTimeString(), $s->copy()->endOfMonth()->toDateTimeString()];
    }
}
