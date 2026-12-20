<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2DelegationController;
use App\Http\Middleware\Jdy2DelegationHooks;
use App\Http\Middleware\Jdy2DelegationInternalToken;
use App\Support\Jdy2\Delegation\DelegateTokenPolicy;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：users-service 的委托身份。
 * providers.php 里的注册行由 overlay/patches.d/55-partner-delegation.mjs 打上，**紧跟在 Jdy2IdentityServiceProvider 之后**——
 * 必须比它晚 boot：那边设了 Sanctum::authenticateAccessTokensUsing(TokenPolicy::check)，这里换成
 * DelegateTokenPolicy::check（普通 token 仍原样交给 TokenPolicy::check，委托 token 走自己的分支）。
 */
class Jdy2DelegationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Sanctum::authenticateAccessTokensUsing([DelegateTokenPolicy::class, 'check']);

        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(Jdy2DelegationHooks::class);
        }

        Route::middleware(['api', Jdy2DelegationInternalToken::class])->prefix('api/v1')->group(function (): void {
            Route::put('/internal/jdy2/delegate/grants', [Jdy2DelegationController::class, 'upsertGrants']);
            Route::delete('/internal/jdy2/delegate/grants/{delegationId}', [Jdy2DelegationController::class, 'deleteGrants'])->whereNumber('delegationId');
            Route::post('/internal/jdy2/delegate/issue-token', [Jdy2DelegationController::class, 'issueToken']);
            Route::put('/internal/jdy2/sandbox-companies/{companyId}', [Jdy2DelegationController::class, 'markSandbox'])->whereNumber('companyId');
            Route::delete('/internal/jdy2/sandbox-companies/{companyId}', [Jdy2DelegationController::class, 'unmarkSandbox'])->whereNumber('companyId');
        });

        Route::middleware(['api', 'auth:sanctum'])->prefix('api/v1')->group(function (): void {
            Route::post('/auth/delegate/exchange', [Jdy2DelegationController::class, 'exchange']);
            Route::post('/auth/delegate/exit', [Jdy2DelegationController::class, 'exit']);
        });
    }
}
