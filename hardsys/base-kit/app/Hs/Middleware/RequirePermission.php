<?php

namespace App\Hs\Middleware;

use App\Hs\Hs;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 路由级权限点：`->middleware('hs.can:hazard.review')`，多个用 | 分隔表示任一即可。 */
final class RequirePermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $list = array_filter(explode('|', $permissions));
        foreach ($list as $p) {
            if (Hs::can($p)) {
                return $next($request);
            }
        }
        Hs::authorize((string) reset($list)); // 抛 403，消息带权限点中文名

        return $next($request);
    }
}
