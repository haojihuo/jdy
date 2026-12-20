<?php

namespace App\Console\Commands;

use App\Billing\Market\MarketOutbox;
use Illuminate\Console\Command;

/** 每分钟：补发给 market-service 的订单 / 退款回调、套餐赠品，以及给 partner-service 的欠款事件（product/15 MH2 / MH8），失败按退避重试，用完标 DEAD 并告警 */
class BillingMarketOutbox extends Command
{
    protected $signature = 'billing:market-outbox {--limit=100}';

    protected $description = '补发 / 重试应用市场相关的外发消息（回调、赠品、伙伴事件）';

    public function handle(MarketOutbox $outbox): int
    {
        $r = $outbox->dispatchLocked(max(1, (int) $this->option('limit')));
        if ($r === null) {
            $this->line('上一轮还在跑，跳过');

            return self::SUCCESS;
        }
        if (MarketOutbox::marketBase() === '') {
            $this->warn('BILLING_MARKET_SERVICE_URL / BILLING_MARKET_CALLBACK_URL 没配置：市场消息只排队，不发送');
        }
        $this->info("sent={$r['sent']} failed={$r['failed']} dead={$r['dead']}");

        return self::SUCCESS;
    }
}
