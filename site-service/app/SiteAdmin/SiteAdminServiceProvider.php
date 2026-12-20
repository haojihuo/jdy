<?php

namespace App\SiteAdmin;

use App\SiteAdmin\Support\GrantChecker;
use App\SiteAdmin\Support\SiteBridge;
use Illuminate\Support\ServiceProvider;

/** S5 平台后台（站点管理 / 下线恢复双审 / 代客调整 / 主题区块库）。路由在 routes/site-admin.php。 */
final class SiteAdminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SiteBridge::class);
        $this->app->bind(GrantChecker::class);
    }
}
