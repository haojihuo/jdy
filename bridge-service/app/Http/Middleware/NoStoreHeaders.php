<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 所有响应：不缓存、不带 Referer（落地页 URL 里有 ticket，302 Location 也不能被中间缓存）。
 */
class NoStoreHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // 落地页允许被普惠智巡的页面 iframe 嵌入（它的「进入」是 iframe 打开）；其余路由一律只允许同源
        $ancestors = trim((string) config('bridge.frame_ancestors', ''));
        if ($ancestors !== '' && $request->is('sso/landing', 'sso/landing/*')) {
            $response->headers->remove('X-Frame-Options');
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self' ".$ancestors);
        } else {
            $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        return $response;
    }
}
