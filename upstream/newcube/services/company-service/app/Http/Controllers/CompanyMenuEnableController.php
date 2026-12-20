<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Menus\MenuEnableService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 租户菜单启用：内部查询接口（供 backend 菜单组装）。
 */
class CompanyMenuEnableController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly MenuEnableService $menuEnable
    ) {}

    /**
     * GET /api/v1/internal/company-menu-enable
     * Header: X-Company-Id
     */
    public function index(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $items = $this->menuEnable->listItems($companyId, true);

        return response()->json([
            'company_id' => $companyId,
            'items' => $items,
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
            return response()->json(['message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"], 404);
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
