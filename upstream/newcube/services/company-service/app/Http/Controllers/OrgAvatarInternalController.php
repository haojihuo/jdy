<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Org\OrgMemberService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrgAvatarInternalController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly OrgMemberService $orgMembers,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService
    ) {}

    /**
     * GET /api/v1/internal/org/avatar?user_id=xxx
     * Header: X-Company-Id
     */
    public function show(Request $request): JsonResponse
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
            return response()->json(['message' => "\u{7528}\u{6237} ID \u{7f3a}\u{5c11}\u{6216}\u{65e0}\u{6548}"], 422);
        }

        $result = $this->orgMembers->getAvatarFileId($companyId, $userId);
        if ($result === null) {
            return response()->json(['message' => "\u{6210}\u{5458}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json($result);
    }

    /**
     * PATCH /api/v1/internal/org/avatar
     * Header: X-Company-Id
     * Body: { user_id: int, avatar_file_id: int }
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

        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'avatar_file_id' => 'required|integer|min:1',
        ]);

        $ok = $this->orgMembers->updateAvatarFileId(
            $companyId,
            (int) $data['user_id'],
            (int) $data['avatar_file_id']
        );

        if (! $ok) {
            return response()->json(['message' => "\u{6210}\u{5458}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json([
            'avatar_file_id' => (int) $data['avatar_file_id'],
        ]);
    }

    /**
     * @return int|JsonResponse
     */
    private function resolveCompanyId(Request $request): int|JsonResponse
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
}
