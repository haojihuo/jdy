<?php

namespace App\Providers;

use App\Console\Commands\Jdy2DelegationAuditFlush;
use App\Http\Controllers\Api\V1\Jdy2DelegationAuthController;
use App\Http\Controllers\Api\V1\Jdy2DelegationNotifyController;
use App\Http\Middleware\Jdy2AuthenticateWithUsersServiceToken;
use App\Http\Middleware\Jdy2DelegationDesignLock;
use App\Http\Middleware\Jdy2DelegationGuard;
use App\Http\Middleware\Jdy2DelegationMenu;
use App\Http\Middleware\Jdy2MustChangePasswordGuard;
use App\Http\Middleware\Jdy2PlatformRouteGuard;
use App\Http\Middleware\Jdy2PublicAuthFlowGuard;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：网关侧委托身份。由 patches.d/55-partner-delegation.mjs 在 bootstrap/providers.php
 * 注册，排在 Jdy2GatewayGuardServiceProvider 之后（它 boot 时已经把鉴权子类和 A 包守卫写进了 middlewarePriority）。
 *
 * 挂了什么：
 *  1. api 组：Jdy2DelegationGuard（委托闸门）、Jdy2DelegationDesignLock（设计锁 423），在 middlewarePriority 里
 *     紧跟鉴权与 A 包三个守卫之后（守卫要读鉴权写进来的 jdy2_me；设计锁要知道这是不是委托请求）；
 *  2. 路由：POST /api/v1/auth/delegate/exchange、/exit（转发 users-service）；
 *  3. 出站：所有发往下游的请求先删掉 X-Delegate-* 四个头，当前是委托请求时再按 jdy2_delegate 写上（ai-service 据此
 *     把 X-Delegate-Id、付款方传给 billing）；发往 forms-service 实例接口的请求，按委托授权改写 X-Form-* ——
 *     委托不靠客户自己的发布配置（P5 §1.2 结论），数据范围直接由委托单决定；
 *  4. 命令 jdy2:delegation-audit-flush，并登记进 schedule 每分钟一次；
 *  5. api 组最外层：Jdy2DelegationMenu（委托会话下裁剪 users/menu，排在 InjectPartnerMenus 等注入之后执行）；
 *  6. 第二批 W2：内部口 POST /api/v1/internal/jdy2/delegation/notify（partner-service 的 GatewayNotifier 推送委托状态，
 *     网关落盘「企业有生效委托」并作废上下文 / 锁清单缓存，见 Jdy2DelegationNotifyController）。只认内部口令，不要登录态。
 */
