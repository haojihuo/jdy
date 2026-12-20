<?php

namespace App\Http\Controllers;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（委托第二批 W1，G §5 ①）：删一版表单定义（MySQL 索引行 + Mongo 正文）。
 *
 * 为什么要它：上游定义是 insert-only，回滚只能「再存一版旧定义」——内容回去了，但最新 definition_id 变了；
 * 发布前根本没有定义的已有栏目（只建了栏目没设计）更是撤不掉。installer 的 Rollbacker 对「发布时另存的那一版」调本接口删掉，
 * 最新定义回到发布前那一版，回滚后与发布前快照逐对象一致。
 *
 * 安全闸：
 *  - 只认 installer 专用口令（Jdy2SandboxUndoToken，XB2 起不再认公共口令）；企业取 X-Company-Id（installer 按发布的客户企业带）；
 *  - 只能删该栏目的最新一版（XB2）；
 *  - 定义必须属于请求里的 system_id + column_id；
 *  - 被任何表单实例引用（MySQL 索引表或 Mongo 实例集合里 definition_id = 它）→ 409 DEFINITION_IN_USE，不删（数据还要靠它渲染）；
 *  - 不存在 → 200 {deleted:false, reason:NOT_FOUND}（幂等：重试时第一次已删掉）。
 * 不动其他版本，不动栏目、发布配置。
 */
class Jdy2SandboxUndoDefinitionsController extends Controller
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $names,
        private readonly TenantMongoWriter $mongo,
    ) {}

    public function destroy(Request $request, int $id): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $systemId = (int) $request->input('system_id', 0);
        $columnId = (int) $request->input('column_id', 0);
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0 || $id <= 0) {
            return self::fail('VALIDATION_FAILED', 'X-Company-Id、system_id、column_id 都必须给', 422);
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $defTable = $this->names->formDefinitions($systemId);
        $idxTable = $this->names->formInstancesIndex($systemId);
        try {
            if (! Schema::connection($conn)->hasTable($defTable)) {
                return self::ok(['deleted' => false, 'reason' => 'NOT_FOUND']);
            }
            $row = DB::connection($conn)->table($defTable)->where('id', $id)->first();
            if ($row === null) {
                return self::ok(['deleted' => false, 'reason' => 'NOT_FOUND']);
            }
            if ((int) $row->system_id !== $systemId || (int) $row->column_id !== $columnId) {
                return self::fail('DEFINITION_SCOPE_MISMATCH', '定义不属于这个系统 / 栏目', 409);
            }
            // XB2（RB2 P1-2）：只能删这一栏目的最新一版——撤销口的唯一用途是删「发布时另存的那一版」，
            // installer 撤之前也核对过「仍是最新一版」；更早的版本一律不动（就算口令泄露也删不到历史版本）
            $latest = (int) DB::connection($conn)->table($defTable)->where('system_id', $systemId)->where('column_id', $columnId)->max('id');
            if ($latest !== $id) {
                return self::fail('DEFINITION_NOT_LATEST', '只能删除这一栏目的最新一版定义', 409, ['definition_id' => $id, 'latest_id' => $latest]);
            }
            $used = Schema::connection($conn)->hasTable($idxTable)
                && DB::connection($conn)->table($idxTable)->where('definition_id', $id)->exists();
            if (! $used) {
                // 索引与 Mongo 双写没有事务（study/05）：两边都查，宁可不删
                $used = $this->mongo->countDocuments($dbName, $this->names->mongoFormInstances($systemId), ['definition_id' => $id]) > 0;
            }
            if ($used) {
                return self::fail('DEFINITION_IN_USE', '这一版定义已经有数据引用，不能删除', 409, ['definition_id' => $id]);
            }
            DB::connection($conn)->table($defTable)->where('id', $id)->delete();
            $oid = (string) ($row->mongo_object_id ?? '');
            if (preg_match('/^[a-f0-9]{24}$/i', $oid)) {
                try {
                    $this->mongo->deleteById($dbName, $oid, $this->names->mongoFormSchemas($systemId));
                } catch (Throwable $e) {
                    // 索引行已删：正文成了孤儿，读不到也不影响任何东西，只记日志
                    Log::warning('jdy2.sandbox_undo.schema_doc_left', ['company_id' => $companyId, 'definition_id' => $id, 'error' => $e->getMessage()]);
                }
            }
            Log::info('jdy2.sandbox_undo.definition_deleted', ['company_id' => $companyId, 'system_id' => $systemId, 'column_id' => $columnId, 'definition_id' => $id, 'by' => $request->headers->get('X-Service-Name')]);

            return self::ok(['deleted' => true, 'definition_id' => $id]);
        } finally {
            DB::purge($conn);
        }
    }

    private static function ok(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data]);
    }

    private static function fail(string $code, string $message, int $status, ?array $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status);
    }
}
