<?php

namespace App\SitePartnerKit\Http\Middleware;

use App\SitePartnerKit\Support\KitJson;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** J7 SITE_PARTNER_KIT_ENABLED=false → 工作台 / 内部接口 503（已安装的区块 / 主题照常渲染，不经过这里） */
class RequireKitEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('site_kit.enabled', true)) {
            return KitJson::fail('SITE_KIT_DISABLED', '服务商素材工具已关闭', 503);
        }

        return $next($request);
    }
}
