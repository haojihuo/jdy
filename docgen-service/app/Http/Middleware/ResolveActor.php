<?php

namespace App\Http\Middleware;

use App\Docgen\Platform\CompanyClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 把操作人的等级（super_admin / admin / employee）挂到 request。
 * 等级问 company-service（带缓存）；问不到按 employee 算，权限只会更小。
 * 配规则、作废关系要管理员；生成、看关联单据不看等级，看的是对具体栏目的数据权限。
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
