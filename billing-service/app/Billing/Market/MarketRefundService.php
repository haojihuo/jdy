<?php

namespace App\Billing\Market;

use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 市场订单退款（product/15 MH3；M1 §5.3、§5.6；14 §3.10）。
 *
 *   - 按行部分退：请求给 lines[{line_no, amount_cents}]（或只给 amount_cents，按各行剩余可退额比例拆）；每行累计退款 ≤ 该行实付分摊。
 *   - 按支付构成退回企业余额：每行付款时已经记了「现金 / 赠送金 / 钱包」三份，退款按该行剩余的三份比例拆（最大余数法），
 *     现金回现金、赠送金回赠送金、预存款回预存款（不会变成现金）。
 *   - 双人审核（沿用退款双人，M1 §5.6「billing 退款双人审核通过」）：发起（market 带 operator_id）→ 另一个人审批。
 *     · market 已在自己那边做完双人（带了 approver_id 且 ≠ operator_id）：建单即执行；
 *     · 否则挂 PENDING，平台在 billing 端 /billing/admin/market-refunds/{no}/approve 审批（审批人 ≠ 发起人，系统发起的也要人批）。
 *   - 售后退款和自动退款，批准时、记账前各去 market 核对一次（按「安装失败」退的要重查安装记录）；核对不通过或问不到，单子留在待审、不动钱。驳回不用核对。
 *   - 审批通过才记账：借 平台收入 贷 企业现金 / 赠送金 / 类型化钱包（biz_type = MARKET_REFUND），并回调 market REFUNDED（带行号）。
 *     结算冲回不在这里做：是否冲伙伴（平台 / 安装器原因不冲）由 market 判断后调 settlement-items/reverse。
 *   - 幂等：idempotency_key 唯一，重放返回同一张（换金额 409 IDEMPOTENCY_CONFLICT）。
 */
class MarketRefundService
{
    /** 要去 market 核对的退款来源：售后、安装失败自动退款、平台特批、先行赔付（后两种要核对应用已经卸载干净） */
    private const VERIFY_KINDS = ['AFTERSALE', 'AUTO', 'SPECIAL', 'COMPENSATION'];

    private const VERIFY_TIMEOUT = 20;

    public function __construct(
        private readonly WalletService $wallets,
        private readonly MarketOrderService $orders,
        private readonly MarketOutbox $outbox,
    ) {}

