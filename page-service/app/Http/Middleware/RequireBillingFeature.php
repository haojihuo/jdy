<?php

namespace App\Http\Middleware;

use App\Support\Billing\BillingClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 套餐功能开关（契约 §3：f_custom_page / f_page_assist）。网关按路由前缀已经拦一道，这里是服务自己的底线：
 * 只拦写操作和花钱的操作（读照常，已有的页面照样能打开），关着回 billing 原文 403 FEATURE_NOT_IN_PLAN。
 * billing 问不到时放行（fail-open，与网关一致）。用法：->middleware('billing.feature:f_custom_page')
 */
class RequireBillingFeature
{
    public function __construct(private readonly BillingClient $billing) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $this->billing->feature((int) $request->attributes->get('company_id', 0), $feature, (int) $request->attributes->get('user_id', 0));
        }

        return $next($request);
    }
}
