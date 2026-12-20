<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2DelegationMembersController;
use App\Http\Middleware\Jdy2DelegationInternalToken;
use App\Http\Middleware\Jdy2DelegationScopeGuard;
use App\Http\Middleware\Jdy2DelegationShadowMemberGuard;
use App\Models\Tenant\IamUser;
use App\Support\Jdy2\Delegation\ShadowSeatScope;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：company-service 的委托影子成员与委托范围。
 * providers.php 里的注册行由 overlay/patches.d/55-partner-delegation.mjs 打上。
 */
class Jdy2DelegationCompanyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 影子成员不占成员名额（见 ShadowSeatScope 的说明：只作用于「加锁 + 按级别」的名额计数查询）
        IamUser::addGlobalScope('jdy2_delegate_shadow_seat', new ShadowSeatScope);

        // 等所有 Provider 都 boot 完再挂：这样它排在单据生成的 DocgenCreateLock 等全局中间件里面，
        // 由本中间件回答的 effective-access 仍会被外层的 DocgenCreateLock 改 can_create。
        $this->app->booted(function (): void {
            $kernel = $this->app->make(Kernel::class);
            if (method_exists($kernel, 'pushMiddleware')) {
                $kernel->pushMiddleware(Jdy2DelegationScopeGuard::class);
                // W3：客户管理员不能在组织界面改动委托影子成员（只能到委托单上结束委托）
                $kernel->pushMiddleware(Jdy2DelegationShadowMemberGuard::class);
            }
        });

        Route::middleware(['api', Jdy2DelegationInternalToken::class])->prefix('api/v1')->group(function (): void {
            Route::put('/internal/jdy2/delegate-members', [Jdy2DelegationMembersController::class, 'replace']);
            Route::delete('/internal/jdy2/delegate-members', [Jdy2DelegationMembersController::class, 'remove']);
            Route::get('/internal/jdy2/delegate/accessible-systems', [Jdy2DelegationMembersController::class, 'accessibleSystems']);
            Route::get('/internal/jdy2/delegate/visible-tree', [Jdy2DelegationMembersController::class, 'visibleTree']);
        });
    }
}
