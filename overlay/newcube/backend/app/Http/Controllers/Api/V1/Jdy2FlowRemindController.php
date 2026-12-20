<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47）：发起人提醒还没处理的人。
 * 企业号、操作人取登录状态；「只有发起人能提醒」、10 分钟一次由 workflow-service 判断。
 */
class Jdy2FlowRemindController extends Controller
{
    /** POST /api/v1/approval-runtime/instances/{id}/remind  body: system_id */
    public function remind(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['system_id' => 'required|integer|min:1']);
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if (config('atomic.mode') !== 'remote' || $companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        $r = Http::timeout(30)->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
            ->post(rtrim((string) config('atomic.workflow_url'), '/').'/api/v1/approval-runtime/instances/'.$id.'/remind', $v);

        return response()->json($r->json(), $r->status());
    }
}
