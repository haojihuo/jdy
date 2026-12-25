<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Jdy2FormsGuardSupport;
use App\Http\Middleware\Jdy2OpsPerm;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\OpsDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay（XL，RG-1 / RG-3）：不经过网关的服务（二维码、消息中心）拿登录人自己的凭证来问「他能管什么」。
 *
 *   GET /api/v1/auth/manage-scope?for=qr|push    头 Authorization（登录人的）
 *
 * 只回答本人在当前企业里的范围，和网关自己的守卫用同一套数据（Jdy2FormsGuardSupport）。问不到就回 502，由调用方拒绝，不放行。
 * 委托、代客查看的凭证不在各自的放行清单里，走到这里已经被拒。
 */
class Jdy2ManageScopeController extends Controller
{
    /** 平台「推送消息」菜单只下发给平台超管（super_admin_only）；运营角色里只有「查看」这一个权限点 */
    private const PUSH_VIEW = 'ops:content:push:view';

    public function show(Request $request): JsonResponse
    {
        $for = (string) $request->query('for', '');
        if (! in_array($for, ['qr', 'push'], true)) {
            return response()->json(['message' => 'for 只能是 qr 或 push'], 422);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['message' => '请先选择企业'], 403);
        }
        $super = GatewayIdentity::isSuperAdmin($companyId, $userId);
        $out = ['company_id' => $companyId, 'user_id' => $userId, 'super' => $super, 'design_ids' => []];
        if (! $super) {
            $ids = Jdy2FormsGuardSupport::designableAppIds($request);
            if ($ids instanceof JsonResponse) {
                return $ids;
            }
            $out['design_ids'] = $ids;
        }

        if ($for === 'qr') {
            $enter = $super ? [] : Jdy2FormsGuardSupport::enterableAppIds($request);
            if ($enter instanceof JsonResponse) {
                return $enter;
            }

            return response()->json($out + ['enter_ids' => $enter, 'maintain' => $super || ! (bool) config('jdy2_dataplane.manage_need_maintain', false) || Jdy2FormsGuardSupport::hasDesignerMaintain($request)]);
        }

        return response()->json($out + [
            'message_push' => $super || (GatewayIdentity::isCompanyAdmin($request) && $this->hasMenu($companyId, $userId, 'basic-settings_message-push')),
            'platform' => $this->platform($request, $companyId, $userId, $super),
        ]);
    }

    /** @return array{read: bool, write: bool} */
    private function platform(Request $request, int $companyId, int $userId, bool $super): array
    {
        if (GatewayIdentity::isPlatformCompany($companyId, $userId) !== true) {
            return ['read' => false, 'write' => false];
        }
        if ((string) config('jdy2_ops.enforce', 'shadow') === 'off') {
            return ['read' => $super, 'write' => $super];
        }
        $staff = OpsDirectory::resolve($request);
        $read = $staff !== null && Jdy2OpsPerm::decide($staff, self::PUSH_VIEW) === null;
        if ((string) config('jdy2_ops.enforce', 'shadow') !== 'on') {
            return ['read' => $super || $read, 'write' => $super];
        }

        // 员工权限强制以后：停用、没登记的员工，哪怕还挂着平台超管也不行
        return ['read' => $read, 'write' => $super && $read];
    }

    private function hasMenu(int $companyId, int $userId, string $routeKey): bool
    {
        $stack = app(MenuAssemblyService::class)->assembleForCompany($companyId, $userId);
        while ($stack !== []) {
            $node = array_pop($stack);
            if (! is_array($node)) {
                continue;
            }
            if ((string) ($node['routeKey'] ?? $node['route_key'] ?? '') === $routeKey) {
                return true;
            }
            foreach ((array) ($node['children'] ?? []) as $child) {
                $stack[] = $child;
            }
        }

        return false;
    }
}
