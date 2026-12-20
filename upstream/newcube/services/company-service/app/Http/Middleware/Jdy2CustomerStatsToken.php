<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（W3 客户统计；X3 / 契约 23 E4 改为独立统计口令）：customer-stats 路由专用口令检查。
 *
 * 只认 X-Customer-Stats-Token = .env JDY2_CUSTOMER_STATS_TOKEN（apply-overlay.sh 从 jdy2.conf 写入）。这把口令只有 custops 与各源服务持有，
 * 网关不持有、出站时还会剥掉这个头；不再认网关转发时会自动附带的 X-Internal-Service-Token（FD3 P0：转发路径一旦能穿越，就能借它跨企业读统计）。
 * 一律强制验：口令没配置也拒绝（fail-closed），不随 INTERNAL_TOKEN_ENFORCE 开关放行。调用方只有 custops-service。
 */
class Jdy2CustomerStatsToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jdy2_customer_stats.stats_token', '');
        $given = (string) $request->headers->get('X-Customer-Stats-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_INVALID', 'message' => '统计口令无效', 'data' => null], 403);
        }

        return $next($request);
    }
}
