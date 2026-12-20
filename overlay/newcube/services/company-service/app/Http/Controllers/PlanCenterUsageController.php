<?php

namespace App\Http\Controllers;

use App\Models\Tenant\IamUser;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * 套餐中心（jdy2 overlay 新增文件）：企业当前占用的套餐额度，只读。
 *
 *  GET /api/v1/internal/plan-center/usage    Header X-Company-Id
 *  返回 { company_id, usage: { max_super_admins, max_admins, max_employees, max_cube_systems } }
 *
 * 口径与上游配额校验一致：人数按 iam_user.permission_level 计（软删除不算、冻结仍占名额，
 * 同 CompanyRoleQuotaService），系统数按租户库 system_apps 计（同 CompanyCubeSystemQuotaService）。
 * 租户库不可用时对应项给 null，前端显示「—」，不让整页失败。
 */
class PlanCenterUsageController extends Controller
{
    public function show(Request $request, TenantConnectionManager $tenants): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', '0');
        if ($companyId <= 0) {
            return response()->json(['message' => 'X-Company-Id is required'], 422);
        }

        $usage = [
            'max_super_admins' => null,
            'max_admins' => null,
            'max_employees' => null,
            'max_cube_systems' => null,
        ];

        try {
            $tenants->configureMysql($companyId);

            $seats = IamUser::query()
                ->where('company_id', $companyId)
                ->selectRaw('permission_level, COUNT(*) AS c')
                ->groupBy('permission_level')
                ->pluck('c', 'permission_level');
            $usage['max_super_admins'] = (int) ($seats[IamUser::PERMISSION_SUPER_ADMIN] ?? 0);
            $usage['max_admins'] = (int) ($seats[IamUser::PERMISSION_ADMIN] ?? 0);
            $usage['max_employees'] = (int) ($seats[IamUser::PERMISSION_EMPLOYEE] ?? 0);

            $usage['max_cube_systems'] = (int) SystemApp::query()->count();
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['company_id' => $companyId, 'usage' => $usage]);
    }
}
