<?php

namespace App\Billing;

use App\Billing\Market\MarketOrderService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Support\Accounts;
use Illuminate\Support\Facades\DB;

/**
 * 对账（§6，billing:reconcile 每天 01:30）：
 *   1. 钱包流水汇总 = 余额（现金、赠送金、冻结三个科目，贷 − 借）；
 *   2. 每笔流水借贷相等；
 *   3. 已完成订单 = 平台收入流水（biz_type=ORDER_PAY 的平台收入贷方合计 = PAID 订单的实付合计）；
 *   4. 用量账本按量应付 = 已扣 + 待扣（usage_ledger.overage_micros 合计 = overage_settled_micros + overage_pending_micros）。
 * 合作伙伴体系新增（product/13 H3、H4；P1 §4.6）：
 *   5. 类型化钱包：流水汇总 = 余额缓存（按企业 + 钱包类型 + 可用 / 赠送 / 冻结）；
 *   6. 伙伴年费 / 钱包充值：PAID 订单实付合计 = biz_type=PARTNER_PAY 的流水金额（平台收入 + 入账到类型化钱包）；
 *   7. 违约金：PLATFORM_PENALTY_INCOME 净额 = 违约账单已扣（含补缴）+ 类型化钱包 deduct 操作合计；
 *   8. 冻结：主钱包冻结 ≥ 申诉期中违约账单冻结的现金，类型化钱包冻结 ≥ 申诉期中违约账单冻结的部分。
 *   （第 3 条只对原有的套餐 / 资源包订单，伙伴类订单走第 6、7 条，市场订单走第 9 条。）
 * 应用市场新增（product/15 MH1 / MH3 / MH6；M2 §5.7）：
 *   9. 市场订单：PAID 实付合计 = MARKET_PAY 平台收入贷方；市场退款单合计 = MARKET_REFUND 冲减收入；行上实付 / 已退合计 = 订单实付 / 退款单；
 *  10. 结算（平台级，不冻结企业，只告警）：每条明细 净额 + 佣金 = 基数；每行 Σ未作废基数 + 核销 + 已冲回 ≤ 行结算基数（行已终结时 =）；
 *      PLATFORM_PARTNER_PAYABLE 净额 = 扣保证金合计 − 抵销转入合计；已付结算单 实付 + 抵销 ≥ 应付。
 * 不平：写 CRITICAL 告警（企业 + 平台各一条，按天去重）并冻结该企业的自动扣费（company_settings.auto_deduct_frozen）。
 * 解冻由平台在核查后通过 PUT /admin/companies/{id}/flags 手工做，不自动解冻。
 */
