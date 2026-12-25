<?php

namespace App\Providers;

use App\Http\Controllers\DocgenInternalController;
use App\Http\Controllers\DocgenWritebackController;
use App\Http\Controllers\Jdy2LookupCandidatesController;
use App\Http\Controllers\Jdy2RecordEventsController;
use App\Http\Middleware\RequireDocgenToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 给 forms-service 的 overlay 新增文件：单据生成（docgen-service）用的内部入口。
 *
 *  - POST /api/v1/internal/docgen/instances  → DocgenInternalController@store（按给定的企业、创建人建一条记录，带防重复键）
 *  - PATCH /api/v1/internal/docgen/instances/fields → DocgenWritebackController@fields（回写一条记录主表的只读字段）
 *  - PATCH /api/v1/internal/docgen/instances/rows → DocgenWritebackController@rows（跟随来源：按来源标识列找到子表的行，只改某几列）
 *  - GET /api/v1/internal/docgen/record-events → Jdy2RecordEventsController@index（自动化：哪些普通表单刚提交，只有编号）
 *  - POST /api/v1/internal/docgen/lookup-candidates → Jdy2LookupCandidatesController（按规则表匹配：规则表很大时，按条件找可能对得上的记录）
 *
 * 为什么要有：公开的 POST /forms/instances 会把只读字段的值剔掉（FormReadonlyValueGuard::stripForCreate），
 * 也没有防重复——同一个请求发两次就是两条记录。程序生成单据时这两样都不能接受。
 *
 * 只认内部口令（X-Docgen-Internal-Token，.env 的 DOCGEN_INTERNAL_TOKEN，apply-overlay.sh 写入）；口令为空时入口关闭。口令在 config/docgen.php（config:cache 之后照样生效）。
 * 只在 providers.php 加一行锚点（patch-upstream.mjs）。路由动作必须指向独立控制器，不能用 Provider 自己的方法。
 */
class DocgenFormsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', RequireDocgenToken::class])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/docgen/instances', [DocgenInternalController::class, 'store']);
            Route::patch('/internal/docgen/instances/fields', [DocgenWritebackController::class, 'fields']);
            Route::patch('/internal/docgen/instances/rows', [DocgenWritebackController::class, 'rows']);
            Route::get('/internal/docgen/record-events', [Jdy2RecordEventsController::class, 'index']);
            Route::post('/internal/docgen/lookup-candidates', Jdy2LookupCandidatesController::class);
        });
    }
}
