<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台后台接口（/survey/admin/*，平台后台 X5）：只给平台企业的超管 / 管理员（契约 22 D3 / 23 E3）。
 * 网关 Jdy2PlatformRouteGuard 对 survey/admin* 已按 need=platform_admin 拦了一道；这里是服务自己的底线：
 *   1. 网关内部口令 X-Gateway-Internal-Token 必须对（不看 GATEWAY_TOKEN_ENFORCE：平台接口一开始就强制；本服务没配口令 = 一律拒绝）；
 *   2. 企业号在 survey.platform_company_ids 里；
 *   3. 操作人等级 super_admin / admin（ResolveActor 问 company-service，问不到按 employee）。
 * 排在 gateway.context、actor 之后。
 */
class RequirePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('survey.gateway_token', '');
        $given = (string) $request->headers->get('X-Gateway-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'GATEWAY_TOKEN_REQUIRED', 'message' => '仅限网关调用'], 401);
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        if (! in_array($companyId, (array) config('survey.platform_company_ids', [1]), true) || ! $request->attributes->get('is_admin')) {
            return response()->json(['code' => 'SURVEY_PLATFORM_ONLY', 'message' => '该功能仅平台管理员可用'], 403);
        }

        return $next($request);
    }
}
