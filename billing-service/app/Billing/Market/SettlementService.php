<?php

namespace App\Billing\Market;

use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴结算明细（product/15 MH6；M2 §5.1–§5.5、§5.7）。经销制：买家的钱全是平台收入，结算明细只是「欠伙伴多少货款、什么时候能结」的台账，
 * 不进钱包复式账（线下对公付款）；只有「抵销转预存款 / 保证金」和「欠款扣保证金」走钱包账（科目 PLATFORM_PARTNER_PAYABLE）。
 *
 * 明细状态机（M2 §5.2）：
 *   PENDING ──到 settle_due_at──► DUE ──出单──► IN_STATEMENT ──结算单付款──► SETTLED
 *   PENDING / DUE ──售后──► ON_HOLD ──售后结束──► 回原状态（到期了就 DUE）
 *   IN_STATEMENT ──伙伴异议──► DISPUTED ──裁定：KEEP → DUE；VOID / ADJUST（双人）→ VOID（+ 调账明细 ADJUST 进下期）
 *   退款冲回：未出单的按金额调减（减到 0 即 VOID）；已出单未付的补负数行进本单并重算；已付的生成负数 REFUND_REVERSAL（DUE，进下一期）
 * 金额：basis_cents（结算基数）= amount_cents（伙伴货款）+ commission_cents（平台佣金）。冲回行三者都是负数。
 * 幂等：明细 idempotency_key = order_no:line_no:partner_id:milestone_no:type（M2 §5.7），冲回 idempotency_key 唯一。
 */
class SettlementService
{
    /** 还没结掉的明细状态（汇总、对账用） */
    public const OPEN = ['PENDING', 'ON_HOLD', 'DUE', 'DISPUTED', 'IN_STATEMENT'];

    /** 已出单、还能改单的结算单状态（退款冲回可补负数行进本单） */
    public const EDITABLE_STATEMENT = ['GENERATED', 'PARTIAL_DISPUTED', 'AWAITING_INVOICE'];

    public function __construct(private readonly MarketOrderService $orders) {}

    // ---------------- 写明细 ----------------

