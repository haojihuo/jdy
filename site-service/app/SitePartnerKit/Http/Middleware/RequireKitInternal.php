<?php

namespace App\SitePartnerKit\Http\Middleware;

use App\SitePartnerKit\Support\KitJson;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部接口 /api/v1/internal/site/kit/*（Q1 调；网关不转发 /api/v1/internal/*）：
 * X-Internal-Service-Token = INTERNAL_SERVICE_TOKEN（jdy2.conf JDY2_INTERNAL_SERVICE_TOKEN）。口令没配 → 一律拒绝。
 * 浏览器经网关来的请求带 X-Site-Gateway-Token 而不是这把口令，进不来。
 */
class RequireKitInternal
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('site_kit.internal_token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return KitJson::fail('SITE_KIT_FORBIDDEN', '内部口令不对', 403);
        }
        $len = (int) $request->headers->get('Content-Length', 0);
        if ($len > (int) config('site_kit.max_request_bytes', 8 * 1024 * 1024)) {
            return KitJson::fail('KIT_TOO_LARGE', '请求体太大', 413);
        }
        $request->attributes->set('kit_caller', mb_substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string) $request->headers->get('X-Service-Name', '')) ?? '', 0, 48));

        return $next($request);
    }
}
