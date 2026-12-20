<?php

namespace App\Billing\Partner;

use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 内部建单（product/13 H1）：PARTNER_FEE（伙伴年费，可分行入账到保证金 / 预存款）、WALLET_TOPUP（给类型化钱包充值）、
 * PENALTY（违约账单，转给 PenaltyService）。
 *
 * 金额只信内部口令调用方（partner-service）给的；企业在费用中心用现有收银台付（POST /billing/orders/{no}/pay，
 * 余额支付，不够先充值），付款成功后回调 partner-service（PartnerCallbackService）。
 *
 * lines[]：每行 {item?, label, amount_cents, credit_to}，credit_to = REVENUE（平台收入）或钱包类型编码（如 DEPOSIT、PREPAID，
 * 入账到这家企业的类型化钱包）。各行合计必须等于 amount_cents。
 *
 * 付款来源：
 *   MAIN（默认）       赠送金（use_gift，只能抵平台收入那几行，不能变成保证金 / 预存款）+ 现金
 *   TYPED:{code}       类型化钱包（钱包类型要「可消费」且可付这类订单；订单里不能有入账到类型化钱包的行，防止钱包之间互转）
 */
class PartnerOrderService
{
    public const TYPES = ['PARTNER_FEE', 'WALLET_TOPUP', 'PENALTY'];