    /**
     * 批量写明细（market 在行完成 / 里程碑验收 / 留存时推）。
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function ingest(array $items): array
    {
        if ($items === [] || count($items) > 200) {
            throw BillingException::invalid('INVALID_ITEMS', '一次 1–200 条明细');
        }
        $out = [];
        foreach ($items as $i => $in) {
            $out[] = $this->ingestOne((array) $in, $i);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function ingestOne(array $in, int $idx): array
    {
        $subject = (int) ($in['partner_subject_id'] ?? $in['owner_partner_id'] ?? $in['partner_id'] ?? 0);
        if ($subject <= 0) {
            // 自营行（owner_type = PLATFORM）不结算；伙伴主体 id 从 1 起，不再把 1 当自营
            throw BillingException::invalid('INVALID_ITEMS', '第 '.($idx + 1).' 条缺少伙伴主体（自营商品不生成结算明细）');
        }
        $type = strtoupper((string) ($in['item_type'] ?? (! empty($in['retention_flag']) ? 'RETENTION' : 'SALE')));
        if (! in_array($type, ['SALE', 'RETENTION', 'GIFT_PURCHASE'], true)) {
            throw BillingException::invalid('INVALID_ITEMS', 'item_type 只能是 SALE / RETENTION / GIFT_PURCHASE（调账、冲回由 billing 生成）');
        }
        $basis = (int) ($in['basis_cents'] ?? $in['amount_cents'] ?? 0);
        if ($basis <= 0) {
            throw BillingException::invalid('INVALID_ITEMS', '第 '.($idx + 1).' 条结算基数要大于 0（免费商品不生成）');
        }
        if (empty($in['settle_due_at'])) {
            throw BillingException::invalid('INVALID_ITEMS', '第 '.($idx + 1).' 条缺少 settle_due_at');
        }
        $due = Carbon::parse((string) $in['settle_due_at']);
        $bp = max(0, min(10000, (int) ($in['commission_bp'] ?? 0)));
        $commission = array_key_exists('commission_cents', $in) ? (int) $in['commission_cents'] : intdiv($basis * $bp * 2 + 10000, 20000);
        if ($commission < 0 || $commission > $basis) {
            throw BillingException::invalid('INVALID_ITEMS', '第 '.($idx + 1).' 条佣金要在 0 到结算基数之间');
        }
        $orderNo = isset($in['order_no']) && $in['order_no'] !== '' ? (string) $in['order_no'] : null;
        $lineNo = isset($in['line_no']) ? (int) $in['line_no'] : null;
        $milestone = isset($in['milestone_no']) ? (int) $in['milestone_no'] : null;
        $mode = strtoupper((string) ($in['settle_mode'] ?? 'RESALE'));
        $order = null;
        $line = null;
        if ($orderNo !== null) {
            $order = $this->orders->findOrFail($orderNo);
            $orderNo = $order->order_no;
            if ($lineNo !== null) {
                $line = DB::table('market_order_lines')->where('order_no', $orderNo)->where('line_no', $lineNo)->first();
                if ($line === null) {
                    throw BillingException::invalid('INVALID_ITEMS', '订单 '.$orderNo.' 没有第 '.$lineNo.' 行');
                }
                if ($line->owner_type !== 'PARTNER' || (int) $line->owner_partner_id !== $subject) {
                    throw BillingException::invalid('LINE_OWNER_MISMATCH', '订单行的主人伙伴和明细不一致', ['line_no' => $lineNo, 'owner_partner_id' => (int) $line->owner_partner_id]);
                }
                $mode = (string) $line->settle_mode;
            }
        }
        if (! in_array($mode, ['RESALE', 'MARKETPLACE'], true)) {
            throw BillingException::invalid('INVALID_ITEMS', 'settle_mode 只能是 RESALE / MARKETPLACE');
        }
        if ($mode === 'MARKETPLACE') {
            MarketOrderService::assertMarketplace();
        }
        $key = (string) ($in['idempotency_key'] ?? implode(':', [$orderNo ?? '-', $lineNo ?? '-', $subject, $milestone ?? '-', $type]));
        $existing = DB::table('partner_settlement_items')->where('idempotency_key', $key)->first();
        if ($existing !== null) {
            // MKI：被退款冲回原地调减过的明细（reversal_no 非空）基数已经不是原值，market outbox 重投时只比主体不比金额，
            // 否则「补 99 号明细后立即冲回」这类场景一旦重投就永远 409（outbox 重试到 DEAD）
            $reduced = $existing->reversal_no !== null && (int) $existing->basis_cents < $basis;
            if ((! $reduced && (int) $existing->basis_cents !== $basis) || (int) $existing->partner_subject_id !== $subject) {
                throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这条明细已经写过、金额不同', ['item_no' => $existing->item_no]);
            }

            return $this->presentItem($existing) + ['duplicate' => true];
        }
        try {
            $row = DB::transaction(function () use ($in, $subject, $type, $basis, $bp, $commission, $due, $orderNo, $lineNo, $milestone, $mode, $key, $order, $line) {
                if ($line !== null) {
                    // 不超结：这一行所有未作废明细的基数 + 本条 ≤ 行结算基数 − 已冲回（M2 §5.7 恒等式的上界）
                    DB::table('market_order_lines')->where('id', $line->id)->lockForUpdate()->first();
                    $used = (int) DB::table('partner_settlement_items')->where('order_no', $orderNo)->where('line_no', $lineNo)->where('status', '<>', 'VOID')->sum('basis_cents');
                    $reversed = (int) DB::table('settlement_reversals')->where('order_no', $orderNo)->where('line_no', $lineNo)->sum('basis_cents');
                    $cap = (int) $line->settle_basis_cents - $reversed;
                    if ($used + $basis > $cap) {
                        throw BillingException::conflict('SETTLE_EXCEEDS_BASIS', '这一行的结算明细超过了行结算基数', ['line_no' => $lineNo, 'cap_cents' => $cap, 'used_cents' => $used]);
                    }
                }
                $no = Ids::make('SI');
                DB::table('partner_settlement_items')->insert([
                    'item_no' => $no, 'idempotency_key' => mb_substr($key, 0, 191), 'partner_subject_id' => $subject,
                    'partner_company_id' => isset($in['partner_company_id']) ? (int) $in['partner_company_id'] : ($line?->partner_company_id),
                    'membership_id' => isset($in['membership_id']) ? (int) $in['membership_id'] : null,
                    'order_no' => $orderNo, 'market_order_no' => $order?->ref_id ?? (isset($in['market_order_no']) ? (string) $in['market_order_no'] : null),
                    'line_no' => $lineNo, 'product_id' => isset($in['product_id']) ? (int) $in['product_id'] : ($line?->product_id),
                    'item_type' => $type, 'bundle_id' => isset($in['bundle_id']) ? (int) $in['bundle_id'] : ($line?->bundle_id),
                    'milestone_no' => $milestone, 'share_bp' => isset($in['share_bp']) ? (int) $in['share_bp'] : null,
                    'retention_flag' => $type === 'RETENTION' || ! empty($in['retention_flag']),
                    'discount_bearer' => $in['discount_bearer'] ?? $line?->discount_bearer,
                    'basis_cents' => $basis, 'commission_bp' => $bp, 'commission_cents' => $commission, 'amount_cents' => $basis - $commission,
                    'status' => $due->lte(now()) ? 'DUE' : 'PENDING', 'settle_due_at' => $due,
                    'settle_mode' => $mode, 'note' => isset($in['note']) ? mb_substr((string) $in['note'], 0, 255) : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->touchPartner($subject, isset($in['partner_company_id']) ? (int) $in['partner_company_id'] : ($line?->partner_company_id !== null ? (int) $line->partner_company_id : null), $in['settlement_cycle'] ?? null);
                if ($line !== null && ! empty($in['line_final'])) {
                    DB::table('market_order_lines')->where('id', $line->id)->update(['settle_final_at' => now(), 'updated_at' => now()]);
                }

                return DB::table('partner_settlement_items')->where('item_no', $no)->first();
            });
        } catch (QueryException $e) {
            $again = DB::table('partner_settlement_items')->where('idempotency_key', $key)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->presentItem($again) + ['duplicate' => true];
        }

        return $this->presentItem($row) + ['duplicate' => false];
    }

    /** 伙伴结算档案：记下伙伴企业号和结算周期（周期只在 BY_ENTITLEMENT 模式下生效） */
    public function touchPartner(int $subject, ?int $companyId, mixed $cycle): void
    {
        $cycle = strtoupper((string) $cycle);
        $cycle = in_array($cycle, ['MONTHLY', 'SEMI_MONTHLY', 'WEEKLY'], true) ? $cycle : null;
        $row = DB::table('settlement_partners')->where('partner_subject_id', $subject)->first();
        if ($row === null) {
            DB::table('settlement_partners')->insertOrIgnore([
                'partner_subject_id' => $subject, 'partner_company_id' => $companyId, 'settlement_cycle' => $cycle ?? 'MONTHLY',
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }
        $upd = [];
        if ($companyId !== null && $companyId > 0 && (int) $row->partner_company_id !== $companyId) {
            $upd['partner_company_id'] = $companyId;
        }
        if ($cycle !== null && $row->settlement_cycle !== $cycle) {
            $upd['settlement_cycle'] = $cycle;
        }
        if ($upd !== []) {
            DB::table('settlement_partners')->where('id', $row->id)->update($upd + ['updated_at' => now()]);
        }
    }

    // ---------------- 售后冻结 ----------------

    /** 售后期内买家申请售后 → 这一单（或这一行）未出单的明细冻结。返回冻结条数。 */
    public function hold(string $orderNo, ?int $lineNo, string $ref): int
    {
        $order = $this->orders->findOrFail($orderNo);

        return DB::transaction(function () use ($order, $lineNo, $ref) {
            $q = DB::table('partner_settlement_items')->where('order_no', $order->order_no)->whereIn('status', ['PENDING', 'DUE']);
            if ($lineNo !== null) {
                $q->where('line_no', $lineNo);
            }
            $n = 0;
            foreach ($q->lockForUpdate()->get() as $it) {
                $n += DB::table('partner_settlement_items')->where('id', $it->id)->where('status', $it->status)->update([
                    'status' => 'ON_HOLD', 'hold_ref' => mb_substr($ref, 0, 64), 'hold_prev_status' => $it->status, 'updated_at' => now(),
                ]);
            }

            return $n;
        });
    }

    /** 售后结束 → 解冻（到期了直接 DUE）。只解同一个 hold_ref 冻的。 */
    public function release(string $orderNo, ?int $lineNo, string $ref): int
    {
        $order = $this->orders->findOrFail($orderNo);

        return DB::transaction(function () use ($order, $lineNo, $ref) {
            $q = DB::table('partner_settlement_items')->where('order_no', $order->order_no)->where('status', 'ON_HOLD')->where('hold_ref', $ref);
            if ($lineNo !== null) {
                $q->where('line_no', $lineNo);
            }
            $n = 0;
            foreach ($q->lockForUpdate()->get() as $it) {
                $to = $it->settle_due_at !== null && Carbon::parse($it->settle_due_at)->lte(now()) ? 'DUE' : 'PENDING';
                $n += DB::table('partner_settlement_items')->where('id', $it->id)->where('status', 'ON_HOLD')->update([
                    'status' => $to, 'hold_ref' => null, 'hold_prev_status' => null, 'updated_at' => now(),
                ]);
            }

            return $n;
        });
    }

    // ---------------- 退款冲回（M2 §5.5） ----------------

    /**
     * 冲回一行的结算基数（basis_cents，或 ratio_bp 按该行当前未冲回基数的比例）。佣金按比例一起冲回。
     *
     * @return array<string, mixed>
     */
    public function reverse(array $in): array
    {
        $idem = (string) $in['idempotency_key'];
        $existing = DB::table('settlement_reversals')->where('idempotency_key', $idem)->first();
        if ($existing !== null) {
            return ['reversal_no' => $existing->reversal_no, 'basis_cents' => (int) $existing->basis_cents, 'detail' => json_decode((string) $existing->detail, true), 'duplicate' => true];
        }
        $order = $this->orders->findOrFail((string) $in['order_no']);
        $lineNo = (int) $in['line_no'];
        try {
            return DB::transaction(function () use ($in, $idem, $order, $lineNo) {
                $line = DB::table('market_order_lines')->where('order_no', $order->order_no)->where('line_no', $lineNo)->lockForUpdate()->first();
                if ($line === null) {
                    throw BillingException::invalid('INVALID_LINES', '订单里没有第 '.$lineNo.' 行');
                }
                $items = DB::table('partner_settlement_items')->where('order_no', $order->order_no)->where('line_no', $lineNo)
                    ->where('status', '<>', 'VOID')->orderByDesc('id')->lockForUpdate()->get();
                $net = (int) $items->sum('basis_cents');
                $x = isset($in['basis_cents']) ? (int) $in['basis_cents'] : intdiv($net * (int) ($in['ratio_bp'] ?? 0) * 2 + 10000, 20000);
                if ($x <= 0 || $x > $net) {
                    throw BillingException::conflict('REVERSAL_EXCEEDS_SETTLED', '冲回金额超过这一行未冲回的结算基数', ['reversible_cents' => max(0, $net), 'line_no' => $lineNo]);
                }
                $no = Ids::make('SR');
                $detail = [];
                $left = $x;
                $children = [];
                foreach ($items as $it) {
                    if ((int) $it->basis_cents < 0) {
                        $children[(int) $it->parent_item_id] = ($children[(int) $it->parent_item_id] ?? 0) + (int) $it->basis_cents;
                    }
                }
                $touched = [];
                foreach ($items as $it) {
                    if ($left <= 0) {
                        break;
                    }
                    if ((int) $it->basis_cents <= 0) {
                        continue;
                    }
                    $room = (int) $it->basis_cents + ($children[(int) $it->id] ?? 0);
                    if ($room <= 0) {
                        continue;
                    }
                    $take = min($left, $room);
                    $cut = intdiv((int) $it->commission_cents * $take * 2 + (int) $it->basis_cents, 2 * (int) $it->basis_cents);
                    if (in_array($it->status, ['PENDING', 'DUE', 'ON_HOLD', 'DISPUTED'], true) && ! isset($children[(int) $it->id])) {
                        // 未出单：原地调减，减到 0 作废
                        $nb = (int) $it->basis_cents - $take;
                        $nc = $nb === 0 ? 0 : (int) $it->commission_cents - $cut;
                        DB::table('partner_settlement_items')->where('id', $it->id)->update([
                            'basis_cents' => $nb, 'commission_cents' => $nc, 'amount_cents' => $nb - $nc,
                            'status' => $nb === 0 ? 'VOID' : $it->status, 'reversal_no' => $no, 'updated_at' => now(),
                        ]);
                        $detail[] = ['item_no' => $it->item_no, 'action' => $nb === 0 ? 'VOID' : 'REDUCE', 'basis_cents' => $take];
                    } else {
                        // 已出单 / 已结：补一条负数冲回行（本单还能改就进本单重算，否则进下一期）
                        $st = $it->statement_id ? DB::table('partner_statements')->where('id', $it->statement_id)->lockForUpdate()->first() : null;
                        $intoStatement = $it->status === 'IN_STATEMENT' && $st !== null && in_array($st->status, self::EDITABLE_STATEMENT, true);
                        $rno = Ids::make('SI');
                        DB::table('partner_settlement_items')->insert([
                            'item_no' => $rno, 'idempotency_key' => 'reversal:'.$no.':'.$it->id, 'partner_subject_id' => $it->partner_subject_id,
                            'partner_company_id' => $it->partner_company_id, 'membership_id' => $it->membership_id,
                            'order_no' => $it->order_no, 'market_order_no' => $it->market_order_no, 'line_no' => $it->line_no, 'product_id' => $it->product_id,
                            'item_type' => 'REFUND_REVERSAL', 'bundle_id' => $it->bundle_id, 'milestone_no' => $it->milestone_no, 'share_bp' => $it->share_bp,
                            'retention_flag' => $it->retention_flag, 'discount_bearer' => $it->discount_bearer,
                            'basis_cents' => -$take, 'commission_bp' => $it->commission_bp, 'commission_cents' => -$cut, 'amount_cents' => -$take + $cut,
                            'status' => $intoStatement ? 'IN_STATEMENT' : 'DUE', 'settle_due_at' => now(),
                            'statement_id' => $intoStatement ? $st->id : null, 'parent_item_id' => $it->id, 'reversal_no' => $no,
                            'settle_mode' => $it->settle_mode, 'note' => mb_substr('退款冲回 '.($in['refund_no'] ?? ''), 0, 255),
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                        if ($intoStatement) {
                            $touched[$st->id] = true;
                        }
                        $detail[] = ['item_no' => $it->item_no, 'action' => $intoStatement ? 'NEGATIVE_IN_STATEMENT' : 'NEGATIVE_NEXT_CYCLE', 'reversal_item_no' => $rno, 'basis_cents' => $take];
                    }
                    $left -= $take;
                }
                foreach (array_keys($touched) as $sid) {
                    app(StatementService::class)->recalc((int) $sid);
                }
                DB::table('settlement_reversals')->insert([
                    'reversal_no' => $no, 'idempotency_key' => $idem, 'order_no' => $order->order_no, 'line_no' => $lineNo,
                    'refund_no' => isset($in['refund_no']) ? mb_substr((string) $in['refund_no'], 0, 40) : null, 'basis_cents' => $x,
                    'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE), 'created_at' => now(),
                ]);

                return ['reversal_no' => $no, 'basis_cents' => $x, 'detail' => $detail, 'duplicate' => false];
            });
        } catch (QueryException $e) {
            $again = DB::table('settlement_reversals')->where('idempotency_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return ['reversal_no' => $again->reversal_no, 'basis_cents' => (int) $again->basis_cents, 'detail' => json_decode((string) $again->detail, true), 'duplicate' => true];
        }
    }

    /** 到期的 PENDING → DUE（billing:settlement 每天跑；写明细时已到期的直接是 DUE） */
    public function sweepDue(): int
    {
        return DB::table('partner_settlement_items')->where('status', 'PENDING')->where('settle_due_at', '<=', now())
            ->update(['status' => 'DUE', 'updated_at' => now()]);
    }

    /**
     * 未结、欠款、冻结合计（P1 退出、P6 上架闸门、MB 用）。
     *
     * @return array<string, mixed>
     */
    public function summary(int $subject): array
    {
        $by = DB::table('partner_settlement_items')->where('partner_subject_id', $subject)->whereIn('status', ['PENDING', 'ON_HOLD', 'DUE', 'DISPUTED'])
            ->groupBy('status')->select('status', DB::raw('SUM(amount_cents) as s'))->pluck('s', 'status');
        $retention = (int) DB::table('partner_settlement_items')->where('partner_subject_id', $subject)->where('retention_flag', true)
            ->whereIn('status', self::OPEN)->sum('amount_cents');
        $unpaid = 0;
        foreach (DB::table('partner_statements')->where('partner_subject_id', $subject)->where('direction', 'PAYABLE')
            ->whereNotIn('status', ['PAID', 'CLOSED', 'NETTED'])->get() as $s) {
            $unpaid += max(0, (int) $s->payable_cents - (int) $s->wallet_offset_cents - (int) $s->paid_cents);
        }
        $debts = DB::table('partner_debts')->where('partner_subject_id', $subject)->where('stage', '<>', 'CLEARED')->get();
        $debt = (int) $debts->sum(fn ($d) => (int) $d->amount_cents - (int) $d->recovered_cents);
        $overdue = (int) $debts->where('stage', 'OVERDUE')->sum(fn ($d) => (int) $d->amount_cents - (int) $d->recovered_cents);
        $pending = (int) ($by['PENDING'] ?? 0);
        $hold = (int) ($by['ON_HOLD'] ?? 0);
        $due = (int) ($by['DUE'] ?? 0);
        $disputed = (int) ($by['DISPUTED'] ?? 0);
        // F3（E07 P2-10）：分销代扣行（DIST_DEDUCT，amount 为负）在冷静期内是 WAITING，原来不计入合计 → 卖家看到的待结算比实际多。
        // 这里把还没出单的代扣（WAITING；PENDING / DUE / ON_HOLD 状态的已在上面按状态汇总）一并扣掉，单列 dist_deduct_waiting_cents（≤ 0）。
        $distWaiting = (int) DB::table('partner_settlement_items')->where('partner_subject_id', $subject)->where('status', 'WAITING')
            ->where('item_type', \App\Billing\Commission\DistributionService::DEDUCT)->sum('amount_cents');
        $unsettled = $pending + $hold + $due + $disputed + $unpaid + $distWaiting;

        return [
            'partner_subject_id' => $subject,
            'pending_cents' => $pending, 'on_hold_cents' => $hold, 'due_cents' => $due, 'disputed_cents' => $disputed,
            'in_statement_unpaid_cents' => $unpaid, 'retention_cents' => $retention, 'dist_deduct_waiting_cents' => $distWaiting,
            'unsettled_cents' => $unsettled, 'debt_cents' => $debt, 'overdue_debt_cents' => $overdue,
            'net_receivable_cents' => $unsettled - $debt,
            'has_overdue_debt' => $overdue > 0,
        ];
    }

    /** @return array<string, mixed> */
    public function presentItem(object $it): array
    {
        return [
            'id' => (int) $it->id, 'item_no' => $it->item_no, 'idempotency_key' => $it->idempotency_key,
            'partner_subject_id' => (int) $it->partner_subject_id, 'partner_company_id' => $it->partner_company_id !== null ? (int) $it->partner_company_id : null,
            'order_no' => $it->order_no, 'market_order_no' => $it->market_order_no, 'line_no' => $it->line_no !== null ? (int) $it->line_no : null,
            'product_id' => $it->product_id !== null ? (int) $it->product_id : null, 'item_type' => $it->item_type,
            'bundle_id' => $it->bundle_id !== null ? (int) $it->bundle_id : null, 'milestone_no' => $it->milestone_no !== null ? (int) $it->milestone_no : null,
            'share_bp' => $it->share_bp !== null ? (int) $it->share_bp : null, 'retention_flag' => (bool) $it->retention_flag,
            'discount_bearer' => $it->discount_bearer,
            'basis_cents' => (int) $it->basis_cents, 'commission_bp' => (int) $it->commission_bp, 'commission_cents' => (int) $it->commission_cents,
            'amount_cents' => (int) $it->amount_cents, 'status' => $it->status,
            'settle_due_at' => $it->settle_due_at ? Carbon::parse($it->settle_due_at)->toIso8601String() : null,
            'hold_ref' => $it->hold_ref, 'statement_id' => $it->statement_id !== null ? (int) $it->statement_id : null,
            'parent_item_id' => $it->parent_item_id !== null ? (int) $it->parent_item_id : null, 'reversal_no' => $it->reversal_no,
            'settle_mode' => $it->settle_mode, 'split_instruction_no' => $it->split_instruction_no, 'split_status' => $it->split_status,
            'psp_sub_merchant_id' => $it->psp_sub_merchant_id, 'split_at' => $it->split_at,
            'note' => $it->note, 'dispute_reason' => $it->dispute_reason,
            'settled_at' => $it->settled_at ? Carbon::parse($it->settled_at)->toIso8601String() : null,
            'created_at' => Carbon::parse($it->created_at)->toIso8601String(),
        ];
    }
}
