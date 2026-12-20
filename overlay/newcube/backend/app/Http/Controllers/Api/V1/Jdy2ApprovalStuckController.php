<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay 新增文件（P4 审批兜底）：管理员查看、处理走不动的审批单。
 *
 * 地址在 approval-flows/ 下，Jdy2ApprovalFlowGuard 会自动挂上：处理（POST）要维护权限 + 系统在可搭建范围内。
 * 查看（GET）那边只要求能访问系统，这里补成和处理同样的要求。
 */
class Jdy2ApprovalStuckController extends Controller
{
    /** GET /api/v1/approval-flows/stuck?system_id=&column_id= */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['system_id' => 'required|integer|min:1', 'column_id' => 'required|integer|min:1']);
        if (! Jdy2FormsGuardSupport::hasDesignerMaintain($request)) {
            return Jdy2FormsGuardSupport::forbidden('没有表单设计器维护权限');
        }
        $allowed = Jdy2FormsGuardSupport::canDesignApp($request, (int) $v['system_id']);
        if ($allowed !== true) {
            return $allowed instanceof JsonResponse ? $allowed : Jdy2FormsGuardSupport::forbidden('该应用不在表单设计器可用范围内');
        }

        return $this->forward($request, 'get', '/stuck', $v);
    }

    /** POST /api/v1/approval-flows/stuck/{id}/resolve */
    public function resolve(Request $request, int $id): JsonResponse
    {
        $v = $request->validate([
            'system_id' => 'required|integer|min:1',
            'action' => 'required|string|in:branch,return',
            'branch_id' => 'required_if:action,branch|nullable|string|max:64',
            'comment' => 'sometimes|nullable|string|max:500',
        ]);

        return $this->forward($request, 'post', '/stuck/'.$id.'/resolve', $v);
    }

    private function forward(Request $request, string $method, string $path, array $data): JsonResponse
    {
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if (config('atomic.mode') !== 'remote' || $companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 401);
        }
        $r = Http::timeout(30)->acceptJson()
            ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
            ->{$method}(rtrim((string) config('atomic.workflow_url'), '/').'/api/v1/approval-flows'.$path, $data);

        return response()->json($r->json(), $r->status());
    }
}
