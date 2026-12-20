<?php

namespace App\Http\Middleware;

use App\Support\Billing\BillingClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 套餐功能点 f_website（H2；口径同 page-service RequireBillingFeature）：只拦写（GET 照常），
 * 平台企业 / 计费总开关关 / 不接计费 / billing 问不到 = 放行；关着回 billing 原文 403 FEATURE_NOT_IN_PLAN。
 * 用法：->middleware('site.feature')（缺省 f_website）
 */
class RequireSiteFeature
{
    public function __construct(private readonly BillingClient $billing) {}

    public function handle(Request $request, Closure $next, string $feature = 'f_website'): Response
    {
        if (! in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $this->billing->feature((int) $request->attributes->get('company_id', 0), $feature, (int) $request->attributes->get('user_id', 0));
        }

        return $next($request);
    }
}
