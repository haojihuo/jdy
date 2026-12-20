<?php

namespace App\Modules\Listing;

use App\Modules\Core\Contracts\ListingGate;
use App\Modules\Core\Contracts\SellerWhitelist;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Listing\Http\Controllers\AdminListingController;
use App\Modules\Listing\Services\ListingEvents;
use App\Modules\Listing\Services\Listings;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Modules\Listing\Services\SellerGate;
use App\Modules\Listing\Services\Whitelist;
use Illuminate\Support\ServiceProvider;

/**
 * MB · Listing：bind 覆盖 MA 的 DefaultListingGate / NullSellerWhitelist（Core 先注册 bindIf，这里后注册 bind 生效）；
 * 订阅 installer 回投（build / verify / smoke / drill / sign）驱动审核流水线；订阅商品 / 版本状态发评分事件；
 * 注册强制安全更新的双人执行器。
 */
final class ListingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ListingGate::class, SellerGate::class);
        $this->app->bind(SellerWhitelist::class, Whitelist::class);
    }

    public function boot(): void
    {
        MarketEvents::on('installer.build.done', static fn (string $type, array $p) => app(Listings::class)->onBuildDone($p));
        foreach (['verify', 'smoke', 'drill', 'sign'] as $k) {
            MarketEvents::on('installer.'.$k.'.done', static fn (string $type, array $p) => app(ReviewPipeline::class)->onInstallerEvent($type, $p));
        }
        MarketEvents::on('catalog.product.status', [ListingEvents::class, 'productStatus']);
        MarketEvents::on('catalog.version.status', [ListingEvents::class, 'versionStatus']);
        DualReview::executor(AdminListingController::SECURITY_ACTION, [AdminListingController::class, 'executeSecurityUpdate']);
    }
}
