<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\SystemApps\DesignableSystemAuthorizer;
use App\Services\SystemApps\DeletedFormPushTaskStopper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

/**
 * 系统应用栏目（租户库）：网关转发至 company-service。
 *
 * 依赖中间件 {@see \App\Http\Middleware\AuthenticateWithUsersServiceToken} 写入 company_id / user_id；
 * 走 {@see \App\Http\Middleware\EnsureTenantDatabaseReady} 保证租户库就绪。
 */
class SystemColumnsEngineController extends Controller
{
    private const NODE_TYPES = ['group', 'form', 'dashboard', 'aggregate', 'flow_form', 'custom_page'];

    public function __construct(
        private readonly DesignableSystemAuthorizer $designable,
        private readonly DeletedFormPushTaskStopper $pushTaskStopper,
    ) {}

    public function tree(Request $request, int $systemAppId): JsonResponse
    {
        if (($denied = $this->denyUnlessDesignable($request, $systemAppId)) !== null) {
            return $denied;
        }

        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/tree'
        );
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/visible-tree
     * 透传 company-service：CUBE 按发布授权裁剪的栏目树。
     */
    public function visibleTree(Request $request, int $systemAppId): JsonResponse
    {
        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/visible-tree'
        );
    }

    public function index(Request $request, int $systemAppId): JsonResponse
    {
        if (($denied = $this->denyUnlessDesignable($request, $systemAppId)) !== null) {
            return $denied;
        }

        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns'
        );
    }

    public function store(Request $request, int $systemAppId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $data = $request->validate([
            'node_type' => ['required', 'string', Rule::in(self::NODE_TYPES)],
            'name' => 'sometimes|nullable|string|max:100',
            'parent_id' => 'sometimes|nullable|integer|min:1',
            'client_node_id' => 'sometimes|nullable|string|max:64',
            'code' => 'prohibited',
            'id' => 'prohibited',
        ]);

        $r = $this->client($request)
            ->post(
                $this->companyUrl('/api/v1/system-apps/'.$systemAppId.'/columns'),
                $data
            );

        return response()->json($r->json(), $r->status());
    }

    public function rename(Request $request, int $id): JsonResponse
    {
        return $this->renameInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套转发：PUT /system-apps/{systemAppId}/columns/{id}/name
     */
    public function renameInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->renameInternal($request, $systemAppId, $id);
    }

    private function renameInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'version' => 'sometimes|nullable|integer|min:1',
        ]);

        $path = $systemAppId > 0
            ? '/api/v1/system-apps/'.$systemAppId.'/columns/'.$id.'/name'
            : '/api/v1/columns/'.$id.'/name';

        $r = $this->client($request)->put($this->companyUrl($path), $data);

        return response()->json($r->json(), $r->status());
    }

    public function move(Request $request, int $id): JsonResponse
    {
        return $this->moveInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套转发：PUT /system-apps/{systemAppId}/columns/{id}/move
     */
    public function moveInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->moveInternal($request, $systemAppId, $id);
    }

    private function moveInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $data = $request->validate([
            'parent_id' => 'sometimes|nullable|integer|min:1',
            'prev_id' => 'sometimes|nullable|integer|min:1',
            'next_id' => 'sometimes|nullable|integer|min:1',
            'version' => 'sometimes|nullable|integer|min:1',
        ]);

        $path = $systemAppId > 0
            ? '/api/v1/system-apps/'.$systemAppId.'/columns/'.$id.'/move'
            : '/api/v1/columns/'.$id.'/move';

        $r = $this->client($request)->put($this->companyUrl($path), $data);

        return response()->json($r->json(), $r->status());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->destroyInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套转发：DELETE /system-apps/{systemAppId}/columns/{id}
     */
    public function destroyInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->destroyInternal($request, $systemAppId, $id);
    }

    private function destroyInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $cascade = $this->parseBool($request->query('cascade'));
        $path = $systemAppId > 0
            ? '/api/v1/system-apps/'.$systemAppId.'/columns/'.$id
            : '/api/v1/columns/'.$id;
        $url = $this->companyUrl($path);
        if ($cascade) {
            $url .= '?cascade=1';
        }

        $r = $this->client($request)->delete($url);
        $deleted = $r->json();
        if (! $r->successful() || ! is_array($deleted)) {
            return response()->json($deleted, $r->status());
        }
        $deletedIds = array_map('intval', (array) ($deleted['deleted_form_column_ids'] ?? []));
        if ($deletedIds === []) {
            return response()->json($deleted, $r->status());
        }
        $resolvedSystemId = (int) ($deleted['system_app_id'] ?? $systemAppId);
        $result = $this->pushTaskStopper->stop(
            (int) $request->attributes->get('company_id', 0),
            $resolvedSystemId,
            $deletedIds,
            (string) $request->bearerToken()
        );
        $deleted['push_task_stop'] = $result;

        return response()->json($deleted, $r->status());
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        return $this->restoreInternal($request, 0, $id);
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
     * 透传 company-service 栏目发布配置回显。
     */
    public function showPublish(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/publish'
        );
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish/effective-access
     * 透传当前用户对该栏目的有效 data_scope。
     */
    public function showPublishEffectiveAccess(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/publish/effective-access'
        );
    }

    /**
     * PUT /api/v1/system-apps/{systemAppId}/columns/{columnId}/publish
     * 透传 company-service 栏目发布配置保存。
     */
    public function upsertPublish(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $data = $request->validate([
            'definition_id' => 'sometimes|nullable|integer|min:1',
            'form_key' => 'sometimes|nullable|string|max:64',
            'scopes' => 'required|array|min:1',
            'scopes.*.name' => 'sometimes|nullable|string|max:100',
            'scopes.*.data_scope' => [
                'required',
                'string',
                Rule::in(['add_only', 'manage_own', 'manage_dept', 'manage_all']),
            ],
            'scopes.*.member_scope' => ['required', 'string', Rule::in(['all', 'custom'])],
            'scopes.*.iam_user_ids' => 'sometimes|array',
            'scopes.*.iam_user_ids.*' => 'integer|min:1',
            'scopes.*.sort_order' => 'sometimes|integer|min:0',
        ]);

        $path = '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/publish';
        $r = $this->client($request)->put($this->companyUrl($path), $data);

        return response()->json($r->json(), $r->status());
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition
     * 透传 company-service：编辑器 / 系统设置预览读最新仪表盘 definition。
     */
    public function showDashboardDefinition(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/dashboard/definition'
        );
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/published
     * 透传 company-service：运行态读 form_publish 钉住的已发布 definition。
     */
    public function showDashboardPublished(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/dashboard/published'
        );
    }

    /**
     * POST /api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition
     * 透传 company-service：保存时 insert 新版本。
     */
    public function storeDashboardDefinition(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $path = '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/dashboard/definition';
        $r = $this->client($request)->post(
            $this->companyUrl($path),
            $request->json()->all()
        );

        return response()->json($r->json(), $r->status());
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition
     * 透传 company-service：编辑器 / 系统设置预览读最新聚合页 definition。
     */
    public function showAggregateDefinition(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        return $this->forwardGet(
            $request,
            '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/aggregate/definition'
        );
    }

    /**
     * POST /api/v1/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition
     * 透传 company-service：保存时 insert 新版本。
     */
    public function storeAggregateDefinition(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $path = '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/aggregate/definition';
        $r = $this->client($request)->post(
            $this->companyUrl($path),
            $request->json()->all()
        );

        return response()->json($r->json(), $r->status());
    }

    /**
     * 方案 B1 嵌套转发：POST /system-apps/{systemAppId}/columns/{id}/restore
     */
    public function restoreInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->restoreInternal($request, $systemAppId, $id);
    }

    private function restoreInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $path = $systemAppId > 0
            ? '/api/v1/system-apps/'.$systemAppId.'/columns/'.$id.'/restore'
            : '/api/v1/columns/'.$id.'/restore';

        $r = $this->client($request)->post($this->companyUrl($path));

        return response()->json($r->json(), $r->status());
    }

    private function denyUnlessDesignable(Request $request, int $systemAppId): ?JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        return $this->designable->authorize(
            (int) $request->attributes->get('company_id', 0),
            (int) $request->attributes->get('user_id', 0),
            $systemAppId
        );
    }

    private function forwardGet(Request $request, string $path): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $r = $this->client($request)->get($this->companyUrl($path));

        return response()->json($r->json(), $r->status());
    }

    private function ensureContext(Request $request): ?JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System columns API requires atomic.mode=remote.',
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
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        return Http::timeout(20)->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ]);
    }

    private function companyUrl(string $path): string
    {
        return rtrim((string) config('atomic.company_url'), '/').$path;
    }

    private function parseBool(mixed $v): bool
    {
        if ($v === null) {
            return false;
        }
        if (is_bool($v)) {
            return $v;
        }
        $s = strtolower((string) $v);

        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }
}
