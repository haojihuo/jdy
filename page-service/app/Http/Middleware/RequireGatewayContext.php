<?php

namespace App\Http\Middleware;

use App\Page\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 接口只接受网关转发过来的请求：
 *   - 带对的内部口令（X-Page-Gateway-Token，网关从自己的 .env 取，浏览器发来的同名头网关不转发）；
 *   - 带网关按登录状态盖上的 X-Company-Id / X-User-Id。
 * 企业号从这里进 CompanyContext，后面所有查库、所有调平台服务都限定在这家企业；
 * 请求体、查询串里的企业号一概不看。
 */
class RequireGatewayContext
{
    public function __construct(private readonly CompanyContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('page.internal_token');
        $given = (string) $request->headers->get('X-Page-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'PAGE_FORBIDDEN', 'message' => '只接受网关转发的请求'], 403);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业和用户信息'], 401);
        }

        $this->context->set($companyId);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }
}
