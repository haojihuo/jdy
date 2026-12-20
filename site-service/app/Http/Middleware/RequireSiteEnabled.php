<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** SITE_ENABLED=false：企业端 / 公开接口 / 预览一律 503（平台端照常，方便排查） */
class RequireSiteEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('site.enabled', true)) {
            return response()->json(['code' => 'SITE_DISABLED', 'message' => '企业官网功能暂时关闭', 'data' => null], 503, [], JSON_UNESCAPED_UNICODE);
        }

        return $next($request);
    }
}
