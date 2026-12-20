<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置）：发起人提醒还没处理的人。
 * 网关已核对登录；这里只认企业号和操作人，「只有发起人能提醒」在引擎里判断。
 */
class Jdy2FlowRemindController extends Controller
{
    public function __construct(private readonly ApprovalRuntimeService $runtime) {}

    /** POST /api/v1/approval-runtime/instances/{id}/remind  body: system_id */
    public function remind(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['system_id' => 'required|integer|min:1']);
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 422);
        }
        try {
            return response()->json($this->runtime->jdy2RemindInstance($companyId, (int) $v['system_id'], $id, $userId));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => '提醒失败，请稍后重试'], 500);
        }
    }
}