class Reconciler
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly AlertService $alerts,
    ) {}

    /** @return array<string, mixed> */
    public function run(bool $dryRun = false): array
    {
        $started = now();
        $companyIds = DB::table('wallets')->pluck('company_id')
            ->merge(DB::table('wallet_entries')->distinct()->pluck('company_id'))
            ->merge(DB::table('orders')->whereIn('status', ['PAID', 'REFUNDED'])->distinct()->pluck('company_id'))
            ->merge(DB::table('usage_ledger')->where('overage_micros', '>', 0)->distinct()->pluck('company_id'))
            ->merge(DB::table('typed_wallets')->distinct()->pluck('company_id'))
            ->merge(DB::table('orders')->whereIn('type', PartnerOrderService::TYPES)->distinct()->pluck('company_id'))
            ->merge(DB::table('market_refunds')->distinct()->pluck('company_id'))
            ->map(fn ($v) => (int) $v)->unique()->sort()->values();

        $mismatches = [];
        foreach ($companyIds as $cid) {
            $issues = $this->checkCompany($cid);
            if ($issues !== []) {
                $mismatches[$cid] = $issues;
            }
        }

        $settlement = $this->checkSettlement();
        $result = ['checked' => $companyIds->count(), 'mismatches' => $mismatches] + ($settlement !== [] ? ['settlement' => $settlement] : []);
        if (! $dryRun) {
            $day = now()->format('Ymd');
            if ($settlement !== []) {
                $this->alerts->raise(null, 'CRITICAL', 'RECONCILE_SETTLEMENT_MISMATCH', '伙伴结算对账不平', null, ['issues' => $settlement], 'reconcile:settlement:'.$day);
            }
            foreach ($mismatches as $cid => $issues) {
                DB::table('company_settings')->insertOrIgnore(['company_id' => $cid, 'overage_mode' => 'STOP', 'created_at' => now(), 'updated_at' => now()]);
                DB::table('company_settings')->where('company_id', $cid)->update([
                    'auto_deduct_frozen' => true, 'frozen_reason' => mb_substr('对账不平：'.implode('；', array_column($issues, 'check')), 0, 255), 'updated_at' => now(),
                ]);
                $this->alerts->raise($cid, 'CRITICAL', 'RECONCILE_MISMATCH', '账务核对异常，已暂停自动扣费', '平台财务正在核查。', ['issues' => $issues], 'reconcile:'.$cid.':'.$day);
            }
            if ($mismatches !== []) {
                $this->alerts->raise(null, 'CRITICAL', 'RECONCILE_MISMATCH', '对账不平：'.count($mismatches).' 家企业', null, ['companies' => array_keys($mismatches)], 'reconcile:platform:'.$day);
            }
            DB::table('reconcile_runs')->insert([
                'started_at' => $started, 'finished_at' => now(), 'ok' => $mismatches === [] && $settlement === [], 'checked' => $companyIds->count(),
                'mismatches' => count($mismatches), 'result' => json_encode($result, JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function checkCompany(int $cid): array
    {
        $issues = [];
        $w = DB::table('wallets')->where('company_id', $cid)->first();
        $calc = $this->wallets->recompute($cid);
        foreach ($calc as $col => $v) {
            $cached = $w ? (int) $w->{$col} : 0;
            if ($cached !== $v) {
                $issues[] = ['check' => 'wallet_balance', 'field' => $col, 'cached' => $cached, 'ledger' => $v];
            }
        }

        $unbalanced = DB::table('wallet_entries')->where('company_id', $cid)
            ->select('txn_no', DB::raw("SUM(CASE WHEN direction = 'D' THEN amount_cents ELSE 0 END) as d"), DB::raw("SUM(CASE WHEN direction = 'C' THEN amount_cents ELSE 0 END) as c"))
            ->groupBy('txn_no')->havingRaw("SUM(CASE WHEN direction = 'D' THEN amount_cents ELSE 0 END) <> SUM(CASE WHEN direction = 'C' THEN amount_cents ELSE 0 END)")
            ->limit(20)->pluck('txn_no')->all();
        if ($unbalanced !== []) {
            $issues[] = ['check' => 'txn_balance', 'txn_nos' => $unbalanced];
        }

        $own = DB::table('orders')->where('company_id', $cid)->whereIn('status', ['PAID', 'REFUNDED'])
            ->whereNotIn('type', array_merge(PartnerOrderService::TYPES, MarketOrderService::TYPES));
        $ordersPaid = (int) (clone $own)->sum(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents'));
        $revenue = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'ORDER_PAY')->where('account', Accounts::REVENUE)->where('direction', 'C')->sum('amount_cents');
        if ($ordersPaid !== $revenue) {
            $issues[] = ['check' => 'orders_vs_revenue', 'orders_cents' => $ordersPaid, 'revenue_cents' => $revenue];
        }
        // S13-5：订单上记的已退 = 已通过的订单退款单 = 从收入退回余额的流水
        $refunded = (int) (clone $own)->sum('refunded_cents');
        $refundDocs = (int) DB::table('refunds')->where('company_id', $cid)->where('kind', 'ORDER')->where('status', 'APPROVED')->sum('amount_cents');
        $refundEntries = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'ORDER_REFUND')->where('account', Accounts::REVENUE)->where('direction', 'D')->sum('amount_cents');
        if ($refunded !== $refundEntries || $refundDocs !== $refundEntries) {
            $issues[] = ['check' => 'order_refunds', 'orders_cents' => $refunded, 'refunds_cents' => $refundDocs, 'entries_cents' => $refundEntries];
        }

        $accrued = (int) DB::table('usage_ledger')->where('company_id', $cid)->sum('overage_micros');
        $settled = $w ? (int) $w->overage_settled_micros + (int) $w->overage_pending_micros : 0;
        $settledEntries = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'OVERAGE')->where('account', Accounts::REVENUE)->where('direction', 'C')->sum('amount_cents');
        if ($accrued !== $settled) {
            $issues[] = ['check' => 'overage_accrual', 'ledger_micros' => $accrued, 'settled_plus_pending_micros' => $settled];
        }
        if ($w && $settledEntries * Accounts::MICROS_PER_CENT !== (int) $w->overage_settled_micros) {
            $issues[] = ['check' => 'overage_settled_vs_entries', 'settled_micros' => (int) $w->overage_settled_micros, 'entries_cents' => $settledEntries];
        }

        return array_merge($issues, $this->checkPartner($cid), $this->checkMarket($cid));
    }

    /** @return list<array<string, mixed>> */
    private function checkMarket(int $cid): array
    {
        $issues = [];
        $paid = (int) DB::table('orders')->where('company_id', $cid)->where('status', 'PAID')->whereIn('type', MarketOrderService::TYPES)
            ->sum(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents'));
        $entries = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'MARKET_PAY')
            ->where('account', Accounts::REVENUE)->where('direction', 'C')->sum('amount_cents');
        if ($paid !== $entries) {
            $issues[] = ['check' => 'market_orders_vs_entries', 'orders_cents' => $paid, 'entries_cents' => $entries];
        }
        $refunds = (int) DB::table('market_refunds')->where('company_id', $cid)->where('status', 'REFUNDED')->sum('amount_cents');
        $refundEntries = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'MARKET_REFUND')
            ->where('account', Accounts::REVENUE)->where('direction', 'D')->sum('amount_cents');
        if ($refunds !== $refundEntries) {
            $issues[] = ['check' => 'market_refunds', 'refunds_cents' => $refunds, 'entries_cents' => $refundEntries];
        }
        if ($paid > 0 || $refunds > 0) {
            $lines = DB::table('market_order_lines')->join('orders', 'orders.order_no', '=', 'market_order_lines.order_no')
                ->where('orders.company_id', $cid)->where('orders.status', 'PAID')
                ->selectRaw('COALESCE(SUM(market_order_lines.paid_cash_cents + market_order_lines.paid_gift_cents + market_order_lines.paid_typed_cents), 0) as p')
                ->selectRaw('COALESCE(SUM(market_order_lines.refunded_cash_cents + market_order_lines.refunded_gift_cents + market_order_lines.refunded_typed_cents), 0) as r')
                ->first();
            if ((int) $lines->p !== $paid || (int) $lines->r !== $refunds) {
                $issues[] = ['check' => 'market_lines', 'lines_paid_cents' => (int) $lines->p, 'orders_cents' => $paid,
                    'lines_refunded_cents' => (int) $lines->r, 'refunds_cents' => $refunds];
            }
        }

        return $issues;
    }

    /**
     * 结算恒等式（平台级，M2 §5.7）。不平只告警（伙伴结算不涉及企业钱包扣费，不冻结企业）。
     *
     * @return list<array<string, mixed>>
     */
    public function checkSettlement(): array
    {
        $issues = [];
        $bad = DB::table('partner_settlement_items')->whereRaw('amount_cents + commission_cents <> basis_cents')->limit(20)->pluck('item_no')->all();
        if ($bad !== []) {
            $issues[] = ['check' => 'settle_item_amount', 'item_nos' => $bad];
        }
        // 每行：全部明细基数（原地调减后的值 + 负数冲回行；冲回减到 0 的作废行基数是 0，异议作废的按原基数算已结）+ 已冲回 ≤ 行结算基数；行已终结时必须相等
        $used = DB::table('partner_settlement_items')->whereNotNull('order_no')->whereNotNull('line_no')
            ->groupBy('order_no', 'line_no')->select('order_no', 'line_no', DB::raw('SUM(basis_cents) as s'))->get()
            ->keyBy(fn ($r) => $r->order_no.'#'.$r->line_no);
        $rev = DB::table('settlement_reversals')->groupBy('order_no', 'line_no')->select('order_no', 'line_no', DB::raw('SUM(basis_cents) as s'))->get()
            ->keyBy(fn ($r) => $r->order_no.'#'.$r->line_no);
        $keys = $used->keys()->merge($rev->keys())->unique();
        foreach ($keys->chunk(500) as $chunk) {
            foreach ($chunk as $k) {
                [$no, $ln] = explode('#', (string) $k);
                $line = DB::table('market_order_lines')->where('order_no', $no)->where('line_no', (int) $ln)->first();
                if ($line === null) {
                    continue;
                }
                $total = (int) ($used[$k]->s ?? 0) + (int) ($rev[$k]->s ?? 0);
                $basis = (int) $line->settle_basis_cents;
                if ($total > $basis || ($line->settle_final_at !== null && $total !== $basis)) {
                    $issues[] = ['check' => 'settle_line_identity', 'order_no' => $no, 'line_no' => (int) $ln, 'settled_cents' => $total,
                        'settle_basis_cents' => $basis, 'final' => $line->settle_final_at !== null];
                }
            }
        }
        $payable = (int) DB::table('wallet_entries')->where('account', Accounts::PARTNER_PAYABLE)
            ->sum(DB::raw("CASE WHEN direction = 'C' THEN amount_cents ELSE -amount_cents END"));
        $deposit = (int) DB::table('partner_debt_applications')->where('kind', 'DEPOSIT')->sum('amount_cents');
        $offset = (int) DB::table('partner_statements')->sum('wallet_offset_cents');
        if ($payable !== $deposit - $offset) {
            $issues[] = ['check' => 'partner_payable_ledger', 'ledger_cents' => $payable, 'deposit_cents' => $deposit, 'offset_cents' => $offset];
        }
        $short = DB::table('partner_statements')->whereIn('status', ['PAID', 'CLOSED'])
            ->whereRaw('paid_cents + wallet_offset_cents < payable_cents')->limit(20)->pluck('statement_no')->all();
        if ($short !== []) {
            $issues[] = ['check' => 'statement_paid', 'statement_nos' => $short];
        }
        // 官网 Q4：分销恒等式（每行 分销人净额 + 卖家代扣 = 0，且不超过按顺序算出的分销佣金）
        $issues = array_merge($issues, app(\App\Billing\Commission\DistributionService::class)->identityIssues());

        return $issues;
    }

    /** @return list<array<string, mixed>> */
    private function checkPartner(int $cid): array
    {
        $issues = [];
        $calc = $this->wallets->recomputeTyped($cid);
        $cached = DB::table('typed_wallets')->where('company_id', $cid)->get()->keyBy('wallet_code');
        foreach (array_unique(array_merge(array_keys($calc), $cached->keys()->all())) as $code) {
            foreach (['available_cents', 'gift_cents', 'frozen_cents'] as $col) {
                $c = isset($cached[$code]) ? (int) $cached[$code]->{$col} : 0;
                $l = (int) ($calc[$code][$col] ?? 0);
                if ($c !== $l) {
                    $issues[] = ['check' => 'typed_wallet_balance', 'wallet_code' => $code, 'field' => $col, 'cached' => $c, 'ledger' => $l];
                }
            }
        }

        $partnerPaid = (int) DB::table('orders')->where('company_id', $cid)->where('status', 'PAID')->whereIn('type', ['PARTNER_FEE', 'WALLET_TOPUP'])
            ->sum(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents'));
        $partnerEntries = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'PARTNER_PAY')->where('direction', 'D')->sum('amount_cents');
        if ($partnerPaid !== $partnerEntries) {
            $issues[] = ['check' => 'partner_orders_vs_entries', 'orders_cents' => $partnerPaid, 'entries_cents' => $partnerEntries];
        }

        // 伙伴订单退款：退款单合计 = PARTNER_REFUND 冲减平台收入的分录合计
        $refunds = (int) DB::table('partner_refunds')->where('company_id', $cid)->sum('amount_cents');
        $refundEntries = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('biz_type', 'PARTNER_REFUND')
            ->where('account', Accounts::REVENUE)->where('direction', 'D')->sum('amount_cents');
        if ($refunds !== $refundEntries) {
            $issues[] = ['check' => 'partner_refunds', 'refunds_cents' => $refunds, 'entries_cents' => $refundEntries];
        }

        $penaltyNet = (int) DB::table('wallet_entries')->where('company_id', $cid)->where('account', Accounts::PENALTY_INCOME)
            ->sum(DB::raw("CASE WHEN direction = 'C' THEN amount_cents ELSE -amount_cents END"));
        $penaltyPaid = (int) DB::table('orders')->where('company_id', $cid)->where('type', 'PENALTY')
            ->sum(DB::raw('paid_gift_cents + paid_cash_cents + paid_typed_cents'));
        $deducted = (int) DB::table('typed_wallet_ops')->where('company_id', $cid)->where('op', 'deduct')->sum('amount_cents');
        // 执行后退回（REVERSED）的违约账单：订单 paid_* 保留历史实收，退回额从违约金收入里扣（X1 R2 P2-9）
        $reversed = (int) DB::table('penalties')->where('company_id', $cid)->sum(DB::raw('reversed_cash_cents + reversed_gift_cents + reversed_typed_cents'));
        if ($penaltyNet !== $penaltyPaid + $deducted - $reversed) {
            $issues[] = ['check' => 'penalty_income', 'ledger_cents' => $penaltyNet, 'penalties_cents' => $penaltyPaid, 'deducted_cents' => $deducted, 'reversed_cents' => $reversed];
        }

        $frozenCash = (int) DB::table('penalties')->where('company_id', $cid)->where('status', 'FROZEN')->sum('frozen_cash_cents');
        $mainFrozen = (int) (DB::table('wallets')->where('company_id', $cid)->value('frozen_cents') ?? 0);
        if ($mainFrozen < $frozenCash) {
            $issues[] = ['check' => 'penalty_frozen_cash', 'wallet_frozen_cents' => $mainFrozen, 'penalties_frozen_cents' => $frozenCash];
        }
        foreach (DB::table('penalties')->where('company_id', $cid)->where('status', 'FROZEN')->whereNotNull('typed_wallet_code')
            ->groupBy('typed_wallet_code')->select('typed_wallet_code', DB::raw('SUM(frozen_typed_cents) as s'))->get() as $r) {
            $f = (int) ($cached[$r->typed_wallet_code]->frozen_cents ?? 0);
            if ($f < (int) $r->s) {
                $issues[] = ['check' => 'penalty_frozen_typed', 'wallet_code' => $r->typed_wallet_code, 'wallet_frozen_cents' => $f, 'penalties_frozen_cents' => (int) $r->s];
            }
        }

        return $issues;
    }
}
