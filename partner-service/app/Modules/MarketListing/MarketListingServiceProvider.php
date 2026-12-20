<?php

namespace App\Modules\MarketListing;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\Outbox;
use App\Modules\MarketListing\Listeners\MarketListingListener;
use App\Modules\MarketListing\Services\MarketStateSync;
use Illuminate\Support\ServiceProvider;

/**
 * MB · MarketListing（应用市场伙伴上架，契约 product/15 §5.1 P1–P6）。A 的 AppServiceProvider 自动注册本类。
 * 不改 Core / Delegation / Sandbox / Flow / Eligibility 的代码：只调用它们的服务、读写委托模块已建好的作品表。
 */
final class MarketListingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'market_listing');
    }

    public function boot(): void
    {
        PartnerEvents::on('membership.*', [MarketListingListener::class, 'membership']);
        PartnerEvents::on('billing.partner_debt.*', [MarketListingListener::class, 'debt']);
        Outbox::handler(MarketStateSync::OUTBOX_KIND, static fn (array $p) => MarketStateSync::deliver($p));
    }
}