    /** @return array<string, mixed> */
    public function request(string $no, array $in): array
    {
        $idem = (string) $in['idempotency_key'];
        $operator = (int) ($in['operator_id'] ?? 0);
        $approver = (int) ($in['approver_id'] ?? 0);
        $order = $this->orders->findOrFail($no);
        $existing = DB::table('market_refunds')->where('idempotency_key', $idem)->first();
        if ($existing !== null) {
            return $this->replay($existing, $order, $in);
        }
        if ($approver > 0 && self::samePerson($approver, $operator)) {
            throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '发起人和审批人必须是不同的人');
        }
        try {
            $refund = DB::transaction(function () use ($order, $in, $idem, $operator) {
                $o = DB::table('orders')->where('id', $order->id)->lockForUpdate()->first();
                if ($o->status !== 'PAID') {
                    throw BillingException::conflict('STATE_CONFLICT', '只有已支付的订单能退款', ['state' => $o->status, 'allowed' => ['PAID']]);
                }
                $lines = DB::table('market_order_lines')->where('order_no', $o->order_no)->orderBy('line_no')->lockForUpdate()->get()->keyBy('line_no');
                $reserved = $this->reserved($o->order_no);
                $remaining = [];
                foreach ($lines as $ln => $l) {
                    $r = $reserved[$ln] ?? ['cash' => 0, 'gift' => 0, 'typed' => 0];
                    $remaining[$ln] = [
                        'cash' => (int) $l->paid_cash_cents - (int) $l->refunded_cash_cents - $r['cash'],
                        'gift' => (int) $l->paid_gift_cents - (int) $l->refunded_gift_cents - $r['gift'],
                        'typed' => (int) $l->paid_typed_cents - (int) $l->refunded_typed_cents - $r['typed'],
                    ];
                }
                $want = $this->wanted($in, $remaining);
                $parts = [];
                $tot = ['cash' => 0, 'gift' => 0, 'typed' => 0];
                foreach ($want as $ln => $amt) {
                    if (! isset($remaining[$ln])) {
                        throw BillingException::invalid('INVALID_LINES', '订单里没有第 '.$ln.' 行', ['line_no' => $ln]);
                    }
                    $rem = $remaining[$ln];
                    $left = $rem['cash'] + $rem['gift'] + $rem['typed'];
                    if ($amt <= 0 || $amt > $left) {
                        throw BillingException::conflict('REFUND_EXCEEDS_PAID', '第 '.$ln.' 行退款金额超过可退金额', [
                            'line_no' => $ln, 'refundable_cents' => max(0, $left),
                        ]);
                    }
                    // 原路退：按该行剩余构成比例拆（顺序 现金、钱包、赠送金；尾差落在赠送金上）
                    [$c, $t, $g] = MarketOrderService::split($amt, [$rem['cash'], $rem['typed'], $rem['gift']]);
                    $parts[] = ['line_no' => $ln, 'amount_cents' => $amt, 'cash_cents' => $c, 'gift_cents' => $g, 'typed_cents' => $t];
                    $tot['cash'] += $c;
                    $tot['gift'] += $g;
                    $tot['typed'] += $t;
                }
                $no = Ids::make('MR');
                DB::table('market_refunds')->insert([
                    'refund_no' => $no, 'idempotency_key' => $idem, 'order_no' => $o->order_no, 'market_order_no' => $o->ref_id,
                    'company_id' => $o->company_id, 'amount_cents' => array_sum(array_column($parts, 'amount_cents')),
                    'cash_cents' => $tot['cash'], 'gift_cents' => $tot['gift'], 'typed_cents' => $tot['typed'],
                    'wallet_code' => $tot['typed'] > 0 ? $o->paid_wallet_code : null,
                    'lines' => json_encode($parts, JSON_UNESCAPED_UNICODE),
                    'reason' => mb_substr((string) ($in['reason'] ?? ''), 0, 255),
                    'reason_kind' => isset($in['reason_kind']) ? mb_substr(strtoupper((string) $in['reason_kind']), 0, 32) : null,
                    'after_sale_no' => isset($in['after_sale_no']) ? mb_substr((string) $in['after_sale_no'], 0, 64) : null,
                    'status' => 'PENDING', 'requested_by' => $operator, 'created_at' => now(), 'updated_at' => now(),
                ]);

                return DB::table('market_refunds')->where('refund_no', $no)->first();
            });
        } catch (QueryException $e) {
            $again = DB::table('market_refunds')->where('idempotency_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->replay($again, $order, $in);
        }
        if ($approver > 0) {
            // market 那边已经两个人签过（发起人 ≠ 审批人）：直接执行
            return $this->review($refund->refund_no, true, $approver, (string) ($in['approve_note'] ?? 'market 双人审核通过'));
        }

        return $this->present($refund, false);
    }

    /** @return array<string, mixed> */
    private function replay(object $r, object $order, array $in): array
    {
        $amount = isset($in['amount_cents']) ? (int) $in['amount_cents'] : array_sum(array_map(static fn ($l) => (int) ($l['amount_cents'] ?? 0), (array) ($in['lines'] ?? [])));
        if ($r->order_no !== $order->order_no || ($amount > 0 && (int) $r->amount_cents !== $amount)) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一笔退款', ['refund_no' => $r->refund_no]);
        }

