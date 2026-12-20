<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SandboxUndoPrintTemplatesController;
use App\Http\Middleware\Jdy2SandboxUndoPrintToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（委托第二批 W1，G §5 ①）：沙箱发布回滚用的「按原 id 恢复已软删的打印模板」内部口（调用方只有 installer-service）。
 *   POST /api/v1/internal/jdy2/print-templates/{id}/restore   body: system_id；头 X-Company-Id + X-Installer-Undo-Token + X-Service-Name（XB2：installer 专用口令）
 * 上游删除本来就是软删（deleted_at，Mongo 正文保留），缺的是「按原 id 撤销删除」：以前回滚只能新建一份，id 变了。
 * providers.php 的注册行由 overlay/patches.d/57-sandbox-delete-endpoints.mjs 打上。
 */
class Jdy2SandboxUndoPrintServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2SandboxUndoPrintToken::class])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/print-templates/{id}/restore', [Jdy2SandboxUndoPrintTemplatesController::class, 'restore'])->whereNumber('id');
        });
    }
}
