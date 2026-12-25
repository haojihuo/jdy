<?php

namespace App\Billing;

use App\Billing\Payments\ChannelRegistry;
use App\Billing\Payments\OnlineChannel;
use App\Billing\Payments\OnlinePayments;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 资金动作：充值（对公转账 / 在线渠道）、转账审核入账、后台入账、调账、退款。
 *
 * 双人审核（§5.4）：调账、后台入账、退款都是「发起 → 另一个平台管理员审批」，发起人和审批人必须不同（TWO_PERSON_REQUIRED）。
 * 记账科目：
 *   充值入账       借 渠道在途     贷 企业现金
 *   后台入账       借 渠道在途     贷 企业现金（赠送时贷 企业赠送金，借 调账）
 *   调增 / 调减     借 调账 贷 企业现金/赠送金 ；反过来
 *   退款申请       借 企业现金     贷 企业冻结（钱先冻住，不能再花）
 *   退款通过       借 企业冻结     贷 渠道在途（原路退回）
 *   退款驳回       借 企业冻结     贷 企业现金
 */
class FinanceService
{
    /** 手工退款的原因：退充值余额、重复扣款、扣错、没提醒就续费、法院或监管要求、支付渠道拒付、其他 */
    public const REFUND_REASONS = ['BALANCE_WITHDRAW', 'DUPLICATE_CHARGE', 'WRONG_CHARGE', 'RENEWAL_NO_NOTICE', 'LEGAL', 'CHARGEBACK', 'OTHER'];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly ChannelRegistry $channels,
        private readonly SettleService $settle,
    ) {}

    // ---------------- 充值 ----------------

    /** @return array<string, mixed> */
    public function createRecharge(int $companyId, int $amount, string $channelCode, int $userId): array
    {
        $min = (int) config('billing.recharge_min_cents');
        $max = (int) config('billing.recharge_max_cents');
        if ($amount < $min || $amount > $max) {
            throw BillingException::invalid('AMOUNT_OUT_OF_RANGE', '充值金额要在 '.number_format($min / 100, 2).' 到 '.number_format($max / 100, 2).' 元之间', ['min_cents' => $min, 'max_cents' => $max]);
        }
        $channelCode = strtoupper($channelCode);
        if ($channelCode === 'ADMIN_CREDIT') {
            throw BillingException::invalid('CHANNEL_NOT_ALLOWED', '后台入账只能由平台发起');
        }
        $channel = $this->channels->enabled($channelCode);
        if ($channel instanceof OnlineChannel) {
            // 连点两次「去支付」给同一个码，免得同一笔付两次
            $same = DB::table('payments as p')->join('recharges as r', 'r.pay_no', '=', 'p.pay_no')
                ->where('p.company_id', $companyId)->where('p.channel', $channelCode)->where('p.amount_cents', $amount)->where('p.status', 'PENDING')
                ->where('p.created_at', '>', now()->subMinutes(5))->where('p.expires_at', '>', now()->addMinutes(5))->where('r.created_by', $userId)->orderByDesc('p.id')->value('r.recharge_no');
            if ($same !== null) {
                $old = $this->presentRecharge(DB::table('recharges')->where('recharge_no', $same)->first());

                return $old + ['pay_params' => $old['pay']];
            }
        }

        $rechargeNo = Ids::make('RC');
        $payNo = Ids::make('PY');
        $expires = $channelCode === 'BANK_TRANSFER'
            ? now()->addDays((int) config('billing.transfer_ttl_days'))
            : now()->addMinutes((int) config('billing.pay_intent_ttl_minutes'));
        $params = $channel->create([
            'pay_no' => $payNo, 'amount_cents' => $amount, 'subject' => '钱包充值', 'company_id' => $companyId,
            'expires_at' => $expires->toIso8601String(),
        ]);
        DB::transaction(function () use ($companyId, $amount, $channelCode, $userId, $rechargeNo, $payNo, $expires, $params): void {
            DB::table('payments')->insert([
                'pay_no' => $payNo, 'company_id' => $companyId, 'biz_type' => 'RECHARGE', 'biz_no' => $rechargeNo,
                'channel' => $channelCode, 'amount_cents' => $amount, 'status' => 'PENDING', 'expires_at' => $expires, 'channel_rev' => $params['channel_rev'] ?? null,
                'extra' => json_encode($params, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('recharges')->insert([
                'recharge_no' => $rechargeNo, 'company_id' => $companyId, 'amount_cents' => $amount, 'channel' => $channelCode,
                'pay_no' => $payNo, 'status' => 'PENDING', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return $this->presentRecharge(DB::table('recharges')->where('recharge_no', $rechargeNo)->first()) + ['pay_params' => $params];
    }

    /** @return array<string, mixed> */
    public function submitReceipt(int $companyId, string $rechargeNo, array $in): array
    {
        $out = DB::transaction(function () use ($companyId, $rechargeNo, $in) {
            $r = DB::table('recharges')->where('recharge_no', $rechargeNo)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($r === null) {
                throw BillingException::notFound('充值单不存在');
            }
            if ($r->channel !== 'BANK_TRANSFER') {
                throw BillingException::conflict('RECEIPT_NOT_NEEDED', '只有对公转账需要上传回单');
            }
            if (! in_array($r->status, ['PENDING', 'SUBMITTED', 'REJECTED'], true)) {
                throw BillingException::conflict('RECHARGE_NOT_EDITABLE', '充值单已入账或已关闭', ['status' => $r->status]);
            }
            DB::table('recharges')->where('id', $r->id)->update([
                'receipt_file_id' => isset($in['file_id']) ? (string) $in['file_id'] : null,
                'receipt_url' => $in['url'] ?? null,
                'receipt_note' => $in['note'] ?? ($in['name'] ?? null),
                'status' => 'SUBMITTED',
                'submitted_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->presentRecharge(DB::table('recharges')->where('id', $r->id)->first());
        });
        app(\App\Billing\Market\MarketOrderService::class)->transferChanged($rechargeNo);

        return $out;
    }

    /**
     * 支付单到账（转账审核通过、在线回调验签通过都走这里）。按商户单号幂等：已经 PAID 的直接返回。
     * $channel：是哪个渠道说「到账了」，必须和支付单的渠道一致（复核 P2-9：免得 A 渠道的回调把 B 渠道的单子入账）。
     * 调用方可以已经在事务里（转账审核），这里的事务就是嵌套的保存点。
     */
    public function markPaid(string $payNo, ?string $channelTradeNo, int $operator, ?int $amountCents, string $channel): object
    {
        $pay = DB::transaction(function () use ($payNo, $channelTradeNo, $operator, $amountCents, $channel) {
            // 先锁充值单再锁支付单：和转账审核、超时关单同一个顺序，不互相等死
            DB::table('recharges')->where('pay_no', $payNo)->lockForUpdate()->value('id');
            $p = DB::table('payments')->where('pay_no', $payNo)->lockForUpdate()->first();
            if ($p === null) {
                throw BillingException::notFound('支付单不存在');
            }
            if (strtoupper($channel) !== (string) $p->channel) {
                throw BillingException::conflict('CHANNEL_MISMATCH', '到账渠道和支付单不一致', ['expected' => $p->channel, 'got' => strtoupper($channel)]);
            }
            if ($p->status === 'PAID') {
                return $p;
            }
            // 在线渠道确认付了、但单子已过期关闭：客户的钱真的到了，照样入账到余额（线下转账仍不行）
            $late = $p->status === 'CLOSED' && $this->channels->get((string) $p->channel) instanceof OnlineChannel;
            if ($p->status !== 'PENDING' && ! $late) {
                throw BillingException::conflict('PAYMENT_NOT_PAYABLE', '支付单已关闭', ['status' => $p->status]);
            }
            if ($amountCents !== null && $amountCents !== (int) $p->amount_cents) {
                throw BillingException::conflict('AMOUNT_MISMATCH', '到账金额和支付单不一致', ['expected_cents' => (int) $p->amount_cents, 'got_cents' => $amountCents]);
            }
            if ($p->biz_type !== 'RECHARGE') {
                throw BillingException::conflict('UNSUPPORTED_PAYMENT', '一期订单只能用余额支付');
            }
            $this->wallets->post((int) $p->company_id, 'RECHARGE', $p->biz_no, 'pay:'.$payNo, [
                [Accounts::IN_TRANSIT, 'D', (int) $p->amount_cents],
                [Accounts::CASH, 'C', (int) $p->amount_cents],
            ], '充值入账 '.$p->biz_no, $operator);
            DB::table('payments')->where('id', $p->id)->update([
                'status' => 'PAID', 'channel_trade_no' => $channelTradeNo, 'paid_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('recharges')->where('recharge_no', $p->biz_no)->update([
                'status' => 'PAID', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('payments')->where('id', $p->id)->first();
        });
        if (DB::transactionLevel() === 0) {
            // 应用市场：这笔充值是为某张市场订单付的（对公转账 / 在线渠道），先自动付那张单，再结按量欠费
            app(\App\Billing\Market\MarketOrderService::class)->afterRechargePaid((string) $pay->biz_no);
            $this->settle->afterCredit((int) $pay->company_id);
        }

        return $pay;
    }

    /**
     * 对公转账审核通过（复核 P1-2）：
     *   - 只审已上传回单的单子（SUBMITTED）；
     *   - 入账金额永远是充值单自己的金额，审核时不能改（实际到账不同：驳回让企业按实际金额重新下单，或走双人调账）；
     *   - 先锁充值单行，状态 SUBMITTED → PAID 只发生一次；重复审核不报错，原样返回当前状态。
     * 单人审核（企业发起 + 平台一人审）：金额不能改、必须有回单，审批人也不能是发起人。
     *
     * @return array<string, mixed>
     */
    public function approveTransfer(string $rechargeNo, int $operator, ?string $note): array
    {
        $r = DB::transaction(function () use ($rechargeNo, $operator, $note) {
            $r = DB::table('recharges')->where('recharge_no', $rechargeNo)->lockForUpdate()->first();
            if ($r === null || $r->channel !== 'BANK_TRANSFER') {
                throw BillingException::notFound('对公转账充值单不存在');
            }
            if ($r->status === 'PAID') {
                return $r; // 重复审核：幂等，不再入账
            }
            if ($r->status !== 'SUBMITTED') {
                throw BillingException::conflict(
                    $r->status === 'PENDING' ? 'RECEIPT_REQUIRED' : 'RECHARGE_NOT_REVIEWABLE',
                    $r->status === 'PENDING' ? '企业还没上传转账回单，不能审核' : '充值单状态不对',
                    ['status' => $r->status],
                );
            }
            if (empty($r->receipt_file_id) && empty($r->receipt_url)) {
                throw BillingException::conflict('RECEIPT_REQUIRED', '企业还没上传转账回单，不能审核', ['status' => $r->status]);
            }
            if (((int) $r->created_by === $operator || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $r->created_by, $operator))) && $operator > 0) { // Y1：按员工判（packages/jdy-ops-client）
                throw new BillingException('TWO_PERSON_REQUIRED', '不能审核自己发起的充值单', 403);
            }
            $p = DB::table('payments')->where('pay_no', $r->pay_no)->first();
            if ($p === null || (int) $p->amount_cents !== (int) $r->amount_cents) {
                throw BillingException::conflict('AMOUNT_MISMATCH', '支付单金额和充值单不一致，请核查', ['recharge_cents' => (int) $r->amount_cents, 'payment_cents' => $p ? (int) $p->amount_cents : null]);
            }
            $this->markPaid((string) $r->pay_no, null, $operator, (int) $r->amount_cents, 'BANK_TRANSFER');
            DB::table('recharges')->where('id', $r->id)->update(['review_note' => $note, 'updated_at' => now()]);

            return DB::table('recharges')->where('id', $r->id)->first();
        });
        // 应用市场：转账是为某张市场订单付的，入账后先自动付那张单（M1 §3.4），再结按量欠费
        app(\App\Billing\Market\MarketOrderService::class)->afterRechargePaid((string) $r->recharge_no);
        $this->settle->afterCredit((int) $r->company_id);

        return $this->presentRecharge(DB::table('recharges')->where('id', $r->id)->first());
    }

    /** @return array<string, mixed> */
    public function rejectTransfer(string $rechargeNo, int $operator, string $reason): array
    {
        $out = DB::transaction(function () use ($rechargeNo, $operator, $reason) {
            $r = DB::table('recharges')->where('recharge_no', $rechargeNo)->lockForUpdate()->first();
            if ($r === null || $r->channel !== 'BANK_TRANSFER') {
                throw BillingException::notFound('对公转账充值单不存在');
            }
            if (! in_array($r->status, ['PENDING', 'SUBMITTED'], true)) {
                throw BillingException::conflict('RECHARGE_NOT_REVIEWABLE', '充值单状态不对', ['status' => $r->status]);
            }
            // 驳回后企业可以重新上传回单（状态回到可编辑），支付单保持 PENDING
            DB::table('recharges')->where('id', $r->id)->update([
                'status' => 'REJECTED', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'review_note' => $reason, 'updated_at' => now(),
            ]);

            return $this->presentRecharge(DB::table('recharges')->where('id', $r->id)->first());
        });
        app(\App\Billing\Market\MarketOrderService::class)->transferChanged($rechargeNo);

        return $out;
    }

    /** @return array<string, mixed> */
    public function presentRecharge(object $r): array
    {
        $extra = $r->pay_no ? json_decode((string) DB::table('payments')->where('pay_no', $r->pay_no)->value('extra'), true) : null;
        $payee = null;
        if (is_array($extra) && isset($extra['payee'])) {
            $payee = [
                'account_name' => $extra['payee']['name'] ?? '', 'bank_name' => trim(($extra['payee']['bank'] ?? '').' '.($extra['payee']['branch'] ?? '')),
                'account_no' => $extra['payee']['account'] ?? '', 'memo' => $extra['remark'] ?? $r->recharge_no,
                'notice' => $extra['remark_hint'] ?? null, 'configured' => (bool) ($extra['payee_configured'] ?? false),
            ];
        }

        return [
            'recharge_no' => $r->recharge_no,
            'company_id' => (int) $r->company_id,
            'amount_cents' => (int) $r->amount_cents,
            'channel' => $r->channel,
            'pay_no' => $r->pay_no,
            // 企业端状态：PENDING（等回单）/ REVIEWING（等平台审核）/ SUCCESS（已入账）/ REJECTED / CLOSED
            'status' => match ($r->status) {
                'SUBMITTED' => 'REVIEWING',
                'PAID' => 'SUCCESS',
                default => $r->status,
            },
            'raw_status' => $r->status,
            'payee' => $payee,
            // 在线扫码付：没付、没过期时给二维码内容
            'pay' => is_array($extra) && ($extra['mode'] ?? '') === 'QR' && $r->status === 'PENDING' && Carbon::parse($extra['expires_at'])->isFuture()
                ? ['mode' => 'QR', 'qr_text' => (string) $extra['qr_text'], 'expires_at' => $extra['expires_at']] : null,
            'credited_at' => $r->status === 'PAID' && $r->reviewed_at ? Carbon::parse($r->reviewed_at)->toIso8601String() : null,
            'receipt' => ['file_id' => $r->receipt_file_id, 'url' => $r->receipt_url, 'note' => $r->receipt_note],
            'submitted_at' => $r->submitted_at ? Carbon::parse($r->submitted_at)->toIso8601String() : null,
            'reviewed_at' => $r->reviewed_at ? Carbon::parse($r->reviewed_at)->toIso8601String() : null,
            'review_note' => $r->review_note,
            'created_at' => Carbon::parse($r->created_at)->toIso8601String(),
            // 平台端页面（Transfer）用的别名
            'no' => $r->recharge_no,
            'receipt_url' => $r->receipt_url,
            'receipt_file_id' => $r->receipt_file_id,
            'remark' => $r->receipt_note,
            'receipt_at' => $r->submitted_at ? Carbon::parse($r->submitted_at)->toIso8601String() : null,
            'reviewer_id' => (int) $r->reviewed_by ?: null,
            'reviewer_name' => null,
            'reject_reason' => $r->status === 'REJECTED' ? $r->review_note : null,
            'review_status' => match ($r->status) {
                'SUBMITTED' => 'PENDING_REVIEW',
                'PAID' => 'APPROVED',
                default => $r->status,
            },
        ];
    }

    // ---------------- 调账 / 后台入账（双人） ----------------

    /** @return array<string, mixed> */
    public function requestAdjustment(int $companyId, string $kind, string $account, string $direction, int $amount, string $reason, int $operator, ?string $voucher = null, ?string $giftExpiresAt = null): array
    {
        if ($amount <= 0) {
            throw BillingException::invalid('AMOUNT_INVALID', '金额必须大于 0');
        }
        // 有效期只对赠送金有意义；给了就必须晚于现在
        $giftExpiresAt = $account === 'GIFT' ? $giftExpiresAt : null;
        if ($giftExpiresAt !== null && $giftExpiresAt !== '' && Carbon::parse($giftExpiresAt)->lte(now())) {
            throw BillingException::invalid('INVALID_EXPIRES_AT', '赠送金有效期必须晚于现在');
        }
        $adjNo = Ids::make($kind === 'ADMIN_CREDIT' ? 'AC' : 'AJ');
        DB::table('wallet_adjustments')->insert([
            'adj_no' => $adjNo, 'company_id' => $companyId, 'kind' => $kind, 'account' => $account, 'direction' => $direction,
            'amount_cents' => $amount, 'reason' => mb_substr($reason, 0, 255), 'status' => 'PENDING', 'requested_by' => $operator,
            'voucher' => $voucher !== null ? mb_substr($voucher, 0, 255) : null,
            'gift_expires_at' => $giftExpiresAt ? Carbon::parse($giftExpiresAt) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->presentAdjustment(DB::table('wallet_adjustments')->where('adj_no', $adjNo)->first());
    }

    /** @return array<string, mixed> */
    public function approveAdjustment(int $id, int $operator, ?string $note): array
    {
        $adj = DB::transaction(function () use ($id, $operator, $note) {
            $a = DB::table('wallet_adjustments')->where('id', $id)->lockForUpdate()->first();
            if ($a === null) {
                throw BillingException::notFound('调账单不存在');
            }
            if ($a->status !== 'PENDING') {
                throw BillingException::conflict('ADJUSTMENT_NOT_PENDING', '调账单已处理', ['status' => $a->status]);
            }
            if ((int) $a->requested_by === $operator || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $a->requested_by, $operator))) { // Y1：按员工判
                throw new BillingException('TWO_PERSON_REQUIRED', '发起人和审批人必须是不同的人', 403);
            }
            $acct = $a->account === 'GIFT' ? Accounts::GIFT : Accounts::CASH;
            $amt = (int) $a->amount_cents;
            if ($a->kind === 'ADMIN_CREDIT') {
                // 后台入账：现金视作线下收款到账；赠送金是平台让利，记在调账科目
                $legs = $acct === Accounts::CASH
                    ? [[Accounts::IN_TRANSIT, 'D', $amt], [Accounts::CASH, 'C', $amt]]
                    : [[Accounts::ADJUSTMENT, 'D', $amt], [Accounts::GIFT, 'C', $amt]];
                $payNo = Ids::make('PY');
                DB::table('payments')->insert([
                    'pay_no' => $payNo, 'company_id' => $a->company_id, 'biz_type' => 'RECHARGE', 'biz_no' => $a->adj_no,
                    'channel' => 'ADMIN_CREDIT', 'amount_cents' => $amt, 'status' => 'PAID', 'paid_at' => now(),
                    'extra' => json_encode(['account' => $a->account]), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                $legs = $a->direction === 'INCREASE'
                    ? [[Accounts::ADJUSTMENT, 'D', $amt], [$acct, 'C', $amt]]
                    : [[$acct, 'D', $amt], [Accounts::ADJUSTMENT, 'C', $amt]];
            }
            $r = $this->wallets->post((int) $a->company_id, $a->kind, $a->adj_no, 'adj:'.$a->adj_no, $legs, $a->reason, $operator);
            // 带有效期的赠送金记一个批次，到期没花完的由 billing:settle 扣回（复核 P2-2）
            $isGiftIn = $acct === Accounts::GIFT && ($a->kind === 'ADMIN_CREDIT' || $a->direction === 'INCREASE');
            if ($isGiftIn && ! $r['duplicate'] && $a->gift_expires_at !== null) {
                if (\Illuminate\Support\Carbon::parse($a->gift_expires_at)->lte(now())) {
                    throw BillingException::invalid('GIFT_ALREADY_EXPIRED', '赠送金有效期已过，请驳回后重新发起');
                }
                $this->wallets->addGiftLot((int) $a->company_id, (string) $a->adj_no, $amt, $a->gift_expires_at);
            }
            DB::table('wallet_adjustments')->where('id', $a->id)->update([
                'status' => 'APPROVED', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'review_note' => $note,
                'txn_no' => $r['txn_no'], 'updated_at' => now(),
            ]);

            return DB::table('wallet_adjustments')->where('id', $a->id)->first();
        });
        if ($adj->direction === 'INCREASE') {
            $this->settle->afterCredit((int) $adj->company_id);
        }

        return $this->presentAdjustment($adj);
    }

    /** @return array<string, mixed> */
    public function rejectAdjustment(int $id, int $operator, ?string $note): array
    {
        return DB::transaction(function () use ($id, $operator, $note) {
            $a = DB::table('wallet_adjustments')->where('id', $id)->lockForUpdate()->first();
            if ($a === null) {
                throw BillingException::notFound('调账单不存在');
            }
            if ($a->status !== 'PENDING') {
                throw BillingException::conflict('ADJUSTMENT_NOT_PENDING', '调账单已处理', ['status' => $a->status]);
            }
            DB::table('wallet_adjustments')->where('id', $a->id)->update([
                'status' => 'REJECTED', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'review_note' => $note, 'updated_at' => now(),
            ]);

            return $this->presentAdjustment(DB::table('wallet_adjustments')->where('id', $a->id)->first());
        });
    }

    /**
     * 双人审核单据的公共字段（平台端页面按 overlay/vueweb/src/typings/billing-admin.d.ts 的 Reviewable 读）。
     * initiator_id / approver_id 就是网关传来的 X-User-Id；名字 billing 不知道，给 null，页面显示编号。
     *
     * @return array<string, mixed>
     */
    private function reviewable(object $x, string $requestedCol): array
    {
        $rejected = $x->status === 'REJECTED';

        return [
            'id' => (int) $x->id,
            'status' => $x->status,
            'company_id' => (int) $x->company_id,
            'company_name' => null,
            'reason' => $x->reason,
            'initiator_id' => (int) $x->{$requestedCol},
            'initiator_name' => null,
            'approver_id' => (int) $x->reviewed_by ?: null,
            'approver_name' => null,
            'reject_reason' => $rejected ? (($x->channel_error ?? null) ?: $x->review_note) : null, // 在线退款没退成时是渠道给的原因
            'review_note' => $x->review_note,
            'created_at' => Carbon::parse($x->created_at)->toIso8601String(),
            'reviewed_at' => $x->reviewed_at ? Carbon::parse($x->reviewed_at)->toIso8601String() : null,
        ];
    }

    /** @return array<string, mixed> */
    public function presentAdjustment(object $a): array
    {
        $signed = $a->direction === 'DECREASE' ? -(int) $a->amount_cents : (int) $a->amount_cents;

        return $this->reviewable($a, 'requested_by') + [
            'adj_no' => $a->adj_no, 'kind' => $a->kind, 'account' => $a->account, 'direction' => $a->direction,
            // 正数加、负数减
            'amount_cents' => $signed,
            'voucher' => $a->voucher ?? null,
            'gift_expires_at' => ($a->gift_expires_at ?? null) ? Carbon::parse($a->gift_expires_at)->toIso8601String() : null,
            'requested_by' => (int) $a->requested_by, 'reviewed_by' => (int) $a->reviewed_by, 'txn_no' => $a->txn_no,
        ];
    }

    // ---------------- 退款（只退现金，D6；双人） ----------------

    /**
     * 退款申请（复核 P2-1：金额受原单约束）。
     *   - 给了原充值单（recharge_no；也接受页面把充值单号填在 order_no 里，或后台入账单号 AC…）：
     *     ≤ 该单入账的现金 − 该单已申请 / 已退的金额；
     *   - 给了订单号：≤ 订单现金实付 − 该订单已申请 / 已退；
     *   - 任何情况下都 ≤ 这家企业真正付进来且还没退的现金（S13-4：几种口径叠加不能超过实付）；
     *   - 订单号和充值单号只能填一个。
     * 另外仍受现金余额约束（冻结时余额不够就 402）。检查和冻结在同一把钱包锁里，并发申请不会一起超额。
     *
     * @return array<string, mixed>
     */
    public function requestRefund(int $companyId, int $amount, string $reason, ?string $rechargeNo, int $operator, ?string $orderNo = null, ?string $reasonCode = null, ?string $evidence = null): array
    {
        [$reasonCode, $evidence] = $this->refundGrounds($reasonCode, $evidence, $reason);
        if ($amount <= 0) {
            throw BillingException::invalid('AMOUNT_INVALID', '金额必须大于 0');
        }
        $rechargeNo = $rechargeNo !== null && trim($rechargeNo) !== '' ? trim($rechargeNo) : null;
        $orderNo = $orderNo !== null && trim($orderNo) !== '' ? trim($orderNo) : null;
        // 页面「原充值单号」字段名是 order_no：先看它是不是充值单 / 后台入账单
        if ($rechargeNo === null && $orderNo !== null && ! DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->exists()) {
            $rechargeNo = $orderNo;
            $orderNo = null;
        }

        if ($rechargeNo !== null && $orderNo !== null) {
            throw BillingException::invalid('REFUND_SOURCE_CONFLICT', '订单号和充值单号只能填一个');
        }

        // 应用市场 K8：套餐订单退款时，已安装的赠品按目录价从可退额里扣（market 给数；只有付款时版本配了赠品的单才问，
        // 问不到 fail-closed 503）。HTTP 调用放在事务外，不在持钱包锁时等网络
        $giftDeduct = 0;
        if ($orderNo !== null) {
            $po = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->first();
            if ($po !== null && $po->status === 'PAID') {
                $giftDeduct = app(\App\Billing\Market\EditionGiftService::class)->refundDeduction($po);
            }
        }
        $refundNo = Ids::make('RF');
        $this->wallets->ensure($companyId);
        DB::transaction(function () use ($companyId, $amount, $reason, $rechargeNo, $operator, $refundNo, $orderNo, $giftDeduct, $reasonCode, $evidence): void {
            // 事务里第一条就是锁钱包：同一企业的退款申请串行；先读后锁的话，MySQL 的快照会停在等锁之前，看不到刚提交的那笔退款
            $this->wallets->lockedQuery($companyId)->first();
            $channel = 'BANK_TRANSFER';
            $total = $this->refundableCash($companyId);
            if ($rechargeNo !== null) {
                [$paidIn, $channel] = $this->refundSource($companyId, $rechargeNo);
                $already = (int) $this->openPayouts($companyId)->where('recharge_no', $rechargeNo)->sum('amount_cents');
                $scope = ['recharge_no' => $rechargeNo];
            } elseif ($orderNo !== null) {
                $o = DB::table('orders')->where('order_no', $orderNo)->where('company_id', $companyId)->first();
                if ($o === null || $o->status !== 'PAID') {
                    throw BillingException::notFound('原订单不存在或未支付');
                }
                if (\App\Billing\Market\MarketOrderService::isMarketType($o->type)) {
                    // 市场订单只走原路退款（product/15 MH3：由市场售后发起，按行退回原支付来源）
                    throw BillingException::conflict('USE_MARKET_REFUND', '应用市场订单请在市场售后发起退款（退回企业余额）', ['order_no' => $o->order_no]);
                }
                $paidIn = (int) $o->paid_cash_cents;
                $already = (int) $this->openPayouts($companyId)->where('order_no', $orderNo)->sum('amount_cents');
                $scope = ['order_no' => $orderNo];
                if ($giftDeduct > 0) {
                    $paidIn = max(0, $paidIn - $giftDeduct);
                    $scope['gift_deduct_cents'] = $giftDeduct;
                }
            } else {
                [$paidIn, $already] = [$total['paid_cents'], $total['refunded_cents']];
                $scope = ['company_id' => $companyId];
            }
            $refundable = max(0, $paidIn - $already);
            if ($refundable > $total['refundable_cents']) { // 原单还能退，但这家企业付进来的钱已经从别的退款里退走了
                [$paidIn, $already, $refundable] = [$total['paid_cents'], $total['refunded_cents'], $total['refundable_cents']];
                $scope['limited_by'] = 'COMPANY_TOTAL';
            }
            if ($amount > $refundable) {
                throw BillingException::conflict('REFUND_EXCEEDS_PAID', isset($scope['limited_by']) ? '这笔钱已经从别的退款里退过一部分，退款金额超过这家企业实际付进来且还没退的金额' : '退款金额超过原单可退金额', $scope + [
                    'paid_cents' => $paidIn, 'refunded_cents' => $already, 'refundable_cents' => $refundable,
                ]);
            }
            // 钱先冻住：赠送金不退（D6），所以只从现金里冻
            $this->wallets->post($companyId, 'REFUND_FREEZE', $refundNo, 'refund-freeze:'.$refundNo, [
                [Accounts::CASH, 'D', $amount],
                [Accounts::FROZEN, 'C', $amount],
            ], '退款冻结 '.$refundNo, $operator);
            DB::table('refunds')->insert([
                'refund_no' => $refundNo, 'company_id' => $companyId, 'amount_cents' => $amount, 'channel' => $channel,
                'recharge_no' => $rechargeNo, 'order_no' => $orderNo, 'reason' => mb_substr($reason, 0, 255), 'status' => 'PENDING',
                'reason_code' => $reasonCode, 'evidence_note' => $evidence,
                'requested_by' => $operator, 'gift_deduct_cents' => (int) ($scope['gift_deduct_cents'] ?? 0), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return $this->presentRefund(DB::table('refunds')->where('refund_no', $refundNo)->first());
    }

    /** 已经打出去、或正要打出去的手工退款 */
    private function openPayouts(int $companyId, int $exceptId = 0): \Illuminate\Database\Query\Builder
    {
        return DB::table('refunds')->where('company_id', $companyId)->where('id', '<>', $exceptId)->whereIn('status', ['PENDING', 'PROCESSING', 'APPROVED']);
    }

    /**
     * 这家企业真正付进来、还没退的现金（S13-4）：充值 + 后台入账 + 推广收益提到余额的（N2），
     * 减去平台调减掉的（先抵平台自己调增送的，抵完才算动了客户的钱），再减去所有手工退款。调用方要先锁钱包行。
     *
     * @return array{paid_cents:int, refunded_cents:int, refundable_cents:int}
     */
    private function refundableCash(int $companyId, int $exceptId = 0): array
    {
        $sum = static fn (string $dir, array $biz): int => (int) DB::table('wallet_entries')->where('company_id', $companyId)
            ->where('account', Accounts::CASH)->where('direction', $dir)->whereIn('biz_type', $biz)->sum('amount_cents');
        $paid = $sum('C', ['RECHARGE', 'ADMIN_CREDIT']) + \App\Billing\Commission\CommissionWallet::withdrawnToCash($companyId)
            - max(0, $sum('D', ['ADJUST']) - $sum('C', ['ADJUST']));
        $out = (int) $this->openPayouts($companyId, $exceptId)->sum('amount_cents');

        return ['paid_cents' => max(0, $paid), 'refunded_cents' => $out, 'refundable_cents' => max(0, $paid - $out)];
    }

    /**
     * 原充值来源入账的现金和渠道：充值单（已入账）或后台入账单（现金、已批准）。
     *
     * @return array{0:int, 1:string}
     */
    private function refundSource(int $companyId, string $no): array
    {
        $r = DB::table('recharges')->where('recharge_no', $no)->where('company_id', $companyId)->first();
        if ($r !== null) {
            if ($r->status !== 'PAID') {
                throw BillingException::notFound('原充值单未入账');
            }

            return [(int) $r->amount_cents, (string) $r->channel];
        }
        $a = DB::table('wallet_adjustments')->where('adj_no', $no)->where('company_id', $companyId)
            ->where('kind', 'ADMIN_CREDIT')->where('account', 'CASH')->where('status', 'APPROVED')->first();
        if ($a !== null) {
            return [(int) $a->amount_cents, 'ADMIN_CREDIT'];
        }
        throw BillingException::notFound('原充值单不存在或未入账');
    }

    /** @return array<string, mixed> */
    public function reviewRefund(int $id, bool $approve, int $operator, ?string $note): array
    {
        $refund = DB::transaction(function () use ($id, $approve, $operator, $note) {
            $f = DB::table('refunds')->where('id', $id)->lockForUpdate()->first();
            if ($f === null) {
                throw BillingException::notFound('退款单不存在');
            }
            if ($f->status !== 'PENDING') {
                throw BillingException::conflict('REFUND_NOT_PENDING', '退款单已处理', ['status' => $f->status]);
            }
            if ($approve && ((int) $f->requested_by === $operator || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $f->requested_by, $operator)))) { // Y1：按员工判
                throw new BillingException('TWO_PERSON_REQUIRED', '发起人和审批人必须是不同的人', 403);
            }
            $amt = (int) $f->amount_cents;
            if ($approve) { // 从申请到批准这段时间，可能又有别的退款或平台调减：先锁钱包再算一次
                $this->wallets->lockedQuery((int) $f->company_id)->first();
                $total = $this->refundableCash((int) $f->company_id, (int) $f->id);
                if ($amt > $total['refundable_cents']) {
                    throw BillingException::conflict('REFUND_EXCEEDS_PAID', '退款金额超过这家企业实际付进来且还没退的金额，请驳回', ['company_id' => (int) $f->company_id] + $total);
                }
            }
            if ($approve && $this->channels->get((string) $f->channel) instanceof OnlineChannel) {
                // 在线原路退：先记成「退款中」，提交事务后再调渠道，渠道确认退了才出账（原来在事务里直接调，失败回滚也可能已经退出去了）
                DB::table('refunds')->where('id', $f->id)->update(['status' => 'PROCESSING', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'review_note' => $note, 'updated_at' => now()]);

                return DB::table('refunds')->where('id', $f->id)->first();
            }
            if ($approve) {
                $this->wallets->post((int) $f->company_id, 'REFUND', $f->refund_no, 'refund:'.$f->refund_no, [
                    [Accounts::FROZEN, 'D', $amt],
                    [Accounts::IN_TRANSIT, 'C', $amt],
                ], '退款 '.$f->refund_no, $operator);
                // 原路退回：线下渠道返回 MANUAL，由财务线下打款
                $this->channels->get((string) $f->channel)->refund((string) ($f->recharge_no ?? ''), (string) $f->refund_no, $amt, (string) $f->reason);
                if (! empty($f->order_no)) {
                    // 服务商体系 V2 · N2：订单退款冲销 / 追偿推广佣金（冷静期内未结算直接冲销，已结算生成追偿）
                    app(\App\Billing\Commission\CommissionService::class)->onRefund('order:'.$f->order_no, $amt, 'refund:'.$f->refund_no);
                }
            } else {
                $this->wallets->post((int) $f->company_id, 'REFUND_UNFREEZE', $f->refund_no, 'refund-unfreeze:'.$f->refund_no, [
                    [Accounts::FROZEN, 'D', $amt],
                    [Accounts::CASH, 'C', $amt],
                ], '退款驳回 '.$f->refund_no, $operator);
            }
            DB::table('refunds')->where('id', $f->id)->update([
                'status' => $approve ? 'APPROVED' : 'REJECTED', 'reviewed_by' => $operator, 'reviewed_at' => now(),
                'review_note' => $note, 'updated_at' => now(),
            ]);

            return DB::table('refunds')->where('id', $f->id)->first();
        });
        if ($refund->status === 'PROCESSING') {
            app(OnlinePayments::class)->executeRefund((int) $refund->id);
            $refund = DB::table('refunds')->where('id', $refund->id)->first();
        }

        return $this->presentRefund($refund);
    }

    /** 在线退款有了结果：退成 → 出账；渠道关闭（没退成）→ 解冻还给企业余额。状态只会从 PROCESSING 变一次 */
    public function settleOnlineRefund(int $id, bool $ok, ?string $error): string
    {
        return DB::transaction(function () use ($id, $ok, $error): string {
            $f = DB::table('refunds')->where('id', $id)->lockForUpdate()->first();
            if ($f === null || $f->status !== 'PROCESSING') {
                return (string) ($f->status ?? 'NOT_FOUND');
            }
            $amt = (int) $f->amount_cents;
            if ($ok) {
                $this->wallets->post((int) $f->company_id, 'REFUND', $f->refund_no, 'refund:'.$f->refund_no, [
                    [Accounts::FROZEN, 'D', $amt],
                    [Accounts::IN_TRANSIT, 'C', $amt],
                ], '退款 '.$f->refund_no, (int) $f->reviewed_by);
                if (! empty($f->order_no)) {
                    app(\App\Billing\Commission\CommissionService::class)->onRefund('order:'.$f->order_no, $amt, 'refund:'.$f->refund_no);
                }
            } else {
                $this->wallets->post((int) $f->company_id, 'REFUND_UNFREEZE', $f->refund_no, 'refund-unfreeze:'.$f->refund_no, [
                    [Accounts::FROZEN, 'D', $amt],
                    [Accounts::CASH, 'C', $amt],
                ], '退款没退成，退回余额 '.$f->refund_no, (int) $f->reviewed_by);
            }
            $status = $ok ? 'APPROVED' : 'REJECTED';
            DB::table('refunds')->where('id', $id)->update(['status' => $status, 'channel_status' => $ok ? 'SUCCESS' : 'CLOSED', 'channel_error' => $error, 'updated_at' => now()]);

            return $status;
        });
    }

    /** @return array<string, mixed> */
    /** 手工退款为什么退、凭什么退（契约 69 §5）。旧页面不带原因码：没打开强制就照旧放行，记成空 @return array{0: ?string, 1: ?string} */
    private function refundGrounds(?string $code, ?string $evidence, string $reason): array
    {
        $code = trim((string) $code);
        $evidence = trim((string) $evidence);
        if ($code === '') {
            if ((bool) config('billing.refund_reason_required', false)) {
                throw BillingException::invalid('REFUND_REASON_REQUIRED', '请选退款原因，并写明凭证');
            }

            return [null, $evidence === '' ? null : mb_substr($evidence, 0, 1000)];
        }
        if (! in_array($code, self::REFUND_REASONS, true)) {
            throw BillingException::invalid('REFUND_REASON_INVALID', '没有这个退款原因');
        }
        if ($evidence === '') {
            throw BillingException::invalid('REFUND_EVIDENCE_REQUIRED', '请写明凭证，比如付款单号、聊天记录编号、文书编号');
        }
        if ($code === 'OTHER' && mb_strlen(trim($reason)) < 20) {
            throw BillingException::invalid('REFUND_REASON_TOO_SHORT', '选「其他」要写清楚原因，不少于 20 个字');
        }

        return [$code, mb_substr($evidence, 0, 1000)];
    }

    public function presentRefund(object $f): array
    {
        return $this->reviewable($f, 'requested_by') + [
            'refund_no' => $f->refund_no, 'amount_cents' => (int) $f->amount_cents, 'channel' => $f->channel,
            'recharge_no' => $f->recharge_no, 'order_no' => $f->order_no ?? null,
            'requested_by' => (int) $f->requested_by, 'reviewed_by' => (int) $f->reviewed_by,
            'gift_deduct_cents' => (int) ($f->gift_deduct_cents ?? 0),
            'reason_code' => $f->reason_code ?? null, 'evidence_note' => $f->evidence_note ?? null,
            // 在线原路退款的进度（退款中 / 失败原因）
            'channel_status' => $f->channel_status ?? null, 'channel_error' => $f->channel_error ?? null,
        ];
    }
}
