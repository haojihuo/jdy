<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 财务权限（D8）。super 参数 = 只有超级管理员（改设置、申请试用） */
class RequireFinance
{
    public function handle(Request $request, Closure $next, string $level = 'finance'): Response
    {
        if ($level === 'super') {
            if ($request->attributes->get('role') !== 'super_admin') {
                return Api::fail('FINANCE_FORBIDDEN', '只有企业超级管理员能做这个操作', 403);
            }
        } elseif (! $request->attributes->get('finance')) {
            return Api::fail('FINANCE_FORBIDDEN', '没有财务权限', 403);
        }

        return $next($request);
    }
}
