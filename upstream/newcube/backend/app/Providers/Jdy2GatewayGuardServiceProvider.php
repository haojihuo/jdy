<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2AuthCacheController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\Jdy2AuthenticateWithUsersServiceToken;
use App\Http\Middleware\Jdy2GatewayResponseFilter;
use App\Http\Middleware\Jdy2MustChangePasswordGuard;
use App\Http\Middleware\Jdy2OaSessionGuard;
use App\Http\Middleware\Jdy2PlatformRouteGuard;
use App\Http\Middleware\Jdy2PublicAuthFlowGuard;
use App\Http\Middleware\Jdy2RequestHygiene;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * 网关守卫（overlay 新增文件，审计修复 2026-12 A 包）。由 patches.d/10-gateway.mjs 在 bootstrap/providers.php 注册。
 * 配置见 config/jdy2_guard.php（全部来自 .env，每一项都能单独关）。
 *
 * 这里做五件事：
 *  1. 把别名 users.service.token.auth 指到 Jdy2AuthenticateWithUsersServiceToken（共享缓存、401 归一，见该类注释）；
 *  2. 往 api 组挂三个守卫，并写进 Router::$middlewarePriority，保证它们排在鉴权之后：
 *       Jdy2PublicAuthFlowGuard      公开认证入口：短信流程开关、去 plan_id、限流
 *       Jdy2PlatformRouteGuard       平台 / 归属守卫 + 控制面的企业暂停检查
 *       Jdy2MustChangePasswordGuard  代开账号没改密之前只能访问 auth/*
 *  3. 往 api 组挂一个响应过滤（套餐读接口、菜单占位页），它在响应阶段才用身份，不需要排序；
 *  4. 网关发往下游的 HTTP 请求统一带内部口令（Http::globalRequestMiddleware，按目标地址前缀匹配）：
 *       users / company / rules / forms / workflow / oss / datafactory / print → X-Internal-Service-Token
 *       crontab（只限内网地址）                                                → X-Internal-Service-Token
 *       ai / weboffice / survey                                               → X-Gateway-Internal-Token
 *     对应口令没配置就不带（先带后验：验的一方各有强制开关）。客户端自己带进来的同名头在这里被覆盖，带不到下游。
 *     同时把表单提交的 Idempotency-Key 透传给 forms-service（Z-114）。
 *  5. 注册内部接口 POST /api/v1/internal/jdy2/auth-cache/revoke，以及面向用户的 POST /api/v1/auth/logout-all
 *     （转发 users-service，成功后作废该用户的鉴权缓存；都在 Jdy2AuthCacheController）。
 *
 * 关于顺序（和 PlanCenterBridgeServiceProvider 同一个做法，原因也一样）：
 *   只改 Router 的数组，不走 Kernel::appendToMiddlewarePriority —— 后者会把 Kernel 的中间件组整个同步回 Router，
 *   把各 overlay Provider 用 Route::pushMiddlewareToGroup 加进去的中间件全部冲掉。
 *   子类必须紧跟在父类后面插进 priority：别的 Provider（套餐、表单、数据面守卫）都是「父类在就往末尾追加自己的守卫」，
 *   子类要是排在它们后面，它们的守卫反而会跑到鉴权前面去。
 *   每个守卫自己还有一道断言（GatewayIdentity::orderBroken）：路由要鉴权而身份还没写进来 → 记 critical 日志。
 */
class Jdy2GatewayGuardServiceProvider extends ServiceProvider
{
    /** 需要排在鉴权之后的守卫，按执行顺序 */
    private const GUARDS = [
        Jdy2PublicAuthFlowGuard::class,
        Jdy2PlatformRouteGuard::class,
        Jdy2MustChangePasswordGuard::class,
        Jdy2OaSessionGuard::class, // XG：公众号自动登录的会话不能再出绑定二维码（OA_LOGIN_CONFIRM 打开后才有）
    ];

