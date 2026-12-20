<?php

namespace App\Providers;

use App\Jdy2History\HistoryRequestState;
use App\Jdy2History\InstanceHistoryController;
use App\Jdy2History\InstanceHistoryRecorder;
use App\Jdy2History\RecordInstanceHistory;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（第四波 Z3 数据修改留痕，契约 product/26 §1 Z3）。
 * 只在 bootstrap/providers.php 加一行（patches.d/99a-form-history.mjs）。
 *
 * 挂了什么：
 *   - 路由：GET /api/v1/forms/instances/history、GET /api/v1/forms/instances/history/recent（InstanceHistoryController）
 *     这两个路径在 forms/instances/ 下，C 包的 Jdy2FormsGuardServiceProvider 会自动给它们挂 Jdy2FormAccessColumnGuard。
 *   - 中间件 RecordInstanceHistory：启动完成后按「路径 + 方法」追加到这些已有路由上（不改上游 routes/api.php，
 *     也不改 overlay 的 DocgenRecordWriter）：
 *       POST/PATCH/DELETE forms/instances、POST/PATCH/DELETE forms/instances/subform-lines、
 *       POST internal/docgen/instances、PATCH internal/docgen/instances/fields、PATCH internal/docgen/instances/rows
 *   - 观察本服务发出的 HTTP 请求（RequestSending 事件）：调过 workflow 的 sync-form-data 就把这次修改记成 approval。
 * 开关：.env FORMS_HISTORY_ENABLED（缺省 true），关了中间件直接放行、查询接口 404。配置 config/jdy2_form_history.php。
 */
class Jdy2FormHistoryServiceProvider extends ServiceProvider
{
    /** 要留痕的路由：uri => 方法 */
    public const WRITE_ROUTES = [
        'api/v1/forms/instances' => ['POST', 'PATCH', 'DELETE'],
        'api/v1/forms/instances/subform-lines' => ['POST', 'PATCH', 'DELETE'],
        'api/v1/internal/docgen/instances' => ['POST'],
        'api/v1/internal/docgen/instances/fields' => ['PATCH'],
        'api/v1/internal/docgen/instances/rows' => ['PATCH'],
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(base_path('config/jdy2_form_history.php'), 'jdy2_form_history');
        $this->app->singleton(HistoryRequestState::class);
        $this->app->singleton(InstanceHistoryRecorder::class);
    }

    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/forms/instances/history', [InstanceHistoryController::class, 'instance']);
            Route::get('/forms/instances/history/recent', [InstanceHistoryController::class, 'recent']);
        });

        Event::listen(RequestSending::class, function (RequestSending $event): void {
            $this->app->make(HistoryRequestState::class)->onRequestSending($event);
        });

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $this->app->booted(static function () use ($router): void {
            self::attach($router);
        });
    }

    /** 可重复调用：已经挂过的不再挂 */
    public static function attach(Router $router): void
    {
        foreach ($router->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $uri = trim($route->uri(), '/');
            $methods = self::WRITE_ROUTES[$uri] ?? null;
            if ($methods === null || array_intersect($methods, $route->methods()) === []) {
                continue;
            }
            if (! in_array(RecordInstanceHistory::class, $route->middleware(), true)) {
                $route->middleware(RecordInstanceHistory::class);
            }
        }
    }
}
