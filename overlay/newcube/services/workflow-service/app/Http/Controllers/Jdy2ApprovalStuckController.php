<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** jdy2 overlay 新增文件（P4 审批兜底）：管理员查看、处理走不动的审批单。权限在网关核对，这里只认企业号和操作人。 */
class Jdy2ApprovalStuckController extends Controller
{
    public function __construct(private readonly ApprovalRuntimeService $runtime) {}

    /** GET /api/v1/approval-flows/stuck?system_id=&column_id= */
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['system_id' => 'required|integer|min:1', 'column_id' => 'required|integer|min:1']);

        return $this->run($request, fn (int $companyId): array => [
            'items' => $this->runtime->jdy2ListStuck($companyId, (int) $v['system_id'], (int) $v['column_id']),
        ]);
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

        return $this->run($request, fn (int $companyId, int $userId): array => $this->runtime->jdy2ResolveStuck(
            $companyId, (int) $v['system_id'], $id, $userId, (string) $v['action'], (string) ($v['branch_id'] ?? ''), $v['comment'] ?? null
        ));
    }

    private function run(Request $request, \Closure $fn): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 422);
        }
        try {
            return response()->json($fn($companyId, $userId));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => '处理失败，请稍后重试'], 500);
        }
    }
}
