<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\SystemApps\SysAppAccessService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/**
 * 业务系统访问成员（系统管理页 + CUBE 可见列表）。
 */
class SysAppAccessController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly SysAppAccessService $access
    ) {}

    /**
     * GET /api/v1/system-apps/{systemAppId}/access-members
     * 只读列表：超管 / systemConfig=edit，或对该系统具备表单设计器 build_scope。
     * （发布弹窗选人候选池需要 designable 只读，不应要求系统管理写权限）
     */
    public function indexMembers(Request $request, int $systemAppId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $auth = $this->authorizeReadMembers($request, $companyId, $systemAppId);
        if ($auth !== null) {
            return $auth;
        }

        try {
            $items = $this->access->listMembers($companyId, $systemAppId);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json(['items' => $items]);
    }

    /**
     * PUT /api/v1/system-apps/{systemAppId}/access-members
     */
    public function replaceMembers(Request $request, int $systemAppId): JsonResponse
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
            'iam_user_ids' => 'present|array',
            'iam_user_ids.*' => 'integer|min:1',
        ]);

        $platformUserId = (int) $request->header('X-User-Id', 0);

        try {
            $this->access->replaceMembers(
                $companyId,
                $systemAppId,
                $data['iam_user_ids'] ?? [],
                $platformUserId > 0 ? $platformUserId : null
            );
            $items = $this->access->listMembers($companyId, $systemAppId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json(['items' => $items]);
    }

    /**
     * GET /api/v1/system-apps/accessible
     * 当前登录用户可在 CUBE 下看到的业务系统。
     */
    public function accessible(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $items = $this->access->listAccessibleSystemApps($companyId, $platformUserId);

        return response()->json($items);
    }

    /**
     * GET /api/v1/system-apps/designable
     * 当前登录用户在「表单设计器（build_scope）」下可搭建的业务系统。
     */
    public function designable(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $items = $this->access->listDesignableSystemApps($companyId, $platformUserId);

        return response()->json($items);
    }

    private function authorizeManage(Request $request, int $companyId): ?JsonResponse
    {
        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        if (! $this->access->canManageAccess($companyId, $platformUserId)) {
            return \Newcube\Nacos\Api\ApiError::json('FORBIDDEN', 'api.forbidden', 403);
        }

        return null;
    }

    /**
     * GET 访问成员：维护权限，或对该系统具备表单设计器 build_scope（只读）。
     */
    private function authorizeReadMembers(Request $request, int $companyId, int $systemAppId): ?JsonResponse
    {
        $platformUserId = (int) $request->header('X-User-Id', 0);
        if ($platformUserId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
        }

        if ($this->access->canManageAccess($companyId, $platformUserId)) {
            return null;
        }

        $apps = $this->access->listDesignableSystemApps($companyId, $platformUserId);
        foreach ($apps as $app) {
            $id = is_object($app) ? (int) ($app->id ?? 0) : (int) ($app['id'] ?? 0);
            if ($id === $systemAppId) {
                return null;
            }
        }

        return \Newcube\Nacos\Api\ApiError::json('FORBIDDEN', 'api.forbidden', 403);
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
