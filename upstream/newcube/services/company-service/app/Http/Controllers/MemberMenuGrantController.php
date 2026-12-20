<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Menus\MemberMenuGrantService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * 员工侧栏菜单授权 HTTP 入口。
 */
class MemberMenuGrantController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly MemberMenuGrantService $grants
    ) {}

    /**
     * GET /api/v1/member-menu-grants/catalog
     */
    public function catalog(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $auth = $this->authorizeManage($request, $companyId);
        if ($auth !== null) {
            return $auth;
        }

        return response()->json(['items' => $this->grants->listAssignableCatalog()]);
    }

    /**
     * GET /api/v1/member-menu-grants/{iamUserId}
     */
    public function show(Request $request, int $iamUserId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $auth = $this->authorizeManage($request, $companyId);
        if ($auth !== null) {
            return $auth;
        }

        try {
            $routeKeys = $this->grants->listGrantedRouteKeys($companyId, $iamUserId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json([
            'iam_user_id' => $iamUserId,
            'route_keys' => $routeKeys,
        ]);
    }

    /**
     * PUT /api/v1/member-menu-grants/{iamUserId}
     */
    public function replace(Request $request, int $iamUserId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $auth = $this->authorizeManage($request, $companyId);
        if ($auth !== null) {
            return $auth;
        }

        $data = $request->validate([
            'route_keys' => 'present|array',
            'route_keys.*' => 'string|max:128',
        ]);

        $platformUserId = (int) $request->header('X-User-Id', 0);

        try {
            $routeKeys = $this->grants->replaceGrants(
                $companyId,
                $iamUserId,
                $data['route_keys'] ?? [],
                $platformUserId > 0 ? $platformUserId : null
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json([
            'iam_user_id' => $iamUserId,
            'route_keys' => $routeKeys,
        ]);
    }

    /**
     * GET /api/v1/internal/member-menu-grants/effective?user_id=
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

        $routeKeys = $this->grants->effectiveRouteKeysForPlatformUser($companyId, $userId);

        return response()->json([
            'company_id' => $companyId,
            'user_id' => $userId,
            'route_keys' => $routeKeys,
        ]);
    }

    private function authorizeManage(Request $request, int $companyId): ?JsonResponse
    {
        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        if (! $this->grants->canManageGrants($companyId, $platformUserId)) {
            return response()->json(['message' => 'forbidden: internalOrg edit required'], 403);
        }

        return null;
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
            return response()->json(['message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        if (($company->provision_status ?? '') !== 'ready') {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{5c1a}\u{672a}\u{5c31}\u{7eea}",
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
