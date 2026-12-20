<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2SiteDelegateController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 官网代建授权 Q3（overlay 新增文件；契约 product/29 J5 / J7，交接单 product/site-handoff/Q3.md）。
 * 由 AiBridgeServiceProvider::register() 顺带注册（只加一行），providers.php 不加锚点。**不改**现有委托（Jdy2Delegation*）中间件。
 *
 *   ANY /api/v1/website-delegate/{grant}/{path?}  服务商打开客户官网编辑器：解析授权 → 以「客户企业 + 代建标记 + 签名」转 site-service /api/v1/website/{path}
 *   ANY /api/v1/site-delegate/{path?}             伙伴中心「代建项目」：以服务商自己的企业身份转 site-service /api/v1/site-delegate/{path}（internal/* 不转）
 *
 * 服务商的登录 token 始终是自己企业的：代建身份只在第一条路由里、只对 site-service 的 /api/v1/website/* 存在，
 * 拿它碰不到客户的表单、数据、组织、其他服务（J5「范围收窄到 website:*」在结构上成立）。
 * 挂 ensure.company.active（服务商企业被暂停就不能代建），不挂 subscription.write.guard（服务商自己的套餐到期不影响给客户干活；
 * 客户企业的 f_website 由 site-service 的 site.feature 按客户企业判）。
 */
class Jdy2SiteDelegateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_site_delegate'))) {
            $this->app['config']->set('jdy2_site_delegate', []);
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active'])->prefix('api/v1')->group(function (): void {
            Route::any('/website-delegate/{grant}/{path?}', [Jdy2SiteDelegateController::class, 'editor'])
                ->where('grant', '[A-Za-z0-9]{1,40}')->where('path', '.*');
            Route::any('/site-delegate/{path?}', [Jdy2SiteDelegateController::class, 'partner'])->where('path', '.*');
        });
    }
}