    public function register(): void
    {
        // config/jdy2_guard.php 由框架自动加载；万一 overlay 只叠了一半（文件没到位），给一个空数组，
        // 各处读配置都带默认值，不会因为缺文件直接 500。
        if (! is_array($this->app['config']->get('jdy2_guard'))) {
            $this->app['config']->set('jdy2_guard', []);
        }
    }

    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        // 0) 可信反代以配置为准（config:cache 之后 bootstrap/app.php 里的 env() 只能拿到缺省值，见 config/jdy2_guard.php）
        $proxies = (array) config('jdy2_guard.trusted_proxies', []);
        if ($proxies !== []) {
            \Illuminate\Http\Middleware\TrustProxies::at($proxies);
        }

        // 1) 鉴权别名指向 overlay 子类
        $router->aliasMiddleware('users.service.token.auth', Jdy2AuthenticateWithUsersServiceToken::class);

        // 2) 排序：父类 → 子类 → 本包守卫
        $priority = $router->middlewarePriority;
        if (! in_array(AuthenticateWithUsersServiceToken::class, $priority, true)) {
            $priority[] = AuthenticateWithUsersServiceToken::class;
        }
        if (! in_array(Jdy2AuthenticateWithUsersServiceToken::class, $priority, true)) {
            $at = (int) array_search(AuthenticateWithUsersServiceToken::class, $priority, true);
            array_splice($priority, $at + 1, 0, [Jdy2AuthenticateWithUsersServiceToken::class]);
        }
        $after = (int) array_search(Jdy2AuthenticateWithUsersServiceToken::class, $priority, true);
        foreach (self::GUARDS as $guard) {
            if (! in_array($guard, $priority, true)) {
                // 紧跟在鉴权后面、别的 overlay 守卫前面：先过平台 / 改密这几道，再谈套餐只读之类
                array_splice($priority, ++$after, 0, [$guard]);
            } else {
                $after = (int) array_search($guard, $priority, true);
            }
        }
        $router->middlewarePriority = $priority;

        // 请求卫生（拒绝方法覆盖、路径里的 ? # 控制字符）放在 api 组最前面：不依赖登录态，
        // 要赶在所有按「方法 + 路径」判断的守卫（包括别的包的）之前把这类请求挡掉。
        Route::prependMiddlewareToGroup('api', Jdy2RequestHygiene::class);

        foreach (self::GUARDS as $guard) {
            Route::pushMiddlewareToGroup('api', $guard);
        }

        // 3) 响应过滤
        Route::pushMiddlewareToGroup('api', Jdy2GatewayResponseFilter::class);

        // 4) 出站请求统一带内部口令
        $this->registerOutboundHeaders();

