<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SandboxUndoPublishController;
use App\Http\Middleware\Jdy2SandboxUndoToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（委托第二批 W1，G §5 ①）：沙箱发布回滚用的「删掉发布时新写的表单发布配置」内部口（调用方只有 installer-service）。
 *   DELETE /api/v1/internal/jdy2/form-publish/{systemAppId}/{columnId}   头 X-Company-Id + X-Installer-Undo-Token + X-Service-Name
 * 上游只有 PUT（写 / 覆盖）没有删除：已有栏目发布前没有发布配置、发布时为它新写了一份时，回滚以前撤不掉。
 * 口令闸（XB2）：Jdy2SandboxUndoToken，只认 installer 专用口令 INSTALLER_UNDO_TOKEN（不再认公共口令）。providers.php 的注册行由 overlay/patches.d/57-sandbox-delete-endpoints.mjs 打上。
 */
class Jdy2SandboxUndoCompanyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2SandboxUndoToken::class])->prefix('api/v1')->group(function (): void {
            Route::delete('/internal/jdy2/form-publish/{systemAppId}/{columnId}', [Jdy2SandboxUndoPublishController::class, 'destroy'])
                ->whereNumber('systemAppId')->whereNumber('columnId');
        });
    }
}
