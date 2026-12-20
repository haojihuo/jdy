<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\WebsiteBridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 企业官网（site-service，127.0.0.1:9233）接入网关（overlay 新增文件；契约 product/28 S1，接口 product/site-handoff/S1-接口.md §9）。
 * 由补丁 overlay/patches.d/99b-site-gateway.mjs 在 bootstrap/providers.php 加一行注册（marker jdy2-s1:）。
 *
 *   ANY /api/v1/website/{path?}        企业端：登录 + 企业有效 + 租户库就绪 + 到期只读写守卫；管理员 / f_website 由 site-service 判
 *   ANY /api/v1/website-admin/{path?}  平台端：登录；Jdy2PlatformRouteGuard 的 website_admin 规则（平台企业超管 / 管理员 + ops.perm）先拦，控制器再判
 * 公网的 /site/、/site-api/、/site-preview/、/site-media/ 由 nginx 直接给 site-service（40-site-service.sh），不经网关。
 *
 * 配置 config/jdy2_website.php（.env，40-site-service.sh 写）：ATOMIC_SITE_URL、SITE_GATEWAY_TOKEN（与 site-service 同值；空则一律 503）、SITE_ENABLED（false → 404）。
 */
class WebsiteBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 正常由 config/jdy2_website.php 提供（config:cache 后照样生效）；文件不在时的兜底
        if (! is_array($this->app['config']->get('jdy2_website'))) {
            $this->app['config']->set('jdy2_website', ['url' => 'http://127.0.0.1:9233', 'gateway_token' => '', 'enabled' => true, 'timeout' => 120]);
        }
    }

    public function boot(): void
    {
        Route::middleware([
            'api',
            'users.service.token.auth',
            'ensure.company.active',
            'ensure.tenant.db.ready',
            'subscription.write.guard',
        ])->prefix('api/v1')->group(function (): void {
            Route::any('/website/{path?}', [WebsiteBridgeController::class, 'tenant'])->where('path', '.*');
        });

        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::any('/website-admin/{path?}', [WebsiteBridgeController::class, 'platform'])->where('path', '.*');
        });
    }
}
