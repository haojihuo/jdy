<?php

namespace App\Console\Commands;

use App\Billing\Market\MarketOrderService;
use App\Billing\Market\MarketOutbox;
use App\Billing\Partner\PartnerCallbackService;
use App\Billing\Partner\PartnerOrderService;
use App\Billing\Payments\ChannelRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 每 5 分钟：关超时的待支付订单、在线支付单、没传回单的对公转账充值单 */
class BillingPayTimeout extends Command
{
    protected $signature = 'billing:pay-timeout';

    protected $description = '关闭超时未付的订单、支付单、充值单';

    public function handle(ChannelRegistry $channels, PartnerCallbackService $callbacks, MarketOrderService $market, MarketOutbox $marketOutbox): int
    {
        $now = now();
        // 应用市场订单逐张锁行关（回单在审的不关，见 MarketOrderService::close）：原来整批更新，会把刚交回单 / 刚到账的单子一起关掉
        $marketClosed = $market->closeExpired();
        // 伙伴类订单（product/13 H2）超时关闭也要回调 partner-service：先记下是哪几张
        $partnerNos = DB::table('orders')->where('status', 'PENDING')->where('expires_at', '<', $now)
            ->whereIn('type', PartnerOrderService::TYPES)->pluck('order_no')->all();
        $orders = DB::table('orders')->where('status', 'PENDING')->where('expires_at', '<', $now)
            ->whereNotIn('type', MarketOrderService::TYPES)
            ->update(['status' => 'CLOSED', 'updated_at' => $now]) + $marketClosed;
        if ($marketClosed > 0) {
            $marketOutbox->dispatchLocked(100);
        }
        foreach ($partnerNos as $no) {
            $o = DB::table('orders')->where('order_no', $no)->first();
            if ($o !== null && $o->status === 'CLOSED') {
                $callbacks->enqueue($o, 'CLOSED');
            }
        }

        $payments = 0;
        DB::table('payments')->where('status', 'PENDING')->where('expires_at', '<', $now)->orderBy('id')->limit(1000)->get()
            ->each(function ($p) use ($channels, $now, &$payments): void {
                if ($p->channel === 'BANK_TRANSFER' && DB::table('recharges')->where('pay_no', $p->pay_no)->where('status', 'SUBMITTED')->exists()) {
                    return;
                }
                try {
                    $channels->get($p->channel)->close($p->pay_no);
                } catch (Throwable) {
                    // 渠道关单失败不影响本地关单；真到账了回调按商户单号会被拒（状态不是 PENDING 时只记原文）
                }
                // 先锁充值单再改（顺序同转账审核）：和上传回单互斥，免得支付单关了、回单却交成了，平台审核时入不了账
                $closed = DB::transaction(function () use ($p, $now): bool {
                    $status = DB::table('recharges')->where('pay_no', $p->pay_no)->lockForUpdate()->value('status');
                    if ($p->channel === 'BANK_TRANSFER' && $status === 'SUBMITTED') {
                        return false; // 对公转账：回单已经上传、等平台审核的不关
                    }
                    if (DB::table('payments')->where('id', $p->id)->where('status', 'PENDING')->update(['status' => 'CLOSED', 'updated_at' => $now]) === 0) {
                        return false;
                    }
                    DB::table('recharges')->where('pay_no', $p->pay_no)->whereIn('status', ['PENDING', 'REJECTED'])->update(['status' => 'CLOSED', 'updated_at' => $now]);

                    return true;
                });
                $payments += $closed ? 1 : 0;
            });
        $this->info("orders_closed={$orders} payments_closed={$payments}");

        return self::SUCCESS;
    }
}
