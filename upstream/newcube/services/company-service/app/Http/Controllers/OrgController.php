<?php

namespace App\Http\Controllers;

use App\Domain\Companies\CompanyInfoService;
use App\Domain\Org\OrgMemberImportExportService;
use App\Domain\Org\OrgMemberConflictException;
use App\Domain\Org\OrgMemberNotFoundException;
use App\Domain\Org\OrgMemberQuotaExceededException;
use App\Domain\Org\OrgMemberService;
use App\Domain\Org\OrgDeptConflictException;
use App\Domain\Org\OrgDeptNotFoundException;
use App\Domain\Org\OrgDeptService;
use App\Domain\Org\OrgTransferService;
use App\Domain\Menus\MemberMenuGrantService;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 内部组织 HTTP 入口（P0-2 部门树，P0-3 成员，P0-5 转岗记录）。
 */
class OrgController extends Controller
{
    public function __construct(
        private readonly CompanyInfoService $companies,
        private readonly TenantMysqlMigrationService $tenantMysqlMigrationService,
        private readonly OrgDeptService $orgDepts,
        private readonly OrgMemberService $orgMembers,
        private readonly OrgTransferService $orgTransfers,
        private readonly OrgMemberImportExportService $orgMemberImportExport,
        private readonly MemberMenuGrantService $memberMenuGrants,
    ) {}

    public function deptTree(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $includeMemberCount = filter_var(
            $request->query('include_member_count', false),
            FILTER_VALIDATE_BOOLEAN
        );
        $manageFields = $this->viewerCanManageOrg($request, $companyId);

        $tree = $this->orgDepts->tree($companyId, $includeMemberCount && $manageFields, $manageFields);

        return response()->json(['items' => $tree]);
    }

