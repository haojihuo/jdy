<?php

namespace App\SiteDelegate;

use App\Http\Middleware\RequireSiteAdmin;
use App\SiteDelegate\Console\PruneDelegateLogs;
use App\SiteDelegate\Http\Middleware\DelegateIdentity;
use App\SiteDelegate\Http\Middleware\DelegateSiteAdmin;
use App\SiteDelegate\Services\Grants;
use App\SiteDelegate\Services\MarketSiteBuild;
use App\SiteDelegate\Services\PartnerCheck;
use App\SiteDelegate\Services\PublishRequests;
use App\SiteDelegate\Services\SiteCore;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Q3 代建站与授权（契约 product/29 J5 / J7；交接单 product/site-handoff/Q3.md）。
 * S1 的 AppServiceProvider 按 glob app/Site*\/Site*ServiceProvider.php 自动注册本类（S1-接口 §7），不改 bootstrap/providers.php。
 *
 *  1. 配置 config('site_delegate.*')（模块目录 config.php）；迁移从模块目录 Migrations/ 加载；
 *  2. DelegateIdentity prepend 进 api 组：本服务所有 /api/* 路由的最外层先识别 / 收窄代建身份（不依赖各包把它写进自己的路由）；
 *     DelegateSiteAdmin 打 S1 的 site.admin_resolvers 标签（RequireSiteAdmin 的正式钩子；只认核验过的代建上下文，普通请求原样走 S1）；
 *  3. 发布前检查第二道 DelegatePublishGuard（tag site.publish_guards）；
 *  4. 命令 site-delegate:prune（每天 03:40）。
 * 路由 routes/site-delegate.php 由 S1 的 routes/api.php 自动 require。
 */
class SiteDelegateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'site_delegate');
        $this->app->singleton(PartnerCheck::class);
        $this->app->singleton(MarketSiteBuild::class);
        $this->app->singleton(SiteCore::class);
        $this->app->singleton(Grants::class);
        $this->app->singleton(PublishRequests::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Migrations');

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->prependMiddlewareToGroup('api', DelegateIdentity::class);
        // HTTP Kernel 若在本 Provider 之后才建（测试、某些入口），构造时会把它自己的组同步回 router、冲掉上面一行：建好后再挂一次。
        // FD7 线上发现：php-fpm 入口（public/index.php → handleRequest）里 Kernel 先于 Provider 建好，afterResolving 不再触发，
        // 而组又以 Kernel 的为准 → 上面只改 router 的那一行不生效、代建身份识别整段被跳过。所以已建好的 Kernel 也要立即改它自己的组（同 SiteMarket 的做法）。
        $hook = static function ($kernel): void {
            try {
                if (! in_array(DelegateIdentity::class, $kernel->getMiddlewareGroups()['api'] ?? [], true)) {
                    $kernel->prependMiddlewareToGroup('api', DelegateIdentity::class);
                }
            } catch (\Throwable) {
                // 没有 api 组 = 没有任何 /api 路由，代建无从进入
            }
        };
        $this->app->afterResolving(HttpKernel::class, $hook);
        if ($this->app->resolved(HttpKernel::class)) {
            $hook($this->app->make(HttpKernel::class));
        }
        // 管理员判断走 S1 的正式钩子（RequireSiteAdmin::RESOLVER_TAG），不再覆盖 site.admin 别名；没挂上 = 代建被 S1 默认判断拒（fail-closed）
        $this->app->tag([DelegateSiteAdmin::class], RequireSiteAdmin::RESOLVER_TAG);

        $this->app->tag([DelegatePublishGuard::class], 'site.publish_guards');

        if ($this->app->runningInConsole()) {
            $this->commands([PruneDelegateLogs::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('site-delegate:prune')->dailyAt('03:40')->withoutOverlapping(30);
            });
        }
    }
}