class Jdy2DelegationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_delegation'))) {
            $this->app['config']->set('jdy2_delegation', []);
        }
    }

    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        $priority = $router->middlewarePriority;
        $after = -1;
        foreach ([Jdy2AuthenticateWithUsersServiceToken::class, Jdy2PublicAuthFlowGuard::class, Jdy2PlatformRouteGuard::class, Jdy2MustChangePasswordGuard::class] as $cls) {
            $at = array_search($cls, $priority, true);
            if ($at !== false) {
                $after = max($after, (int) $at);
            }
        }
        foreach ([Jdy2DelegationGuard::class, Jdy2DelegationDesignLock::class] as $cls) {
            if (in_array($cls, $priority, true)) {
                $after = (int) array_search($cls, $priority, true);
                continue;
            }
            if ($after < 0) {
                $priority[] = $cls;
                $after = count($priority) - 1;
            } else {
                array_splice($priority, ++$after, 0, [$cls]);
            }
        }
        $router->middlewarePriority = $priority;

        Route::pushMiddlewareToGroup('api', Jdy2DelegationGuard::class);
        Route::pushMiddlewareToGroup('api', Jdy2DelegationDesignLock::class);
        // 委托会话的菜单裁剪要在所有 Inject*Menu 注入之后：等全部 Provider boot 完再 prepend，保证它是 api 组最外层
        $this->app->booted(static function (): void {
            Route::prependMiddlewareToGroup('api', Jdy2DelegationMenu::class);
        });

        Route::middleware(['api', 'users.service.token.auth:optional_company'])->prefix('api/v1')->group(function (): void {
            Route::post('/auth/delegate/exchange', [Jdy2DelegationAuthController::class, 'exchange']);
            Route::post('/auth/delegate/exit', [Jdy2DelegationAuthController::class, 'exit']);
        });
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/delegation/notify', [Jdy2DelegationNotifyController::class, 'notify']);
        });

        $this->registerOutbound();

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2DelegationAuditFlush::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                $schedule->command('jdy2:delegation-audit-flush')->everyMinute()->withoutOverlapping(10);
            });
        }
    }

    private function registerOutbound(): void
    {
        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            try {
                $bypass = $request->hasHeader(Jdy2DelegationGuard::BYPASS_HEADER);
                $request = $request->withoutHeader(Jdy2DelegationGuard::BYPASS_HEADER);
                foreach (Jdy2DelegationGuard::INBOUND_HEADERS as $h) {
                    $request = $request->withoutHeader($h);
                }
                if (! app()->bound('request')) {
                    return $request;
                }
                $current = app('request');
                $d = $current->attributes->get(Jdy2DelegationGuard::ATTR);
                if (! is_array($d)) {
                    return $request;
                }
                $uri = (string) $request->getUri();
                if (! self::isInternal($uri)) {
                    return $request;
                }
                $request = $request
                    ->withHeader('X-Delegate-Id', (string) (int) ($d['delegation_id'] ?? 0))
                    ->withHeader('X-Real-User-Id', (string) (int) ($d['real_user_id'] ?? 0))
                    ->withHeader('X-Delegate-Mode', (string) ($d['mode'] ?? ''));
                if ((int) ($d['payer_company_id'] ?? 0) > 0) {
                    $request = $request->withHeader('X-Delegate-Payer-Company-Id', (string) (int) $d['payer_company_id']);
                }

                $ops = $current->attributes->get(Jdy2DelegationGuard::ATTR_FORM_OPS);
                $forms = rtrim((string) config('atomic.forms_url'), '/');
                if (! $bypass && is_array($ops) && $forms !== '' && str_starts_with($uri, $forms.'/api/v1/forms/instances')) {
                    $can = static fn (string $op): string => in_array($op, $ops, true) ? '1' : '0';
                    $headers = [
                        'X-Form-Access-Enforce' => '1',
                        'X-Form-Data-Scope' => 'manage_all',
                        'X-Form-Created-By-In' => '*',
                        'X-Form-Can-Create' => $can('create'),
                        'X-Form-Can-Read' => $can('view'),
                        'X-Form-Can-Mutate' => (in_array('update', $ops, true) || in_array('delete', $ops, true)) ? '1' : '0',
                        // 委托人永远不按超管算（流程表单已提交数据只有超管能删）
                        'X-Form-Is-Super-Admin' => '0',
                    ];
                    foreach ($headers as $k => $v) {
                        $request = $request->withHeader($k, $v);
                    }
                }
            } catch (Throwable) {
                // 加头失败不影响请求；委托范围的主闸门在 Jdy2DelegationGuard，这里只是下游的第二道
            }

            return $request;
        });
    }

    /** 只给我们自己的下游服务加委托头（atomic.*_url 和 partner），外部地址（微信等）不带 */
    private static function isInternal(string $uri): bool
    {
        $bases = [];
        foreach ((array) config('atomic', []) as $k => $v) {
            if (is_string($k) && str_ends_with($k, '_url') && is_string($v) && $v !== '') {
                $bases[] = rtrim($v, '/');
            }
        }
        $bases[] = rtrim((string) config('jdy2_delegation.partner_url', ''), '/');
        foreach ($bases as $b) {
            if ($b !== '' && ($uri === $b || str_starts_with($uri, $b.'/') || str_starts_with($uri, $b.'?'))) {
                return true;
            }
        }

        return false;
    }
}
