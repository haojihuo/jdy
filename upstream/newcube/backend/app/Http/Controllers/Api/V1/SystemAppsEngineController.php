<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnsureTenantDatabaseReady;
use App\Services\SystemApps\DeletedFormPushTaskStopper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 系统应用（租户库）：网关转发至 company-service。
 *
 * 依赖中间件 {@see AuthenticateWithUsersServiceToken} 写入 company_id / user_id，
 * 以及 {@see EnsureTenantDatabaseReady} 确保租户库就绪。
 */
class SystemAppsEngineController extends Controller
{
    public function __construct(private readonly DeletedFormPushTaskStopper $pushTaskStopper) {}

    public function index(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $query = [];
        $keyword = $request->query('keyword');
        if (is_string($keyword) && $keyword !== '') {
            $query['keyword'] = $keyword;
        }

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps', $query);

        return response()->json($r->json(), $r->status());
    }

    /**
     * GET /api/v1/system-apps/accessible — 当前用户 CUBE 可见业务系统。
     */
    public function accessible(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/accessible');

        return response()->json($r->json(), $r->status());
    }

    /**
     * GET /api/v1/system-apps/designable — 当前用户表单设计器可搭建系统（build_scope）。
     */
    public function designable(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/designable');

        return response()->json($r->json(), $r->status());
    }

    /**
     * GET /api/v1/system-apps/{systemAppId}/access-members
     */
    public function accessMembers(Request $request, int $systemAppId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $url = rtrim((string) config('atomic.company_url'), '/')
            .'/api/v1/system-apps/'.$systemAppId.'/access-members';

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get($url);

        return response()->json($r->json(), $r->status());
    }

    /**
     * PUT /api/v1/system-apps/{systemAppId}/access-members
     */
    public function replaceAccessMembers(Request $request, int $systemAppId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $data = $request->validate([
            'iam_user_ids' => 'present|array',
            'iam_user_ids.*' => 'integer|min:1',
        ]);

        $url = rtrim((string) config('atomic.company_url'), '/')
            .'/api/v1/system-apps/'.$systemAppId.'/access-members';

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->put($url, $data);

        return response()->json($r->json(), $r->status());
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$id;

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->get($url);

        return response()->json($r->json(), $r->status());
    }

    public function store(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $data = $request->validate([
            'name' => 'required|string|max:50',
            'icon' => 'sometimes|nullable|string|max:512',
            'code' => 'prohibited',
        ]);

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->post(rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps', $data);

        return response()->json($r->json(), $r->status());
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $data = $request->validate([
            'name' => 'required|string|max:50',
            'icon' => 'sometimes|nullable|string|max:512',
            'code' => 'prohibited',
        ]);

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$id;

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->put($url, $data);

        return response()->json($r->json(), $r->status());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'System apps API requires atomic.mode=remote.',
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

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/system-apps/'.$id;

        $r = Http::timeout(20)
            ->withHeaders([
                'X-Company-Id' => (string) $companyId,
                'X-User-Id' => (string) $userId,
            ])
            ->delete($url);

        $deleted = $r->json();
        if ($r->successful() && is_array($deleted)) {
            $formColumnIds = array_map('intval', (array) ($deleted['deleted_form_column_ids'] ?? []));
            if ($formColumnIds !== []) {
                $deleted['push_task_stop'] = $this->pushTaskStopper->stop(
                    $companyId,
                    $id,
                    $formColumnIds,
                    (string) $request->bearerToken()
                );
            }
        }

        return response()->json($deleted, $r->status());
    }
}
