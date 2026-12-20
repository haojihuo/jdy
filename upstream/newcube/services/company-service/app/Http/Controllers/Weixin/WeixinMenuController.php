<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Weixin\WeixinMenuService;
use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Admin APIs for WeChat OA custom menu (tenant DB + WeChat menu/create).
 */
class WeixinMenuController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly WeixinMenuService $menus,
    ) {}

    /**
     * GET /api/v1/weixin/menus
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

        return response()->json(['items' => $this->menus->getTree()]);
    }

    /**
     * PUT /api/v1/weixin/menus
     */
    public function update(Request $request): JsonResponse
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
            return response()->json(['items' => $this->menus->saveTree($this->extractItems($request))]);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * POST /api/v1/weixin/menus/publish
     */
    public function publish(Request $request): JsonResponse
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
            return response()->json($this->menus->publishTree($companyId, $this->extractItems($request)));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractItems(Request $request): array
    {
        $items = $request->input('items', []);
        if (! is_array($items)) {
            return [];
        }

        /** @var list<array<string, mixed>> $list */
        $list = array_values(array_filter($items, 'is_array'));

        return $list;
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

    private function validationError(ValidationException $e): JsonResponse
    {
        return response()->json([
            'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
            'errors' => $e->errors(),
        ], 422);
    }
}
