<?php

namespace App\Domain\CubeBuild\Http;

use App\Domain\CubeBuild\BoundSession;
use App\Domain\CubeBuild\CubeError;
use App\Http\Support\RouteRel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 绑定了手建系统的会话，旧的 /sessions/{session}/… 接口也要按这个系统的搭建权限来（安全测试 S11-1）。
 *
 * 以前这些接口只看是不是同一个企业：只管别的系统的管理员，绕开 AI 搭建接口就能看全设计、往清单里加表、停掉或删掉会话。
 * 现在：读要能搭这个系统；写（含删除、停止、修改、聊天、大纲、字段、附件……）只给绑定的人和企业超管，而且他们也要仍有搭建权限。
 *
 * 挂在所有带 {session} 的业务路由组上（api.php 和各 routes/studio_*.php、ai_*.php），排在 AiAccessControl 之后。
 * 内部回报接口不在这些组里。没绑定的会话一律不管，老工作台的行为不变。开关关着也照样拦，因为绑定还在。
 */
class BoundSessionGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $rel = RouteRel::of($request);
        if ($rel === null || ! str_starts_with($rel, 'sessions/*') || RouteRel::isInternal($rel)) {
            return $next($request);
        }
        $raw = $request->route('session');
        $sessionId = is_numeric($raw) ? (int) $raw : 0;
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($sessionId <= 0 || $companyId <= 0) {
            return $next($request);
        }
        try {
            BoundSession::guard($companyId, max(0, (int) $request->headers->get('X-User-Id', 0)), $sessionId, ! in_array(strtoupper($request->method()), ['GET', 'HEAD', 'OPTIONS'], true));
        } catch (CubeError $e) {
            return $e->render();
        }

        return $next($request);
    }
}
