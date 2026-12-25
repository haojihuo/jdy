<?php

namespace App\Modules\Discovery;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Discovery\Services\DiscoveryEvents;
use App\Modules\Discovery\Services\DiscoverySettings;
use Illuminate\Support\ServiceProvider;

/**
 * MB · Discovery：订阅商品 / 版本状态、资料和规格改动做增量索引与到货通知。
 * PromotedListings 由 MS2 绑定（Core 默认 Null），这里只调用不绑定。
 */
final class DiscoveryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        DiscoverySettings::flush(); // 静态缓存：每个应用实例（含每个测试用例）重新读
    }

    public function boot(): void
    {
        MarketEvents::on('catalog.product.status', [DiscoveryEvents::class, 'productStatus']);
        MarketEvents::on('catalog.version.status', [DiscoveryEvents::class, 'versionStatus']);
        MarketEvents::on('catalog.product.updated', [DiscoveryEvents::class, 'productUpdated']);
    }
}
