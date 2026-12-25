<?php

/* MA · License 路由：我的应用、安装与运维、续费 / 升档 / 试用；平台授权（补发 / 撤销双人）、installer 任务监控；内部快照 / 工具授权 / installer 事件 / 安装令牌 / 套餐赠送 */

use App\Modules\License\Http\Controllers\AdminController as A;
use App\Modules\License\Http\Controllers\InternalController as I;
use App\Modules\License\Http\Controllers\LicenseController as L;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::get('my/licenses', [L::class, 'myLicenses']);
    Route::get('my/installations', [L::class, 'myInstallations']);
    Route::get('licenses/{id}', [L::class, 'show'])->whereNumber('id');
    Route::post('licenses/{id}/install', [L::class, 'install'])->whereNumber('id');
    Route::put('licenses/{id}/seats', [L::class, 'seats'])->whereNumber('id');
    Route::post('licenses/{id}/renew', [L::class, 'renew'])->whereNumber('id');
    Route::get('licenses/{id}/auto-renew', [L::class, 'autoRenewShow'])->whereNumber('id');
    Route::post('licenses/{id}/auto-renew', [L::class, 'autoRenewSet'])->whereNumber('id'); // 关闭不受开关影响，开启在服务里判
    Route::post('licenses/{id}/change', [L::class, 'change'])->whereNumber('id')->middleware('feature:subscription');
    Route::post('licenses/{id}/update-service', [L::class, 'updateService'])->whereNumber('id');
    Route::post('products/{code}/trial', [L::class, 'trial'])->where('code', '[A-Za-z0-9._-]+')->middleware('feature:subscription');
    Route::post('installations/{iid}/confirm', [L::class, 'confirm'])->where('iid', '[A-Za-z0-9_-]+');
    Route::match(['post', 'put'], 'installations/{iid}/{op}', [L::class, 'operate'])->where('iid', '[A-Za-z0-9_-]+')
        ->whereIn('op', ['upgrade-preview', 'upgrade', 'rollback', 'repair', 'uninstall', 'bindings']);
    Route::get('tasks/{taskId}', [L::class, 'task'])->where('taskId', '[A-Za-z0-9_-]+');
    Route::get('tasks/{taskId}/export', [L::class, 'exportDownload'])->where('taskId', '[A-Za-z0-9_-]+');
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('licenses', [A::class, 'index']);
    Route::get('licenses/{id}', [A::class, 'show'])->whereNumber('id');
    Route::post('licenses/grant', [A::class, 'grant']);
    Route::post('licenses/{id}/revoke', [A::class, 'revoke'])->whereNumber('id');
    Route::get('installer/tasks', [A::class, 'installerTasks']);
    Route::get('installer/residuals', [A::class, 'residuals']);
    Route::post('installer/residuals/{id}/{act}', [A::class, 'residualAct'])->whereNumber('id')->whereIn('act', ['retry', 'dismiss']);
    Route::get('installer/installations', [A::class, 'installerInstallations']);
    Route::post('installer/tasks/{taskId}/retry', [A::class, 'retryTask'])->where('taskId', '[A-Za-z0-9_-]+');
});

Route::prefix('v1/internal/market')->middleware('market.internal')->group(function () {
    Route::get('runtime-snapshot', [I::class, 'runtimeSnapshot']);
    Route::get('tool-license', [I::class, 'toolLicense']);
});

// ME（MD 复核 S4，P2）：安装事件（安装成功 / 交付 / 签名完成…）和安装令牌核验只有 installer 能调——只认 installer 专用口令
// INSTALLER_MARKET_TOKEN（market ↔ installer 同一把）；公共 MARKET_INTERNAL_TOKEN 在网关 / ai / partner / billing 都有，不能用来伪造事件
Route::prefix('v1/internal/market')->middleware(['internal.token:installer', 'throttle:market-internal'])->group(function () {
    Route::post('installer-events', [I::class, 'installerEvents']);
    Route::match(['get', 'post'], 'install-token/verify', [I::class, 'verifyInstallToken']);
    Route::get('install-check', [I::class, 'installCheck']); // 契约 61 §6.2：installer 真正开始装之前再问一次
});

// MD 安全复核（P1）：套餐赠品会给任意企业开 GIFT 授权，只有 billing 能调——只认 billing 专用口令 MARKET_BILLING_CALLBACK_TOKEN
// （同支付回调，照 partner X1）；公共的 MARKET_INTERNAL_TOKEN 在网关 / ai / installer 都有，不能用来发授权
Route::prefix('v1/internal/market')->middleware(['internal.token:billing-callback', 'throttle:market-internal'])->group(function () {
    Route::post('edition-gifts', [I::class, 'editionGifts']);
    Route::get('edition-gifts/deductions', [I::class, 'giftDeductions']);
    Route::post('edition-gifts/revoke', [I::class, 'revokeGifts']);
});
