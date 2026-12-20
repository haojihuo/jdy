<?php

namespace App\Market\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 市场口口令：X-Installer-Internal-Token 必须等于 INSTALLER_MARKET_TOKEN（与 W1 / G 的 INSTALLER_INTERNAL_TOKEN 分开，市场口只认这一把）。
 * 没配置一律拒绝（fail-closed）。
 */
final class RequireMarketToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('installer_market.token', '');
        $given = (string) $request->headers->get('X-Installer-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => '需要市场内部口令', 'data' => null], 403);
        }

        return $next($request);
    }
}
