<?php

namespace App\Http\Middleware;

use App\Services\Tenant\TenantDatabaseGuard;
use Closure;
use Illuminate\Http\Request;

class EnsureTenantDatabaseReady
{
    public function __construct(
        private readonly TenantDatabaseGuard $guard
    ) {}

    /**
     * 在进入业务控制器前检查租户库是否就绪。
     *
     * 处理策略：
     * - pass=true  : 放行
     * - pass=false : 直接返回标准 JSON，避免控制器重复处理
     */
    public function handle(Request $request, Closure $next)
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $check = $this->guard->ensureReady($companyId);

        if (! $check['pass']) {
            return response()->json([
                'code' => $check['code'],
                'message' => $check['message'],
                'company_id' => $companyId,
                'data' => $check['data'] ?? null,
            ], (int) $check['http_status']);
        }

        // 供后续链路做调试和观测（比如响应头或日志打点）。
        $request->attributes->set('tenant_guard_code', $check['code']);

        return $next($request);
    }
}

