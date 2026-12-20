<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2-market: MG —— 应用市场内部口（installer-service 调用）的入口检查。overlay 新增文件。
 *
 * 顺序和理由：
 *   1. 带反代头（X-Forwarded-For / X-Real-IP / Forwarded）→ 404：这些口只给本机的 installer 直连，
 *      经 nginx / 网关转进来的一律当不存在（不暴露「这里有个口，只是口令不对」）。
 *   2. 服务端没配口令 → 403 MARKET_TOKEN_NOT_CONFIGURED：没配就是关着，不是放行。
 *   3. 口令不对 → 403 FORBIDDEN（hash_equals 常量时间比较）。
 *   4. 缺 X-Company-Id 或不是正整数 → 422。企业只认这个可信头，请求体 / 查询串里的 company_id 一概不用，
 *      写进 request attributes（market_company_id / market_user_id）给控制器取。
 */
class MarketInternalToken
{
    private const PROXY_HEADERS = ['X-Forwarded-For', 'X-Real-IP', 'Forwarded'];

    public function handle(Request $request, Closure $next): Response
    {
        foreach (self::PROXY_HEADERS as $h) {
            if ($request->headers->has($h)) {
                return response()->json(['code' => 'NOT_FOUND', 'message' => 'not found', 'data' => null], 404);
            }
        }

        $expected = (string) config('jdy2_market.token', '');
        if ($expected === '') {
            return response()->json(['code' => 'MARKET_TOKEN_NOT_CONFIGURED', 'message' => 'market internal token is not configured', 'data' => null], 403);
        }
        $given = (string) $request->headers->get('X-Market-Internal-Token', '');
        if ($given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'market internal token mismatch', 'data' => null], 403);
        }

        $cid = trim((string) $request->headers->get('X-Company-Id', ''));
        if ($cid === '' || ! ctype_digit($cid) || (int) $cid <= 0) {
            return response()->json([
                'code' => 'VALIDATION_FAILED',
                'message' => 'X-Company-Id is required',
                'data' => ['errors' => ['X-Company-Id' => ['required, positive integer']]],
            ], 422);
        }
        $uid = trim((string) $request->headers->get('X-User-Id', ''));

        $request->attributes->set('market_company_id', (int) $cid);
        $request->attributes->set('market_user_id', ctype_digit($uid) ? (int) $uid : 0);
        $request->attributes->set('market_service_name', substr((string) $request->headers->get('X-Service-Name', ''), 0, 64));

        return $next($request);
    }
}
