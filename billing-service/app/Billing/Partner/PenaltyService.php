<?php

namespace App\Billing\Partner;

use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\Support\TwoPerson;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 违约账单 PENALTY（product/13 Z5、H4；12 §7.2）。
 *
 * 建单（partner-service 双人审核后调）：一张 type=PENALTY 的订单 + 一行 penalties。建单即按顺序冻结（默认先企业现金余额，
 * 再保证金；顺序可配），冻不够的部分记「待缴」（arrears）。申诉期内钱只冻不划。
 *   execute：冻结 → 平台违约金收入；还有待缴的，订单保持待支付，企业在费用中心补缴（POST /billing/orders/{no}/pay）。
 *   cancel ：（只在执行前）全部解冻，订单 CANCELLED。
 *   reverse：（执行后，投诉处罚被撤销 / 申诉成立，X1 复核修复 R2 P2-9）原路退回：扣现金的退现金、扣保证金的退回保证金、
 *            没缴的欠款冲销；双人（operator ≠ approver），按幂等键 / 订单只做一次，状态 REVERSED，回调 REVERSED。
 * 每次状态变化都回调 partner-service（FROZEN / EXECUTED / PAID / CANCELLED），带 arrears_cents，partner-service 据此打 / 摘 ARREARS 标记。
 */
class PenaltyService
{
    public function __construct(
        private readonly WalletService $wallets,
        private readonly TypedWalletService $typed,
        private readonly PartnerCallbackService $callbacks,
    ) {}

    /**
     * @param  array<string, mixed>  $in  company_id, amount_cents, idempotency_key, reason, operator_id, approver_id, appeal_days?, deduct_order?, title?, ref_type?, ref_id?
     */
    public function create(array $in, string $service): object
    {
        $cid = (int) $in['company_id'];
        $amount = (int) $in['amount_cents'];
        $idem = (string) $in['idempotency_key'];
        $operator = (int) ($in['operator_id'] ?? 0);
        $approver = (int) ($in['approver_id'] ?? 0);
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少企业号');
        }
        $same = BillingException::conflict('DUAL_REVIEW_REQUIRED', '违约账单需要双人：operator_id 和 approver_id 都要填且不同');
        if ($operator <= 0 || $approver <= 0) {
            throw $same;
        }
        TwoPerson::assertPair($operator, $approver, $same, TwoPerson::isSystem($operator));
        $existing = DB::table('orders')->where('ext_idem_key', $idem)->first();
        if ($existing !== null) {
            if ((int) $existing->company_id !== $cid || $existing->type !== 'PENALTY' || (int) $existing->payable_cents !== $amount) {
                throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经建过另一张单', ['order_no' => $existing->order_no]);
            }
            $existing->_duplicate = true;

            return $existing;
        }
        $order = $this->deductOrder($in['deduct_order'] ?? null);
        $appealDays = isset($in['appeal_days']) ? max(0, (int) $in['appeal_days']) : (int) config('billing.partner.penalty_appeal_days', 7);

