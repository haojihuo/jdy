<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\CustopsBridgeController;
use App\Http\Middleware\InjectCustomerCenterMenu;
use App\Http\Middleware\Jdy2CustomerDirectEditLock;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台 W2：客户中心（custops-service）网关桥（overlay 新增文件；方案 product/admin-plan/A2 C4，契约 product/22 W2、C0 §4）。
 * 由 AiBridgeServiceProvider::register() 在 Jdy2AdminMenuServiceProvider 之后带起（同 M1 / W4，不加 providers.php 锚点）。
 *
 *  1. 路由：ANY /api/v1/platform/customer-center/{path?} → custops /api/v1/platform/customer-center/{path}
 *     登录即可进，Jdy2PlatformRouteGuard 的 customer_center 规则（平台企业超管 / 管理员）先拦一道，控制器再判一次。
 *  2. 菜单（InjectCustomerCenterMenu）：booted 里追加到 api 组末尾 = 最内层，响应阶段最先注入，之后才经过
 *     Jdy2GatewayResponseFilter（隐藏名单）、Jdy2PlatformMenuGrouper（分组表 g-customer 第一位）、Jdy2DelegationMenu。
 *     做法同 Jdy2OpsConfigServiceProvider；顺序由 Jdy2CustopsGatewayTest::test_menu_injector_order_on_real_app 兜底。
 *  3. 上游客户管理的四个直改接口停用（Jdy2CustomerDirectEditLock）：改版本、延期、暂停、恢复只走客户中心的双人复核。
 *  配置：config/jdy2_custops.php（ATOMIC_CUSTOPS_URL / CUSTOPS_GATEWAY_TOKEN / CUSTOMER_CENTER_ENABLED）。
 */
class CustopsBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->register(Jdy2CompanyHoldServiceProvider::class); // 到期冻结闸门（product/67 §8），开关关着时什么都不挂
        if (! is_array($this->app['config']->get('jdy2_custops'))) {
            $this->app['config']->set('jdy2_custops', [
                'url' => (string) env('ATOMIC_CUSTOPS_URL', 'http://127.0.0.1:9232'),
                'gateway_token' => (string) env('CUSTOPS_GATEWAY_TOKEN', ''),
                'enabled' => filter_var(env('CUSTOMER_CENTER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
                'timeout' => 15,
            ]);
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::any('/platform/customer-center/{path?}', [CustopsBridgeController::class, 'forward'])->where('path', '.*');
        });

        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** 直改锁和 InjectCustomerCenterMenu 追加到 api 组末尾，菜单注入保持最内层。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => ! in_array($m, [Jdy2CustomerDirectEditLock::class, InjectCustomerCenterMenu::class], true)));
        $api[] = Jdy2CustomerDirectEditLock::class;
        $api[] = InjectCustomerCenterMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
