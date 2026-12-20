<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\PathGate;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 异常路径一律拒绝（overlay 新增文件，S13-1）。全局中间件，排在第一个：早于路由匹配，也早于任何守卫和转发桥。
 *
 * 为什么拒绝而不是改写：改写之后，日志、缓存键、下游签名看到的和客户端发的不是一回事；正常客户端也不会发出这些写法。
 * 判断规则见 App\Support\Jdy2\PathGate；开关沿用 JDY2_GW_PATH_HYGIENE（enforce / log / off）。
 */
class Jdy2PathGate
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('jdy2_guard.path_hygiene', 'enforce');
        if ($mode === 'off') {
            return $next($request);
        }
        $raw = explode('?', $request->getRequestUri(), 2)[0];
        $reason = PathGate::reason($raw);
        if ($reason === null) {
            return $next($request);
        }
        Log::warning('jdy2_guard.bad_path_rejected', [
            'mode' => $mode, 'reason' => $reason, 'method' => $request->getRealMethod(),
            'path' => mb_strcut(mb_scrub($raw), 0, 300), 'ip' => (string) $request->headers->get('X-Real-IP', (string) $request->ip()),
        ]);
        if ($mode === 'enforce') {
            return response()->json(['code' => 'BAD_PATH', 'message' => '请求路径不合法'], 400);
        }

        return $next($request);
    }
}
