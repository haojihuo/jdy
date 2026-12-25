<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\Runtime\ApprovalRuntimeSchema;
use App\Domain\Workflow\Runtime\ApprovalRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 审批流运行时（Phase1：启流 + 我的待办 + 同意/拒绝）。
 */
class ApprovalRuntimeController extends Controller
{
    public function __construct(
        private readonly ApprovalRuntimeService $runtime
    ) {}

    /** POST /api/v1/approval-runtime/start */
    public function start(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'form_instance_id' => 'required|string|max:64',
            'form_data' => 'sometimes|array',
            'field_map' => 'sometimes|array',
            'form_definition_id' => 'sometimes|integer|min:1',
            'initiator_id' => 'sometimes|integer|min:1',
        ]);

        $initiatorId = isset($validated['initiator_id']) ? (int) $validated['initiator_id'] : $userId;
        if ($initiatorId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        return $this->guard(fn () => response()->json($this->runtime->start(
            $companyId,
            $initiatorId,
            (int) $validated['system_id'],
            (int) $validated['column_id'],
            (string) $validated['form_instance_id'],
            is_array($validated['form_data'] ?? null) ? $validated['form_data'] : [],
            is_array($validated['field_map'] ?? null) ? $validated['field_map'] : [],
            (int) ($validated['form_definition_id'] ?? 0),
        ), 201));
    }

    /** GET /api/v1/approval-runtime/readiness?system_id=&column_id= 栏目当前能否发起审批 */
    public function readiness(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->checkStartReadiness(
            $companyId,
            (int) $validated['system_id'],
            (int) $validated['column_id'],
        )));
    }

    /** GET /api/v1/approval-runtime/instances/{id}?system_id= */
    public function showInstance(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 400);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'task_id' => 'sometimes|integer|min:1',
        ]);

        return $this->guard(function () use ($companyId, $userId, $validated, $id) {
            $row = $this->runtime->getInstance(
                $companyId,
                (int) $validated['system_id'],
                $id,
                $userId,
                (int) ($validated['task_id'] ?? 0)
            );
            if (! $row) {
                return response()->json(['message' => 'approval instance not found'], 404);
            }

            return response()->json($row);
        });
    }

    /** GET /api/v1/approval-runtime/tasks/mine?system_id=|system_ids=&status=pending */
    public function myTasks(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required_without:system_ids|integer|min:1',
            'system_ids' => 'sometimes',
            'status' => 'sometimes|string|in:pending,done,cancelled,all',
            'task_type' => 'sometimes|string|in:approve,cc,resubmit',
        ]);

        $status = (string) ($validated['status'] ?? 'pending');
        $taskType = (string) ($validated['task_type'] ?? 'approve');

        if ($request->has('system_ids')) {
            $systemIds = ApprovalRuntimeSchema::normalizeSystemIds(
                $validated['system_ids'] ?? null,
                (int) ($validated['system_id'] ?? 0),
            );

            return $this->guard(fn () => response()->json([
                'items' => $this->runtime->listMyTasksAcross($companyId, $userId, $systemIds, $status, $taskType),
            ]));
        }

        return $this->guard(fn () => response()->json([
            'items' => $this->runtime->listMyTasks(
                $companyId,
                (int) $validated['system_id'],
                $userId,
                $status,
                $taskType,
            ),
        ]));
    }

    /** GET /api/v1/approval-runtime/tasks/mine/count */
    public function myTodoCount(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'sometimes|integer|min:1',
            'system_ids' => 'sometimes',
        ]);

        $systemIds = ApprovalRuntimeSchema::normalizeSystemIds(
            $validated['system_ids'] ?? null,
            (int) ($validated['system_id'] ?? 0),
        );

        return $this->guard(fn () => response()->json([
            'count' => $this->runtime->countMyPendingTodos($companyId, $userId, $systemIds),
        ]));
    }

    /** GET /api/v1/approval-runtime/instances/mine?system_id=|system_ids=&status=all */
    public function myInitiated(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required_without:system_ids|integer|min:1',
            'system_ids' => 'sometimes',
            'status' => 'sometimes|string|in:running,approved,rejected,revoked,cancelled,paused,returned,all',
        ]);

        $status = (string) ($validated['status'] ?? 'all');

        if ($request->has('system_ids')) {
            $systemIds = ApprovalRuntimeSchema::normalizeSystemIds(
                $validated['system_ids'] ?? null,
                (int) ($validated['system_id'] ?? 0),
            );

            return $this->guard(fn () => response()->json([
                'items' => $this->runtime->listMyInitiatedAcross($companyId, $userId, $systemIds, $status),
            ]));
        }

        return $this->guard(fn () => response()->json([
            'items' => $this->runtime->listMyInitiated(
                $companyId,
                (int) $validated['system_id'],
                $userId,
                $status
            ),
        ]));
    }

    /** POST /api/v1/approval-runtime/tasks/{id}/actions */
    public function act(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'action' => 'required|string|in:approve,reject,rollback,transfer,addsign',
            'comment' => 'sometimes|nullable|string|max:1000',
            // 退回目标；发起人用 __initiator__。可选值由引擎按实际跑过的节点校验，这里只管格式
            'target_node_id' => 'sometimes|nullable|string|max:64',
            'resume_mode' => 'sometimes|nullable|string|in:restart,current',
            // 转交受让人；是否在候选内由引擎按流程快照校验
            'assignee_id' => 'sometimes|integer|min:1',
            // 加签人；人数上限、是否在候选内、能不能加，都由引擎按节点配置校验
            'assignee_ids' => 'sometimes|array',
            'assignee_ids.*' => 'integer|min:1',
            // 加签方式；合不合法取决于节点的多人审批策略，同样交给引擎判
            'sign_mode' => 'sometimes|string|in:before,after,parallel',
            // 手写签名图片的 OSS 文件 id；节点开没开签名、是否必填由运行时按快照判
            'signature_file_id' => 'sometimes|nullable|integer|min:1',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->actOnTask(
            $companyId,
            (int) $validated['system_id'],
            $id,
            $userId,
            (string) $validated['action'],
            $validated['comment'] ?? null,
            $validated['target_node_id'] ?? null,
            $validated['resume_mode'] ?? null,
            (int) ($validated['assignee_id'] ?? 0),
            array_map(intval(...), $validated['assignee_ids'] ?? []),
            (string) ($validated['sign_mode'] ?? ''),
            (int) ($validated['signature_file_id'] ?? 0),
        )));
    }

    /** POST /api/v1/approval-runtime/instances/{id}/revoke */
    /** POST /api/v1/approval-runtime/tasks/{id}/read */
    public function markRead(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->markTaskRead(
            $companyId,
            (int) $validated['system_id'],
            $id,
            $userId,
        )));
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'comment' => 'sometimes|nullable|string|max:1000',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->revokeInstance(
            $companyId,
            (int) $validated['system_id'],
            $id,
            $userId,
            $validated['comment'] ?? null,
        )));
    }

    /** GET /api/v1/approval-runtime/instance-state?system_id=&form_instance_id= */
    public function instanceState(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'form_instance_id' => 'required|string|max:64',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->instanceStateByForm(
            $companyId,
            (int) $validated['system_id'],
            (string) $validated['form_instance_id'],
            (int) $request->headers->get('X-User-Id', 0),
        )));
    }

    /** GET /api/v1/approval-runtime/instances/by-forms?system_id=&form_instance_ids=a,b,c */
    public function statesByForms(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'form_instance_ids' => 'required|string',
        ]);

        $ids = array_values(array_unique(array_filter(
            array_map('trim', explode(',', (string) $validated['form_instance_ids'])),
            static fn (string $id): bool => $id !== ''
        )));
        // 一页数据的量级；再多就是拿列表接口当导出用了
        if (count($ids) > 100) {
            return response()->json(['message' => 'form_instance_ids accepts at most 100 ids'], 422);
        }
        foreach ($ids as $id) {
            if (strlen($id) > 64) {
                return response()->json(['message' => 'form_instance_ids contains an id longer than 64'], 422);
            }
        }

        return $this->guard(fn () => response()->json([
            'items' => $this->runtime->listStatesByForms($companyId, (int) $validated['system_id'], $ids, (int) $request->headers->get('X-User-Id', 0)), // jdy2-xb: states viewer id
        ]));
    }

    /** POST /api/v1/approval-runtime/sync-form-data */
    public function syncFormData(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'form_instance_id' => 'required|string|max:64',
            'form_data' => 'required|array',
            'resync' => 'sometimes|boolean',
            'server_field_ids' => 'sometimes|array|max:2000', // jdy2-auto: server fields
            'server_field_ids.*' => 'string|max:128',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->syncFormData(
            $companyId,
            $userId,
            (int) $validated['system_id'],
            (string) $validated['form_instance_id'],
            $validated['form_data'],
            (bool) ($validated['resync'] ?? false), // jdy2-xb: resync
            array_values((array) ($validated['server_field_ids'] ?? [])), // jdy2-auto: server fields
        )));
    }

    /** POST /api/v1/approval-runtime/resubmit */
    public function resubmit(Request $request): JsonResponse
    {
        if (($err = $this->companyId($request, $companyId)) !== null) {
            return $err;
        }
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($userId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'form_instance_id' => 'required|string|max:64',
            'form_data' => 'sometimes|array',
            'field_map' => 'sometimes|array',
            'form_definition_id' => 'sometimes|integer|min:0',
        ]);

        return $this->guard(fn () => response()->json($this->runtime->resubmit(
            $companyId,
            $userId,
            (int) $validated['system_id'],
            (string) $validated['form_instance_id'],
            is_array($validated['form_data'] ?? null) ? $validated['form_data'] : [],
            is_array($validated['field_map'] ?? null) ? $validated['field_map'] : [],
            (int) ($validated['form_definition_id'] ?? 0),
        )));
    }

    private function companyId(Request $request, ?int &$companyId): ?JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required (header X-Company-Id)'], 422);
        }

        return null;
    }

    private function guard(\Closure $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            $msg = $e->getMessage();
            if ($e instanceof \RuntimeException
                && (str_contains($msg, 'disabled') || str_contains($msg, 'not installed'))) {
                return response()->json(['message' => $msg], 503);
            }
            report($e);

            // jdy2-xb: no internals (approval) —— 原文里有数据库语句，只进日志
            if ($e instanceof \PDOException && preg_match('/deadlock|lock wait timeout/i', $msg) === 1) {
                return response()->json(['message' => '有人正在处理同一张单子，请刷新后再试'], 409);
            }

            return response()->json(['message' => 'approval runtime operation failed'], 500);
        }
    }
}
