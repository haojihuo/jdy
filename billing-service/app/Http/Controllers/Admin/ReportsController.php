<?php

namespace App\Http\Controllers\Admin;

use App\Billing\Catalog;
use App\Billing\EntitlementService;
use App\Billing\Support\Accounts;
use App\Billing\Support\Api;
use App\Billing\Upstream\UpstreamClient;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 平台端报表（§5.4）：收入、用量排行、成本毛利、对账告警。
 * 形状按平台端页面（product/billing-handoff/F.md §4 第 7 条）。
 */
class ReportsController extends Controller
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly UpstreamClient $upstream,
    ) {}

    /** @param list<int> $ids @return array<int, string> */
    private function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            return [];
        }
        try {
            $out = [];
            foreach ((array) ($this->upstream->resolveNames($ids)['items'] ?? []) as $it) {
                $out[(int) ($it['company_id'] ?? 0)] = (string) ($it['company_name'] ?? '');
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** 'YYYY-MM' / 'YYYYMM' → 'YYYYMM'，默认本月 */
    private function month(?string $v): string
    {
        return ($v !== null && $v !== '') ? str_replace('-', '', $v) : EntitlementService::month();
    }

    /**
     * 收入：from / to 为日期（YYYY-MM-DD，默认最近 30 天），group_by = day | month。
     * revenue = 平台收入科目贷方（订单 + 按量续用）− 订单退款；recharge = 充值到账（不含后台入账）；refund = 已批准退款。
     */
    public function revenue(Request $request): JsonResponse
    {
        $in = $request->validate([
            'from' => 'sometimes|nullable|date',
            'to' => 'sometimes|nullable|date',
            'group_by' => 'sometimes|nullable|in:day,month',
        ]);
        $end = ! empty($in['to']) ? Carbon::parse($in['to'])->endOfDay() : now()->endOfDay();
        $start = ! empty($in['from']) ? Carbon::parse($in['from'])->startOfDay() : $end->copy()->subDays(29)->startOfDay();
        $byMonth = ($in['group_by'] ?? 'day') === 'month';
        $key = static fn ($t) => Carbon::parse($t)->format($byMonth ? 'Y-m' : 'Y-m-d');

        $series = [];
        for ($d = $start->copy(); $d->lte($end); $byMonth ? $d->addMonthNoOverflow()->startOfMonth() : $d->addDay()) {
            $series[$d->format($byMonth ? 'Y-m' : 'Y-m-d')] = ['date' => $d->format($byMonth ? 'Y-m' : 'Y-m-d'), 'revenue_cents' => 0, 'recharge_cents' => 0, 'refund_cents' => 0, 'orders' => 0];
        }
        $byType = [];
        foreach (DB::table('wallet_entries')->where('account', Accounts::REVENUE)->where('direction', 'C')->whereBetween('created_at', [$start, $end])->get(['biz_type', 'amount_cents', 'created_at']) as $r) {
            $k = $key($r->created_at);
            if (isset($series[$k])) {
                $series[$k]['revenue_cents'] += (int) $r->amount_cents;
            }
            $byType[$r->biz_type] = ($byType[$r->biz_type] ?? 0) + (int) $r->amount_cents;
        }
        // S13-5：订单退款从平台收入退回企业余额，要从收入里减掉
        foreach (DB::table('wallet_entries')->where('account', Accounts::REVENUE)->where('direction', 'D')->where('biz_type', 'ORDER_REFUND')->whereBetween('created_at', [$start, $end])->get(['amount_cents', 'created_at']) as $r) {
            $k = $key($r->created_at);
            if (isset($series[$k])) {
                $series[$k]['revenue_cents'] -= (int) $r->amount_cents;
            }
            $byType['ORDER_REFUND'] = ($byType['ORDER_REFUND'] ?? 0) - (int) $r->amount_cents;
        }
        foreach (DB::table('payments')->where('biz_type', 'RECHARGE')->where('status', 'PAID')->where('channel', '!=', 'ADMIN_CREDIT')->whereBetween('paid_at', [$start, $end])->get(['amount_cents', 'paid_at']) as $r) {
            $k = $key($r->paid_at);
            if (isset($series[$k])) {
                $series[$k]['recharge_cents'] += (int) $r->amount_cents;
            }
        }
        foreach (DB::table('refunds')->where('kind', '<>', 'ORDER')->where('status', 'APPROVED')->whereBetween('reviewed_at', [$start, $end])->get(['amount_cents', 'reviewed_at']) as $r) {
            $k = $key($r->reviewed_at);
            if (isset($series[$k])) {
                $series[$k]['refund_cents'] += (int) $r->amount_cents;
            }
        }
        foreach (DB::table('orders')->where('status', 'PAID')->whereBetween('paid_at', [$start, $end])->get(['paid_at']) as $r) {
            $k = $key($r->paid_at);
            if (isset($series[$k])) {
                $series[$k]['orders']++;
            }
        }
        $series = array_values($series);
        $typeNames = ['ORDER_PAY' => '订单', 'OVERAGE' => '按量续用', 'ORDER_REFUND' => '订单退款'];

        return Api::ok([
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'group_by' => $byMonth ? 'month' : 'day',
            'total_cents' => array_sum(array_column($series, 'revenue_cents')),
            'recharge_cents' => array_sum(array_column($series, 'recharge_cents')),
            'refund_cents' => array_sum(array_column($series, 'refund_cents')),
            'orders' => array_sum(array_column($series, 'orders')),
            'series' => $series,
            'by_type' => array_map(static fn ($t, $v) => ['type' => $t, 'name' => $typeNames[$t] ?? $t, 'amount_cents' => $v], array_keys($byType), array_values($byType)),
        ]);
    }

    /** 用量排行：month=YYYY-MM，meter 可选，limit 默认 50 → 列表 {company_id, company_name, meter, qty, overage_cents} */
    public function usage(Request $request): JsonResponse
    {
        $in = $request->validate([
            'month' => ['sometimes', 'nullable', 'regex:/^\d{4}-?\d{2}$/'],
            'meter' => 'sometimes|nullable|string|max:48',
            'limit' => 'sometimes|integer|min:1|max:200',
        ]);
        $month = $this->month($in['month'] ?? null);
        $q = DB::table('usage_monthly')->where('month', $month)->where('used', '>', 0);
        if (! empty($in['meter'])) {
            $q->where('meter_key', $in['meter']);
        }
        $rows = $q->orderByDesc('used')->limit((int) ($in['limit'] ?? 50))->get();
        $names = $this->names($rows->pluck('company_id')->map(fn ($v) => (int) $v)->all());
        $items = $rows->map(fn ($r) => [
            'company_id' => (int) $r->company_id,
            'company_name' => $names[(int) $r->company_id] ?? null,
            'meter' => $r->meter_key,
            'meter_name' => $this->catalog->meter($r->meter_key)?->name,
            'qty' => (int) $r->used,
            'plan_qty' => (int) $r->plan_used,
            'pack_qty' => (int) $r->pack_used,
            'overage_qty' => (int) $r->overage_qty,
            'overage_cents' => intdiv((int) $r->overage_micros, Accounts::MICROS_PER_CENT),
        ])->all();

        return Api::ok(['month' => substr($month, 0, 4).'-'.substr($month, 4), 'items' => $items, 'total' => count($items)]);
    }

    /**
     * 成本毛利：qty = 本月用量；cost = qty × 单位成本；revenue = 按量续用收入（订单收入不按计量项拆，另给 order_revenue_cents）。
     */
    public function cost(Request $request): JsonResponse
    {
        $in = $request->validate(['month' => ['sometimes', 'nullable', 'regex:/^\d{4}-?\d{2}$/']]);
        $month = $this->month($in['month'] ?? null);
        $rows = DB::table('usage_monthly')->where('month', $month)->groupBy('meter_key')
            ->select('meter_key', DB::raw('SUM(used) as used'), DB::raw('SUM(overage_micros) as overage_micros'))->get();
        $items = [];
        foreach ($rows as $r) {
            $m = $this->catalog->meter($r->meter_key);
            $cost = intdiv((int) $r->used * (int) ($m->unit_cost_micros ?? 0), Accounts::MICROS_PER_CENT);
            $rev = intdiv((int) $r->overage_micros, Accounts::MICROS_PER_CENT);
            $items[] = [
                'meter' => $r->meter_key, 'name' => $m?->name ?? $r->meter_key, 'unit' => $m?->unit,
                'qty' => (int) $r->used, 'unit_cost_micros' => (int) ($m->unit_cost_micros ?? 0),
                'revenue_cents' => $rev, 'cost_cents' => $cost, 'margin_cents' => $rev - $cost,
            ];
        }
        $start = Carbon::createFromFormat('Ym', $month)->startOfMonth();
        $orderRevenue = (int) DB::table('wallet_entries')->where('account', Accounts::REVENUE)->where('direction', 'C')->where('biz_type', 'ORDER_PAY')
            ->whereBetween('created_at', [$start, $start->copy()->endOfMonth()])->sum('amount_cents');
        $orderRevenue -= (int) DB::table('wallet_entries')->where('account', Accounts::REVENUE)->where('direction', 'D')->where('biz_type', 'ORDER_REFUND')
            ->whereBetween('created_at', [$start, $start->copy()->endOfMonth()])->sum('amount_cents');
        $cost = array_sum(array_column($items, 'cost_cents'));
        $overage = array_sum(array_column($items, 'revenue_cents'));

        return Api::ok([
            'month' => substr($month, 0, 4).'-'.substr($month, 4),
            'items' => $items,
            'cost_cents' => $cost,
            'revenue_cents' => $overage,
            'order_revenue_cents' => $orderRevenue,
            'margin_cents' => $orderRevenue + $overage - $cost,
        ]);
    }

    /**
     * 对账告警：status = OPEN（默认）| RESOLVED | ALL。一条企业级对账告警（一家一天一条）拆成每个检查项一行。
     * 处理（解冻自动扣费、标记已处理）一期走平台端「企业 → 标记」接口：PUT /admin/companies/{id}/flags {auto_deduct_frozen:false}。
     */
    public function reconcile(Request $request): JsonResponse
    {
        $in = $request->validate(['status' => 'sometimes|nullable|in:OPEN,RESOLVED,ALL,open,resolved,all']);
        $status = strtoupper((string) ($in['status'] ?? 'OPEN'));
        $q = DB::table('alerts')->where('type', 'RECONCILE_MISMATCH')->whereNotNull('company_id');
        if ($status === 'OPEN') {
            $q->whereNull('resolved_at');
        } elseif ($status === 'RESOLVED') {
            $q->whereNotNull('resolved_at');
        }
        $alerts = $q->orderByDesc('id')->limit(200)->get();
        $names = $this->names($alerts->pluck('company_id')->map(fn ($v) => (int) $v)->all());
        $items = [];
        foreach ($alerts as $a) {
            $issues = (array) (json_decode((string) $a->data, true)['issues'] ?? []);
            foreach ($issues === [] ? [[]] : $issues as $i => $issue) {
                [$expected, $actual] = $this->expectedActual($issue);
                $items[] = [
                    'id' => (int) $a->id * 100 + $i,
                    'alert_id' => (int) $a->id,
                    'company_id' => (int) $a->company_id,
                    'company_name' => $names[(int) $a->company_id] ?? null,
                    'check' => (string) ($issue['check'] ?? 'unknown'),
                    'expected' => $expected,
                    'actual' => $actual,
                    'diff' => $expected !== null && $actual !== null ? $actual - $expected : null,
                    'status' => $a->resolved_at === null ? 'OPEN' : 'RESOLVED',
                    'message' => $a->title,
                    'detail' => $issue,
                    'created_at' => Carbon::parse($a->created_at)->toIso8601String(),
                ];
            }
        }
        $last = DB::table('reconcile_runs')->orderByDesc('id')->first();
        $frozen = DB::table('company_settings')->where('auto_deduct_frozen', true)->get(['company_id', 'frozen_reason', 'updated_at']);

        return Api::ok([
            'last_run_at' => $last?->finished_at ? Carbon::parse($last->finished_at)->toIso8601String() : null,
            'ok' => $last === null ? true : (bool) $last->ok,
            'checked' => (int) ($last->checked ?? 0),
            'mismatches' => (int) ($last->mismatches ?? 0),
            'items' => $items,
            'frozen_companies' => $frozen,
        ]);
    }

    /** 各检查项的「应为 / 实际」 @return array{0:?int,1:?int} */
    private function expectedActual(array $issue): array
    {
        return match ($issue['check'] ?? null) {
            'wallet_balance' => [(int) ($issue['ledger'] ?? 0), (int) ($issue['cached'] ?? 0)],
            'orders_vs_revenue' => [(int) ($issue['orders_cents'] ?? 0), (int) ($issue['revenue_cents'] ?? 0)],
            'overage_accrual' => [(int) ($issue['ledger_micros'] ?? 0), (int) ($issue['settled_plus_pending_micros'] ?? 0)],
            'overage_settled_vs_entries' => [intdiv((int) ($issue['settled_micros'] ?? 0), Accounts::MICROS_PER_CENT), (int) ($issue['entries_cents'] ?? 0)],
            // 合作伙伴体系新增的检查项（product/13 H3、H4）
            'typed_wallet_balance' => [(int) ($issue['ledger'] ?? 0), (int) ($issue['cached'] ?? 0)],
            'partner_refunds' => [(int) ($issue['refunds_cents'] ?? 0), (int) ($issue['entries_cents'] ?? 0)],
            'partner_orders_vs_entries' => [(int) ($issue['orders_cents'] ?? 0), (int) ($issue['entries_cents'] ?? 0)],
            'penalty_income' => [(int) ($issue['penalties_cents'] ?? 0) + (int) ($issue['deducted_cents'] ?? 0), (int) ($issue['ledger_cents'] ?? 0)],
            'penalty_frozen_cash', 'penalty_frozen_typed' => [(int) ($issue['penalties_frozen_cents'] ?? 0), (int) ($issue['wallet_frozen_cents'] ?? 0)],
            default => [null, null],
        };
    }
}
