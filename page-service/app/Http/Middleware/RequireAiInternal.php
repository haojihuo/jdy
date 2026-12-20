<?php

namespace App\Http\Middleware;

use App\Page\Tenancy\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 只给 ai-service 调的内部接口（/api/v1/page-internal/*，契约 17 · A9「按需求书生成页面」）。
 *
 *  - 认 ai-service 带来的 X-Ai-Internal-Token，比对的是**专用口令** PAGE_INTERNAL_AI_TOKEN（XA · RA P2-11：只写在 ai-service 与
 *    本服务两边），不再是网关 / 写死系统也有的 AI_INTERNAL_TOKEN；没配就一律拒；
 *  - 网关只转发 /api/v1/pages/*，这组路径浏览器够不着；
 *  - 企业号 / 用户号取 ai-service 盖的 X-Company-Id / X-User-Id，进 CompanyContext，后面一样按企业隔离；
 *  - 委托归属（X-Delegate-Id / X-Delegate-Payer-Company-Id）挂到 request 上，由控制器记进任务状态。
 */
class RequireAiInternal
{
    public function __construct(private readonly CompanyContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('assistant.page_internal_ai_token');
        $given = (string) $request->headers->get('X-Ai-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'PAGE_FORBIDDEN', 'message' => '只接受平台 AI 服务的内部调用'], 403);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业和用户信息'], 401);
        }

        $this->context->set($companyId);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $delegate = (int) $request->headers->get('X-Delegate-Id', 0);
        if ($delegate > 0) {
            $request->attributes->set('delegate', [
                'delegate_id' => $delegate,
                'payer_company_id' => max(0, (int) $request->headers->get('X-Delegate-Payer-Company-Id', 0)),
            ]);
        }

        try {
            return $next($request);
        } finally {
            $this->context->clear();
        }
    }
}
