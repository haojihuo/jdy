<?php

namespace App\Modules\CustomerStats\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W3 客户统计的口令检查（X3 / 契约 23 E4 新增文件，替换原来挂的 market.internal（X-Market-Internal-Token））。
 * X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（config customer_stats.token = .env JDY2_CUSTOMER_STATS_TOKEN），
 * 不再认本服务原有的内部口令 / 网关口令（网关转发时会自动附带它们，FD3 P0：转发路径一旦能穿越就能借它跨企业读统计）。
 * 一律强制验：口令没配置也拒绝（fail-closed），不受任何「先带后验」开关影响。调用方只有 custops-service。
 */
class RequireStatsToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('customer_stats.token', ''));
        $given = (string) $request->headers->get('X-Customer-Stats-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_INVALID', 'message' => '只接受客户中心服务调用', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }

        return $next($request);
    }
}
