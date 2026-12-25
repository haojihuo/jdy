<?php

use App\Release\ReleaseController as C;
use Illuminate\Support\Facades\Route;

/* 到期与数据释放（契约 product/67 §7）。由 ReleaseServiceProvider 挂在 /api 下；单家企业的动作走 ops-requests/release-*。 */
Route::prefix('v1/platform/customer-center/data-release')->middleware('custops.admin')->group(function (): void {
    $id = '[1-9][0-9]{0,17}';
    Route::get('/{what}', [C::class, 'read'])->whereIn('what', ['cases', 'batches', 'notices', 'runtime']);
    Route::get('/cases/{id}', [C::class, 'case'])->where('id', $id);
    Route::post('/cases/{id}/phone-notice', [C::class, 'phone'])->where('id', $id);
    Route::get('/rules', [C::class, 'rules']);
    Route::post('/rules/preview', [C::class, 'preview']);
    Route::post('/pause', [C::class, 'pause']);
    Route::get('/changes', [C::class, 'changes']);
    Route::post('/changes', [C::class, 'submit']);
    Route::post('/changes/{id}/approve', [C::class, 'approve'])->where('id', $id);
    Route::post('/changes/{id}/reject', [C::class, 'reject'])->where('id', $id);
    Route::post('/changes/{id}/withdraw', [C::class, 'withdraw'])->where('id', $id);
});
