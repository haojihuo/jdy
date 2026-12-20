<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Weixin\WeixinArticleService;
use App\Domain\Weixin\WeixinBroadcastCapabilityService;
use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Admin APIs for WeChat OA articles (message / publish).
 */
class WeixinArticleController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly WeixinArticleService $articles,
        private readonly WeixinBroadcastCapabilityService $broadcastCapability,
    ) {}

    /**
     * GET /api/v1/weixin/articles?biz_type=message|publish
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

        try {
            $bizType = (string) $request->query('biz_type', '');
            $keyword = $request->query('keyword');
            $page = (int) $request->query('page', 1);
            $pageSize = (int) $request->query('page_size', 15);
            $sortBy = (string) $request->query('sort_by', 'updated_at');
            $sortOrder = (string) $request->query('sort_order', 'desc');

            return response()->json($this->articles->list(
                $bizType,
                is_string($keyword) ? $keyword : '',
                $page,
                $pageSize,
                $sortBy,
                $sortOrder,
            ));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * POST /api/v1/weixin/articles
     */
    public function store(Request $request): JsonResponse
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
            return response()->json($this->articles->create($request->all()), 201);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * PUT /api/v1/weixin/articles/{id}
     */
    public function update(Request $request, int $id): JsonResponse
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
            return response()->json($this->articles->update($id, $request->all()));
        } catch (ValidationException $e) {
            $status = array_key_exists('id', $e->errors()) ? 404 : 422;

            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
                'errors' => $e->errors(),
            ], $status);
        }
    }

    /**
     * DELETE /api/v1/weixin/articles/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $bizType = $request->query('biz_type');
        try {
            $this->articles->delete($id, is_string($bizType) && $bizType !== '' ? $bizType : null);

            return response()->json(['message' => 'ok']);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Not found',
                'errors' => $e->errors(),
            ], 404);
        }
    }

    /**
     * GET /api/v1/weixin/broadcast-capability?probe=0|1
     */
    public function broadcastCapability(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $probeRaw = $request->query('probe', '0');
        $probe = filter_var($probeRaw, FILTER_VALIDATE_BOOLEAN)
            || $probeRaw === '1'
            || $probeRaw === 1;

        try {
            return response()->json($this->broadcastCapability->get($companyId, $probe));
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * POST /api/v1/weixin/articles/{id}/broadcast — mass send to all followers (message only).
     */
    public function broadcast(Request $request, int $id): JsonResponse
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
            return response()->json($this->articles->broadcastToAll($companyId, $id));
        } catch (ValidationException $e) {
            $status = array_key_exists('id', $e->errors()) ? 404 : 422;

            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
                'errors' => $e->errors(),
            ], $status);
        }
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