        // 5) 内部接口
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/auth-cache/revoke', [Jdy2AuthCacheController::class, 'revoke']);
        });

        // 退出所有设备：转发 users-service 的 POST /auth/logout-all（B 包新增），上游 routes/api.php 里没有这条。
        // 中间件与上游那组 /auth/logout、/auth/change-password 相同（允许还没选企业的会话）。
        Route::middleware(['api', 'users.service.token.auth:optional_company'])->prefix('api/v1')->group(function (): void {
            Route::post('/auth/logout-all', [Jdy2AuthCacheController::class, 'logoutAll']);
        });
    }

    private static function isInternalHost(string $host): bool
    {
        return $host === 'localhost' || (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
    }

    private function registerOutboundHeaders(): void
    {
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            // X3 / 契约 23 E4：customer-stats 的独立统计口令只在 custops 与各源服务之间用，网关不持有、也绝不往外带——
            // 不管目标是谁、客户端（或任何转发代码）塞进来什么，出站一律去掉（放在 try 外，加别的头出错也照样去掉）。
            $request = $request->withoutHeader('X-Customer-Stats-Token');
            try {
                $uri = (string) $request->getUri();

                $serviceToken = (string) config('jdy2_guard.internal_service_token', '');
                $gatewayToken = (string) config('jdy2_guard.gateway_internal_token', '');

                // 目标归哪一类：按「最长的地址前缀」算，免得两个服务地址互为前缀时（同主机不同路径）认错
                $kind = self::classify($uri, [
                    'identity' => [config('atomic.users_url'), config('atomic.company_url'), config('atomic.rules_url')],
                    'forms' => [config('atomic.forms_url')],
                    'data' => [
                        config('atomic.workflow_url'), config('atomic.oss_url'),
                        config('atomic.data_factory_url'), config('atomic.print_url'),
                    ],
                    'crontab' => [config('atomic.crontab_url')],
                    'self_built' => [config('atomic.ai_url'), config('atomic.weboffice_url'), config('atomic.survey_url')],
                ]);

                if ($kind === 'identity' || $kind === 'forms' || $kind === 'data') {
                    // 不管客户端有没有带，一律以网关配置为准（没配置就把这个头去掉，不让外面的值混进去）
                    $request = $request->withoutHeader('X-Internal-Service-Token');
                    if ($serviceToken !== '') {
                        $request = $request->withHeader('X-Internal-Service-Token', $serviceToken);
                    }
                    // 身份服务对没有 Accept 的请求会把 401 / 422 渲染成跳转，最后变成 500 或「假成功」（Z-128）
                    if ($kind === 'identity' && ! $request->hasHeader('Accept')) {
                        $request = $request->withHeader('Accept', 'application/json');
                    }
                    if ($kind === 'forms' && in_array(strtoupper($request->getMethod()), ['POST', 'PUT', 'PATCH'], true)) {
                        $key = self::inboundIdempotencyKey();
                        if ($key !== null && ! $request->hasHeader('Idempotency-Key')) {
                            $request = $request->withHeader('Idempotency-Key', $key);
                        }
                    }
                } elseif ($kind === 'crontab') {
                    // XL（RG-3）：消息中心靠它认「平台服务替人发起」的调用。地址没配时缺省是外网的，口令只给内网地址
                    $request = $request->withoutHeader('X-Internal-Service-Token');
                    if ($serviceToken !== '' && self::isInternalHost($request->getUri()->getHost())) {
                        $request = $request->withHeader('X-Internal-Service-Token', $serviceToken);
                    }
                } elseif ($kind === 'self_built') {
                    $request = $request->withoutHeader('X-Gateway-Internal-Token');
                    if ($gatewayToken !== '') {
                        $request = $request->withHeader('X-Gateway-Internal-Token', $gatewayToken);
                    }
                }
            } catch (Throwable) {
                // 加头失败不能影响请求本身
            }

            return $request;
        });
    }

    /**
     * @param  array<string, array<int, mixed>>  $groups  类别 => 地址前缀列表
     * @return string|null 命中的类别；都不是返回 null（外部地址，比如微信接口，什么头都不加）
     */
    private static function classify(string $uri, array $groups): ?string
    {
        $best = null;
        $bestLen = 0;
        foreach ($groups as $kind => $bases) {
            foreach ($bases as $base) {
                $base = is_string($base) ? rtrim($base, '/') : '';
                if ($base === '' || strlen($base) <= $bestLen) {
                    continue;
                }
                if ($uri === $base || str_starts_with($uri, $base.'/') || str_starts_with($uri, $base.'?')) {
                    $best = $kind;
                    $bestLen = strlen($base);
                }
            }
        }

        return $best;
    }

    /** 当前入站请求带的幂等键（只接受短的、字符集受限的值，避免把任意内容塞进下游的请求头） */
    private static function inboundIdempotencyKey(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }
        $key = app('request')->header('Idempotency-Key');
        if (! is_string($key) || preg_match('/^[A-Za-z0-9_\-:.]{8,128}$/', $key) !== 1) {
            return null;
        }

        return $key;
    }
}
