<?php

namespace App\Modules\Service;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Outbox;
use App\Modules\Service\Fulfillers\ServiceFulfiller;
use App\Modules\Service\Services\LockedRenewal;
use App\Modules\Service\Services\WorkOrders;
use App\Modules\Trade\Services\Fulfillers;
use Illuminate\Support\ServiceProvider;

/**
 * MS2 · Service：SERVICE 行履约（契约 §4.2 §7.5）、P8 / P9 外发、委托事件回流、K7 锁定期续费。
 * 配置 config('market_ms2.*') 也在这里合并（其他 MS2 模块共用）。
 */
final class ServiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'market_ms2');
        $this->app->singleton(WorkOrders::class);
        $this->app->singleton(LockedRenewal::class);
    }

    public function boot(): void
    {
        Fulfillers::register('SERVICE', ServiceFulfiller::class);
        $this->loadRoutesFrom(__DIR__.'/Http/site_build_routes.php'); // Q3：官网建设里程碑模板、site-service 授权候选内部口

        Outbox::handler('MS2_COOP', static fn (array $p) => app(WorkOrders::class)->ensureCooperation((int) $p['wo_id']));
        Outbox::handler('MS2_DRAFT', static fn (array $p) => app(WorkOrders::class)->requestDraft((int) $p['wo_id']));

        // partner MarketFulfil 转来的委托事件（partner-events 统一加 partner. 前缀）
        MarketEvents::on('partner.fulfil.delegation.*', static fn (string $type, array $p) => app(WorkOrders::class)->onDelegationEvent($type, $p));
        // K7：登记伙伴退出与售后义务期末；锁定期续费交付后重排转副本
        MarketEvents::on('partner.membership.*', static fn (string $type, array $p) => app(LockedRenewal::class)->onMembership($type, $p));
        MarketEvents::on('trade.line.status', static fn (string $type, array $p) => app(LockedRenewal::class)->onRenewDelivered($p));
    }
}
