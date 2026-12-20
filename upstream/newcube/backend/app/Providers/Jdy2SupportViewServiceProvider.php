<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2SupportViewController;
use App\Http\Middleware\InjectSupportViewMenu;
use App\Http\Middleware\Jdy2AuditTap;
use App\Http\Middleware\Jdy2SupportViewGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * 平台后台 Y3：只读代查看（overlay 新增文件；契约 product/24 Y3 / F4 / F7；交接单 product/admin-handoff/Y3.md）。
 * 由 AiBridgeServiceProvider::register() 带起（一行），**排在 CustopsBridgeServiceProvider 之前**：
 * 平台端路由 platform/customer-center/support/* 要先于客户中心的通配转发 platform/customer-center/{path?} 注册（先注册先匹配）。
 *
 *  1. 路由：ANY /api/v1/platform/customer-center/support/{path}、/api/v1/tenant/support-grants/{path?}（登录即可进，控制器判身份）；
 *     GET /api/v1/support-view/session、POST /api/v1/support-view/exit（只 api 组：只读 token 由守卫回答）。
 *  2. Jdy2SupportViewGuard：booted 里放到 api 组 Jdy2AuditTap 之后（没有它就放最前）= 在鉴权、各守卫、活跃打点之外；
 *  3. InjectSupportViewMenu：api 组末尾（最内层，先注入、后经分组器）；
 *  4. 出站：发往任何地址的请求，Authorization 是只读 token 的一律剥掉（只读 token 永远不出网关）。
 * 配置：config/jdy2_support_view.php（CUSTOMER_SUPPORT_VIEW_ENABLED 缺省 false）。
 */
class Jdy2SupportViewServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_support_view'))) {
            $this->app['config']->set('jdy2_support_view', ['enabled' => false]);
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::any('/platform/customer-center/support/{path?}', [Jdy2SupportViewController::class, 'platform'])->where('path', '.*');
            Route::any('/tenant/support-grants/{path?}', [Jdy2SupportViewController::class, 'tenant'])->where('path', '.*');
        });
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::get('/support-view/session', [Jdy2SupportViewController::class, 'session']);
            Route::post('/support-view/exit', [Jdy2SupportViewController::class, 'session']);
        });

        Http::globalRequestMiddleware([self::class, 'stripSupportToken']);

        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** 出站：只读 token 永远不出网关（上游转发控制器会把 Authorization 原样带给下游） */
    public static function stripSupportToken(RequestInterface $request): RequestInterface
    {
        try {
            if (str_starts_with($request->getHeaderLine('Authorization'), 'Bearer '.Jdy2SupportViewGuard::TOKEN_PREFIX)) {
                return $request->withoutHeader('Authorization');
            }
        } catch (Throwable) {
        }

        return $request;
    }

    /** 守卫紧跟 Jdy2AuditTap（最外层之一），菜单注入器放最内层。可重复调用。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== Jdy2SupportViewGuard::class && $m !== InjectSupportViewMenu::class));
        $at = array_search(Jdy2AuditTap::class, $api, true);
        array_splice($api, $at === false ? 0 : (int) $at + 1, 0, [Jdy2SupportViewGuard::class]);
        $api[] = InjectSupportViewMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
