<?php

namespace App\Providers;

use App\Http\Controllers\DocgenFinishedInstancesController;
use App\Http\Controllers\DocgenInstanceSnapshotController;
use App\Http\Middleware\RequireDocgenToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 给 workflow-service 的 overlay 新增文件：单据生成（docgen-service）的「流程办结后自动生成下一张单」。
 *
 * 审批引擎一行不改。上游的事实（docs/单据生成自动触发业务方案.md §6）：流程结束只有一个出口
 * ApprovalRuntimeEngine::finishInstance，它把实例的 status 改成 approved / rejected / revoked、写 ended_at 和 updated_at；
 * 实例表 system_{系统}_approval_instances 本来就有 (status, updated_at) 的索引。
 * 所以这里只加一个**只读**的内部入口，让 docgen-service 自己来问「最近有哪些流程结束了」：
 *
 *   GET /api/v1/internal/docgen/finished-instances    Header X-Docgen-Internal-Token
 *
 * 第二个入口（回写以后加的）：PATCH /api/v1/internal/docgen/instance-snapshots/fields
 *   单据生成回写了一条记录的只读字段以后，把这条记录名下的审批实例里存的那份单据内容的同名字段改成一样的值
 *   （流程详情页显示的是那一份）。只改实例表的 form_data 一列，见 DocgenInstanceSnapshotController。
 *
 * 只认内部口令（.env 的 DOCGEN_INTERNAL_TOKEN，apply-overlay.sh 写入）；口令为空时关闭。口令在 config/docgen.php（config:cache 之后照样生效）。
 * 只在 providers.php 加一行锚点（patch-upstream.mjs），不改上游任何类；不建表。
 */
class DocgenWorkflowServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', RequireDocgenToken::class])->prefix('api/v1')->group(function (): void {
            Route::get('/internal/docgen/finished-instances', [DocgenFinishedInstancesController::class, 'index']);
            // 回写以后，把实例里存的那份单据内容的同名字段同步过去（只改 form_data 这一列，见控制器的说明）
            Route::patch('/internal/docgen/instance-snapshots/fields', [DocgenInstanceSnapshotController::class, 'fields']);
        });
    }
}
