<?php

namespace App\Providers;

use App\Http\Controllers\DocgenColumnLocksController;
use App\Http\Middleware\DocgenCreateLock;
use App\Http\Middleware\RequireDocgenToken;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 给 company-service 的 overlay 新增文件：单据生成（docgen-service）的「目标栏目只能由程序生成」。
 *
 * 上游的事实（docs/单据生成能力设计方案.md §3 第 9 条）：发布权限四档下「能新建」恒为真，没有「不许手工新建」的设置；
 * 但 PC 列表的「新增」、仅添加页、小程序表单页、网关给 forms-service 的权限头（X-Form-Can-Create）读的都是
 * GET /api/v1/system-apps/{系统}/columns/{栏目}/publish/effective-access 这一个接口的 can_create。
 * 所以只在这个接口的出口改一处，四处一起生效：
 *
 *  - DocgenCreateLock（全局中间件，只认上面那一条路径的 GET）：栏目在 docgen_column_locks 里时把 can_create 改成 false。
 *  - PUT /api/v1/internal/docgen/column-locks：docgen-service 把「哪些栏目锁着」同步过来（整家企业一次换掉）。
 *  - GET /api/v1/internal/docgen/column-locks?company_id=：查看，排查用。
 *
 * 内部接口只认内部口令（X-Docgen-Internal-Token，.env 的 DOCGEN_INTERNAL_TOKEN，apply-overlay.sh 写入）；口令为空时关闭。
 * 只在 providers.php 加一行锚点（patch-upstream.mjs），不改上游任何类。
 */
class DocgenCompanyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 口令从 config/jdy2.php 取（那里读 .env 的 DOCGEN_INTERNAL_TOKEN）。Provider 里不能直接 env()：
        // 一旦执行过 config:cache，运行时 env() 取不到值，口令变成空串，RequireDocgenToken 会把入口全部关掉。
        // RequireDocgenToken 读的键名 docgen.internal_token 不变，缺省行为（没配 = 拒绝）也不变。
        $this->app['config']->set('docgen.internal_token', trim((string) $this->app['config']->get('jdy2.docgen_internal_token', '')));
    }

    public function boot(): void
    {
        // 上游的 effective-access 路由不动：中间件挂成全局的，自己只认那一条路径
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(DocgenCreateLock::class);
        }

        Route::middleware(['api', RequireDocgenToken::class])->prefix('api/v1')->group(function (): void {
            Route::put('/internal/docgen/column-locks', [DocgenColumnLocksController::class, 'replace']);
            Route::get('/internal/docgen/column-locks', [DocgenColumnLocksController::class, 'index']);
        });
    }
}