        return $this->present($r, true);
    }

    /**
     * 待审批退款占住的各行构成（防两笔待审退款一起超退）。
     *
     * @return array<int, array{cash:int, gift:int, typed:int}>
     */
    private function reserved(string $orderNo): array
    {
        $out = [];
        foreach (DB::table('market_refunds')->where('order_no', $orderNo)->where('status', 'PENDING')->get() as $r) {
            foreach (json_decode((string) $r->lines, true) ?: [] as $l) {
                $ln = (int) $l['line_no'];
                $out[$ln] ??= ['cash' => 0, 'gift' => 0, 'typed' => 0];
                $out[$ln]['cash'] += (int) $l['cash_cents'];
                $out[$ln]['gift'] += (int) $l['gift_cents'];
                $out[$ln]['typed'] += (int) $l['typed_cents'];
            }
        }

        return $out;
    }

    /**
     * 每行要退多少。给了 lines 就按行；只给 amount_cents 就按各行剩余可退额比例拆。
     *
     * @param  array<int, array{cash:int, gift:int, typed:int}>  $remaining
     * @return array<int, int>
     */
    private function wanted(array $in, array $remaining): array
    {
        if (! empty($in['lines'])) {
            $out = [];
            foreach ((array) $in['lines'] as $l) {
                $ln = (int) ($l['line_no'] ?? 0);
                $out[$ln] = ($out[$ln] ?? 0) + (int) ($l['amount_cents'] ?? 0);
            }

            return $out;
        }
        $amount = (int) ($in['amount_cents'] ?? 0);
        $left = array_map(static fn ($r) => max(0, $r['cash'] + $r['gift'] + $r['typed']), $remaining);
        if ($amount <= 0 || $amount > array_sum($left)) {
            throw BillingException::conflict('REFUND_EXCEEDS_PAID', '退款金额超过可退金额', ['refundable_cents' => array_sum($left)]);
        }
        $keys = array_keys($left);
        $split = MarketOrderService::split($amount, array_values($left));
        $out = [];
        foreach ($keys as $i => $ln) {
            if ($split[$i] > 0) {
                $out[$ln] = $split[$i];
            }
        }

        return $out;
    }

    /**
     * 审批：通过 → 原路记账 + 回调 market；驳回 → 释放占用 + 回调 market。审批人 ≠ 发起人（DUAL_REVIEW_REQUIRED）。
     *
     * @return array<string, mixed>
     */
    public function review(string $refundNo, bool $approve, int $reviewer, ?string $note): array
    {
        if ($reviewer <= 0) {
            throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '审批人不能为空');
        }
        if ($approve) {
            $pre = DB::table('market_refunds')->where('refund_no', $refundNo)->first();
            if ($pre !== null && $pre->status === 'PENDING' && ! self::samePerson((int) $pre->requested_by, $reviewer)) {
                $this->verifyWithMarket($pre);
            }
        }
        $refund = DB::transaction(function () use ($refundNo, $approve, $reviewer, $note) {
            $f = DB::table('market_refunds')->where('refund_no', $refundNo)->lockForUpdate()->first();
            if ($f === null) {
                throw BillingException::notFound('退款单不存在');
            }
            if ($f->status !== 'PENDING') {
                if (($approve && $f->status === 'REFUNDED') || (! $approve && $f->status === 'REJECTED')) {
                    return $f; // 重复审批：幂等
                }
                throw BillingException::conflict('STATE_CONFLICT', '退款单已处理', ['state' => $f->status, 'allowed' => ['PENDING']]);
            }
            if (self::samePerson((int) $f->requested_by, $reviewer)) {
                throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '发起人和审批人必须是不同的人');
            }
            $o = DB::table('orders')->where('order_no', $f->order_no)->lockForUpdate()->first();
            $parts = json_decode((string) $f->lines, true) ?: [];
            $txn = null;
            if ($approve) {
                $this->verifyWithMarket($f); // 等锁的时候情况可能又变了：动钱前再查一次，不通过就整笔回滚
                $legs = [[Accounts::REVENUE, 'D', (int) $f->amount_cents], [Accounts::CASH, 'C', (int) $f->cash_cents], [Accounts::GIFT, 'C', (int) $f->gift_cents]];
                if ((int) $f->typed_cents > 0) {
                    // MD 安全复核（资金口径，P1）：预存款付款时用到的「钱包赠送子余额」(TYPED_GIFT) 必须退回赠送子余额，
                    // 原先整笔退成 TYPED_AVAILABLE——赠送变成可用余额后可随伙伴退出转入企业现金再走现金退款提走（违背 10 D6、原路退）。
                    $tg = $this->typedGiftPart($o, (string) $f->wallet_code, (int) $f->typed_cents);
                    $legs[] = [Accounts::TYPED_AVAILABLE, 'C', (int) $f->typed_cents - $tg, (string) $f->wallet_code];
                    $legs[] = [Accounts::TYPED_GIFT, 'C', $tg, (string) $f->wallet_code];
                }
                $txn = $this->wallets->post((int) $f->company_id, 'MARKET_REFUND', $f->refund_no, 'market-refund:'.$f->refund_no, $legs, '应用市场退款 '.$f->order_no, $reviewer)['txn_no'];
                foreach ($parts as $p) {
                    DB::table('market_order_lines')->where('order_no', $f->order_no)->where('line_no', (int) $p['line_no'])->update([
                        'refunded_cash_cents' => DB::raw('refunded_cash_cents + '.(int) $p['cash_cents']),
                        'refunded_gift_cents' => DB::raw('refunded_gift_cents + '.(int) $p['gift_cents']),
                        'refunded_typed_cents' => DB::raw('refunded_typed_cents + '.(int) $p['typed_cents']),
                        'updated_at' => now(),
                    ]);
                }
                // 服务商体系 V2 · N2：按行冲销 / 追偿推广佣金（只看退回的现金）
                foreach ($parts as $p) {
                    app(\App\Billing\Commission\CommissionService::class)->onRefund('market:'.$f->order_no.':'.(int) $p['line_no'], (int) $p['cash_cents'], 'mrefund:'.$f->refund_no);
                }
            }
            DB::table('market_refunds')->where('id', $f->id)->update([
                'status' => $approve ? 'REFUNDED' : 'REJECTED', 'reviewed_by' => $reviewer, 'reviewed_at' => now(),
                'review_note' => $note !== null ? mb_substr($note, 0, 255) : null, 'txn_no' => $txn, 'updated_at' => now(),
            ]);
            $f = DB::table('market_refunds')->where('id', $f->id)->first();
            $refunded = (int) DB::table('market_refunds')->where('order_no', $f->order_no)->where('status', 'REFUNDED')->sum('amount_cents');
            $status = $approve ? 'REFUNDED' : 'REFUND_REJECTED';
            $this->orders->notify($o, $status, [
                'event_key' => $o->order_no.':'.$status.':'.$f->refund_no,
                'refund_no' => $f->refund_no, 'refund_cents' => (int) $f->amount_cents, 'refunded_cents' => $refunded,
                'refund_to' => ['cash_cents' => (int) $f->cash_cents, 'gift_cents' => (int) $f->gift_cents, 'typed_cents' => (int) $f->typed_cents, 'wallet_code' => $f->wallet_code],
                'refund_lines' => $parts, 'after_sale_no' => $f->after_sale_no, 'reason_kind' => $f->reason_kind,
            ]);

            return $f;
        });
        $this->outbox->flush($refund->order_no);

        return $this->present($refund, false);
    }

    /** 按员工判断，不只比账号：同一个人有两个员工编号也认得出来（packages/jdy-ops-client） */
    private static function samePerson(int $a, int $b): bool
    {
        return $a === $b || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same($a, $b));
    }

    /** 问 market 这笔退款现在还能不能退；只有明确回答「可以」才放行 */
    private function verifyWithMarket(object $f): void
    {
        if (! in_array((string) $f->reason_kind, self::VERIFY_KINDS, true)) {
            return;
        }
        $base = MarketOutbox::marketBase();
        $token = (string) config('billing.market.callback_token');
        $down = static fn () => new BillingException('REFUND_VERIFY_UNAVAILABLE', '现在核对不了这笔退款，单子还在待审，请稍后再批', 503, ['refund_no' => $f->refund_no]);
        if ($base === '' || $token === '') {
            throw $down();
        }
        try {
            $res = Http::timeout(self::VERIFY_TIMEOUT)->connectTimeout(3)->acceptJson()->withHeaders(['X-Market-Internal-Token' => $token])
                ->post($base.'/api/v1/internal/market/refunds/verify', ['refund_key' => (string) $f->idempotency_key, 'amount_cents' => (int) $f->amount_cents]);
        } catch (ConnectionException) {
            throw $down();
        }
        $j = $res->json();
        $d = is_array($j) && is_array($j['data'] ?? null) ? $j['data'] : [];
        if ($res->successful() && ($d['ok'] ?? false) === true && ($d['refund_key'] ?? null) === $f->idempotency_key && (int) ($d['amount_cents'] ?? 0) === (int) $f->amount_cents) {
            return;
        }
        if ($res->status() === 409 && is_string($j['code'] ?? null)) {
            throw BillingException::conflict((string) $j['code'], '不能批准：'.mb_substr((string) ($j['message'] ?? '核对没有通过'), 0, 300), ['refund_no' => $f->refund_no]);
        }
        throw $down();
    }

    /**
     * 本次退回钱包的 $typed 分里有多少要回「钱包赠送子余额」：按订单付款时预存款的构成（付款流水里的 TYPED_GIFT 借方）
     * 减去本单已退回赠送子余额的部分，按剩余赠送 / 剩余钱包付款的比例拆，向上取整（宁可多回赠送，不让赠送变现金）；
     * 本次退完剩余全部钱包付款时，剩余赠送全部回赠送。账本是唯一依据，不需要新列。
     */
    private function typedGiftPart(object $o, string $code, int $typed): int
    {
        $payTxn = DB::table('wallet_txns')->where('idempotency_key', 'market-pay:'.$o->order_no)->value('txn_no');
        if ($payTxn === null || $typed <= 0) {
            return 0;
        }
        $paidGift = (int) DB::table('wallet_entries')->where('txn_no', $payTxn)->where('account', Accounts::TYPED_GIFT)
            ->where('direction', 'D')->where('wallet_code', $code)->sum('amount_cents');
        if ($paidGift <= 0) {
            return 0;
        }
        $refundTxns = DB::table('market_refunds')->where('order_no', $o->order_no)->where('status', 'REFUNDED')->whereNotNull('txn_no')->pluck('txn_no')->all();
        $giftBack = $refundTxns === [] ? 0 : (int) DB::table('wallet_entries')->whereIn('txn_no', $refundTxns)
            ->where('account', Accounts::TYPED_GIFT)->where('direction', 'C')->where('wallet_code', $code)->sum('amount_cents');
        $typedBack = (int) DB::table('market_refunds')->where('order_no', $o->order_no)->where('status', 'REFUNDED')->sum('typed_cents');
        $giftLeft = max(0, $paidGift - $giftBack);
        $typedLeft = max(0, (int) ($o->paid_typed_cents ?? 0) - $typedBack);
        if ($giftLeft === 0) {
            return 0;
        }
        if ($typedLeft <= $typed) {
            return min($typed, $giftLeft);
        }

        return min($typed, $giftLeft, intdiv($typed * $giftLeft + $typedLeft - 1, $typedLeft));
    }

    /** @return array<string, mixed> */
    public function present(object $r, bool $duplicate): array
    {
        $o = DB::table('orders')->where('order_no', $r->order_no)->first();
        $refunded = (int) DB::table('market_refunds')->where('order_no', $r->order_no)->where('status', 'REFUNDED')->sum('amount_cents');

        return [
            'refund_no' => $r->refund_no, 'order_no' => $r->order_no, 'market_order_no' => $r->market_order_no, 'company_id' => (int) $r->company_id,
            'amount_cents' => (int) $r->amount_cents, 'status' => $r->status,
            'to' => ['cash_cents' => (int) $r->cash_cents, 'gift_cents' => (int) $r->gift_cents, 'typed_cents' => (int) $r->typed_cents, 'wallet_code' => $r->wallet_code],
            'lines' => json_decode((string) $r->lines, true) ?: [],
            'reason' => $r->reason, 'reason_kind' => $r->reason_kind, 'after_sale_no' => $r->after_sale_no,
            'idempotency_key' => $r->idempotency_key,
            'requested_by' => (int) $r->requested_by, 'reviewed_by' => (int) $r->reviewed_by ?: null,
            'initiator_id' => (int) $r->requested_by, 'approver_id' => (int) $r->reviewed_by ?: null,
            'review_note' => $r->review_note,
            'reviewed_at' => $r->reviewed_at ? Carbon::parse($r->reviewed_at)->toIso8601String() : null,
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
            'refunded_cents' => $refunded,
            'order_amount_cents' => $o ? (int) $o->payable_cents : null,
            'duplicate' => $duplicate,
        ];
    }
}
