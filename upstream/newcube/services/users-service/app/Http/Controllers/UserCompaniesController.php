<?php

namespace App\Http\Controllers;

use App\Domain\Users\UserCompanyMemberStatusService;
use App\Domain\Users\UserCompanyMembershipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 用户-企业成员关系（服务间调用）。
 */
class UserCompaniesController extends Controller
{
    public function __construct(
        private readonly UserCompanyMembershipService $memberships,
        private readonly UserCompanyMemberStatusService $memberStatus
    ) {}

    public function ensure(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'company_id' => 'required|integer|min:1',
            'permission_level' => 'sometimes|nullable|string|in:super_admin,admin,employee',
        ]);

        $membership = $this->memberships->ensureActiveMembership(
            (int) $data['user_id'],
            (int) $data['company_id'],
            isset($data['permission_level']) ? (string) $data['permission_level'] : null
        );

        return response()->json([
            'user_id' => (int) $membership->user_id,
            'company_id' => (int) $membership->company_id,
            'member_status' => (string) $membership->member_status,
            'permission_level' => (string) $membership->permission_level,
        ]);
    }

    public function ensureBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'items' => 'required|array|min:1|max:300',
            'items.*.user_id' => 'required|integer|min:1',
            'items.*.permission_level' => 'sometimes|nullable|string|in:super_admin,admin,employee',
        ]);

        return response()->json([
            'items' => $this->memberships->ensureMany((int) $data['company_id'], $data['items']),
        ]);
    }

    public function updateMemberStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'company_id' => 'required|integer|min:1',
            'member_status' => 'required|string|in:active,frozen',
            'operator_user_id' => 'sometimes|integer|min:1',
        ]);

        $result = $this->memberStatus->updateForCompanyMember(
            (int) $data['user_id'],
            (int) $data['company_id'],
            (string) $data['member_status'],
            isset($data['operator_user_id']) ? (int) $data['operator_user_id'] : null
        );

        return response()->json($result);
    }

    /**
     * PATCH /api/v1/user-companies/permission-level
     * 同步租户 iam_user.permission_level → user_companies.permission_level。
     */
    public function updatePermissionLevel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'company_id' => 'required|integer|min:1',
            'permission_level' => 'required|string|in:super_admin,admin,employee',
        ]);

        $result = $this->memberships->syncPermissionLevel(
            (int) $data['user_id'],
            (int) $data['company_id'],
            (string) $data['permission_level']
        );

        return response()->json($result);
    }
}
