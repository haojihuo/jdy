<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormInstanceService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * jdy2 overlay 新增文件：单据生成（docgen-service）的内部建单入口。
 *
 *  POST /api/v1/internal/docgen/instances
 *    { company_id, created_by, system_id, definition_id, submit_mode, root_values, subform_values?, idem_key }
 *
 * 和公开的 POST /forms/instances 的区别只有三处：
 *   1. 只认内部口令（RequireDocgenToken），企业号、创建人写在请求体里，都必须大于 0（公开入口缺用户号时记在 5 号名下）；
 *   2. 只读字段不剔除（store 的 $readonlyMode 传 none；长度、数字校验和数字归一照常做）；
 *   3. 带防重复键：同一个 company_id + idem_key 只会建出一条记录，再来就返回已有的那一条。
 * 它只能新建，不能改、不能删已有记录。流水号、消息推送、流程表单的启流都和公开入口一样（同一个 store）。
 *
 * 不做发布权限检查——调用方（docgen-service）负责先确认触发的人有权执行这条规则。
 */
class DocgenInternalController extends Controller
{
    /** 占位超过这么久还没建成，认为上一次中途断了，结果不确定 */
    private const PENDING_STALE_SECONDS = 120;

    public function __construct(private readonly FormInstanceService $instances) {}

    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'company_id' => 'required|integer|min:1',
            'created_by' => 'required|integer|min:1',
            'system_id' => 'required|integer|min:1',
            'definition_id' => 'required|integer|min:1',
            'submit_mode' => 'required|string|in:draft,submit',
            'root_values' => 'present|array',
            'subform_values' => 'sometimes|array',
            'idem_key' => ['required', 'string', 'min:8', 'max:120', 'regex:/^[A-Za-z0-9:_\-\.]+$/'],
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $validator->errors()->first()], 422);
        }
        // 上游文件上的锚点没打上时（update 之后漏叠 overlay），多传的参数会被 PHP 悄悄丢掉、只读字段照样被剔除。宁可不干。
        $params = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(FormInstanceService::class, 'store'))->getParameters()
        );
        if (! in_array('readonlyMode', $params, true)) {
            return response()->json(['code' => 'DOCGEN_PATCH_MISSING', 'message' => 'forms-service overlay patch is not applied'], 503);
        }

        $in = $validator->validated();
        $companyId = (int) $in['company_id'];
        $idemKey = (string) $in['idem_key'];

        // 1) 占位：唯一索引保证同一个键只有一个请求往下走
        $rowId = null;
        try {
            $rowId = DB::table('docgen_idempotency')->insertGetId([
                'company_id' => $companyId,
                'idem_key' => $idemKey,
                'state' => 'pending',
                'system_id' => (int) $in['system_id'],
                'definition_id' => (int) $in['definition_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            if (! $this->isDuplicate($e)) {
                throw $e;
            }
        }

        if ($rowId === null) {
            $row = DB::table('docgen_idempotency')->where('company_id', $companyId)->where('idem_key', $idemKey)->first();
            if ($row === null) {
                // 刚才还撞了唯一索引，现在没了：另一个请求建单失败把占位撤了。让调用方重试。
                return response()->json(['code' => 'DOCGEN_RETRY', 'message' => 'previous attempt was withdrawn, retry'], 409);
            }
            if ((string) $row->state === 'done') {
                $result = json_decode((string) ($row->result ?? ''), true);

                return response()->json((is_array($result) ? $result : ['mongo_instance_id' => (string) $row->mongo_instance_id]) + ['replayed' => true], 200);
            }
            $age = now()->getTimestamp() - strtotime((string) $row->updated_at);

            return response()->json([
                'code' => $age > self::PENDING_STALE_SECONDS ? 'DOCGEN_UNCERTAIN' : 'DOCGEN_IN_PROGRESS',
                'message' => $age > self::PENDING_STALE_SECONDS
                    ? 'a previous attempt with this key did not finish; whether a record was created is unknown'
                    : 'another request with this key is in progress',
                'pending_seconds' => max(0, $age),
            ], 409);
        }

        // 2) 建单：和公开入口同一个 store，只是只读字段不剔除
        try {
            $subformValues = $in['subform_values'] ?? [];
            $result = $this->instances->store(
                $companyId,
                (int) $in['created_by'],
                (int) $in['definition_id'],
                (string) $in['submit_mode'],
                (array) $in['root_values'],
                is_array($subformValues) ? $subformValues : [],
                (int) $in['system_id'],
                'none'
            );
        } catch (\Throwable $e) {
            // 没建成（store 自己会把主单撤掉）：撤掉占位，同一个键可以再试
            DB::table('docgen_idempotency')->where('id', $rowId)->delete();
            if ($e instanceof \App\Support\Jdy2\SystemShut) { // jdy2-close: docgen store
                return response()->json(['code' => 'DOCGEN_INVALID', 'message' => $e->getMessage()], 422);
            }
            if ($e instanceof \App\Release\CompanyFrozen) { // jdy2-freeze: docgen store
                return response()->json(['code' => 'DOCGEN_INVALID', 'message' => $e->getMessage()], 422);
            }
            if ($e instanceof \InvalidArgumentException) {
                return response()->json(['code' => 'DOCGEN_INVALID', 'message' => $e->getMessage()], 422);
            }
            if ($e instanceof \RuntimeException
                && (str_contains($e->getMessage(), 'disabled') || str_contains($e->getMessage(), 'not installed'))) {
                return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => $e->getMessage()], 503);
            }
            Log::error('docgen.internal_store_failed', [
                'company_id' => $companyId, 'definition_id' => (int) $in['definition_id'], 'error' => $e->getMessage(),
            ]);

            return response()->json(['code' => 'DOCGEN_SAVE_FAILED', 'message' => $e->getMessage()], 500);
        }

        // 3) 记下结果。这一步和上一步之间进程死掉，占位会一直是 pending，下次同一个键来回 DOCGEN_UNCERTAIN，由人确认。
        $keep = [
            'mongo_instance_id' => (string) ($result['mongo_instance_id'] ?? ''),
            'definition_id' => (int) ($result['definition_id'] ?? 0),
            'lines_inserted' => (int) ($result['lines_inserted'] ?? 0),
            'approval' => $result['approval'] ?? null,
        ];
        DB::table('docgen_idempotency')->where('id', $rowId)->update([
            'state' => 'done',
            'mongo_instance_id' => $keep['mongo_instance_id'],
            'result' => json_encode($keep, JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);

        return response()->json($keep + ['replayed' => false], 201);
    }

    private function isDuplicate(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' || (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
