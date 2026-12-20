<?php

namespace App\CustomerStats;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * W3 客户统计（product/22 §1 W3）新增文件：customer-stats 路由专用口令检查。
 *
 * X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（config customer_stats.token = .env JDY2_CUSTOMER_STATS_TOKEN），
 * 不再认本服务原有的内部口令 / 网关口令（网关转发时会自动附带它们，FD3 P0：转发路径一旦能穿越就能借它跨企业读统计）。
 * 一律强制验：口令没配置也拒绝（fail-closed），不受任何「先带后验」开关影响。调用方只有 custops-service。
 */
class RequireStatsToken
{
    private const HEADER = 'X-Customer-Stats-Token';

    private const CONFIG = 'customer_stats.token';

    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config(self::CONFIG, ''));
        $given = (string) $request->headers->get(self::HEADER, '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return StatsApi::error('INTERNAL_TOKEN_INVALID', '只接受内部服务调用', 403);
        }

        return $next($request);
    }
}
