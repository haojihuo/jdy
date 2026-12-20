<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P2-6）：GET /api/v1/approval-runtime/tasks/mine/count 带 kind 时透传 kind。
 *
 * 上游 ApprovalRuntimeEngineController::myTodoCount 只转发 system_id / system_ids，kind 会被丢掉、回的是待办数。
 * 带 kind=initiated|done|cc 时这里直接转给 workflow-service（那边 Jdy2ApprovalKindCount 真实 COUNT），
 * 企业号、用户号只取登录态（和上游 client() 一样），请求里自带的同名头不认。不带 kind 照旧走上游控制器。
 */
class Jdy2ApprovalKindCount
{
    public function handle(Request $request, Closure $next): Response
    {
        $kind = (string) $request->query('kind', '');
        if (! in_array($kind, ['initiated', 'done', 'cc'], true) || config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        [$companyId, $userId] = Jdy2FormsGuardSupport::context($request);
        if ($companyId <= 0 || $userId <= 0) {
            return $next($request);
        }
        $params = ['kind' => $kind];
        $sids = $request->query('system_ids');
        if (is_string($sids) && preg_match('/^\d+(,\d+)*$/', $sids) === 1) {
            $params['system_ids'] = $sids;
        }
        try {
            $r = Http::timeout(30)->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId])
                ->get(rtrim((string) config('atomic.workflow_url'), '/').'/api/v1/approval-runtime/tasks/mine/count', $params);
        } catch (\Throwable) {
            return response()->json(['message' => '审批服务暂时不可用'], 502);
        }

        return response()->json($r->json() ?? ['message' => '审批服务返回异常'], $r->status());
    }
}
