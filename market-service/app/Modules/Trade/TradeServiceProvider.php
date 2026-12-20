<?php

namespace App\Modules\Trade;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Trade\Listeners\TradeListeners;
use Illuminate\Support\ServiceProvider;

final class TradeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        MarketEvents::on('trade.line.status', [TradeListeners::class, 'lineStatus']);
        MarketEvents::on('trade.line.refunded', [TradeListeners::class, 'lineRefunded']);
        MarketEvents::on('market.order.paid', [TradeListeners::class, 'orderPaid']);
        // F3：伙伴身份进入退出中（partner 按主体投 membership.paused）→ 售后期内的伙伴行补登记退出义务
        MarketEvents::on('partner.membership.paused', [TradeListeners::class, 'partnerPaused']);
    }
}