        try {
            $orderNo = DB::transaction(function () use ($cid, $amount, $idem, $operator, $approver, $in, $service, $order, $appealDays) {
                $wallet = $this->wallets->lock($cid);
                $remaining = $amount;
                $cash = 0;
                $typedAmt = 0;
                $typedCode = null;
                $legs = [];
                foreach ($order as $src) {
                    if ($remaining <= 0) {
                        break;
                    }
                    if ($src === 'CASH') {
                        $cash = min((int) $wallet->cash_cents, $remaining);
                        $remaining -= $cash;
                        $legs[] = [Accounts::CASH, 'D', $cash];
                        $legs[] = [Accounts::FROZEN, 'C', $cash];
                    } else {
                        $tw = $this->wallets->lockTyped($cid, $src);
                        $typedAmt = min((int) $tw->available_cents, $remaining);
                        $typedCode = $src;
                        $remaining -= $typedAmt;
                        $legs[] = [Accounts::TYPED_AVAILABLE, 'D', $typedAmt, $src];
                        $legs[] = [Accounts::TYPED_FROZEN, 'C', $typedAmt, $src];
                    }
                }
                $orderNo = Ids::make('PN');
                $reason = mb_substr((string) ($in['reason'] ?? ''), 0, 255);
                DB::table('orders')->insert([
                    'order_no' => $orderNo, 'company_id' => $cid, 'type' => 'PENALTY',
                    'sub_type' => isset($in['sub_type']) ? mb_substr(strtoupper((string) $in['sub_type']), 0, 16) : null,
                    'title' => mb_substr((string) ($in['title'] ?? ('违约账单'.($reason !== '' ? '：'.$reason : ''))), 0, 128),
                    'qty' => 1, 'months' => 0, 'list_cents' => $amount, 'credit_cents' => 0, 'payable_cents' => $amount,
                    'status' => 'PENDING', 'breakdown' => json_encode(['reason' => $reason, 'deduct_order' => $order], JSON_UNESCAPED_UNICODE),
                    // 违约账单不会超时关闭（pay-timeout 只关 expires_at 不为空的）
                    'expires_at' => null,
                    'ext_service' => mb_substr($service !== '' ? $service : 'partner-service', 0, 48), 'ext_idem_key' => $idem,
                    'ref_type' => isset($in['ref_type']) ? mb_substr((string) $in['ref_type'], 0, 48) : null,
                    'ref_id' => isset($in['ref_id']) ? mb_substr((string) $in['ref_id'], 0, 64) : null,
                    'order_lines' => json_encode([['item' => 'PENALTY', 'label' => '违约金', 'amount_cents' => $amount, 'credit_to' => 'PENALTY_INCOME']], JSON_UNESCAPED_UNICODE),
                    'operator_id' => $operator, 'created_by' => 0, 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($cash + $typedAmt > 0) {
                    $this->wallets->post($cid, 'PENALTY_FREEZE', $orderNo, 'penalty-freeze:'.$orderNo, $legs, '违约账单冻结 '.$orderNo, $operator);
                }
                DB::table('penalties')->insert([
                    'order_no' => $orderNo, 'company_id' => $cid, 'amount_cents' => $amount,
                    'frozen_cash_cents' => $cash, 'frozen_typed_cents' => $typedAmt, 'typed_wallet_code' => $typedCode,
                    'arrears_cents' => $remaining, 'status' => 'FROZEN', 'deduct_order' => json_encode($order),
                    'appeal_ends_at' => now()->addDays($appealDays), 'reason' => $reason,
                    'operator_id' => $operator, 'approver_id' => $approver, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $o = DB::table('orders')->where('order_no', $orderNo)->first();
                $this->callbacks->enqueue($o, 'FROZEN', ['penalty' => self::presentPenalty(DB::table('penalties')->where('order_no', $orderNo)->first())]);

                return $orderNo;
            }, 3);
        } catch (QueryException $e) {
            $again = DB::table('orders')->where('ext_idem_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }
            $again->_duplicate = true;

            return $again;
        }
        $this->callbacks->flushOrder($orderNo);

        return DB::table('orders')->where('order_no', $orderNo)->first();
    }

    /** @return list<string> */
    private function deductOrder(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : (array) config('billing.partner.penalty_deduct_order', ['CASH', 'DEPOSIT']);
        $out = [];
        $typedSeen = 0;
        foreach ($list as $src) {
            $src = strtoupper(trim((string) $src));
            if ($src === '' || in_array($src, $out, true)) {
                continue;
            }
            if ($src !== 'CASH') {
                $t = $this->typed->typeOrFail($src);
                if (! TypedWalletService::rule($t, 'penaltyable', false) || ! TypedWalletService::rule($t, 'freezable', true)) {
                    throw BillingException::conflict('WALLET_RULE_VIOLATION', $t->name.'不能被扣罚', ['wallet_code' => $t->code]);
                }
                // 一张违约账单最多从一个类型化钱包冻结（penalties 只记一个钱包编码）
                if (++$typedSeen > 1) {
                    throw BillingException::invalid('INVALID_DEDUCT_ORDER', '扣款顺序里最多一个钱包类型');
                }
                $src = $t->code;
            }
            $out[] = $src;
        }
        if ($out === []) {
            throw BillingException::invalid('INVALID_DEDUCT_ORDER', '扣款顺序不能为空');
        }

        return $out;
    }

    private function lockPenalty(string $orderNo): array
    {
        $o = DB::table('orders')->where('order_no', $orderNo)->where('type', 'PENALTY')->lockForUpdate()->first();
        if ($o === null) {
            throw BillingException::notFound('违约账单不存在');
        }
        $p = DB::table('penalties')->where('order_no', $orderNo)->lockForUpdate()->first();

        return [$o, $p];
    }

    /** 正式扣：冻结 → 平台违约金收入。重复调用返回当前状态。 */
    public function execute(string $orderNo, int $operator): object
    {
        DB::transaction(function () use ($orderNo, $operator): void {
            [$o, $p] = $this->lockPenalty($orderNo);
            if (in_array($p->status, ['EXECUTED', 'SETTLED'], true)) {
                return;
            }
            if ($p->status !== 'FROZEN') {
                throw BillingException::conflict('STATE_CONFLICT', '违约账单已撤销，不能执行', ['state' => $p->status, 'allowed' => ['FROZEN']]);
            }
            $cid = (int) $o->company_id;
            $cash = (int) $p->frozen_cash_cents;
            $typedAmt = (int) $p->frozen_typed_cents;
            if ($cash + $typedAmt > 0) {
                $legs = [[Accounts::FROZEN, 'D', $cash], [Accounts::PENALTY_INCOME, 'C', $cash + $typedAmt]];
                if ($typedAmt > 0) {
                    $legs[] = [Accounts::TYPED_FROZEN, 'D', $typedAmt, (string) $p->typed_wallet_code];
                }
                $this->wallets->post($cid, 'PENALTY_EXECUTE', $orderNo, 'penalty-execute:'.$orderNo, $legs, '违约账单执行 '.$orderNo, $operator);
            }
            $settled = (int) $p->arrears_cents === 0;
            DB::table('penalties')->where('id', $p->id)->update([
                'status' => $settled ? 'SETTLED' : 'EXECUTED', 'executed_by' => $operator, 'executed_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('orders')->where('id', $o->id)->update([
                'paid_cash_cents' => $cash, 'paid_typed_cents' => $typedAmt, 'paid_wallet_code' => $typedAmt > 0 ? $p->typed_wallet_code : null,
                'status' => $settled ? 'PAID' : 'PENDING', 'paid_at' => $settled ? now() : null,
                'fulfilled_at' => $settled ? now() : null, 'updated_at' => now(),
            ]);
            $o = DB::table('orders')->where('id', $o->id)->first();
            $p = DB::table('penalties')->where('id', $p->id)->first();
            $this->callbacks->enqueue($o, $settled ? 'PAID' : 'EXECUTED', ['penalty' => self::presentPenalty($p)]);
        });
        $this->callbacks->flushOrder($orderNo);

        return DB::table('orders')->where('order_no', $orderNo)->first();
    }

    /** 撤销（执行前）：全部解冻 */
    public function cancel(string $orderNo, int $operator, string $reason): object
    {
        DB::transaction(function () use ($orderNo, $operator, $reason): void {
            [$o, $p] = $this->lockPenalty($orderNo);
            if ($p->status === 'CANCELLED') {
                return;
            }
            if ($p->status !== 'FROZEN') {
                throw BillingException::conflict('STATE_CONFLICT', '违约账单已执行，不能撤销（要退请走退款，退到企业现金余额）', ['state' => $p->status, 'allowed' => ['FROZEN']]);
            }
            $cid = (int) $o->company_id;
            $cash = (int) $p->frozen_cash_cents;
            $typedAmt = (int) $p->frozen_typed_cents;
            if ($cash + $typedAmt > 0) {
                $this->wallets->post($cid, 'PENALTY_UNFREEZE', $orderNo, 'penalty-cancel:'.$orderNo, [
                    [Accounts::FROZEN, 'D', $cash], [Accounts::CASH, 'C', $cash],
                    [Accounts::TYPED_FROZEN, 'D', $typedAmt, $typedAmt > 0 ? (string) $p->typed_wallet_code : null],
                    [Accounts::TYPED_AVAILABLE, 'C', $typedAmt, $typedAmt > 0 ? (string) $p->typed_wallet_code : null],
                ], '违约账单撤销 '.$orderNo, $operator);
            }
            DB::table('penalties')->where('id', $p->id)->update([
                'status' => 'CANCELLED', 'cancelled_by' => $operator, 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_at' => now(),
            ]);
            DB::table('orders')->where('id', $o->id)->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'updated_at' => now()]);
            $o = DB::table('orders')->where('id', $o->id)->first();
            // 来源是结算欠款转来的违约账单：撤销后欠款恢复待追（product/15 MH6 追加）
            app(\App\Billing\Market\DebtService::class)->restoreFromPenalty($o, 'CANCELLED', $reason);
            $this->callbacks->enqueue($o, 'CANCELLED', ['penalty' => self::presentPenalty(DB::table('penalties')->where('id', $p->id)->first())]);
        });
        $this->callbacks->flushOrder($orderNo);

        return DB::table('orders')->where('order_no', $orderNo)->first();
    }

    /**
     * 执行后撤销（原路退回）。只认 EXECUTED / SETTLED；FROZEN 的请走 cancel（解冻），CANCELLED 的没扣过钱。
     * 退多少按订单实际收到的：paid_cash_cents（建单冻结的现金 + 现金补缴）退现金，paid_typed_cents 退回原钱包（paid_wallet_code，
     * 没有则用冻结时的钱包），paid_gift_cents（历史上不会有，兜底）退赠送金；剩下没缴的欠款记 written_off，不再追缴。
     * 分录：PLATFORM_PENALTY_INCOME 借（冲减违约金收入）/ 企业各账户贷，复式平衡。订单原 paid_* 不改，对账按 reversed_* 扣减。
     * 幂等：同一张单只冲正一次；同一幂等键重放返回当前结果；已冲正后换键再调也返回当前结果（不会退两次）。
     */
    public function reverse(string $orderNo, string $idem, int $operator, int $approver, string $reason): object
    {
        $same = BillingException::conflict('DUAL_REVIEW_REQUIRED', '违约账单退回需要双人：operator_id 和 approver_id 都要填且不同');
        if ($operator <= 0 || $approver <= 0) {
            throw $same;
        }
        TwoPerson::assertPair($operator, $approver, $same, TwoPerson::isSystem($operator));
        $byKey = DB::table('penalties')->where('reverse_idem_key', $idem)->first();
        if ($byKey !== null && $byKey->order_no !== $orderNo) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一张违约账单的退回', ['order_no' => $byKey->order_no]);
        }
        $done = DB::transaction(function () use ($orderNo, $idem, $operator, $approver, $reason): bool {
            [$o, $p] = $this->lockPenalty($orderNo);
            if ($p === null) {
                throw BillingException::notFound('违约账单不存在');
            }
            if ($p->status === 'REVERSED') {
                return false;
            }
            if (! in_array($p->status, ['EXECUTED', 'SETTLED'], true)) {
                throw BillingException::conflict('STATE_CONFLICT', $p->status === 'FROZEN' ? '违约账单还在申诉期（未执行），请走撤销（解冻）' : '违约账单已撤销，没有可退的钱',
                    ['state' => $p->status, 'allowed' => ['EXECUTED', 'SETTLED']]);
            }
            $cid = (int) $o->company_id;
            $cash = (int) $o->paid_cash_cents;
            $gift = (int) $o->paid_gift_cents;
            $typed = (int) ($o->paid_typed_cents ?? 0);
            $code = $typed > 0 ? strtoupper((string) ($o->paid_wallet_code ?: $p->typed_wallet_code)) : null;
            $writtenOff = max(0, (int) $p->arrears_cents - (int) $p->arrears_paid_cents);
            if ($cash + $gift + $typed > 0) {
                $this->wallets->lock($cid);
                if ($code !== null) {
                    $this->wallets->lockTyped($cid, $code);
                }
                $this->wallets->post($cid, 'PENALTY_REVERSE', $orderNo, 'penalty-reverse:'.$orderNo, [
                    [Accounts::PENALTY_INCOME, 'D', $cash + $gift + $typed],
                    [Accounts::CASH, 'C', $cash],
                    [Accounts::GIFT, 'C', $gift],
                    [Accounts::TYPED_AVAILABLE, 'C', $typed, $code],
                ], '违约账单退回 '.$orderNo, $operator);
            }
            DB::table('penalties')->where('id', $p->id)->update([
                'status' => 'REVERSED', 'reversed_cash_cents' => $cash, 'reversed_gift_cents' => $gift, 'reversed_typed_cents' => $typed,
                'reversed_wallet_code' => $code, 'written_off_cents' => $writtenOff, 'reverse_idem_key' => $idem,
                'reverse_reason' => mb_substr($reason, 0, 255), 'reversed_by' => $operator, 'reverse_approver_id' => $approver,
                'reversed_at' => now(), 'updated_at' => now(),
            ]);
            // 还有待缴的单（PENDING）不再能缴：关掉；已缴清的（PAID）保留 PAID（paid_* 是历史实收），退回看 penalty.reversed_*
            if ($o->status === 'PENDING') {
                DB::table('orders')->where('id', $o->id)->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'updated_at' => now()]);
            }
            $o = DB::table('orders')->where('id', $o->id)->first();
            app(\App\Billing\Market\DebtService::class)->restoreFromPenalty($o, 'REVERSED', $reason);
            $this->callbacks->enqueue($o, 'REVERSED', [
                'refund_cents' => $cash + $gift + $typed, 'written_off_cents' => $writtenOff,
                'penalty' => self::presentPenalty(DB::table('penalties')->where('id', $p->id)->first()),
            ]);

            return true;
        }, 3);
        if ($done) {
            $this->callbacks->flushOrder($orderNo);
        }

