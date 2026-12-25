<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\SystemApps\CubeSystemQuotaExceededException;
use App\Domain\SystemApps\SystemAppDeletionBlockedException;
use App\Domain\SystemApps\SystemAppService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;
use RuntimeException;

class SystemAppsController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly SystemAppService $systemApps
    ) {}

    public function index(Request $request): JsonResponse
    {
        $resolved = $this->resolveCompanyId($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantResponse = $this->prepareTenantContext($resolved);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $keyword = $request->query('keyword');
        $items = $this->systemApps->list(is_string($keyword) ? $keyword : null);
        $items = collect(\App\Domain\SystemApps\Jdy2Close\SystemLifecycle::pick($items, $request->query('state'))); // jdy2-close: state filter

        return response()->json($items->values());
    }

    public function show(int $id, Request $request): JsonResponse
    {
        $resolved = $this->resolveCompanyId($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantResponse = $this->prepareTenantContext($resolved);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $app = $this->systemApps->find($id);
        if ($app === null) {
            return ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        return response()->json($app);
    }

    public function store(Request $request): JsonResponse
    {
        $resolved = $this->resolveCompanyId($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantResponse = $this->prepareTenantContext($resolved);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $creatorId = $this->resolveCreatorUserId($request);
        if ($creatorId instanceof JsonResponse) {
            return $creatorId;
        }

        $data = $request->validate([
            'name' => 'required|string|max:50',
            'icon' => 'sometimes|nullable|string|max:512',
            'code' => 'prohibited',
        ]);

        try {
            $created = $this->systemApps->create($data, $creatorId, $resolved);
        } catch (CubeSystemQuotaExceededException $e) {
            return response()->json([
                'code' => 'PLAN_CUBE_SYSTEM_QUOTA_EXCEEDED',
                'message' => $e->getMessage(),
                'used' => $e->used,
                'limit' => $e->limit,
            ], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($created, 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $resolved = $this->resolveCompanyId($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantResponse = $this->prepareTenantContext($resolved);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'name' => 'required|string|max:50',
            'icon' => 'sometimes|nullable|string|max:512',
            'code' => 'prohibited',
        ]);

        $updated = $this->systemApps->update($id, $data);
        if ($updated === null) {
            return ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        return response()->json($updated);
    }

    public function destroy(int $id, Request $request): JsonResponse
    {
        $resolved = $this->resolveCompanyId($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        $tenantResponse = $this->prepareTenantContext($resolved);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        try {
            $deletedFormColumnIds = $this->systemApps->deleteWithFormColumnIds($id);
        } catch (SystemAppDeletionBlockedException $e) {
            return response()->json([
                'code' => 'SYSTEM_APP_HAS_COLUMN_DATA',
                'message' => $e->getMessage(),
            ], 409);
        }

        if ($deletedFormColumnIds === null) {
            return ApiError::json('SYSTEM_APP_NOT_FOUND', 'common.system_app_not_found', 404);
        }

        return response()->json([
            'id' => $id,
            'deleted' => true,
            'deleted_form_column_ids' => $deletedFormColumnIds,
        ]);
    }

    private function resolveCreatorUserId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-User-Id');
        if ($raw === null || $raw === '') {
            return ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $id = (int) $raw;
        if ($id <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{7528}\u{6237} ID \u{65e0}\u{6548}"], 422);
        }

        return $id;
    }

    private function resolveCompanyId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-Company-Id');
        if ($raw === null || $raw === '') {
            return ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $id = (int) $raw;
        if ($id <= 0) {
            return response()->json(['message' => "\u{8bf7}\u{6c42}\u{5934}\u{4f01}\u{4e1a} ID \u{65e0}\u{6548}"], 422);
        }

        return $id;
    }

    /**
     * 配置租户连接、补齐租户库表结构；校验公司已存在且租户库已就绪。
     */
    private function prepareTenantContext(int $companyId): ?JsonResponse
    {
        $company = $this->companies->getById($companyId);
        if ($company === null) {
            return ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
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

        return null;
    }
}
