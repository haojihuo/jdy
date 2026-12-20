<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SandboxUndoDefinitionsController;
use App\Http\Middleware\Jdy2SandboxUndoToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（委托第二批 W1，G §5 ①）：沙箱发布回滚用的「删除一版表单定义」内部口（调用方只有 installer-service）。
 *   DELETE /api/v1/internal/jdy2/form-definitions/{id}   body/query: system_id, column_id；头 X-Company-Id + X-Installer-Undo-Token + X-Service-Name（XB2：installer 专用口令）
 * providers.php 的注册行由 overlay/patches.d/57-sandbox-delete-endpoints.mjs 打上。
 */
class Jdy2SandboxUndoFormsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2SandboxUndoToken::class])->prefix('api/v1')->group(function (): void {
            Route::delete('/internal/jdy2/form-definitions/{id}', [Jdy2SandboxUndoDefinitionsController::class, 'destroy'])->whereNumber('id');
        });
    }
}
