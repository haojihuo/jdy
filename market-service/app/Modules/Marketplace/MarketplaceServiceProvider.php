<?php

namespace App\Modules\Marketplace;

use App\Modules\Core\Contracts\SplitGateway;
use App\Modules\Core\Services\DualReview;
use App\Modules\Marketplace\Contracts\NullSplitGateway;
use App\Modules\Marketplace\Services\Marketplace;
use Illuminate\Support\ServiceProvider;

final class MarketplaceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SplitGateway::class, NullSplitGateway::class);
    }

    public function boot(): void
    {
        DualReview::executor('MARKETPLACE_SWITCH', static fn (array $p, object $req) => app(Marketplace::class)->executeSwitch((string) $p['request_no']));
    }
}
