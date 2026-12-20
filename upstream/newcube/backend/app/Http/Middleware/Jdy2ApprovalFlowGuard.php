<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-021）：审批流模板接口的权限检查。挂在 /api/v1/approval-flows* 的全部路由上。
 *
 * 原来网关只查有没有登录就原样转发，workflow-service 也只读企业号、用户号：
 * 企业内任何成员都能把任意流程表单的审批流改成自己审批、删节点、启用旧版本或删除模板。
 * 对比表单定义的保存，是要过「表单设计器维护权限 + 该应用在可搭建范围内」两道检查的。
 *
 * 现在：
 *   - 写接口（保存、新增版本、启用、删除）：要有表单设计器维护权限，并且该应用在调用者的可搭建范围内；
 *   - 读接口（版本列表、当前版本、版本详情）：要对该应用有访问权（可访问或可搭建）。
 *     不要求可搭建，是因为数据管理页打开新增界面时会读一次版本列表。
 *
 * 所有这些路由的 system_id 本来就是必填；缺了由控制器回 422。
 */
class Jdy2ApprovalFlowGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        $systemId = (int) $request->input('system_id', 0);
        if ($companyId <= 0 || $userId <= 0 || $systemId <= 0) {
            return $next($request);
        }

        if ($request->isMethodSafe()) {
            $allowed = Jdy2FormsGuardSupport::canAccessApp($request, $systemId);
            if ($allowed instanceof JsonResponse) {
                return $allowed;
            }

            return $allowed ? $next($request) : Jdy2FormsGuardSupport::forbidden('无权访问该应用');
        }

        if (! Jdy2FormsGuardSupport::hasDesignerMaintain($request)) {
            return Jdy2FormsGuardSupport::forbidden('没有表单设计器维护权限');
        }
        $allowed = Jdy2FormsGuardSupport::canDesignApp($request, $systemId);
        if ($allowed instanceof JsonResponse) {
            return $allowed;
        }

        return $allowed ? $next($request) : Jdy2FormsGuardSupport::forbidden('该应用不在表单设计器可用范围内');
    }
}
