<?php

namespace App\Http\Middleware;

use App\Platform\PlatformProbe;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 新建 / 部署 / 配置写死系统：限企业超管与管理员（用户决定：企业超管 + 「写死系统管理」权限；第 1 批先按平台管理员等级）。
 */
class RequireCompanyAdmin
{
    public function __construct(private readonly PlatformProbe $probe) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->attributes->get('company_id');
        $userId = (int) $request->attributes->get('user_id');
        $m = $this->probe->member($companyId, $userId);
        if (! in_array($m['level'], ['super_admin', 'admin'], true)) {
            return response()->json(['code' => 'HS_FORBIDDEN', 'message' => '只有企业超管 / 管理员可以管理写死系统'], 403);
        }
        $request->attributes->set('member', $m);

        return $next($request);
    }
}
