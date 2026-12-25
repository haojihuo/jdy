<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 请求卫生（overlay 新增文件，第二轮复核 R1-02、R1-03）。挂在 api 组，对所有 api/v1 请求生效，不依赖登录态。
 *
 * 这两条是网关的通用规则，不是某个守卫自己的事：每个守卫都按「方法 + 路径」判断，
 * 只要网关和下游对方法或路径的理解不一致，任何一个守卫都可能被绕过。
 *
 *  1. 方法覆盖：带 X-HTTP-Method-Override 头，或查询串 / 表单体 / JSON 体里有 _method 的请求一律 400。
 *     框架对真实方法为 POST 的请求先看头、再看 _method；网关转发时头不带过去而 _method 留在体里，
 *     下游会按 _method 再认一次（例：头写 POST、体写 DELETE，网关当读放行，下游当删除执行）。
 *  2. 路径：按路由层的规则解码一次之后，含 ?、#、控制字符，或有单独的「.」「..」段的一律 400。
 *     通配透传把路径原样拼进下游 URL，? 之后会变成查询串：守卫看到的是 x/probe?，下游执行的是 x/probe。
 *     「.」「..」段在转发时会被 HTTP 客户端合并：守卫看到的是 a/./admin，下游执行的是 a/admin。
 *
 *  3. 编码（2026-12-24）：路径里字母、数字、- _ . 被写成 %XX，或 / 控制字符被编码（多编几层也算），一律 400。
 *     路由按解码后的路径匹配，有的守卫拿没解码的 path() 比：/api/v1/pl%61ns 守卫认不出、路由照样命中，普通企业就能改全平台套餐。
 *     正常客户端不会编码这些字符；中文、空格、括号、反斜杠、% 本身这类正常编码不受影响（外部库表名会用到）。
 *     值里带 / 的（%2F）本来就用不了：下游没有接受斜杠的路由，解码后都是 404。连续斜杠由 GatewayIdentity::apiPath 归一，不在这里拒。
 *
 * 这几条都可以单独设成 log（只记日志）或 off，见 config/jdy2_guard.php。
 */
class Jdy2RequestHygiene
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = GatewayIdentity::apiPath($request);
        if ($path === null) {
            return $next($request);
        }

        $overrideMode = (string) config('jdy2_guard.method_override', 'enforce');
        if ($overrideMode !== 'off' && $this->hasMethodOverride($request)) {
            Log::warning('jdy2_guard.method_override_rejected', [
                'mode' => $overrideMode, 'path' => $request->path(), 'real_method' => $request->getRealMethod(), 'ip' => $request->ip(),
            ]);
            if ($overrideMode === 'enforce') {
                return response()->json(['code' => 'METHOD_OVERRIDE_NOT_ALLOWED', 'message' => '不支持用 _method 或 X-HTTP-Method-Override 改写请求方法'], 400);
            }
        }

        $pathMode = (string) config('jdy2_guard.path_hygiene', 'enforce');
        if ($pathMode !== 'off' && (preg_match('~[?#\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)~', $path) === 1 || self::disguised($request->path()))) {
            Log::warning('jdy2_guard.bad_path_rejected', ['mode' => $pathMode, 'path' => $request->path(), 'ip' => $request->ip()]);
            if ($pathMode === 'enforce') {
                return response()->json(['code' => 'BAD_PATH', 'message' => '请求路径不合法'], 400);
            }
        }

        return $next($request);
    }

    /** 没解码的路径里有没有不该编码的编码（字母 数字 - _ . / 控制字符，逐层解码看） */
    public static function disguised(string $raw): bool
    {
        for ($i = 0; $i < 6; $i++) {
            if (preg_match('/%(?:[01][0-9a-f]|2[def]|3[0-9]|[46][1-9a-f]|[57][0-9a]|5f|7f)/i', $raw) === 1) {
                return true;
            }
            $next = rawurldecode($raw);
            if ($next === $raw) {
                return false;
            }
            $raw = $next;
        }

        return true;
    }

    private function hasMethodOverride(Request $request): bool
    {
        if ($request->headers->has('X-HTTP-Method-Override')) {
            return true;
        }
        if ($request->query->has('_method') || $request->request->has('_method')) {
            return true;
        }
        if ($request->isJson()) {
            try {
                return $request->json()->has('_method');
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }
}
