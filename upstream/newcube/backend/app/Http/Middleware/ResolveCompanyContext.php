<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class ResolveCompanyContext
{
    /**
     * 从登录态或请求头提取 company_id，并写入 request attributes。
     *
     * 说明：
     * - 该中间件只做“解析上下文”，不做是否可放行的判定。
     * - 真正的“租户库就绪校验”在 EnsureTenantDatabaseReady 中执行。
     */
    public function handle(Request $request, Closure $next)
    {
        $source = (string) config('tenant.company_id_source', 'both');
        $headerName = (string) config('tenant.company_id_header', 'X-Company-Id');

        $companyId = $this->resolveCompanyId($request, $source, $headerName);

        // 后续中间件/控制器可通过该属性读取统一 company_id。
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('company_id_source', $source);

        return $next($request);
    }

    /**
     * 提取公司 ID。
     * 支持 auth/header/both 三种策略，默认 both（先 auth，后 header 兜底）。
     */
    private function resolveCompanyId(Request $request, string $source, string $headerName): int
    {
        if ($source === 'auth') {
            return $this->fromAuth($request);
        }

        if ($source === 'header') {
            return $this->fromHeader($request, $headerName);
        }

        $fromAuth = $this->fromAuth($request);
        if ($fromAuth > 0) {
            return $fromAuth;
        }

        return $this->fromHeader($request, $headerName);
    }

    /**
     * 从登录态用户解析 company_id。
     */
    private function fromAuth(Request $request): int
    {
        $user = $request->user();
        if ($user === null) {
            return 0;
        }

        $companyId = $user->company_id ?? null;

        return is_numeric($companyId) ? (int) $companyId : 0;
    }

    /**
     * 从请求头解析 company_id。
     */
    private function fromHeader(Request $request, string $headerName): int
    {
        $value = $request->headers->get($headerName);

        return is_numeric($value) ? (int) $value : 0;
    }
}

