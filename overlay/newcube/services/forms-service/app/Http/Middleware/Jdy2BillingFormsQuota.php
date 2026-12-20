<?php

namespace App\Http\Middleware;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\FormsQuota;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：表单记录数、单系统表单数的拦截（契约 §3 max_records、max_forms_per_system）。
 * 由 Jdy2BillingServiceProvider 按路径挂到：
 *   POST /api/v1/forms/instances              新增记录
 *   POST /api/v1/forms/designer/definitions   保存表单定义（只有这个 column 第一次保存才算新建表单）
 *
 * 为什么放中间件而不是 Service：上游控制器对 store() 抛出的任何异常都 catch (\Throwable) 转 500，
 * billing 的 402 从 Service 里抛出来会被吞掉。中间件在控制器之前，拒绝时直接回 billing 的状态码和 body。
 * billing 没配置 / 不可用时一律放行（上游本来就没有这两项限制）。
 */
class Jdy2BillingFormsQuota
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId > 0 && $request->isMethod('POST')) {
            $userId = (int) $request->headers->get('X-User-Id', 0);
            $path = trim($request->path(), '/');
            try {
                if ($path === 'api/v1/forms/instances') {
                    FormsQuota::checkNewRecord($companyId, $userId);
                } elseif ($path === 'api/v1/forms/designer/definitions') {
                    FormsQuota::checkNewForm($companyId, (int) $request->input('system_id', 0), (int) $request->input('column_id', 0), $userId);
                }
            } catch (BillingDenied $e) {
                return $e->render();
            }
        }

        return $next($request);
    }
}
