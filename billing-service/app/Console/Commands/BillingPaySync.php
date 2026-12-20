<?php

namespace App\Console\Commands;

use App\Billing\Launch\LaunchService;
use App\Billing\Payments\OnlinePayments;
use Illuminate\Console\Command;

/** 每 2 分钟：补查没收到通知的在线付款、推进原路退款，并记一次「这台机器读得到收款资料」 */
class BillingPaySync extends Command
{
    protected $signature = 'billing:pay-sync';

    protected $description = '在线付款补查、原路退款推进';

    public function handle(OnlinePayments $online, LaunchService $launch): int
    {
        $launch->heartbeat();
        $this->info('paid='.$online->syncPending().' refunded='.$online->runRefunds());

        return self::SUCCESS;
    }
}