        return DB::table('orders')->where('order_no', $orderNo)->first();
    }

    /**
     * 企业补缴待缴部分（OrderService::pay 转过来，订单行已锁）。只能用现金（不用赠送金），或者可扣罚的钱包类型（如保证金）。
     */
    public function payArrearsLocked(object $order, ?string $sourceCode, int $userId, PartnerOrderService $orders): object
    {
        $p = DB::table('penalties')->where('order_no', $order->order_no)->lockForUpdate()->first();
        if ($p === null) {
            throw BillingException::notFound('违约账单不存在');
        }
        if ($p->status === 'FROZEN') {
            throw BillingException::conflict('PENALTY_IN_APPEAL', '违约账单在申诉期内，期满或申诉驳回后才能缴', ['appeal_ends_at' => Carbon::parse($p->appeal_ends_at)->toIso8601String()]);
        }
        $due = (int) $p->arrears_cents - (int) $p->arrears_paid_cents;
        if ($p->status !== 'EXECUTED' || $due <= 0) {
            throw BillingException::conflict('ORDER_NOT_PAYABLE', '这张违约账单没有待缴金额', ['status' => $p->status]);
        }
        $cid = (int) $order->company_id;
        $cash = 0;
        $typedAmt = 0;
        if ($sourceCode !== null) {
            $orders->payFromTyped($cid, $sourceCode, 'PENALTY', $due, false, 'PENALTY_PAY', $order->order_no, 'penalty-pay:'.$order->order_no.':'.$p->arrears_paid_cents, $userId, Accounts::PENALTY_INCOME);
            $typedAmt = $due;
        } else {
            $w = $this->wallets->lock($cid);
            if ($due > (int) $w->cash_cents) {
                throw BillingException::insufficientBalance($due, (int) $w->cash_cents);
            }
            $this->wallets->post($cid, 'PENALTY_PAY', $order->order_no, 'penalty-pay:'.$order->order_no.':'.$p->arrears_paid_cents, [
                [Accounts::CASH, 'D', $due], [Accounts::PENALTY_INCOME, 'C', $due],
            ], '补缴违约金 '.$order->order_no, $userId);
            $cash = $due;
        }
        DB::table('penalties')->where('id', $p->id)->update(['arrears_paid_cents' => (int) $p->arrears_paid_cents + $due, 'status' => 'SETTLED', 'updated_at' => now()]);
        DB::table('orders')->where('id', $order->id)->update([
            'paid_cash_cents' => (int) $order->paid_cash_cents + $cash,
            'paid_typed_cents' => (int) $order->paid_typed_cents + $typedAmt,
            'paid_wallet_code' => $order->paid_wallet_code ?? ($typedAmt > 0 ? strtoupper((string) $sourceCode) : null),
            'status' => 'PAID', 'paid_at' => now(), 'fulfilled_at' => now(), 'updated_at' => now(),
        ]);
        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->callbacks->enqueue($fresh, 'PAID', ['penalty' => self::presentPenalty(DB::table('penalties')->where('id', $p->id)->first())]);

        return $fresh;
    }

    /** @return array<string, mixed> */
    public static function presentPenalty(object $p): array
    {
        return [
            'status' => $p->status,
            'amount_cents' => (int) $p->amount_cents,
            'frozen_cash_cents' => (int) $p->frozen_cash_cents,
            'frozen_typed_cents' => (int) $p->frozen_typed_cents,
            'typed_wallet_code' => $p->typed_wallet_code,
            // 已冲正（REVERSED）的单剩余欠款已冲销，不再显示待缴
            'arrears_cents' => ($p->status ?? null) === 'REVERSED' ? 0 : max(0, (int) $p->arrears_cents - (int) $p->arrears_paid_cents),
            'arrears_total_cents' => (int) $p->arrears_cents,
            'arrears_paid_cents' => (int) $p->arrears_paid_cents,
            'appeal_ends_at' => $p->appeal_ends_at ? Carbon::parse($p->appeal_ends_at)->toIso8601String() : null,
            'reason' => $p->reason,
            'executed_at' => $p->executed_at ? Carbon::parse($p->executed_at)->toIso8601String() : null,
            'cancelled_at' => $p->cancelled_at ? Carbon::parse($p->cancelled_at)->toIso8601String() : null,
            'reversed_at' => ! empty($p->reversed_at) ? Carbon::parse($p->reversed_at)->toIso8601String() : null,
            'reversed_cents' => (int) ($p->reversed_cash_cents ?? 0) + (int) ($p->reversed_gift_cents ?? 0) + (int) ($p->reversed_typed_cents ?? 0),
            'reversed_cash_cents' => (int) ($p->reversed_cash_cents ?? 0),
            'reversed_typed_cents' => (int) ($p->reversed_typed_cents ?? 0),
            'reversed_wallet_code' => $p->reversed_wallet_code ?? null,
            'written_off_cents' => (int) ($p->written_off_cents ?? 0),
        ];
    }
}
