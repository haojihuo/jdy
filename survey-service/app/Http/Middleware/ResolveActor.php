<?php

namespace App\Http\Middleware;

use App\Survey\PlatformProbe;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 把「谁在操作」算出来挂到 request：等级（super_admin / admin / employee）决定能管全部问卷还是只管自己建的。
 * 等级问 company-service（带缓存）；问不到就当 employee，权限只会更小。
 */
class ResolveActor
{
    public function __construct(private readonly PlatformProbe $probe) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        $level = $this->probe->permissionLevel($companyId, $userId);
        $request->attributes->set('level', $level);
        $request->attributes->set('is_admin', in_array($level, ['super_admin', 'admin'], true));

        return $next($request);
    }
}
