<?php

namespace App\Http\Middleware;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\ReportQuota;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（应用商店用量自检）：报表张数的拦截，由 Jdy2BillingServiceProvider 按路径挂上（URIS）。
 * 放中间件的原因同 forms-service 的 Jdy2BillingFormsQuota：控制器会把异常转成别的状态码。
 */
class Jdy2BillingReportQuota
{
    public const URIS = [
        'api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/definition',
        'api/v1/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition',
        'api/v1/system-apps/{systemAppId}/columns/{id}/restore',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) ($request->header('X-Company-Id') ?: $request->query('company_id', 0)); // 与控制器取企业号的顺序一致
        $columnId = (int) ($request->route('columnId') ?? $request->route('id'));
        if ($companyId <= 0 || $columnId <= 0) {
            return $next($request);
        }
        try {
            return ReportQuota::guard($companyId, (int) $request->route('systemAppId'), $columnId, (int) $request->header('X-User-Id', 0), fn (): Response => $next($request));
        } catch (BillingDenied $e) {
            return $e->render();
        }
    }
}
