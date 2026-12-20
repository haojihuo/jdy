<?php

namespace App\Http\Middleware;

use App\Site\Models\Site;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 企业端：取「当前登录企业」的站点放进 $request->attributes->get('site')；没有 → 404 SITE_NOT_FOUND。站点只按网关给的企业号取。 */
class ResolveSite
{
    public function handle(Request $request, Closure $next): Response
    {
        $site = Site::query()->where('company_id', (int) $request->attributes->get('company_id', 0))->first();
        if ($site === null) {
            return response()->json(['code' => 'SITE_NOT_FOUND', 'message' => '还没有开通官网', 'data' => ['can_create' => true]], 404, [], JSON_UNESCAPED_UNICODE);
        }
        $request->attributes->set('site', $site);

        return $next($request);
    }
}
