<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-044 的同一条规则落在 workflow-service）：
 * 本服务只该被网关和 forms-service 调用，调用方要带服务间口令（X-Internal-Service-Token）声明身份。
 *
 * 为什么要有：审批模板和审批运行时接口只读 X-Company-Id / X-User-Id，谁能连到 9203 端口谁就能冒充任何人审批。
 * 现在只靠「只监听本机」，本机任何进程（包括被攻破的别的服务）都能直接调。
 *
 * 是否拒绝由 INTERNAL_TOKEN_ENFORCE 决定，默认 false：只记一条 warning、请求照常处理；
 * 打开后口令没配也拒绝，不放行。单据生成的内部入口（/internal/docgen/*）有它自己的口令，这里不重复拦。
 */
class Jdy2InternalCallerGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = trim($request->path(), '/');
        if (str_starts_with($path, 'api/v1/internal/docgen/')) {
            return $next($request);
        }

        $expected = (string) config('jdy2_audit.internal_token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        $problem = null;
        if ($expected === '') {
            $problem = 'not_configured';
        } elseif ($given === '') {
            $problem = 'missing';
        } elseif (! hash_equals($expected, $given)) {
            $problem = 'mismatch';
        }

        if ($problem !== null) {
            if ((bool) config('jdy2_audit.internal_token_enforce', false)) {
                return response()->json([
                    'code' => 'INTERNAL_TOKEN_REQUIRED',
                    'message' => 'internal service token required',
                ], 401);
            }
            $this->warnOnce('workflow.internal_token_'.$problem, $request, $path);
        }

        return $next($request);
    }

    /** 同一类问题、同一个路径每分钟只记一条，免得开关关着的那段时间把日志刷爆；缓存不可用时退回每次都记 */
    private function warnOnce(string $event, Request $request, string $path): void
    {
        try {
            // 路径里的数字（实例号、任务号）抹掉再算键，否则每个 id 都是一条
            $shape = preg_replace('/\d+/', '{n}', $path);
            if (! Cache::add('jdy2:warn:'.$event.':'.sha1($request->method().' '.$shape), 1, 60)) {
                return;
            }
        } catch (\Throwable) {
            // 落到下面照常记
        }

        Log::warning($event, [
            'method' => $request->method(),
            'path' => $path,
            'company_id' => (int) $request->headers->get('X-Company-Id', 0),
            'user_agent' => substr((string) $request->userAgent(), 0, 80),
            'enforce' => false,
        ]);
    }
}
