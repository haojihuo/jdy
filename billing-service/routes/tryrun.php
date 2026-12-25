<?php

use App\Http\Controllers\TryRunSandboxController;
use App\Http\Middleware\RequireTryRunToken;
use Illuminate\Support\Facades\Route;

// AI 换角色试用：试用间登记成沙箱版、拆除后收回（product/88 §10.1）。公共内部口令之外，另要试用专用口令 X-TryRun-Token，两把都要对
Route::prefix('v1/internal/billing/tryrun-sandboxes')->middleware(['billing.internal', RequireTryRunToken::class, 'throttle:billing-internal'])->group(function (): void {
    Route::put('/{id}', [TryRunSandboxController::class, 'put'])->whereNumber('id');
    Route::delete('/{id}', [TryRunSandboxController::class, 'delete'])->whereNumber('id');
});
