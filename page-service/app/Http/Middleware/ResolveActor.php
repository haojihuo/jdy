<?php

namespace App\Http\Middleware;

use App\Page\Platform\CompanyClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 把操作人的等级（super_admin / admin / employee）挂到 request。
 * 等级问 company-service（带缓存）；问不到按 employee 算，权限只会更小。
 * 建页面、存版本、发布要管理员（还要有这个系统的设计权限）；看页面、取数不看等级，看的是「能不能打开这个栏目」。
 */
class ResolveActor
{
    public function __construct(private readonly CompanyClient $company) {}

    public function handle(Request $request, Closure $next): Response
    {
        $level = $this->company->permissionLevel((int) $request->attributes->get('user_id', 0));
        $request->attributes->set('level', $level);
        $request->attributes->set('is_admin', in_array($level, ['super_admin', 'admin'], true));

        return $next($request);
    }
}
