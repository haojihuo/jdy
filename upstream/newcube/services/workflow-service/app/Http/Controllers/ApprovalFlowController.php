<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\ApprovalFlowService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 审批流模板：按栏目多版本存储于租户库。
 *
 * 租户上下文由网关透传的 X-Company-Id / X-User-Id 提供。
 */
class ApprovalFlowController extends Controller
{
    public function __construct(
        private readonly ApprovalFlowService $flows
    ) {}

    /** GET /api/v1/approval-flows?system_id=&column_id= 版本列表 */
    public function index(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
        ]);

        return $this->guard(fn () => response()->json([
            'items' => $this->flows->listVersions(
                $companyId,
                (int) $validated['system_id'],
                (int) $validated['column_id']
            ),
        ]));
    }

    /** GET /api/v1/approval-flows/current?system_id=&column_id= 当前应打开的版本（含流程结构） */
    public function current(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
        ]);

        return $this->guard(function () use ($companyId, $validated) {
            $row = $this->flows->getCurrentVersion(
                $companyId,
                (int) $validated['system_id'],
                (int) $validated['column_id']
            );

            return response()->json($row ?? ['id' => null, 'flow' => ['nodes' => []]]);
        });
    }

    /** GET /api/v1/approval-flows/{id}?system_id= 单版本详情 */
    public function show(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate(['system_id' => 'required|integer|min:1']);

        return $this->guard(function () use ($companyId, $validated, $id) {
            $row = $this->flows->getVersion($companyId, (int) $validated['system_id'], $id);
            if (! $row) {
                return response()->json(['message' => 'approval flow version not found'], 404);
            }

            return response()->json($row);
        });
    }

    /** POST /api/v1/approval-flows 保存流程结构（设计中版本） */
    public function store(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'id' => 'sometimes|nullable|integer|min:1',
            'flow' => 'required|array',
            'flow.nodes' => 'required|array',
            // 流程级设置（撤回规则等）。整个 flow 已按数组校验，这条只是把它写明白
            'flow.settings' => 'sometimes|array',
        ]);

        return $this->guard(fn () => response()->json($this->flows->save(
            $companyId,
            $userId,
            (int) $validated['system_id'],
            (int) $validated['column_id'],
            $validated['flow'],
            isset($validated['id']) ? (int) $validated['id'] : null
        )));
    }

    /** POST /api/v1/approval-flows/versions 新增版本（可复制） */
    public function createVersion(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'copy_from_id' => 'sometimes|nullable|integer|min:1',
        ]);

        return $this->guard(fn () => response()->json($this->flows->createVersion(
            $companyId,
            $userId,
            (int) $validated['system_id'],
            (int) $validated['column_id'],
            isset($validated['copy_from_id']) ? (int) $validated['copy_from_id'] : null
        ), 201));
    }

    /** POST /api/v1/approval-flows/{id}/enable 启用该版本 */
    public function enable(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);

        $validated = $request->validate(['system_id' => 'required|integer|min:1']);

        return $this->guard(fn () => response()->json(
            $this->flows->enable($companyId, $userId, (int) $validated['system_id'], $id)
        ));
    }

    /** DELETE /api/v1/approval-flows/{id}?system_id= 删除该版本 */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate(['system_id' => 'required|integer|min:1']);

        return $this->guard(function () use ($companyId, $validated, $id) {
            $this->flows->deleteVersion($companyId, (int) $validated['system_id'], $id);

            return response()->json(['deleted' => true]);
        });
    }

    // ---------------- 内部工具 ----------------

    /** 解析并校验 X-Company-Id；不合法时返回响应，否则返回 null 并写出 $companyId。 */
    private function companyId(Request $request, ?int &$companyId): ?JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required (header X-Company-Id)'], 422);
        }

        return null;
    }

    /** 统一异常映射，与表单设计器定义接口保持一致。 */
    private function guard(\Closure $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            // 租户能力未开启：可恢复的部署态问题，返回 503 便于前端提示
            $msg = $e->getMessage();
            if ($e instanceof \RuntimeException
                && (str_contains($msg, 'disabled') || str_contains($msg, 'not installed'))) {
                return response()->json(['message' => $msg], 503);
            }

            // 其余（含租户库连接/权限失败的 QueryException）统一返回 500，
            // 不再向外抛出，避免泄露异常堆栈、也避免网关拿到空响应体
            report($e);

            return response()->json([
                'message' => 'approval flow operation failed',
                'error' => $msg,
            ], 500);
        }
    }
}
