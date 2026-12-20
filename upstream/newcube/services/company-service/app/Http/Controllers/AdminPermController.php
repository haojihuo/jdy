<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Menus\AdminPermService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * 管理员权限配置 HTTP 入口。
 */
class AdminPermController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly AdminPermService $adminPerm
    ) {}

    public function indexGroups(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $domain = (string) $request->query('domain', '');
        try {
            $items = $this->adminPerm->listGroups($companyId, $domain);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['items' => $items]);
    }

    public function storeGroup(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'domain' => 'required|string|in:cloud,basic',
            'name' => 'required|string|max:64',
        ]);

        $createdBy = (int) $request->header('X-User-Id', 0);
        try {
            $group = $this->adminPerm->createGroup(
                $companyId,
                (string) $data['domain'],
                (string) $data['name'],
                $createdBy > 0 ? $createdBy : null
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($group, 201);
    }

    public function showGroup(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        try {
            return response()->json($this->adminPerm->getGroupDetail($companyId, $id));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function updateGroup(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'name' => 'sometimes|string|max:64',
            'sort_order' => 'sometimes|integer|min:0',
            'status' => 'sometimes|integer|in:0,1',
        ]);

        try {
            return response()->json($this->adminPerm->updateGroup($companyId, $id, $data));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    public function destroyGroup(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        try {
            $this->adminPerm->deleteGroup($companyId, $id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json(['ok' => true]);
    }

    public function replaceMembers(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'iam_user_ids' => 'present|array',
            'iam_user_ids.*' => 'integer|min:1',
        ]);

        try {
            $this->adminPerm->replaceMembers($companyId, $id, $data['iam_user_ids'] ?? []);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($this->adminPerm->getGroupDetail($companyId, $id));
    }

    public function replaceItems(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'items' => 'present|array',
            'items.*.perm_key' => 'required|string|max:64',
            'items.*.access_level' => 'required|string|in:none,view,edit',
        ]);

        try {
            $this->adminPerm->replaceItems($companyId, $id, $data['items'] ?? []);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($this->adminPerm->getGroupDetail($companyId, $id));
    }

    public function replaceBuildScope(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $data = $request->validate([
            'scope_mode' => 'required|string|in:all,custom',
            'scopes' => 'sometimes|array',
            'scopes.*.system_app_id' => 'required_with:scopes|integer|min:1',
            'scopes.*.column_id' => 'nullable|integer|min:1',
        ]);

        try {
            $this->adminPerm->replaceBuildScopes(
                $companyId,
                $id,
                (string) $data['scope_mode'],
                $data['scopes'] ?? []
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($this->adminPerm->getGroupDetail($companyId, $id));
    }

    /**
     * GET /api/v1/internal/admin-perm/effective?user_id=
     */
    public function effective(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $userId = (int) $request->query('user_id', 0);
        if ($userId <= 0) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{7528}\u{6237} ID"], 422);
        }

        $payload = $this->adminPerm->effectiveForPlatformUser($companyId, $userId);

        return response()->json([
            'company_id' => $companyId,
            'user_id' => $userId,
            'permission_level' => $payload['permission_level'],
            'perm_keys' => $payload['perm_keys'],
        ]);
    }

    private function resolveCompanyId(Request $request): int|JsonResponse
    {
        $raw = $request->header('X-Company-Id', $request->query('company_id'));
        $companyId = (int) $raw;
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        return $companyId;
    }

    private function prepareTenantContext(int $companyId): ?JsonResponse
    {
        $company = $this->companies->getById($companyId);
        if ($company === null) {
            return \Newcube\Nacos\Api\ApiError::json('COMPANY_NOT_FOUND', 'api.company_not_found', 404);
        }

        if (($company->provision_status ?? '') !== 'ready') {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{5c1a}\u{672a}\u{5c31}\u{7eea}",
                'provision_status' => $company->provision_status,
            ], 409);
        }

        $this->tenantMysqlMigrationService->ensureSchema($companyId);

        return null;
    }
}
