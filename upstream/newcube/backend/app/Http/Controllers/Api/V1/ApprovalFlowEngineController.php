<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 审批流模板网关控制器。
 *
 * 依赖 {@see \App\Http\Middleware\AuthenticateWithUsersServiceToken} 解析登录 Token，
 * 再经 {@see \App\Http\Middleware\EnsureTenantDatabaseReady} 保证租户库就绪后转发 workflow-service。
 * 审批流模板存租户库（按栏目多版本），故仅在 atomic.mode=remote 下可用。
 */
class ApprovalFlowEngineController extends Controller
{
    /** GET /api/v1/approval-flows?system_id=&column_id= 版本列表 */
    public function index(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
        ]);

        $r = $this->client($request)->get($this->url(), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-flows/current?system_id=&column_id= 当前版本（含流程结构） */
    public function current(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
        ]);

        $r = $this->client($request)->get($this->url('/current'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** GET /api/v1/approval-flows/{id}?system_id= 单版本详情 */
    public function show(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate(['system_id' => 'required|integer|min:1']);

        $r = $this->client($request)->get($this->url('/'.$id), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** POST /api/v1/approval-flows 保存流程结构（设计中版本） */
    public function store(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'id' => 'sometimes|nullable|integer|min:1',
            'flow' => 'required|array',
            'expected_updated_at' => 'sometimes|nullable|string|max:64', // jdy2-audit: Z-186 expected_updated_at (rule)
            'flow.nodes' => 'required|array',
            // 流程级设置（撤回规则等）。flow 整个已按数组校验、会原样透传，
            // 这条只是把它写明白，免得再被当成「网关没放行」去排查
            'flow.settings' => 'sometimes|array',
        ]);

        $r = $this->client($request)->withHeaders(['X-Jdy2-Flow-Check' => '1'])->post($this->url(), $validated); // jdy2-xe: flow check on save

        return response()->json($r->json(), $r->status());
    }

    /** POST /api/v1/approval-flows/versions 新增版本 */
    public function createVersion(Request $request)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate([
            'system_id' => 'required|integer|min:1',
            'column_id' => 'required|integer|min:1',
            'copy_from_id' => 'sometimes|nullable|integer|min:1',
        ]);

        $r = $this->client($request)->post($this->url('/versions'), $validated);

        return response()->json($r->json(), $r->status());
    }

    /** POST /api/v1/approval-flows/{id}/enable 启用该版本 */
    public function enable(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate(['system_id' => 'required|integer|min:1']);

        $r = $this->client($request)->withHeaders(['X-Jdy2-Flow-Check' => '1'])->post($this->url('/'.$id.'/enable'), $validated); // jdy2-p4: flow check

        return response()->json($r->json(), $r->status());
    }

    /** DELETE /api/v1/approval-flows/{id} 删除该版本 */
    public function destroy(Request $request, int $id)
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $validated = $request->validate(['system_id' => 'required|integer|min:1']);

        $r = $this->client($request)->delete($this->url('/'.$id), $validated);

        return response()->json($r->json(), $r->status());
    }

    // ---------------- 内部工具 ----------------

    private function url(string $suffix = ''): string
    {
        return config('atomic.workflow_url').'/api/v1/approval-flows'.$suffix;
    }

    private function ensureContext(Request $request): ?JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Approval flow APIs require atomic.mode=remote.',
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