    public function storeDept(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $data = $request->validate([
            'parent_id' => 'sometimes|nullable|integer|min:1',
            'name' => 'required|string|max:128',
            'sort_order' => 'sometimes|integer|min:0',
        ]);

        try {
            $created = $this->orgDepts->create(
                $companyId,
                isset($data['parent_id']) ? (int) $data['parent_id'] : null,
                $data['name'],
                (int) ($data['sort_order'] ?? 0)
            );
        } catch (OrgDeptConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($created, 201);
    }

    public function updateDept(int $id, Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $data = $request->validate([
            'name' => 'sometimes|string|max:128',
            'sort_order' => 'sometimes|integer|min:0',
            'status' => 'sometimes|integer|in:0,1',
        ]);

        try {
            $updated = $this->orgDepts->update($companyId, $id, $data);
        } catch (OrgDeptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgDeptConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($updated);
    }

    public function moveDept(int $id, Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $data = $request->validate([
            'parent_id' => 'sometimes|nullable|integer|min:1',
            'sort_order' => 'sometimes|integer|min:0',
        ]);

        try {
            $moved = $this->orgDepts->move($companyId, $id, $data);
        } catch (OrgDeptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgDeptConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($moved);
    }

    public function destroyDept(int $id, Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        try {
            $this->orgDepts->delete($companyId, $id);
        } catch (OrgDeptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgDeptConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }

    public function indexMembers(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $deptId = $request->query('dept_id');
        $keyword = $request->query('keyword');
        $permissionLevel = $request->query('permission_level');
        $page = (int) $request->query('page', 1);
        $pageSize = (int) $request->query('page_size', 20);

        $result = $this->orgMembers->paginate(
            $companyId,
            is_numeric($deptId) ? (int) $deptId : null,
            is_string($keyword) ? $keyword : null,
            is_string($permissionLevel) ? $permissionLevel : null,
            $page,
            $pageSize,
            $this->viewerCanManageOrg($request, $companyId)
        );

        return response()->json($result);
    }

    public function memberStats(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $deptId = $request->query('dept_id');
        $keyword = $request->query('keyword');
        $permissionLevel = $request->query('permission_level');

        $stats = $this->orgMembers->stats(
            $companyId,
            is_numeric($deptId) ? (int) $deptId : null,
            is_string($keyword) ? $keyword : null,
            is_string($permissionLevel) ? $permissionLevel : null
        );

        return response()->json($stats);
    }

    public function exportMembers(Request $request): StreamedResponse|JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $deptId = $request->query('dept_id');
        $keyword = $request->query('keyword');
        $permissionLevel = $request->query('permission_level');

        $export = $this->orgMemberImportExport->buildExportCsv(
            $companyId,
            is_numeric($deptId) ? (int) $deptId : null,
            is_string($keyword) ? $keyword : null,
            is_string($permissionLevel) ? $permissionLevel : null
        );

        return response()->streamDownload(
            static function () use ($export): void {
                echo $export['content'];
            },
            $export['filename'],
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function importMemberTemplate(Request $request): StreamedResponse|JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $content = $this->orgMemberImportExport->buildTemplateCsv();

        return response()->streamDownload(
            static function () use ($content): void {
                echo $content;
            },
            'org-members-import-template.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function importMembers(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $operatorUserId = $this->requireOrgManager($request, $companyId);
        if ($operatorUserId instanceof JsonResponse) {
            return $operatorUserId;
        }

        $data = $request->validate([
            'rows' => 'required|array|min:1|max:300',
        ], [
            'rows.max' => "\u{5355}\u{6B21}\u{6700}\u{591A}\u{5BFC}\u{5165} 300 \u{6761}\u{6570}\u{636E}\u{FF0C}\u{8BF7}\u{5C06}\u{6587}\u{4EF6}\u{62C6}\u{5206}\u{540E}\u{5206}\u{591A}\u{6B21}\u{5BFC}\u{5165}\u{3002}",
        ]);

        try {
            $result = $this->orgMemberImportExport->importRows(
                $companyId,
                $operatorUserId,
                $data['rows']
            );
        } catch (OrgMemberConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($result);
    }

    public function showMember(int $iamUserId, Request $request): JsonResponse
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
            $detail = $this->orgMembers->findDetail(
                $companyId,
                $iamUserId,
                $this->viewerCanManageOrg($request, $companyId)
            );
        } catch (OrgMemberNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($detail);
    }

    public function storeMember(Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $operatorUserId = $this->requireOrgManager($request, $companyId);
        if ($operatorUserId instanceof JsonResponse) {
            return $operatorUserId;
        }

        $data = $request->validate([
            'mobile' => 'required|string|max:20',
            'display_name' => 'required|string|max:64',
            'employee_no' => 'sometimes|nullable|string|max:32',
            'email' => 'sometimes|nullable|email|max:128',
            'permission_level' => 'required|string|in:super_admin,admin,employee',
            'dept_id' => 'required_without:departments|integer|min:1',
            'is_dept_head' => 'sometimes|boolean',
            'primary_dept_id' => 'sometimes|integer|min:1',
            'departments' => 'required_without:dept_id|array|min:1',
            'departments.*.dept_id' => 'required|integer|min:1',
            'departments.*.is_dept_head' => 'sometimes|boolean',
        ]);

        try {
            $created = $this->orgMembers->create($companyId, $operatorUserId, $data);
        } catch (OrgDeptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgMemberQuotaExceededException $e) {
            return response()->json([
                'code' => 'PLAN_ROLE_QUOTA_EXCEEDED',
                'message' => $e->getMessage(),
                'role' => $e->role,
                'used' => $e->used,
                'limit' => $e->limit,
            ], 409);
        } catch (OrgMemberConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($created, 201);
    }

    public function updateMember(int $iamUserId, Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $operatorUserId = $this->requireOrgManager($request, $companyId);
        if ($operatorUserId instanceof JsonResponse) {
            return $operatorUserId;
        }

        $data = $request->validate([
            'mobile' => [
                'sometimes',
                'string',
                'max:20',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'display_name' => 'sometimes|string|max:64',
            'employee_no' => 'sometimes|nullable|string|max:32',
            'email' => 'sometimes|nullable|email|max:128',
            'permission_level' => 'sometimes|string|in:super_admin,admin,employee',
            'member_status' => 'sometimes|string|in:active,frozen',
            'primary_dept_id' => 'sometimes|integer|min:1',
            'departments' => 'sometimes|array|min:1',
            'departments.*.dept_id' => 'required|integer|min:1',
            'departments.*.is_dept_head' => 'sometimes|boolean',
            'transfer_reason' => 'sometimes|nullable|string|max:255',
            'transfer_remark' => 'sometimes|nullable|string|max:500',
            'effective_at' => 'sometimes|nullable|date',
        ]);

        try {
            $updated = $this->orgMembers->update($companyId, $iamUserId, $data, $operatorUserId);
        } catch (OrgMemberNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgDeptNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgMemberQuotaExceededException $e) {
            return response()->json([
                'code' => 'PLAN_ROLE_QUOTA_EXCEEDED',
                'message' => $e->getMessage(),
                'role' => $e->role,
                'used' => $e->used,
                'limit' => $e->limit,
            ], 409);
        } catch (OrgMemberConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($updated);
    }

    public function memberTransfers(int $iamUserId, Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        $page = (int) $request->query('page', 1);
        $pageSize = (int) $request->query('page_size', 20);

        try {
            $result = $this->orgTransfers->listByMember($companyId, $iamUserId, $page, $pageSize);
        } catch (OrgMemberNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        return response()->json($result);
    }

    public function destroyMember(int $iamUserId, Request $request): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        $manager = $this->requireOrgManager($request, $companyId);
        if ($manager instanceof JsonResponse) {
            return $manager;
        }

        try {
            $this->orgMembers->remove($companyId, $iamUserId);
        } catch (OrgMemberNotFoundException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (OrgMemberConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }

    /**
     * 服务间调用：按平台 user_id 读取租户内成员档案摘要。
     *
     * GET /api/v1/org/internal/platform-users/{userId}/profile
     * Header: X-Company-Id
     */
    public function platformUserProfile(Request $request, int $userId): JsonResponse
    {
        $companyId = $this->resolveCompanyId($request);
        if ($companyId instanceof JsonResponse) {
            return $companyId;
        }

        $tenantResponse = $this->prepareTenantContext($companyId);
        if ($tenantResponse !== null) {
            return $tenantResponse;
        }

        if ($userId <= 0) {
            return response()->json(['message' => "\u{7528}\u{6237} ID \u{65e0}\u{6548}"], 422);
        }

        $profile = $this->orgMembers->platformUserProfile($companyId, $userId);
        if ($profile === null) {
            return response()->json(['message' => "\u{6210}\u{5458}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json($profile);
    }

    /**
     * 组织写操作：超级管理员，或具备 internalOrg=edit 的管理员。
     *
     * @return JsonResponse|int
     */
    private function viewerCanManageOrg(Request $request, int $companyId): bool
    {
        $operatorUserId = $this->resolveOperatorUserId($request);
        if ($operatorUserId instanceof JsonResponse) {
            return false;
        }

        return $this->memberMenuGrants->canManageGrants($companyId, $operatorUserId);
    }

    private function requireOrgManager(Request $request, int $companyId): JsonResponse|int
    {
        $operatorUserId = $this->resolveOperatorUserId($request);
        if ($operatorUserId instanceof JsonResponse) {
            return $operatorUserId;
        }

        if ($this->memberMenuGrants->canManageGrants($companyId, $operatorUserId)) {
            return $operatorUserId;
        }

        return response()->json([
            'message' => "\u{6CA1}\u{6709}\u{7EC4}\u{7EC7}\u{6210}\u{5458}\u{7BA1}\u{7406}\u{6743}\u{9650}",
        ], 403);
    }

    private function resolveOperatorUserId(Request $request): JsonResponse|int
    {
        $raw = $request->header('X-User-Id');
        if ($raw === null || $raw === '') {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);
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
}
