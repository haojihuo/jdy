<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2MarketPublicShotController;
use App\Http\Controllers\Api\V1\MarketBridgeController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\EnforceMarketLicense;
use App\Http\Middleware\InjectMarketMenus;
use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\MarketSystemAppsDecorator;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 应用市场接入网关（overlay 新增文件，市场 MG 包；契约 product/15 §6.1、MZ12）。
 * 由 overlay/patches.d/17-market-gateway.mjs 在 bootstrap/providers.php 注册（**不**经 AiBridgeServiceProvider，那个文件本包不改）。
 *
 *  1. 转发：/api/v1/market/admin/* → 平台端；/api/v1/market/* → 企业端 / 伙伴端（MarketBridgeController）。
 *     中间件 api + users.service.token.auth；不挂 subscription.write.guard、ensure.company.active：
 *     套餐过期 / 只读的企业正需要来市场续费、看订单、走售后（同 billing 的转发）。
 *  2. 网关自答：GET /api/v1/market/platform-info（登录）、GET /api/v1/internal/market/platform-info 与
 *     POST /api/v1/internal/market/cache-bust（内部口令）。
 *  3. 菜单 InjectMarketMenus：全部 Provider 启动后插到 api 组里 InjectPartnerMenus 的外层（数组里排在它前面 = 响应阶段在它之后），
 *     这样「服务商」「合作伙伴中心」已经在菜单里，「应用市场」才能排到服务商前面、伙伴页面才能挂进伙伴中心。
 *     不碰 Jdy2DelegationMenu（它自己在 booted 里 prepend 到最外层，仍然最后执行，委托会话的裁剪不受影响）。
 *  4. 运行时授权闸门 EnforceMarketLicense：挂 api 组，在 Router::$middlewarePriority 里排到
 *     鉴权 → EnforceBillingFeatures → Jdy2DelegationGuard / Jdy2DelegationDesignLock 之后（契约 §6.1-3 的挂载顺序）。
 *     也放在 booted 里做：本 Provider 可能比 Billing / 委托 Provider 先启动，那时它们的类还不在 priority 里。
 *     上游 subscription.write.guard 是路由级中间件、原先不在 priority 里，会排在所有 api 组中间件之后执行，与契约不符。
 *     ME（MD 复核 P2）：placeSubscriptionGuard 把它插进 priority——鉴权之后、EnforceBillingFeatures / 委托闸门 / 设计锁之前，
 *     闸门再排在它们全部之后（契约 §6.1-3：鉴权 → subscription.write.guard → EnforceBillingFeatures → 委托闸门 / 设计锁 → EnforceMarketLicense）。
 *  5. 系统列表装饰 MarketSystemAppsDecorator（响应阶段，不需要排序）。
 *
 * 配置：config/jdy2_market.php（全部来自 .env）。
 */
class MarketBridgeServiceProvider extends ServiceProvider
{
    private const SUBSCRIPTION_GUARD = 'App\\Http\\Middleware\\EnforceCompanySubscriptionWriteGuard';

    /** subscription.write.guard 要排在这些之前（存在几个算几个） */
    private const SUBSCRIPTION_BEFORE = [
        EnforceBillingFeatures::class,
        'App\\Http\\Middleware\\Jdy2DelegationGuard',
        'App\\Http\\Middleware\\Jdy2DelegationDesignLock',
        EnforceMarketLicense::class,
    ];

    /** subscription.write.guard 要排在这些之后（鉴权，存在几个算几个） */
    private const SUBSCRIPTION_AFTER = [
        AuthenticateWithUsersServiceToken::class,
        'App\\Http\\Middleware\\Jdy2AuthenticateWithUsersServiceToken',
    ];

