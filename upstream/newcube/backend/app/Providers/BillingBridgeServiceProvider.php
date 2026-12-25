<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\BillingBridgeController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\InjectBillingPlatformMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 套餐 · 钱包 · 支付（billing-service，127.0.0.1:9225）接入网关（overlay 新增文件，套餐钱包 D 包；契约 product/10 §2、§3、§5、§7 D）。
 * 由 AiBridgeServiceProvider::register() 顺带 $this->app->register()，providers.php 不加新锚点。
 *
 *  1. 转发（BillingBridgeController）：
 *       /api/v1/billing/admin/*       平台端，只有平台企业的管理员（否则网关 403 PLATFORM_ONLY），带 X-Platform-Admin: 1
 *       /api/v1/billing/*             企业端，登录用户；**不挂 subscription.write.guard、ensure.company.active**：
 *                                     套餐过期 / 只读的企业正要来这里续费、充值（和 plan-center/overview 同一个道理）
 *       POST /api/v1/pay/notify/{ch}  支付渠道回调，不鉴权，请求体逐字节原样转发
 *  2. 功能开关（EnforceBillingFeatures）：挂 api 组，排到鉴权之后；按 §3 路由表拦写操作，fail-open。
 *  3. 菜单（InjectBillingPlatformMenu）：平台企业的管理员在「平台管理」下多 5 个计费菜单。
 *     「套餐中心」改名「费用中心」在 InjectPlanCenterMenu 里（PlanCenterBridgeServiceProvider 挂的）。
 *
 * 配置来自 .env，经 config/jdy2_bridge.php 读入（config:cache 安全）；apply-overlay.sh 从 jdy2.conf 写：
 *   ATOMIC_BILLING_URL=http://127.0.0.1:9225
 *   BILLING_GATEWAY_TOKEN=<= JDY2_BILLING_GATEWAY_TOKEN，与 billing-service .env 的 BILLING_GATEWAY_TOKEN 同值；空 → 转发 503>
 *   BILLING_INTERNAL_TOKEN=<= JDY2_BILLING_INTERNAL_TOKEN；空 → 功能开关不拦>
 *   BILLING_ENFORCE=true            （= JDY2_BILLING_ENFORCE；false → 功能开关不拦）
 */
class BillingBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'billing_url' => 'http://127.0.0.1:9225',
            'billing_gateway_token' => '',
            'billing_internal_token' => '',
            'billing_enforce' => true,
        ]);
    }

    public function boot(): void
    {
        \App\Http\Controllers\Api\V1\Jdy2ReleaseExportController::routes(); // 整包导出（product/67 §18.9）：必须在下面的通配之前
        // 企业端 / 平台端：只要登录（鉴权中间件写 company_id、user_id）。admin 必须先注册，否则会被 billing/{path} 的通配先吃掉
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::any('/billing/admin/{path?}', [BillingBridgeController::class, 'admin'])->where('path', '.*');
            Route::any('/billing/{path?}', [BillingBridgeController::class, 'enterprise'])->where('path', '.*');
        });

        // 支付回调：渠道服务器直接打过来，没有登录态
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::post('/pay/notify/{channel}', [BillingBridgeController::class, 'notify'])
                ->where('channel', '[A-Za-z0-9_-]{1,32}');
        });

        // prepend = 最外层：响应最后经过它，「平台管理」这一级已由上游 / 其它注入组装好
        Route::prependMiddlewareToGroup('api', InjectBillingPlatformMenu::class);

        // 功能开关：挂 api 组末尾，并排到鉴权中间件之后（做法同 PlanCenterBridgeServiceProvider：只改 Router 的 middlewarePriority，
        // 不走 Kernel::appendToMiddlewarePriority，那会把其它 Provider 用 Route::*MiddlewareToGroup 加的中间件冲掉）
        Route::pushMiddlewareToGroup('api', EnforceBillingFeatures::class);
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        if (! in_array(AuthenticateWithUsersServiceToken::class, $router->middlewarePriority, true)) {
            $router->middlewarePriority[] = AuthenticateWithUsersServiceToken::class;
        }
        if (! in_array(EnforceBillingFeatures::class, $router->middlewarePriority, true)) {
            $router->middlewarePriority[] = EnforceBillingFeatures::class;
        }
    }
}
