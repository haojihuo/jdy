<?php

namespace App\Http\Controllers;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay 新增文件（委托第二批 W1，G §5 ①）：把发布时软删的打印模板按原 id 恢复（deleted_at 置空）。
 * 只认服务间口令；模板必须属于请求里的 system_id；已经是正常状态 → 200 {restored:false, reason:ALREADY_ACTIVE}（幂等）；
 * 不存在 → 404 PRINT_TEMPLATE_NOT_FOUND（installer 收到 404 会退回「新建一份」的老办法）。
 * 不动 Mongo 正文（软删时就保留着）；内容是否要改回由 installer 随后走正常的更新接口。
 */
class Jdy2SandboxUndoPrintTemplatesController extends Controller
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $names,
    ) {}

    public function restore(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $systemId = (int) ($request->input('system_id') ?? $request->headers->get('X-System-Id', 0));
        if ($companyId <= 0 || $systemId <= 0 || $id <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'X-Company-Id、system_id 都必须给', 'data' => null], 422);
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $table = $this->names->printTemplates($systemId);
        try {
            $row = Schema::connection($conn)->hasTable($table)
                ? DB::connection($conn)->table($table)->where('id', $id)->where('system_id', $systemId)->first()
                : null;
            if ($row === null) {
                return response()->json(['code' => 'PRINT_TEMPLATE_NOT_FOUND', 'message' => '打印模板不存在', 'data' => null], 404);
            }
            if ($row->deleted_at === null) {
                return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['restored' => false, 'reason' => 'ALREADY_ACTIVE', 'id' => $id]]);
            }
            DB::connection($conn)->table($table)->where('id', $id)->whereNotNull('deleted_at')->update(['deleted_at' => null, 'updated_at' => now()]);
            Log::info('jdy2.sandbox_undo.print_restored', ['company_id' => $companyId, 'system_id' => $systemId, 'id' => $id, 'by' => $request->headers->get('X-Service-Name')]);

            return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['restored' => true, 'id' => $id]]);
        } finally {
            DB::purge($conn);
        }
    }
}
