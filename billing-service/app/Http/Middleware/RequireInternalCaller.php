<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 按口令认定的调用方放行（X1 复核修复，R1 P1-4）。放在 billing.internal 之后：
 *   ->middleware('billing.caller:partner-service')
 * 伙伴订单 / 违约账单 / 类型化钱包 / 加成 / 礼包 / 沙箱版 / 代付 / 汇总只给 partner-service（它自己的口令），
 * 其他服务（哪怕拿着公共口令、自报 X-Service-Name: partner-service）一律 403。
 */
class RequireInternalCaller
{
    public function handle(Request $request, Closure $next, string ...$callers): Response
    {
        $caller = (string) $request->attributes->get('caller', '');
        if ($caller === '' || ! in_array($caller, $callers, true)) {
            return Api::fail('BILLING_FORBIDDEN', '这个内部接口只允许指定服务调用（口令不对）', 403);
        }

        return $next($request);
    }
}
