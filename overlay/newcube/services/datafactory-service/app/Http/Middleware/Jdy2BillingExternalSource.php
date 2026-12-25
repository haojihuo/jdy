<?php

namespace App\Http\Middleware;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\ExternalSource;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件：外部数据源的拦截，由 Jdy2BillingServiceProvider 按路径挂到已有 POST 路由上（URIS）。
 * 测试连接：已经有连接的企业要改连接，得让它测；一条都没有的只可能是想新建，拦住。
 */
class Jdy2BillingExternalSource
{
    public const URIS = [
        'api/v1/file-import/upload',
        'api/v1/file-import/{jobId}/parse',
        'api/v1/file-import/{jobId}/confirm',
        'api/v1/connections',
        'api/v1/connections/test',
        'api/v1/datasets/database',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return $next($request); // 缺企业头由后面的中间件回 400
        }
        try {
            if ($request->route()?->uri() !== 'api/v1/connections/test' || ! ExternalSource::hasConnection($companyId)) {
                ExternalSource::guard($companyId, (int) ($request->headers->get('X-Operator-Id') ?: $request->headers->get('X-User-Id', 0)));
            }
        } catch (BillingDenied $e) {
            return $e->render();
        }

        return $next($request);
    }
}
