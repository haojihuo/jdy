<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\SystemApps\SystemAppService;
use App\Domain\SystemColumns\SystemColumnDeletionBlockedException;
use App\Domain\SystemColumns\SystemColumnService;
use App\Domain\SystemColumns\SystemColumnVersionConflictException;
use App\Models\Tenant\SystemColumn;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 租户库栏目接口（分组 + 真实栏目共表）。
 *
 * 协议沿用 system-apps：X-Company-Id（必填）、X-User-Id（写接口必填）。
 */
class SystemColumnsController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly SystemAppService $systemApps,
        private readonly SystemColumnService $systemColumns
    ) {}

    public function tree(Request $request, int $systemAppId): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        if ($this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        return response()->json($this->systemColumns->tree($systemAppId));
    }

    public function index(Request $request, int $systemAppId): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        if ($this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        return response()->json($this->systemColumns->listFlat($systemAppId));
    }

    public function store(Request $request, int $systemAppId): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        if ($this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        $data = $request->validate([
            'node_type' => ['required', 'string', Rule::in(SystemColumn::TYPES)],
            'name' => 'sometimes|nullable|string|max:100',
            'parent_id' => 'sometimes|nullable|integer|min:1',
            'client_node_id' => 'sometimes|nullable|string|max:64',
            'code' => 'prohibited',
            'id' => 'prohibited',
        ]);

        try {
            $created = $this->systemColumns->create($systemAppId, $data, $userId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($created, 201);
    }

    public function rename(Request $request, int $id): JsonResponse
    {
        return $this->renameInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套路由：/system-apps/{systemAppId}/columns/{id}/name
     * 隔离模式下用 systemAppId 定位应用表；同时校验栏目归属。
     */
    public function renameInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->renameInternal($request, $systemAppId, $id);
    }

    private function renameInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        if ($systemAppId > 0 && $this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        $data = $request->validate([
            'name' => 'required|string|max:100',
            'version' => 'sometimes|nullable|integer|min:1',
        ]);

        try {
            $updated = $this->systemColumns->rename(
                $id,
                (string) $data['name'],
                isset($data['version']) ? (int) $data['version'] : null,
                $userId,
                $systemAppId
            );
        } catch (SystemColumnVersionConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($updated);
    }

    public function move(Request $request, int $id): JsonResponse
    {
        return $this->moveInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套路由：/system-apps/{systemAppId}/columns/{id}/move
     */
    public function moveInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->moveInternal($request, $systemAppId, $id);
    }

    private function moveInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        if ($systemAppId > 0 && $this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        $data = $request->validate([
            'parent_id' => 'sometimes|nullable|integer|min:1',
            'prev_id' => 'sometimes|nullable|integer|min:1',
            'next_id' => 'sometimes|nullable|integer|min:1',
            'version' => 'sometimes|nullable|integer|min:1',
        ]);

        try {
            $updated = $this->systemColumns->move(
                $id,
                isset($data['parent_id']) ? (int) $data['parent_id'] : null,
                isset($data['prev_id']) ? (int) $data['prev_id'] : null,
                isset($data['next_id']) ? (int) $data['next_id'] : null,
                isset($data['version']) ? (int) $data['version'] : null,
                $userId,
                $systemAppId
            );
        } catch (SystemColumnVersionConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($updated);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->destroyInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套路由：DELETE /system-apps/{systemAppId}/columns/{id}
     */
    public function destroyInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->destroyInternal($request, $systemAppId, $id);
    }

    private function destroyInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        if ($systemAppId > 0 && $this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        $cascade = $this->parseBool($request->query('cascade')) || $this->parseBool($request->input('cascade'));

        try {
            $deleted = $this->systemColumns->softDelete($id, $cascade, $userId, $systemAppId);
        } catch (SystemColumnDeletionBlockedException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'cascade_required' => true,
            ], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($deleted);
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        return $this->restoreInternal($request, 0, $id);
    }

    /**
     * 方案 B1 嵌套路由：POST /system-apps/{systemAppId}/columns/{id}/restore
     */
    public function restoreInApp(Request $request, int $systemAppId, int $id): JsonResponse
    {
        return $this->restoreInternal($request, $systemAppId, $id);
    }

    private function restoreInternal(Request $request, int $systemAppId, int $id): JsonResponse
    {
        $resolved = $this->prepareTenant($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $userId = $this->resolveUserId($request);
        if ($userId instanceof JsonResponse) {
            return $userId;
        }

        if ($systemAppId > 0 && $this->systemApps->find($systemAppId) === null) {
            return \Newcube\Nacos\Api\ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        try {
            $restored = $this->systemColumns->restore($id, $userId, $systemAppId);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($restored);
    }

    private function prepareTenant(Request $request): JsonResponse|true
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $company = $this->companies->getById($companyId);
        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }
        if (($company->provision_status ?? '') !== 'ready') {
            return response()->json([
                'message' => "\u{8be5}\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{5c1a}\u{672a}\u{5c31}\u{7eea}",
                'provision_status' => $company->provision_status,
            ], 409);
        }

        try {
            $this->tenantMysqlMigrationService->ensureSchema($companyId);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{521d}\u{59cb}\u{5316}\u{5931}\u{8d25}",
                'error' => $e->getMessage(),
            ], 500);
        }

        return true;
    }

    private function resolveCompanyId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-Company-Id');
        if ($raw === null || $raw === '') {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }
        $id = (int) $raw;
        if ($id <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{4f01}\u{4e1a} ID \u{65e0}\u{6548}"], 422);
        }

        return $id;
    }

    private function resolveUserId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-User-Id');
        if ($raw === null || $raw === '') {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }
        $id = (int) $raw;
        if ($id <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{7528}\u{6237} ID \u{65e0}\u{6548}"], 422);
        }

        return $id;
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
