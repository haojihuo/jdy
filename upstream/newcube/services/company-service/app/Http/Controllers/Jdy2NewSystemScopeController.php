<?php

namespace App\Http\Controllers;

use App\Domain\Menus\AdminPermService;
use App\Models\Tenant\AdminPermBuildScope;
use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupItem;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（P4）：只许搭指定系统的管理员新建系统后，把这个新系统加进他自己的可搭建范围。
 * 只给网关在「新建系统成功」之后调，网关没有对外开这个地址，编号取自刚建成功的返回，不取请求里的。
 *
 * 这里再核对一遍，编号传错也加不进别的系统：必须是他本人建的、刚建不到两分钟、而且没有任何权限组配过它。
 * 范围是按权限组存的，不是按人：只加进他所在的一个组（要有维护权限；成员最少的优先），同组的人也会看到这个系统。
 */
class Jdy2NewSystemScopeController extends Controller
{
    private const FRESH_SECONDS = 120;

    public function __invoke(Request $request, AdminPermService $perms, TenantConnectionManager $connections, int $id): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '缺少登录信息'], 422);
        }
        // 超管和「全部系统」返回 null，本来就看得到；空数组是没配范围或不是管理员，不替他开范围
        $scope = $perms->effectiveBuildScopeSystemIds($companyId, $userId);
        if ($scope === null || $scope === [] || in_array($id, $scope, true)) {
            return response()->json(['granted' => false]);
        }

        $connections->configureMysql($companyId);
        $groupId = DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->transaction(function () use ($companyId, $userId, $id): ?int {
            $app = SystemApp::query()->whereKey($id)->lockForUpdate()->first();
            if ($app === null || (int) $app->created_by_user_id !== $userId || $app->created_at === null
                || $app->created_at->lt(now()->subSeconds(self::FRESH_SECONDS))
                || AdminPermBuildScope::query()->where('company_id', $companyId)->where('system_app_id', $id)->exists()) {
                return null;
            }
            $groupId = $this->pickGroup($companyId, $userId);
            if ($groupId !== null) {
                AdminPermBuildScope::query()->create([
                    'company_id' => $companyId, 'group_id' => $groupId, 'scope_mode' => 'custom', 'system_app_id' => $id, 'column_id' => null,
                ]);
            }

            return $groupId;
        });
        Log::info('jdy2.new_system_scope', ['company_id' => $companyId, 'user_id' => $userId, 'system_id' => $id, 'group_id' => $groupId]);

        return $groupId === null
            ? response()->json(['message' => '只能把自己刚新建的系统加进自己的范围'], 403)
            : response()->json(['granted' => true, 'group_id' => $groupId]);
    }

    /** 他所在的、启用的、有维护权限的、范围是「设置系统」的组 */
    private function pickGroup(int $companyId, int $userId): ?int
    {
        $iamId = IamUser::query()->where('company_id', $companyId)->where('user_id', $userId)
            ->where('employment_status', IamUser::EMPLOYMENT_ACTIVE)->value('id');
        $mine = AdminPermGroupMember::query()->where('company_id', $companyId)->where('iam_user_id', (int) $iamId)->pluck('group_id');
        $edit = AdminPermGroupItem::query()->where('company_id', $companyId)->whereIn('group_id', $mine)
            ->where('perm_key', 'formDesignerMaintain')->where('access_level', 'edit')->pluck('group_id');

        $best = null;
        foreach (AdminPermGroup::query()->where('company_id', $companyId)->whereIn('id', $edit)->where('status', 1)->orderBy('id')->lockForUpdate()->get() as $group) {
            if (! AdminPermBuildScope::query()->where('group_id', $group->id)->where('scope_mode', 'custom')->exists()) {
                continue;
            }
            $members = AdminPermGroupMember::query()->where('group_id', $group->id)->count();
            if ($best === null || $members < $best[1]) {
                $best = [(int) $group->id, $members];
            }
        }

        return $best[0] ?? null;
    }
}
