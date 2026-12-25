<?php

namespace App\Http\Middleware;

use App\Jdy2\FlowNotifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）：挂在审批运行时的写接口上
 * （发起、同意 / 驳回 / 退回、重新提交、撤回、催办、卡住单据处理）。
 * 请求开始时记下时间；响应发出去以后（terminate，FPM 下用户已经拿到结果）按这段时间里新出现的任务和流水发站内信。
 * 发通知出任何错都不影响这次请求。
 */
class Jdy2FlowNotifyTap
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('jdy2_notify_since', now()->subSeconds(1)->format('Y-m-d H:i:s'));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $since = (string) $request->attributes->get('jdy2_notify_since', '');
            $status = $response->getStatusCode();
            if ($since === '' || $status < 200 || $status >= 300) {
                return;
            }
            $companyId = (int) $request->headers->get('X-Company-Id', 0);
            $systemId = (int) $request->input('system_id', 0);
            if ($companyId <= 0 || $systemId <= 0) {
                return;
            }
            app(FlowNotifier::class)->notifySince($companyId, $systemId, $since, (int) $request->headers->get('X-User-Id', 0));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
