<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Weixin\WeixinPushService;
use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Admin APIs for WeChat OA message push tasks.
 */
class WeixinPushController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly WeixinPushService $pushes,
    ) {}

    /**
     * GET /api/v1/weixin/push-recipients
     */
    public function recipients(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $limit = (int) $request->query('limit', 200);
        $keyword = $request->query('keyword');

        return response()->json([
            'items' => $this->pushes->listRecipients(
                $limit,
                is_string($keyword) ? $keyword : ''
            ),
        ]);
    }

    /**
     * GET /api/v1/weixin/pushes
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

        $keyword = $request->query('keyword');
        $page = (int) $request->query('page', 1);
        $pageSize = (int) $request->query('page_size', 15);
        $sortBy = (string) $request->query('sort_by', 'updated_at');
        $sortOrder = (string) $request->query('sort_order', 'desc');

        return response()->json($this->pushes->list(
            is_string($keyword) ? $keyword : '',
            $page,
            $pageSize,
            $sortBy,
            $sortOrder,
        ));
    }

    /**
     * POST /api/v1/weixin/pushes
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
            return response()->json($this->pushes->createAndDispatch($companyId, $request->all()), 201);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }
    }

    /**
     * PUT /api/v1/weixin/pushes/{id}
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
            return response()->json($this->pushes->update($id, $request->all()));
        } catch (ValidationException $e) {
            $status = array_key_exists('id', $e->errors()) ? 404 : 422;

            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Invalid request',
                'errors' => $e->errors(),
            ], $status);
        }
    }

    /**
     * DELETE /api/v1/weixin/pushes/{id}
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

        try {
            $this->pushes->delete($id);

            return response()->json(['message' => 'ok']);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? 'Not found',
                'errors' => $e->errors(),
            ], 404);
        }
    }

    /**
     * POST /api/v1/weixin/pushes/{id}/send
     */
    public function send(Request $request, int $id): JsonResponse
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
            return response()->json($this->pushes->dispatchAgain($companyId, $id));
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
