<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 审批流运行时网关（Phase1：启流 / 待办 / 同意拒绝）。
 */
class ApprovalRuntimeEngineController extends Controller
{
    /** POST /api/v1/approval-runtime/start */
    public function start(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'form_instance_id' => 'required|string|max:64',
            'form_data' => 'sometimes|array',
            'field_map' => 'sometimes|array',
            'form_definition_id' => 'sometimes|integer|min:1',
            'initiator_id' => 'sometimes|integer|min:1',
        ]);

        $r = $this->client($request)->post($this->url('/start'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-runtime/instances/{id} */
    public function showInstance(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'task_id' => 'sometimes|integer|min:1',
        ]);
        $r = $this->client($request)->get($this->url('/instances/'.$id), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-runtime/tasks/mine */
    public function myTasks(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required_without:system_ids|integer|min:1',
            'system_ids' => 'sometimes',
            'status' => 'sometimes|string|in:pending,done,cancelled,all',
            'task_type' => 'sometimes|string|in:approve,cc,resubmit',
            // jdy2-audit: Z-130 list paging (tasks)
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'omit_form_data' => 'sometimes|boolean',
        ]);

        $r = $this->client($request)->get($this->url('/tasks/mine'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-runtime/tasks/mine/count */
    public function myTodoCount(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'sometimes|integer|min:1',
            'system_ids' => 'sometimes',
        ]);

        $r = $this->client($request)->get($this->url('/tasks/mine/count'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-runtime/instances/mine */
    public function myInitiated(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        // status 的取值由 workflow-service 定义，这里不再抄一份枚举：
        // 网关照抄下游的枚举，等于每加一个实例状态都要改两处，漏一处就是这个接口 422、
        // 而下游其实早就支持了。取值合不合法交给下游判，它的 422 会原样透传回来。
        $validated = $request->validate([
            'system_id' => 'required_without:system_ids|integer|min:1',
            'system_ids' => 'sometimes',
            'status' => 'sometimes|string|max:32',
            // jdy2-audit: Z-130 list paging (initiated)
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'omit_form_data' => 'sometimes|boolean',
        ]);

        $r = $this->client($request)->get($this->url('/instances/mine'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-runtime/instances/by-forms 数据列表按页取审批状态 */
    public function statesByForms(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        // 个数和单个长度的上限由 workflow-service 判，这里不再抄一份
        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'form_instance_ids' => 'required|string',
        ]);

        $r = $this->client($request)->get($this->url('/instances/by-forms'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** POST /api/v1/approval-runtime/instances/{id}/revoke 发起人撤回 */
    public function revoke(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'comment' => 'sometimes|nullable|string|max:1000',
        ]);

        $r = $this->client($request)->post($this->url('/instances/'.$id.'/revoke'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** POST /api/v1/approval-runtime/tasks/{id}/actions */
    public function act(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'action' => 'required|string|in:approve,reject,rollback,transfer,addsign',
            'target_node_id' => 'sometimes|nullable|string|max:64',
            'resume_mode' => 'sometimes|nullable|string|in:restart,current',
            'assignee_id' => 'sometimes|integer|min:1',
            // 加签可以一次加多人；具体能不能加由 workflow-service 按节点配置判
            'assignee_ids' => 'sometimes|array',
            'assignee_ids.*' => 'integer|min:1',
            'sign_mode' => 'sometimes|string|in:before,after,parallel',
            'comment' => 'sometimes|nullable|string|max:1000',
            'signature_file_id' => 'sometimes|nullable|integer|min:1',
        ]);

        $r = $this->client($request)->post($this->url('/tasks/'.$id.'/actions'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** POST /api/v1/approval-runtime/tasks/{id}/read */
    public function markRead(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
        ]);

        $r = $this->client($request)->post($this->url('/tasks/'.$id.'/read'), $validated);

        return response()->json($r->json(), $r->status());
    }

    private function url(string $suffix = ''): string
    {
        return config('atomic.workflow_url').'/api/v1/approval-runtime'.$suffix;
    }

    private function ensureContext(Request $request): ?JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Approval runtime APIs require atomic.mode=remote.',
            ], 501);
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        return null;
    }

    private function client(Request $request): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout(30)->withHeaders([
            'X-Company-Id' => (string) (int) $request->attributes->get('company_id', 0),
            'X-User-Id' => (string) (int) $request->attributes->get('user_id', 0),
        ]);
    }
}
