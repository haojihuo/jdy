<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Weixin\WeixinMemberBindService;
use App\Http\Controllers\Controller;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Internal APIs for weixin_member_bind, called by users-service.
 * Auth: service-to-service (no Bearer token), company context via X-Company-Id header.
 */
class WeixinMemberBindInternalController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMigration,
        private readonly WeixinMemberBindService $binds,
    ) {}

    /**
     * GET /api/v1/internal/weixin-member-bind/find-by-openid?openid=xxx
     */
    public function findByOpenid(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $openid = trim((string) $request->query('openid', ''));
        if ($openid === '') {
            return response()->json(['message' => "\u{7f3a}\u{5c11} openid"], 422);
        }

        $tenantError = $this->prepareTenant($companyId);
        if ($tenantError !== null) {
            return $tenantError;
        }

        $result = $this->binds->findByOpenid($openid);
        if ($result === null) {
            return response()->json(['message' => "\u{672a}\u{627e}\u{5230}\u{7ed1}\u{5b9a}"], 404);
        }

        return response()->json($result);
    }

    /**
     * POST /api/v1/internal/weixin-member-bind/bind
     * Body: { user_id, openid, unionid? }
     */
    public function bind(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'openid' => 'required|string|max:128',
            'unionid' => 'sometimes|nullable|string|max:128',
        ]);

        $tenantError = $this->prepareTenant($companyId);
        if ($tenantError !== null) {
            return $tenantError;
        }

        try {
            $result = $this->binds->bindUserByOpenid(
                $companyId,
                (int) $data['user_id'],
                (string) $data['openid'],
                isset($data['unionid']) ? (string) $data['unionid'] : null,
            );

            return response()->json($result);
        } catch (ValidationException $e) {
            return response()->json([
                'message' => collect($e->errors())->flatten()->first() ?? "\u{7ed1}\u{5b9a}\u{5931}\u{8d25}",
                'errors' => $e->errors(),
            ], 422);
        }
    }

    private function resolveCompanyId(Request $request): int|JsonResponse
    {
        $raw = $request->header('X-Company-Id', $request->query('company_id'));
        $id = (int) $raw;
        if ($id <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        return $id;
    }

    private function prepareTenant(int $companyId): ?JsonResponse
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
            $this->tenantMigration->ensureSchema($companyId);
        } catch (Throwable $e) {
            return response()->json([
                'message' => "\u{4f01}\u{4e1a}\u{6570}\u{636e}\u{5e93}\u{521d}\u{59cb}\u{5316}\u{5931}\u{8d25}",
                'error' => $e->getMessage(),
            ], 500);
        }

        return null;
    }
}
