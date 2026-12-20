<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-080 的可修部分）：设计器「选择数据」的两个数据源接口加应用授权。
 * 挂在 GET /api/v1/forms/designer/data-sources 和 /data-sources/display-fields 上。
 *
 * 原来只查有没有登录：任何成员都能列出任意应用的表单清单和字段定义。
 * 现在要求调用者对目标应用有访问权（在「可访问的应用」或「可搭建的应用」里）。
 * 不能只认「可搭建」：display-fields 在普通成员填表时也会调（选择数据弹窗要知道显示哪些列）。
 *
 * 字段级权限（能读一张表就能读它的全部字段）是功能缺口，需要产品方案，这里不解决。
 */
class Jdy2FormsDesignerSourceGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $next($request);
        }

        $systemId = (int) $request->input('system_id', 0);
        $definitionId = (int) $request->input('definition_id', 0);
        if ($definitionId > 0) {
            // 按定义查的：以定义真正所属的应用为准（请求里同时带的 system_id 不作数）
            $scope = Jdy2FormsGuardSupport::definitionScope($request, $definitionId);
            if ($scope instanceof JsonResponse) {
                return $scope;
            }
            $systemId = $scope['system_id'];
        }
        if ($systemId <= 0) {
            // 参数不全，控制器 / forms-service 会回 422
            return $next($request);
        }

        $allowed = Jdy2FormsGuardSupport::canAccessApp($request, $systemId);
        if ($allowed instanceof JsonResponse) {
            return $allowed;
        }
        if (! $allowed) {
            return Jdy2FormsGuardSupport::forbidden('无权访问该应用');
        }

        return $next($request);
    }
}
