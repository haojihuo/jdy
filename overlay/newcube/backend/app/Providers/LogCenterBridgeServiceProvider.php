<?php

namespace App\Providers;

use App\Console\Commands\Jdy2LogExportRun;
use App\Http\Controllers\Api\V1\LogCenterBridgeController;
use App\Http\Middleware\InjectLogCenterMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台 X2：日志中心网关桥（overlay 新增文件；契约 product/23 X2，设计 admin-plan/A3 LG6 / LG7）。
 * 由 AiBridgeServiceProvider::register() 在 CustopsBridgeServiceProvider 之后带起（同 W2 / W4，不加 providers.php 锚点）。
 *
 *  1. 路由（api + users.service.token.auth）：
 *       /api/v1/platform/logs/exports*、/api/v1/platform/logs/{path}   平台端（守卫 log_center 规则先拦：平台企业超管 / 管理员）
 *       /api/v1/tenant/logs/*                                          企业端（范围由控制器强制）
 *  2. 菜单（InjectLogCenterMenu）：booted 里追加到 api 组末尾 = 最内层，先注入、后经 ResponseFilter / Grouper（g-audit）/ DelegationMenu。
 *  3. 命令 jdy2:log-export-run：手工补跑卡住的导出任务（正常由请求结束后的 terminating 回调跑）。
 *  配置：config/jdy2_log_center.php。
 */
class LogCenterBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_log_center'))) {
            $this->app['config']->set('jdy2_log_center', require __DIR__.'/../../config/jdy2_log_center.php');
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            $id = '[a-z0-9]{28}';
            Route::post('/platform/logs/exports', [LogCenterBridgeController::class, 'platformExportCreate']);
            Route::get('/platform/logs/exports', [LogCenterBridgeController::class, 'platformExportList']);
            Route::get('/platform/logs/exports/{id}', [LogCenterBridgeController::class, 'platformExportShow'])->where('id', $id);
            Route::get('/platform/logs/exports/{id}/download', [LogCenterBridgeController::class, 'platformExportDownload'])->where('id', $id);
            Route::any('/platform/logs/{path?}', [LogCenterBridgeController::class, 'platformQuery'])->where('path', '.*');

            Route::get('/tenant/logs/context', [LogCenterBridgeController::class, 'tenantContext']);
            Route::post('/tenant/logs/exports', [LogCenterBridgeController::class, 'tenantExportCreate']);
            Route::get('/tenant/logs/exports', [LogCenterBridgeController::class, 'tenantExportList']);
            Route::get('/tenant/logs/exports/{id}', [LogCenterBridgeController::class, 'tenantExportShow'])->where('id', $id);
            Route::get('/tenant/logs/exports/{id}/download', [LogCenterBridgeController::class, 'tenantExportDownload'])->where('id', $id);
            Route::get('/tenant/logs/{kind}', [LogCenterBridgeController::class, 'tenantQuery'])->where('kind', 'login|my-login|audit|platform-ops');
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2LogExportRun::class]);
        }

        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** InjectLogCenterMenu 追加到 api 组末尾（最内层）。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectLogCenterMenu::class));
        $api[] = InjectLogCenterMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
