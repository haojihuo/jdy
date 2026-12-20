<?php

namespace App\Modules\MarketFulfil;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\Outbox;
use App\Modules\MarketFulfil\Services\MarketFulfilment;
use Illuminate\Support\ServiceProvider;

/** MS2 · MarketFulfil（契约 §5.1 P8 P9 + 试装沙箱）。只调用 Coop / Delegation / Sandbox，不改它们的文件 */
final class MarketFulfilServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'market_fulfil');
    }

    public function boot(): void
    {
        PartnerEvents::on('delegation.*', static fn ($e) => app(MarketFulfilment::class)->onDelegationEvent((string) $e->type, (array) $e->payload, (string) $e->uid));
        Outbox::handler(MarketFulfilment::OUTBOX_KIND, static fn (array $p) => MarketFulfilment::deliver($p));
    }
}
