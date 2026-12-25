<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2PartnerMenuNotifyController;
use App\Http\Controllers\Api\V1\PartnerBridgeController;
use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\Jdy2ActivityPing;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 合作伙伴（partner-service，127.0.0.1:9229）接入网关（overlay 新增文件，合作伙伴 I 包；契约 product/13 §2、§3、§6、§8）。
 * 由 AiBridgeServiceProvider::register() 顺带 $this->app->register()，providers.php 不加新锚点（照 BillingBridgeServiceProvider）。
 *
 *  1. 转发（PartnerBridgeController）：
 *       /api/v1/partner/admin/*   平台端，只有平台企业的管理员（否则网关 403 PLATFORM_ONLY），带 X-Platform-Admin: 1
 *       /api/v1/partner/*         企业端 / 伙伴端，登录用户；**不挂 subscription.write.guard**（契约 §6.1：
 *                                 套餐过期 / 只读的企业照样能看名录、续伙伴年费、处理委托验收）。挂 ensure.company.active：
 *                                 被平台暂停的企业不能再对外合作。
 *     内部前缀 /api/v1/internal/partner/* 网关**不**注册任何路由（契约 §3），从外面打过来就是上游的 404。
 *  2. 菜单（InjectPartnerMenus）：企业端「服务商」、伙伴端「合作伙伴中心」、平台端「平台管理」下的伙伴页面。
 *  3. 每日活跃打点（Jdy2ActivityPing）：已登录请求每人每企业每个北京日第一次时，在 terminate 阶段（响应已发出）POST 一次。
 *
 * 配置来自 .env，经 config/jdy2_bridge.php 读入（config:cache 安全）；apply-overlay.sh 从 jdy2.conf 写：
 *   ATOMIC_PARTNER_URL=http://127.0.0.1:9229
 *   PARTNER_GATEWAY_TOKEN=<= JDY2_PARTNER_GATEWAY_TOKEN；空 → 转发 503>
 *   PARTNER_INTERNAL_TOKEN=<= JDY2_PARTNER_INTERNAL_TOKEN；空 → 菜单只给名录、不打点>
 *   PARTNER_DELEGATION_ENABLED=<审计强制开关核过才是 true>
 */
class PartnerBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'partner_url' => 'http://127.0.0.1:9229',
            'partner_gateway_token' => '',
            'partner_internal_token' => '',
            'partner_delegation_enabled' => false,
            'partner_menu_inject' => true,
            'partner_activity_ping' => true,
        ]);
    }

    public function boot(): void
    {
        // admin 必须先注册，否则会被 partner/{path} 的通配先吃掉（控制器里对大小写变体再兜一道）
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active'])->prefix('api/v1')->group(function (): void {
            Route::any('/partner/admin/{path?}', [PartnerBridgeController::class, 'admin'])->where('path', '.*');
            Route::any('/partner/{path?}', [PartnerBridgeController::class, 'enterprise'])->where('path', '.*');
        });

        // 内部口：partner-service 通知「某家企业的伙伴菜单变了」。只认内部口令，不挂用户鉴权
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/partner/menu-changed', [Jdy2PartnerMenuNotifyController::class, 'notify']);
        });

        // prepend = 最外层：响应最后经过它，上游菜单和其它 overlay 注入（AI、费用中心、平台计费）都已组装好，位置才排得准。
        // 本 Provider 在 BillingBridgeServiceProvider 之后 boot，所以比 InjectBillingPlatformMenu 更外层。
        if ((bool) config('atomic.partner_menu_inject', true)) {
            Route::prependMiddlewareToGroup('api', InjectPartnerMenus::class);
        }

        // 活跃打点：handle 里在 $next() 之后才读身份（那时鉴权中间件一定跑完了），所以不需要调中间件优先级；
        // 真正的 HTTP 调用在 terminate()，响应已经发给浏览器（Response::send 里 fastcgi_finish_request）。
        if ((bool) config('atomic.partner_activity_ping', true)) {
            Route::pushMiddlewareToGroup('api', Jdy2ActivityPing::class);
        }
    }
}
