<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * 联调用：为表单设计器保存链路注入模拟登录用户（含 company_id），便于 ResolveCompanyContext 从 auth 取值。
 *
 * 仅当 config tenant.mock_designer_user_enabled 为 true 时生效；关闭时不改任何认证状态。
 */
class MockDesignerAuth
{
    public function handle(Request $request, Closure $next)
    {
        if (! config('tenant.mock_designer_user_enabled')) {
            return $next($request);
        }

        $user = new GenericUser([
            'id' => (int) config('tenant.mock_designer_user_id', 5),
            'name' => 'MockDesigner',
            'email' => 'mock-designer@local.test',
            'company_id' => (int) config('tenant.mock_designer_company_id', 1),
        ]);

        Auth::guard('web')->setUser($user);

        return $next($request);
    }
}
