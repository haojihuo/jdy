<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2InstanceIdempotency;
use App\Jdy2Rules\FormRuleEngine;
use App\Jdy2Rules\Http\FormRulesController;
use App\Jdy2Rules\Http\FormRulesGuard;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay（第四波 Z2，表单校验规则）：forms-service 这一侧。bootstrap/providers.php 加一行（patches.d/99-form-rules.mjs）。
 *
 *   - 规则配置接口 /api/v1/forms/rules*（FormRulesController；只由网关转发，网关判设计权限）
 *   - 按路径给上游实例写接口追加 FormRulesGuard：POST/PATCH/DELETE /forms/instances、/forms/instances/subform-lines
 *   - FormRuleEngine 以 scoped 方式注册（每个请求一份，规则 / 定义缓存不跨请求）；Z1 导入直接 app(FormRuleEngine::class)
 *
 * 开关 FORMS_RULES_ENABLED（config/jdy2_form_rules.php，默认 true）：关掉后配置接口 404、提交不校验。
 */
class Jdy2FormRulesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(FormRuleEngine::class);
    }

    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1/forms/rules')->group(function (): void {
            Route::get('/', [FormRulesController::class, 'index']);
            Route::get('/source-fields', [FormRulesController::class, 'sourceFields']);
            Route::post('/', [FormRulesController::class, 'store']);
            Route::put('/order', [FormRulesController::class, 'reorder']);
            Route::post('/dry-run', [FormRulesController::class, 'dryRun']);
            Route::patch('/{id}', [FormRulesController::class, 'update'])->where('id', '[0-9a-z]{1,32}');
            Route::delete('/{id}', [FormRulesController::class, 'destroy'])->where('id', '[0-9a-z]{1,32}');
        });

        $this->app->booted(function (): void {
            /** @var Router $router */
            $router = $this->app->make(Router::class);
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                $uri = trim($route->uri(), '/');
                if (! in_array($uri, ['api/v1/forms/instances', 'api/v1/forms/instances/subform-lines'], true)) {
                    continue;
                }
                if (! array_intersect(['POST', 'PATCH', 'DELETE'], $route->methods())) {
                    continue;
                }
                // 新建接口上的防重复键（C 包 Jdy2InstanceIdempotency）必须排在规则之前：
                // 同一个键的重放应直接拿到第一次的结果，而不是被唯一规则判成「和自己重复」。
                // 那个中间件由另一个 Provider 追加，追加先后取决于 providers.php 的顺序，这里先把它放到自己前面；
                // 它之后再追加一次也没关系——Laravel 收集路由中间件时去重并保留第一次出现的位置。
                if ($uri === 'api/v1/forms/instances' && in_array('POST', $route->methods(), true)
                    && class_exists(Jdy2InstanceIdempotency::class)
                    && ! in_array(Jdy2InstanceIdempotency::class, (array) ($route->action['middleware'] ?? []), true)) {
                    $route->middleware(Jdy2InstanceIdempotency::class);
                }
                $route->middleware(FormRulesGuard::class);
            }
        });
    }
}
