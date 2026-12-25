<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2CompanyHoldController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceBillingFeatures;
use App\Http\Middleware\EnforceMarketLicense;
use App\Http\Middleware\Jdy2CompanyHoldGate;
use App\Support\Jdy2\CompanyHold;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 到期冻结闸门的挂载（overlay 新增文件；契约 product/67 §8）。由 CustopsBridgeServiceProvider::register() 带起。
 * 开关 JDY2_GW_COMPANY_HOLD 不是 on 时：中间件不进 api 组，中间件顺序表也不动；只多一个内部口，给 billing 查闸门开没开。
 */
class Jdy2CompanyHoldServiceProvider extends ServiceProvider
{
    /** 排在这些之后（存在几个算几个） */
    private const RUN_AFTER = [
        AuthenticateWithUsersServiceToken::class,
        'App\\Http\\Middleware\\Jdy2AuthenticateWithUsersServiceToken',
    ];

    /** 排在这些之前（存在几个算几个） */
    private const RUN_BEFORE = [
        'App\\Http\\Middleware\\EnforceCompanySubscriptionWriteGuard',
        EnforceBillingFeatures::class,
        'App\\Http\\Middleware\\Jdy2DelegationGuard',
        'App\\Http\\Middleware\\Jdy2DelegationDesignLock',
        'App\\Http\\Middleware\\Jdy2ClosedSystemGate',
        EnforceMarketLicense::class,
    ];

    public function boot(): void
    {
        Route::middleware(['api'])->prefix('api/v1')->get('/internal/jdy2/company-hold', [Jdy2CompanyHoldController::class, 'show']);
        if (! CompanyHold::enabled()) {
            return;
        }
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** 可重复调用（先删再放） */
    public static function place(Router $router): void
    {
        $priority = array_values(array_filter($router->middlewarePriority, static fn ($m): bool => $m !== Jdy2CompanyHoldGate::class));
        $after = -1;
        foreach (self::RUN_AFTER as $cls) {
            $at = array_search($cls, $priority, true);
            $after = $at === false ? $after : max($after, (int) $at);
        }
        $before = count($priority);
        foreach (self::RUN_BEFORE as $cls) {
            $at = array_search($cls, $priority, true);
            $before = $at === false ? $before : min($before, (int) $at);
        }
        array_splice($priority, max($after + 1, $before), 0, [Jdy2CompanyHoldGate::class]);
        $router->middlewarePriority = $priority;

        $api = array_values(array_filter($router->getMiddlewareGroups()['api'] ?? [], static fn ($m): bool => $m !== Jdy2CompanyHoldGate::class));
        $api[] = Jdy2CompanyHoldGate::class;
        $router->middlewareGroup('api', $api);
    }
}
