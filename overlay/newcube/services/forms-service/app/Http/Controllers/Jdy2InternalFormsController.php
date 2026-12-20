<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormInstanceService;
use App\Jdy2\DefinitionScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay 新增文件（审计 Z-018、Z-022）：给网关用的两个只读内部入口。网关没有对应的公开路由，外面到不了。
 *
 *  GET /api/v1/internal/jdy2/forms/definition-scope?definition_id=
 *      → { system_id, column_id }：这张表单定义真正属于哪个应用、哪个栏目。
 *        网关据此算数据权限，不再相信请求里带的 column_id。
 *
 *  GET /api/v1/internal/jdy2/forms/approval-payload?system_id=&column_id=&mongo_instance_id=
 *      → { definition_id, status, created_by, form_data, field_map }：这张单据交给审批流的真实数据。
 *        网关的启流入口据此核对创建人、替换掉请求里自带的 form_data，不再让调用方自己说「发起人是谁、表单填了什么」。
 *
 * 企业号取自 X-Company-Id；口令规则和本服务其它接口一样（Jdy2InternalCallerGuard）。
 */
class Jdy2InternalFormsController extends Controller
{
    public function __construct(
        private readonly DefinitionScopeResolver $scopes,
        private readonly FormInstanceService $instances,
    ) {}

    public function definitionScope(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $definitionId = (int) $request->query('definition_id', 0);
        if ($companyId <= 0 || $definitionId <= 0) {
            return response()->json(['message' => 'X-Company-Id and definition_id are required'], 422);
        }

        $scope = $this->scopes->resolve($companyId, (int) $request->headers->get('X-System-Id', 0), $definitionId);
        if ($scope === null) {
            return response()->json(['message' => 'definition_id not found'], 404);
        }

        return response()->json($scope);
    }

    public function approvalPayload(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $systemId = (int) $request->query('system_id', 0);
        $columnId = (int) $request->query('column_id', 0);
        $mongoInstanceId = trim((string) $request->query('mongo_instance_id', ''));
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0
            || strlen($mongoInstanceId) !== 24 || ! ctype_xdigit($mongoInstanceId)) {
            return response()->json(['message' => 'X-Company-Id, system_id, column_id and mongo_instance_id are required'], 422);
        }

        // 这个方法是 patches.d/30-forms-workflow.mjs 追加到上游类里的；update 之后漏叠 overlay 时宁可明说，不要 500
        if (! method_exists($this->instances, 'jdy2ApprovalStartPayload')) {
            return response()->json(['code' => 'JDY2_PATCH_MISSING', 'message' => 'forms-service overlay patch is not applied'], 503);
        }

        try {
            return response()->json(
                $this->instances->jdy2ApprovalStartPayload($companyId, $systemId, $columnId, $mongoInstanceId)
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if ($msg === 'instance not found') {
                return response()->json(['message' => $msg], 404);
            }
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            return response()->json(['message' => 'query failed'], 500);
        } catch (\Throwable) {
            return response()->json(['message' => 'query failed'], 500);
        }
    }
}
