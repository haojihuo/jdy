<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：普通员工读系统列表 / 系统详情，只给他能进入的。
 *
 * 上游 GET /system-apps 不分身份回全企业的系统，带名称和创建人；GET /system-apps/{id} 同样。
 * 管理员照旧：系统管理、权限配置、审批流程、推送设置这些后台页要用完整列表。
 * 员工端（电脑和手机的侧栏、首页、官网）用的是 /system-apps/accessible，本来就只有能进入的，不受影响。
 */
class Jdy2SystemListScope
{
    public function handle(Request $request, Closure $next): Response
    {
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if (config('atomic.mode') !== 'remote' || $companyId <= 0 || $userId <= 0 || GatewayIdentity::isCompanyAdmin($request)
            || is_array($request->attributes->get(Jdy2DelegationGuard::ATTR))) { // 委托会话：委托守卫已按范围裁过
            return $next($request);
        }

        $id = (int) $request->route('id', 0);
        if ($id > 0) {
            $allowed = Jdy2FormsGuardSupport::canAccessApp($request, $id);
            if ($allowed === true) {
                return $next($request);
            }

            // 和「没有这个系统」回一样的话，免得拿编号试出来
            return $allowed instanceof JsonResponse
                ? $allowed
                : response()->json(['code' => 'SYSTEM_APP_NOT_FOUND', 'message' => '系统不存在，或您没有进入它的权限'], 404);
        }

        $ids = Jdy2FormsGuardSupport::enterableAppIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        $response = $next($request);
        $rows = $response instanceof JsonResponse ? $response->getData(true) : null;
        if ($response->getStatusCode() === 200 && is_array($rows)) {
            $response->setData(array_values(array_filter(
                $rows,
                static fn ($row): bool => is_array($row) && in_array((int) ($row['id'] ?? 0), $ids, true),
            )));
        }

        return $response;
    }
}