    /** 闸门要排在它们之后（存在几个算几个） */
    private const RUN_AFTER = [
        AuthenticateWithUsersServiceToken::class,
        'App\\Http\\Middleware\\Jdy2AuthenticateWithUsersServiceToken',
        'App\\Http\\Middleware\\Jdy2PublicAuthFlowGuard',
        'App\\Http\\Middleware\\Jdy2PlatformRouteGuard',
        'App\\Http\\Middleware\\Jdy2MustChangePasswordGuard',
        'App\\Http\\Middleware\\EnforceCompanySubscriptionWriteGuard',
        EnforceBillingFeatures::class,
        'App\\Http\\Middleware\\Jdy2DelegationGuard',
        'App\\Http\\Middleware\\Jdy2DelegationDesignLock',
    ];

    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_market'))) {
            $this->app['config']->set('jdy2_market', []);
        }
    }

    public function boot(): void
    {
        // 官网素材公开截图（F3 修复）：免登录，必须先于 market/{path} 通配注册（注册顺序 = 匹配顺序），否则被要求登录的通配吃掉
        Route::middleware(['api', 'throttle:240,1,jdy2-market-shot:'])->prefix('api/v1')->group(function (): void {
            Route::get('/market/public/site-items/{code}/shots/{n}', [Jdy2MarketPublicShotController::class, 'shot'])
                ->where('code', Jdy2MarketPublicShotController::CODE_PATTERN)->where('n', '[0-9]{1,3}');
        });
        // admin 先注册，否则会被 market/{path} 的通配先吃掉；platform-info 由控制器在通配里认出来
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::any('/market/admin/{path?}', [MarketBridgeController::class, 'admin'])->where('path', '.*');
            Route::any('/market/{path?}', [MarketBridgeController::class, 'enterprise'])->where('path', '.*');
        });
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::get('/internal/market/platform-info', [MarketBridgeController::class, 'internalPlatformInfo']);
            Route::post('/internal/market/cache-bust', [MarketBridgeController::class, 'cacheBust']);
        });

        Route::pushMiddlewareToGroup('api', EnforceMarketLicense::class);
        Route::pushMiddlewareToGroup('api', MarketSystemAppsDecorator::class);

        $this->app->booted(function (): void {
            /** @var Router $router */
            $router = $this->app->make(Router::class);
            self::placeSubscriptionGuard($router);
            self::placeEnforcer($router);
            if ((bool) config('jdy2_market.menu_inject', true)) {
                self::placeMenus($router);
            }
        });
    }

    /**
     * subscription.write.guard 插进 middlewarePriority：紧挨在 SUBSCRIPTION_BEFORE 里最先出现的那个之前；
     * 但不早于鉴权（SUBSCRIPTION_AFTER 里最后出现的之后）。都没有就追加到末尾。可重复调用。
     */
    public static function placeSubscriptionGuard(Router $router): void
    {
        $priority = array_values(array_filter($router->middlewarePriority, static fn ($m): bool => $m !== self::SUBSCRIPTION_GUARD));
        $before = count($priority);
        foreach (self::SUBSCRIPTION_BEFORE as $cls) {
            $at = array_search($cls, $priority, true);
            if ($at !== false) {
                $before = min($before, (int) $at);
            }
        }
        $after = -1;
        foreach (self::SUBSCRIPTION_AFTER as $cls) {
            $at = array_search($cls, $priority, true);
            if ($at !== false) {
                $after = max($after, (int) $at);
            }
        }
        array_splice($priority, max($before, $after + 1), 0, [self::SUBSCRIPTION_GUARD]);
        $router->middlewarePriority = $priority;
    }

    /** 闸门插进 middlewarePriority：排在 RUN_AFTER 里最后一个出现的之后；一个都没有就追加到末尾 */
    public static function placeEnforcer(Router $router): void
    {
        $priority = array_values(array_filter($router->middlewarePriority, static fn ($m): bool => $m !== EnforceMarketLicense::class));
        $after = -1;
        foreach (self::RUN_AFTER as $cls) {
            $at = array_search($cls, $priority, true);
            if ($at !== false) {
                $after = max($after, (int) $at);
            }
        }
        if ($after < 0) {
            $priority[] = EnforceMarketLicense::class;
        } else {
            array_splice($priority, $after + 1, 0, [EnforceMarketLicense::class]);
        }
        $router->middlewarePriority = $priority;
    }

    /** 菜单注入放到 InjectPartnerMenus 的外层（数组里紧挨在它前面）；没有伙伴注入就放最外层 */
    public static function placeMenus(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectMarketMenus::class));
        $at = array_search(InjectPartnerMenus::class, $api, true);
        array_splice($api, $at === false ? 0 : (int) $at, 0, [InjectMarketMenus::class]);
        $router->middlewareGroup('api', $api);
    }
}