    public const TITLES = ['PARTNER_FEE' => '伙伴年费', 'WALLET_TOPUP' => '钱包充值', 'PENALTY' => '违约账单'];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly TypedWalletService $typed,
        private readonly PartnerCallbackService $callbacks,
    ) {}

    public static function isPartnerType(?string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /**
     * @param  array<string, mixed>  $in  company_id, type, amount_cents, idempotency_key, lines?, target_wallet_type?, sub_type?, title?, ref_type?, ref_id?, expires_in_minutes?, operator_id?
     * @return object 订单行
     */
    public function create(array $in, string $service): object
    {
        $type = strtoupper((string) $in['type']);
        $cid = (int) $in['company_id'];
        $amount = (int) $in['amount_cents'];
        $idem = (string) $in['idempotency_key'];
        if ($cid <= 0) {
            throw BillingException::invalid('MISSING_COMPANY_ID', '缺少企业号');
        }
        $existing = DB::table('orders')->where('ext_idem_key', $idem)->first();
        if ($existing !== null) {
            return $this->replay($existing, $cid, $type, $amount);
        }
        $target = isset($in['target_wallet_type']) && $in['target_wallet_type'] !== '' ? strtoupper((string) $in['target_wallet_type']) : null;
        $lines = $this->normalizeLines($type, (array) ($in['lines'] ?? []), $amount, $target);

        $orderNo = Ids::make('OD');
        $ttl = (int) ($in['expires_in_minutes'] ?? config('billing.partner.order_ttl_minutes'));
        try {
            DB::table('orders')->insert([
                'order_no' => $orderNo,
                'company_id' => $cid,
                'type' => $type,
                'sub_type' => isset($in['sub_type']) ? mb_substr(strtoupper((string) $in['sub_type']), 0, 16) : null,
                'title' => isset($in['title']) ? mb_substr((string) $in['title'], 0, 128) : null,
                'qty' => 1,
                'months' => (int) ($in['months'] ?? 0),
                'list_cents' => $amount,
                'credit_cents' => 0,
                'payable_cents' => $amount,
                'status' => 'PENDING',
                'breakdown' => json_encode(['lines' => $lines, 'ref_type' => $in['ref_type'] ?? null, 'ref_id' => $in['ref_id'] ?? null], JSON_UNESCAPED_UNICODE),
                'expires_at' => now()->addMinutes(max(5, $ttl)),
                'ext_service' => mb_substr($service !== '' ? $service : 'partner-service', 0, 48),
                'ext_idem_key' => $idem,
                'ref_type' => isset($in['ref_type']) ? mb_substr((string) $in['ref_type'], 0, 48) : null,
                'ref_id' => isset($in['ref_id']) ? mb_substr((string) $in['ref_id'], 0, 64) : null,
                'target_wallet_type' => $target,
                'order_lines' => json_encode($lines, JSON_UNESCAPED_UNICODE),
                'operator_id' => (int) ($in['operator_id'] ?? 0),
                'created_by' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            // 并发的同键请求先建好了（ext_idem_key 唯一）
            $again = DB::table('orders')->where('ext_idem_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->replay($again, $cid, $type, $amount);
        }

        return DB::table('orders')->where('order_no', $orderNo)->first();
    }

    private function replay(object $o, int $cid, string $type, int $amount): object
    {
        if ((int) $o->company_id !== $cid || $o->type !== $type || (int) $o->payable_cents !== $amount) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经建过另一张单', ['order_no' => $o->order_no]);
        }
        $o->_duplicate = true;

        return $o;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array{item:?string, label:string, amount_cents:int, credit_to:string}>
     */
    private function normalizeLines(string $type, array $lines, int $amount, ?string $target): array
    {
        if ($type === 'WALLET_TOPUP') {
            if ($target === null) {
                throw BillingException::invalid('TARGET_WALLET_REQUIRED', '钱包充值要给 target_wallet_type');
            }
            $t = $this->typed->typeOrFail($target, true);
            if (! TypedWalletService::rule($t, 'rechargeable', true)) {
                throw BillingException::conflict('WALLET_RULE_VIOLATION', '这个钱包类型不能充值', ['wallet_code' => $t->code]);
            }
            $min = (int) TypedWalletService::rule($t, 'recharge_min_cents', 0);
            $max = (int) TypedWalletService::rule($t, 'recharge_max_cents', 0);
            if (($min > 0 && $amount < $min) || ($max > 0 && $amount > $max)) {
                throw BillingException::invalid('RECHARGE_AMOUNT_OUT_OF_RANGE', '充值金额不在允许范围内', ['min_cents' => $min, 'max_cents' => $max]);
            }
            if ($lines === []) {
                $lines = [['item' => 'TOPUP', 'label' => $t->name.'充值', 'amount_cents' => $amount, 'credit_to' => $t->code]];
            }
        }
        if ($lines === []) {
            $lines = [['item' => 'FEE', 'label' => self::TITLES[$type] ?? $type, 'amount_cents' => $amount, 'credit_to' => 'REVENUE']];
        }
        $out = [];
        $sum = 0;
        foreach ($lines as $i => $l) {
            $amt = (int) ($l['amount_cents'] ?? 0);
            if ($amt <= 0) {
                throw BillingException::invalid('INVALID_LINES', '第 '.($i + 1).' 行金额必须大于 0');
            }
            $to = strtoupper((string) ($l['credit_to'] ?? $l['wallet_type'] ?? 'REVENUE'));
            if ($to !== 'REVENUE') {
                $t = $this->typed->typeOrFail($to, true);
                if (! TypedWalletService::rule($t, 'rechargeable', true)) {
                    throw BillingException::conflict('WALLET_RULE_VIOLATION', $t->name.'不能充值', ['wallet_code' => $t->code]);
                }
                $to = $t->code;
            }
            if ($type === 'WALLET_TOPUP' && $to !== $target) {
                throw BillingException::invalid('INVALID_LINES', '钱包充值的各行只能入账到 target_wallet_type');
            }
            $out[] = [
                'item' => isset($l['item']) ? mb_substr(strtoupper((string) $l['item']), 0, 32) : null,
                'label' => mb_substr((string) ($l['label'] ?? ($to === 'REVENUE' ? '平台服务费' : $to)), 0, 64),
                'amount_cents' => $amt,
                'credit_to' => $to,
            ];
            $sum += $amt;
        }
        if ($sum !== $amount) {
            throw BillingException::invalid('LINES_MISMATCH', '各行合计和订单金额对不上', ['lines_cents' => $sum, 'amount_cents' => $amount]);
        }

        return $out;
    }

    /** 解析付款来源：null / MAIN → null；TYPED:{code} → code */
    public static function parseSource(?string $source): ?string
    {
        $s = strtoupper(trim((string) $source));
        if ($s === '' || $s === 'MAIN' || $s === 'BALANCE') {
            return null;
        }
        if (str_starts_with($s, 'TYPED:') && strlen($s) > 6) {
            return substr($s, 6);
        }
        throw BillingException::invalid('INVALID_PAY_SOURCE', '付款来源只能是 MAIN 或 TYPED:{钱包类型}');
    }

    /**
     * 用类型化钱包付一笔（调用方在事务里）。先赠送子余额（钱包允许赠送且 use_gift）再可用，整单付，不拆单。
     *
     * @return array{typed:int, txn_no:?string}
     */
    public function payFromTyped(int $cid, string $code, string $orderType, int $amount, bool $useGift, string $bizType, string $bizNo, string $idem, int $operator, string $creditAccount = Accounts::REVENUE): array
    {
        $t = $this->typed->typeOrFail($code, true);
        $group = TypedWalletService::ORDER_TYPE_GROUP[$orderType] ?? $orderType;
        $payable = (array) TypedWalletService::rule($t, 'payable_order_types', []);
        if ($creditAccount === Accounts::PENALTY_INCOME) {
            if (! TypedWalletService::rule($t, 'penaltyable', false)) {
                throw BillingException::conflict('WALLET_RULE_VIOLATION', $t->name.'不能用来缴违约金', ['wallet_code' => $t->code]);
            }
        } elseif (! TypedWalletService::rule($t, 'consumable', false) || ! in_array($group, $payable, true)) {
            throw BillingException::conflict('WALLET_RULE_VIOLATION', $t->name.'不能支付这类订单', ['wallet_code' => $t->code, 'order_type' => $group]);
        }
        if ($amount <= 0) {
            return ['typed' => 0, 'txn_no' => null];
        }
        $this->wallets->lock($cid);
        $w = $this->wallets->lockTyped($cid, $t->code);
        $gift = ($useGift && TypedWalletService::rule($t, 'allow_gift', false)) ? min((int) $w->gift_cents, $amount) : 0;
        $avail = $amount - $gift;
        if ($avail > (int) $w->available_cents) {
            throw new BillingException('INSUFFICIENT_BALANCE', '余额不足', 402, [
                'need_cents' => $amount, 'balance_cents' => (int) $w->available_cents + $gift, 'wallet_code' => $t->code,
            ]);
        }
        $r = $this->wallets->post($cid, $bizType, $bizNo, $idem, [
            [Accounts::TYPED_GIFT, 'D', $gift, $t->code],
            [Accounts::TYPED_AVAILABLE, 'D', $avail, $t->code],
            [$creditAccount, 'C', $amount],
        ], $t->name.'支付 '.$bizNo, $operator);

        return ['typed' => $amount, 'txn_no' => $r['txn_no']];
    }

    /**
     * 付 PARTNER_FEE / WALLET_TOPUP（OrderService::pay 转过来，订单行已锁、状态已校验）。返回付完的订单行。
     */
    public function payLocked(object $order, bool $useGift, ?string $sourceCode, int $userId): object
    {
        $cid = (int) $order->company_id;
        $lines = json_decode((string) $order->order_lines, true) ?: [];
        $revenue = 0;
        $typedLines = [];
        foreach ($lines as $l) {
            if (($l['credit_to'] ?? 'REVENUE') === 'REVENUE') {
                $revenue += (int) $l['amount_cents'];
            } else {
                $typedLines[] = $l;
            }
        }
        $amount = (int) $order->payable_cents;
        $paid = ['gift' => 0, 'cash' => 0, 'typed' => 0, 'code' => null];

        if ($sourceCode !== null) {
            if ($typedLines !== []) {
                throw BillingException::conflict('WALLET_RULE_VIOLATION', '订单里有入账到钱包的部分，只能用企业余额付', ['order_no' => $order->order_no]);
            }
            $r = $this->payFromTyped($cid, $sourceCode, (string) $order->type, $amount, $useGift, 'PARTNER_PAY', $order->order_no, 'partner-order-pay:'.$order->order_no, $userId);
            $paid['typed'] = $r['typed'];
            $paid['code'] = strtoupper($sourceCode);
        } else {
            $this->wallets->lock($cid);
            if ($useGift) {
                $this->wallets->expireGifts($cid);
            }
            $w = $this->wallets->lockedQuery($cid)->first();
            // 赠送金只能抵平台收入那几行（保证金 / 预存款以后能转回现金，不能用赠送金充）
            $gift = $useGift ? min((int) $w->gift_cents, $revenue) : 0;
            $cash = $amount - $gift;
            if ($cash > (int) $w->cash_cents) {
                throw BillingException::insufficientBalance($amount, (int) $w->cash_cents + $gift);
            }
            $legs = [[Accounts::GIFT, 'D', $gift], [Accounts::CASH, 'D', $cash], [Accounts::REVENUE, 'C', $revenue]];
            foreach ($typedLines as $l) {
                $legs[] = [Accounts::TYPED_AVAILABLE, 'C', (int) $l['amount_cents'], (string) $l['credit_to']];
            }
            $this->wallets->post($cid, 'PARTNER_PAY', $order->order_no, 'partner-order-pay:'.$order->order_no, $legs, '余额支付 '.$order->order_no, $userId);
            $paid['gift'] = $gift;
            $paid['cash'] = $cash;
        }

        DB::table('orders')->where('id', $order->id)->update([
            'status' => 'PAID',
            'paid_gift_cents' => $paid['gift'],
            'paid_cash_cents' => $paid['cash'],
            'paid_typed_cents' => $paid['typed'],
            'paid_wallet_code' => $paid['code'],
            'paid_at' => now(),
            'fulfilled_at' => now(),
            'updated_at' => now(),
        ]);
        $fresh = DB::table('orders')->where('id', $order->id)->first();
        $this->callbacks->enqueue($fresh, 'PAID');

        return $fresh;
    }

    /**
     * 已付伙伴订单退款（A 包：付款后申请被驳回、平台原因退出按天退、升级取消）。
     *
     * 只退「平台收入」里企业真金白银付的那部分：
     *  - 余额付的：可退 = 现金付款 − 入账到钱包的行（保证金 / 预存款那几行留在钱包里，由钱包操作处理）；赠送金部分不退（D6）。
     *  - 类型化钱包（如预存款）付的：退回原钱包，不变成现金（否则预存款可以借退款绕开「只存不出」）。
     * 可以多次部分退，累计不超过可退额；幂等键重放返回同一笔。PENALTY、WALLET_TOPUP 没有可退的平台收入，409。
     * 订单状态保持 PAID（对账按 PARTNER_PAY 核原付款），退款另记 partner_refunds + PARTNER_REFUND 分录，并回调 REFUNDED。
     *
     * @return array<string, mixed>
     */
    public function refund(string $orderNo, int $amount, string $idem, string $reason, int $operator): array
    {
        $existing = DB::table('partner_refunds')->where('idempotency_key', $idem)->first();
        if ($existing !== null) {
            if ($existing->order_no !== $orderNo || (int) $existing->amount_cents !== $amount) {
                throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个幂等键已经用于另一笔退款', ['refund_no' => $existing->refund_no]);
            }

            return $this->presentRefund($existing, true);
        }
        if ($amount <= 0) {
            throw BillingException::invalid('INVALID_AMOUNT', '退款金额要大于 0');
        }
        try {
            $row = DB::transaction(function () use ($orderNo, $amount, $idem, $reason, $operator) {
                $o = DB::table('orders')->where('order_no', $orderNo)->lockForUpdate()->first();
                if ($o === null || ! self::isPartnerType($o->type)) {
                    throw BillingException::notFound('订单不存在');
                }
                if ($o->status !== 'PAID') {
                    throw BillingException::conflict('STATE_CONFLICT', '只有已支付的订单能退款', ['state' => $o->status, 'allowed' => ['PAID']]);
                }
                $max = $this->refundableCents($o);
                $done = (int) DB::table('partner_refunds')->where('order_no', $orderNo)->sum('amount_cents');
                if ($amount > $max - $done) {
                    throw BillingException::conflict('REFUND_EXCEEDS_PAID', '退款金额超过可退金额', ['refundable_cents' => max(0, $max - $done), 'refunded_cents' => $done]);
                }
                $cid = (int) $o->company_id;
                $code = (int) ($o->paid_typed_cents ?? 0) > 0 ? (string) $o->paid_wallet_code : null;
                $no = Ids::make('RF');
                $credit = $code !== null ? [Accounts::TYPED_AVAILABLE, 'C', $amount, $code] : [Accounts::CASH, 'C', $amount];
                $txn = $this->wallets->post($cid, 'PARTNER_REFUND', $no, 'partner-refund:'.$idem, [[Accounts::REVENUE, 'D', $amount], $credit], '伙伴订单退款 '.$orderNo, $operator);
                DB::table('partner_refunds')->insert([
                    'refund_no' => $no, 'idempotency_key' => $idem, 'order_no' => $orderNo, 'company_id' => $cid, 'amount_cents' => $amount,
                    'to_account' => $code !== null ? 'TYPED' : 'CASH', 'wallet_code' => $code, 'reason' => mb_substr($reason, 0, 255),
                    'operator_id' => $operator, 'txn_no' => $txn['txn_no'] ?? null, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->callbacks->enqueue($o, 'REFUNDED', [
                    'event_key' => $orderNo.':REFUNDED:'.$no, 'refund_no' => $no, 'refund_cents' => $amount,
                    'refunded_cents' => $done + $amount, 'refund_to' => $code !== null ? 'TYPED:'.$code : 'CASH',
                ]);

                return DB::table('partner_refunds')->where('refund_no', $no)->first();
            });
        } catch (QueryException $e) {
            $again = DB::table('partner_refunds')->where('idempotency_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->presentRefund($again, true);
        }
        $this->callbacks->flushOrder($orderNo);

        return $this->presentRefund($row, false);
    }

    /** 这张单最多能退多少（不扣已退） */
    public function refundableCents(object $o): int
    {
        if (! in_array($o->type, ['PARTNER_FEE'], true) || $o->status !== 'PAID') {
            return 0;
        }
        if ((int) ($o->paid_typed_cents ?? 0) > 0) {
            return (int) $o->paid_typed_cents;
        }
        $toWallets = 0;
        foreach (json_decode((string) ($o->order_lines ?? ''), true) ?: [] as $l) {
            if (($l['credit_to'] ?? 'REVENUE') !== 'REVENUE') {
                $toWallets += (int) $l['amount_cents'];
            }
        }

        return max(0, (int) $o->paid_cash_cents - $toWallets);
    }

    /** @return array<string, mixed> */
    private function presentRefund(object $r, bool $duplicate): array
    {
        $o = DB::table('orders')->where('order_no', $r->order_no)->first();
        $done = (int) DB::table('partner_refunds')->where('order_no', $r->order_no)->sum('amount_cents');

        return [
            'refund_no' => $r->refund_no, 'order_no' => $r->order_no, 'company_id' => (int) $r->company_id, 'amount_cents' => (int) $r->amount_cents,
            'to' => $r->to_account === 'TYPED' ? 'TYPED:'.$r->wallet_code : 'CASH', 'idempotency_key' => $r->idempotency_key, 'reason' => $r->reason,
            'refunded_cents' => $done, 'refundable_cents' => $o ? max(0, $this->refundableCents($o) - $done) : 0,
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(), 'duplicate' => $duplicate,
        ];
    }

    /** 内部关单：PENDING → CLOSED（违约账单要走 penalties/{no}/cancel） */
    public function close(string $orderNo, string $reason = ''): object
    {
        $order = DB::transaction(function () use ($orderNo) {
            $o = DB::table('orders')->where('order_no', $orderNo)->lockForUpdate()->first();
            if ($o === null || ! self::isPartnerType($o->type)) {
                throw BillingException::notFound('订单不存在');
            }
            if ($o->type === 'PENALTY') {
                throw BillingException::conflict('STATE_CONFLICT', '违约账单请用 penalties/{no}/cancel 撤销', ['state' => $o->status, 'allowed' => []]);
            }
            if ($o->status === 'CLOSED' || $o->status === 'CANCELLED') {
                return $o;
            }
            if ($o->status !== 'PENDING') {
                throw BillingException::conflict('STATE_CONFLICT', '只有待支付的订单能关闭', ['state' => $o->status, 'allowed' => ['PENDING']]);
            }
            DB::table('orders')->where('id', $o->id)->update(['status' => 'CLOSED', 'cancelled_at' => now(), 'updated_at' => now()]);
            $o = DB::table('orders')->where('id', $o->id)->first();
            $this->callbacks->enqueue($o, 'CLOSED');

            return $o;
        });
        $this->callbacks->flushOrder($orderNo);

        return $order;
    }

    /**
     * 订单展示的补充字段（presentOrder 里合并）。
     *
     * @return array<string, mixed>
     */
    public function extra(object $o): array
    {
        $lines = json_decode((string) ($o->order_lines ?? ''), true) ?: [];
        $paid = (int) $o->paid_gift_cents + (int) $o->paid_cash_cents + (int) ($o->paid_typed_cents ?? 0);
        $out = [
            'category' => 'PARTNER',
            'sub_type' => $o->sub_type ?? null,
            'ref_type' => $o->ref_type ?? null,
            'ref_id' => $o->ref_id ?? null,
            'target_wallet_type' => $o->target_wallet_type ?? null,
            'order_lines' => $lines,
            'paid_typed_cents' => (int) ($o->paid_typed_cents ?? 0),
            'paid_wallet_code' => $o->paid_wallet_code ?? null,
            'due_cents' => in_array($o->status, ['PENDING'], true) ? max(0, (int) $o->payable_cents - $paid) : 0,
            'payable_now' => $o->status === 'PENDING',
            'cancellable' => $o->status === 'PENDING' && $o->type !== 'PENALTY',
            'refunded_cents' => $o->status === 'PAID' ? (int) DB::table('partner_refunds')->where('order_no', $o->order_no)->sum('amount_cents') : 0,
        ];
        if ($o->type === 'PENALTY') {
            $p = DB::table('penalties')->where('order_no', $o->order_no)->first();
            if ($p !== null) {
                $due = max(0, (int) $p->arrears_cents - (int) $p->arrears_paid_cents);
                $out['due_cents'] = in_array($p->status, ['CANCELLED', 'REVERSED'], true) ? 0 : ($p->status === 'FROZEN' ? (int) $p->amount_cents : $due);
                $out['payable_now'] = $p->status === 'EXECUTED' && $due > 0;
                $out['penalty'] = PenaltyService::presentPenalty($p);
            }
        }

        return $out;
    }

    /**
     * 订单明细行（企业端页面直接列）
     *
     * @return list<array{label:string, amount_cents:int, note?:string|null}>
     */
    public function lines(object $o): array
    {
        $out = [];
        foreach (json_decode((string) ($o->order_lines ?? ''), true) ?: [] as $l) {
            $to = $l['credit_to'] ?? 'REVENUE';
            $note = match (true) {
                $to === 'REVENUE' => null,
                $to === 'PENALTY_INCOME' => null,
                default => '入账到「'.($this->typed->type((string) $to)?->name ?? $to).'」',
            };
            $label = (string) ($l['label'] ?? '');
            // 早先的伙伴订单行把内部代码当成了名字（PARTNER_FEE / DEPOSIT / PREPAID）
            $label = ['PARTNER_FEE' => '伙伴年费', 'DEPOSIT' => '保证金', 'PREPAID' => '预存款'][$label] ?? $label;
            $out[] = ['label' => $label, 'amount_cents' => (int) ($l['amount_cents'] ?? 0), 'note' => $note];
        }
        if ($o->type === 'PENALTY') {
            $p = DB::table('penalties')->where('order_no', $o->order_no)->first();
            if ($p !== null) {
                if ((int) $p->frozen_cash_cents > 0) {
                    $out[] = ['label' => '从企业余额'.($p->status === 'FROZEN' ? '冻结' : '扣除'), 'amount_cents' => -(int) $p->frozen_cash_cents, 'note' => null];
                }
                if ((int) $p->frozen_typed_cents > 0) {
                    $out[] = ['label' => '从'.($this->typed->type((string) $p->typed_wallet_code)?->name ?? '保证金').($p->status === 'FROZEN' ? '冻结' : '扣除'), 'amount_cents' => -(int) $p->frozen_typed_cents, 'note' => null];
                }
                if ((int) $p->arrears_paid_cents > 0) {
                    $out[] = ['label' => '已补缴', 'amount_cents' => -(int) $p->arrears_paid_cents, 'note' => null];
                }
                $out[] = ['label' => '待缴', 'amount_cents' => max(0, (int) $p->arrears_cents - (int) $p->arrears_paid_cents), 'note' => $p->status === 'FROZEN' ? '申诉期内，期满或申诉驳回后扣' : null];

                return $out;
            }
        }
        $out[] = ['label' => '应付', 'amount_cents' => (int) $o->payable_cents];

        return $out;
    }

    public function title(object $o): string
    {
        if (! empty($o->title)) {
            return (string) $o->title;
        }
        $base = self::TITLES[$o->type] ?? $o->type;
        if ($o->type === 'WALLET_TOPUP' && ! empty($o->target_wallet_type)) {
            return $base.' · '.($this->typed->type((string) $o->target_wallet_type)?->name ?? $o->target_wallet_type);
        }

        return $base;
    }
}
