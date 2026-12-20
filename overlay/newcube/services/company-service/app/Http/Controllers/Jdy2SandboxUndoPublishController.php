<?php

namespace App\Http\Controllers;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（委托第二批 W1，G §5 ①）：删除某栏目的表单发布配置（form_publish + form_publish_scope + form_publish_scope_member）。
 * 只认服务间口令；企业取 X-Company-Id；只动这一个系统 + 栏目的行；没有 → 200 {deleted:false, reason:NOT_FOUND}（幂等）。
 * 用途只有一个：installer 回滚「发布前没有发布配置、发布时新写了一份」的已有栏目，回到发布前的样子（没有发布配置 = 未发布）。
 */
class Jdy2SandboxUndoPublishController extends Controller
{
    public function __construct(private readonly TenantConnectionManager $connections) {}

    public function destroy(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0 || $systemAppId <= 0 || $columnId <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'X-Company-Id、系统、栏目都必须给', 'data' => null], 422);
        }
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            if (! Schema::connection($conn)->hasTable('form_publish')) {
                return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['deleted' => false, 'reason' => 'NOT_FOUND']]);
            }
            $ids = DB::connection($conn)->table('form_publish')
                ->where('company_id', $companyId)->where('system_app_id', $systemAppId)->where('column_id', $columnId)
                ->pluck('id')->map(static fn ($v) => (int) $v)->all();
            if ($ids === []) {
                return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['deleted' => false, 'reason' => 'NOT_FOUND']]);
            }
            DB::connection($conn)->transaction(static function () use ($conn, $ids): void {
                DB::connection($conn)->table('form_publish_scope_member')->whereIn('publish_id', $ids)->delete();
                DB::connection($conn)->table('form_publish_scope')->whereIn('publish_id', $ids)->delete();
                DB::connection($conn)->table('form_publish')->whereIn('id', $ids)->delete();
            });
            Log::info('jdy2.sandbox_undo.form_publish_deleted', ['company_id' => $companyId, 'system_app_id' => $systemAppId, 'column_id' => $columnId, 'publish_ids' => $ids, 'by' => $request->headers->get('X-Service-Name')]);

            return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['deleted' => true, 'publish_ids' => $ids]]);
        } finally {
            DB::purge($conn);
        }
    }
}
