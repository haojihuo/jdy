<?php

namespace App\Providers;

use App\Support\SafeLog;
use App\Tasks\Dispatcher;
use App\Tasks\LaneRegistry;
use App\Tasks\TaskRegistry;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 测试里用 instance() 换成 SQLite / 内存实现
        $this->app->singleton(TenantConnections::class);
        $this->app->singleton(WriterFactory::class);
        $this->app->singleton(TaskRegistry::class);
        // W1：市场注册通道用的接口，与 TaskRegistry 是同一个实例
        $this->app->alias(TaskRegistry::class, LaneRegistry::class);
        $this->app->singleton(Dispatcher::class);

        // W1 给应用市场（MI）留的自动发现：存在 app/Market/MarketServiceProvider.php 就注册（不存在时无影响）。
        // routes/market.php 的加载见 bootstrap/app.php。
        if (is_file(app_path('Market/MarketServiceProvider.php')) && class_exists(\App\Market\MarketServiceProvider::class)) {
            $this->app->register(\App\Market\MarketServiceProvider::class);
        }
    }

    public function boot(): void
    {
        SafeLog::install();
    }
}
