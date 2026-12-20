<?php

namespace App\Billing\Payments;

use App\Billing\AlertService;
use App\Billing\FinanceService;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 在线付款的「主动查」和退款执行。回调只是快的那条路，丢了、晚了、解不开，都靠这里兜住：
 *   - sync：向渠道查单，付了就入账（和回调走同一个 markPaid，幂等）；
 *   - executeRefund / settleRefund：审批通过后把钱原路退回。网络调用都在数据库事务外面，同一退款单号重复提交渠道不会多退。
 */
class OnlinePayments
{
    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly AlertService $alerts,
    ) {}

    /** 查一笔付款，付了就入账。返回支付单现在的状态。渠道连不上抛 ChannelException */
    public function sync(string $payNo): string
    {
        $p = DB::table('payments')->where('pay_no', $payNo)->first();
        $channel = $p !== null ? $this->channels->get((string) $p->channel) : null;
        if (! $channel instanceof OnlineChannel || ! in_array($p->status, ['PENDING', 'CLOSED'], true)) {
            return (string) ($p->status ?? 'NOT_FOUND');
        }
        DB::table('payments')->where('id', $p->id)->update(['synced_at' => now()]);
        $q = $channel->query($payNo);
        if (empty($q['paid'])) {
            return (string) $p->status;
        }
        try {
            return (string) $this->credit($payNo, $q['channel_trade_no'] ?? null, (int) $q['amount_cents'], $channel->code())->status;
        } catch (BillingException $e) {
            return $e->errorCode;
        }
    }

    /** 渠道说付了（回调验签通过 / 查单查到）：入账；金额不符、单子对不上时给平台留告警再抛出 */
    public function credit(string $payNo, ?string $tradeNo, ?int $cents, string $channel): object
    {
        $was = DB::table('payments')->where('pay_no', $payNo)->value('status');
        try {
            $p = app(FinanceService::class)->markPaid($payNo, $tradeNo, 0, $cents, $channel);
        } catch (BillingException $e) {
            if ($e->errorCode !== 'NOT_FOUND') {
                $this->alerts->raise(null, 'CRITICAL', 'ONLINE_PAY_MISMATCH', '有一笔在线付款没能入账，请核对', $e->getMessage().'。支付单 '.$payNo.'，渠道交易号 '.($tradeNo ?? '-').'。钱已经在商户平台里，没有丢失。',
                    ['pay_no' => $payNo, 'trade_no' => $tradeNo, 'code' => $e->errorCode, 'amount_cents' => $cents], 'online-pay-mismatch:'.$payNo);
            }
            throw $e;
        }
        if ($was === 'CLOSED') {
            $this->alerts->raise((int) $p->company_id, 'INFO', 'ONLINE_PAY_LATE', '付款已到账，已存入企业余额', '这笔付款到账时原来的付款单已经过期，'.number_format((int) $p->amount_cents / 100, 2).' 元已进入企业余额，可以直接用，也可以申请退款。',
                ['pay_no' => $payNo], 'online-pay-late:'.$payNo);
        }

        return $p;
    }

    /** 定时补查：没付的每轮查；过期关掉的一天内每小时再查一次（防止最后一刻付了、回调又丢了） */
    public function syncPending(int $limit = 200): int
    {
        $n = 0;
        $nos = DB::table('payments')->whereIn('channel', $this->channels->onlineCodes())->where(fn ($q) => $q
            ->where(fn ($a) => $a->where('status', 'PENDING')->where('created_at', '<', now()->subSeconds(30)))
            ->orWhere(fn ($b) => $b->where('status', 'CLOSED')->where('expires_at', '>', now()->subDay())
                ->where(fn ($c) => $c->whereNull('synced_at')->orWhere('synced_at', '<', now()->subHour()))))
            ->orderByRaw('synced_at is not null')->orderBy('synced_at')->limit($limit)->pluck('pay_no');
        foreach ($nos as $no) {
            try {
                $n += $this->sync((string) $no) === 'PAID' ? 1 : 0;
            } catch (Throwable $e) {
                $this->log('billing.pay_sync_failed', ['pay_no' => $no], $e);
            }
        }

        return $n;
    }

    /** 处理在途的在线退款 */
    public function runRefunds(int $limit = 100): int
    {
        $n = 0;
        foreach (DB::table('refunds')->where('status', 'PROCESSING')->orderBy('updated_at')->limit($limit)->pluck('id') as $id) {
            $n += $this->executeRefund((int) $id) === 'APPROVED' ? 1 : 0;
        }

        return $n;
    }

    /** 审批通过的在线退款：先查有没有退过，没有才提交；永不抛异常（失败留着下轮再试，钱还冻着） */
    public function executeRefund(int $id): string
    {
        // 抢占：两台机器 / 人工和定时任务不会同时处理同一张
        $got = DB::table('refunds')->where('id', $id)->where('status', 'PROCESSING')
            ->where(fn ($q) => $q->whereNull('channel_status')->orWhere('channel_status', '!=', 'CALLING')->orWhere('updated_at', '<', now()->subMinutes(3)))
            ->update(['channel_status' => 'CALLING', 'channel_tries' => DB::raw('channel_tries + 1'), 'updated_at' => now()]);
        $f = DB::table('refunds')->where('id', $id)->first();
        if ($got === 0 || $f === null) {
            return (string) ($f->status ?? 'NOT_FOUND');
        }
        $state = ['status' => 'PROCESSING', 'error' => null];
        try {
            $channel = $this->channels->get((string) $f->channel);
            $payNo = (string) DB::table('recharges')->where('recharge_no', $f->recharge_no)->value('pay_no');
            if (! $channel instanceof OnlineChannel || $payNo === '') {
                throw new ChannelException('NOT_ONLINE', '找不到原来的在线付款单', true);
            }
            $state = $channel->queryRefund($payNo, (string) $f->refund_no);
            if ($state['status'] === 'NOT_FOUND') {
                $state = $channel->refund($payNo, (string) $f->refund_no, (int) $f->amount_cents, (string) $f->reason);
            }
        } catch (ChannelException $e) {
            $state = ['status' => 'ERROR', 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            $this->log('billing.refund_failed', ['refund_no' => $f->refund_no], $e);
            $state = ['status' => 'ERROR', 'error' => '退款时出错，系统会自动重试'];
        }
        if ($state['status'] === 'SUCCESS' || $state['status'] === 'CLOSED') {
            return app(FinanceService::class)->settleOnlineRefund($id, $state['status'] === 'SUCCESS', $state['error']);
        }
        DB::table('refunds')->where('id', $id)->where('status', 'PROCESSING')->update(['channel_status' => $state['status'], 'channel_error' => $state['error'] !== null ? mb_substr($state['error'], 0, 255) : null, 'updated_at' => now()]);
        if (in_array($state['status'], ['ERROR', 'ABNORMAL'], true)) {
            $this->alerts->raise(null, 'CRITICAL', 'ONLINE_REFUND_STUCK', '有一笔原路退款没成功', '退款单 '.$f->refund_no.'：'.$state['error'].'。客户的钱仍冻结在企业余额里，没有丢失；系统会继续重试。',
                ['refund_no' => $f->refund_no, 'company_id' => (int) $f->company_id], 'online-refund-stuck:'.$f->refund_no);
        }

        return 'PROCESSING';
    }

    private function log(string $event, array $ctx, Throwable $e): void
    {
        // 只记我们自己写的中文说明或异常类名，不记对方原文和请求内容
        Log::warning($event, $ctx + ['error' => $e instanceof ChannelException || $e instanceof BillingException ? $e->getMessage() : $e::class]);
    }
}
