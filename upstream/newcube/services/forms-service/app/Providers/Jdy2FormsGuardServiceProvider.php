<?php

namespace App\Providers;

use App\Console\Commands\Jdy2CounterRecover;
use App\Console\Commands\Jdy2CounterStatus;
use App\Console\Commands\Jdy2ReconcileInstances;
use App\Http\Controllers\Jdy2InternalFormsController;
use App\Http\Middleware\Jdy2DefinitionBaseGuard;
use App\Http\Middleware\Jdy2FieldBaseRetry;
use App\Http\Middleware\Jdy2FormAccessColumnGuard;
use App\Http\Middleware\Jdy2InstanceIdempotency;
use App\Http\Middleware\Jdy2InternalCallerGuard;
use App\Jdy2Counter\Http\CounterController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 overlay 新增文件（审计修复 2026-12，C 包）：forms-service 这一侧的守卫都从这里挂上去。
 * 只在 bootstrap/providers.php 加一行（patches.d/30-forms-workflow.mjs）。
 *
 * 挂了什么：
 *   - 所有 /api/* 路由：Jdy2InternalCallerGuard（服务间口令、X-User-Id，受 INTERNAL_TOKEN_ENFORCE 控制）—— Z-044、Z-041
 *   - /api/v1/forms/instances*：Jdy2FormAccessColumnGuard（权限头对应的栏目必须和 definition 一致）—— Z-018
 *   - POST /api/v1/forms/instances：Jdy2InstanceIdempotency（可选的 Idempotency-Key）—— Z-114
 *   - POST /api/v1/forms/designer/definitions：Jdy2DefinitionBaseGuard（可选的 base_definition_id）—— Z-117
 *   - 两个给网关用的只读内部入口（Jdy2InternalFormsController）—— Z-018、Z-022
 *   - 调 workflow-service、company-service 时带上服务间口令 —— Z-044
 *   - 消息推送超时设上限 —— Z-187
 *   - 对账命令 jdy2:forms-reconcile —— Z-088
 *
 * 为什么用「启动后按路径给路由追加中间件」而不是改 routes/api.php：上游路由文件每天会被 git reset 回去，
 * 改它就要多一处锚点；按路径追加不动上游文件，上游新增同前缀的路由也会自动被管到。
 */
class Jdy2FormsGuardServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->pushMiddlewareToGroup('api', Jdy2InternalCallerGuard::class);
        $router->prependMiddlewareToGroup('api', Jdy2FieldBaseRetry::class);   // 在最外面：重来时授权、规则、留痕都要重做；只管 PATCH forms/instances

        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/internal/jdy2/forms/definition-scope', [Jdy2InternalFormsController::class, 'definitionScope']);
            // 跨表加减的设置（jdy2-counter）
            Route::controller(CounterController::class)->prefix('forms/counters')->group(function (): void {
                Route::get('/active', 'active');
                Route::get('/meta', 'meta');
                Route::get('/rules', 'index');
                Route::post('/rules', 'store');
                Route::get('/ledger', 'ledger');
                Route::get('/reviews', 'reviews');
                Route::post('/reconcile', 'reconcile');
                Route::whereNumber('id')->group(function (): void {
                    Route::put('/rules/{id}', 'update');
                    Route::delete('/rules/{id}', 'destroy');
                    Route::post('/rules/{id}/trial', 'trial');
                    Route::post('/rules/{id}/enable', 'enable');
                    Route::post('/rules/{id}/disable', 'disable');
                    Route::get('/balances/{id}', 'balance');
                    Route::post('/balances/{id}/correct', 'correct');
                });
            });
            Route::get('/internal/jdy2/forms/approval-payload', [Jdy2InternalFormsController::class, 'approvalPayload']);
        });

        // 上游路由在各 Provider boot 时注册，这里等全部启动完再按路径追加
        $this->app->booted(function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                $uri = trim($route->uri(), '/');
                if ($uri === 'api/v1/forms/instances' || str_starts_with($uri, 'api/v1/forms/instances/')) {
                    $route->middleware(Jdy2FormAccessColumnGuard::class);
                    if ($uri === 'api/v1/forms/instances' && in_array('POST', $route->methods(), true)) {
                        $route->middleware(Jdy2InstanceIdempotency::class);
                    }
                }
                if ($uri === 'api/v1/forms/designer/definitions' && in_array('POST', $route->methods(), true)) {
                    $route->middleware(Jdy2DefinitionBaseGuard::class);
                }
            }
        });

        $this->attachTokenToInternalCalls();
        $this->capFormPushTimeout();

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2ReconcileInstances::class, Jdy2CounterRecover::class, Jdy2CounterStatus::class]);
        }
    }

    /**
     * 本服务发往平台内部服务的请求统一带上服务间口令：
     *   - workflow-service：预检、启流、同步审批快照；
     *   - company-service：消息推送时查成员（CompanyMemberClient）。
     * 口令读配置（jdy2_audit.internal_token ← .env 的 INTERNAL_SERVICE_TOKEN），为空就不带。
     *   - 消息中心 crontab：提交单据后替提交人查任务、排作业、发提醒（XL，RG-3：它据此和「员工自己调接口」区分开）。
     * 按「主机 + 端口」认目标，只给这几个地址加；消息中心的地址不是内网的时候不带，任何外部地址都不带。
     * 写法和 users / company 那一侧的 Jdy2IdentityServiceProvider 一致。
     */
    private function attachTokenToInternalCalls(): void
    {
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            $token = (string) config('jdy2_audit.internal_token', '');
            if ($token === '' || $request->hasHeader('X-Internal-Service-Token')) {
                return $request;
            }
            foreach ([(string) config('services.workflow.url', ''), (string) config('services.company.url', '')] as $base) {
                if ($base !== '' && self::sameOrigin($request, $base)) {
                    return $request->withHeader('X-Internal-Service-Token', $token);
                }
            }
            $crontab = (string) config('services.crontab.url', '');
            $host = $request->getUri()->getHost();
            if ($crontab !== '' && self::sameOrigin($request, $crontab) && ($host === 'localhost' || (filter_var($host, FILTER_VALIDATE_IP) !== false
                && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false))) {
                return $request->withHeader('X-Internal-Service-Token', $token);
            }

            return $request;
        });
    }

    private static function sameOrigin(RequestInterface $request, string $baseUrl): bool
    {
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || empty($parts['host'])) {
            return false;
        }
        $uri = $request->getUri();
        $basePort = $parts['port'] ?? (($parts['scheme'] ?? 'http') === 'https' ? 443 : 80);
        $uriPort = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);

        return strcasecmp($uri->getHost(), (string) $parts['host']) === 0 && (int) $uriPort === (int) $basePort;
    }

    /**
     * 表单提交后的消息推送在响应返回之后、同一个 fpm 进程里同步发（QUEUE_CONNECTION=sync），
     * 消息中心慢的时候每次提交多占一个进程最长 CRONTAB_TIMEOUT 秒（线上是 20）。这里给它一个上限。
     */
    private function capFormPushTimeout(): void
    {
        $cap = (int) config('jdy2_audit.form_push_timeout_cap', 8);
        $current = (int) config('services.crontab.timeout', 20);
        if ($cap > 0 && $current > $cap) {
            config(['services.crontab.timeout' => $cap]);
        }
    }
}
