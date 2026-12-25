<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：users-service 的内部写接口必须带服务间口令，全局中间件。
 *
 * 和 Jdy2InternalServiceToken 的区别：那一个管全部接口，开不开由 INTERNAL_TOKEN_ENFORCE 决定，关着时只记日志。
 * 这里只管改成员关系和平台账号的写接口（代开账号、改手机号、开通 / 改状态 / 改级别、重置密码、踢登录态），
 * 不看那个开关，缺口令、口令不对、本服务没配口令都拒绝。读接口不在这里。
 * 合法调用方（company-service、身份桥）现在都带口令，清单见 product/fix-handoff/XC-管理员权限.md。
 *
 * INTERNAL_WRITE_GUARD = enforce（缺省）| log（只记日志，应急用）| off。不认识的值按 enforce。
 */
class Jdy2InternalWriteGuard
{
    /** 方法 => 路径（解码后的，和路由匹配用的是同一个） */
    private const RULES = [
        [['POST'], '#^api/v1/users/provision-by-mobiles?$#'],
        [['PATCH'], '#^api/v1/users/[^/]+/mobile$#'],
        // 上游的账号增删改：能改任何人的手机号和密码，只要求登录。经网关默认 404，直连也不放
        [['POST', 'PUT', 'PATCH', 'DELETE'], '#^api/v1/users(/\d+)?$#'],
        [['POST'], '#^api/v1/user-companies/ensure(-batch)?$#'],
        [['PATCH'], '#^api/v1/user-companies/(member-status|permission-level)$#'],
        [['DELETE'], '#^api/v1/internal/company-sessions/#'],
        [['POST'], '#^api/v1/internal/jdy2/(membership-removed|me-cache/forget|member-password-reset|oa-login/revoke)$#'],
        [['POST'], '#^api/v1/tenant/self-crud-probe$#'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $mode = strtolower(trim((string) config('jdy2.internal_write_guard', 'enforce')));
        if ($mode === 'off' || $request->isMethodSafe() || ! self::covers($request)) {
            return $next($request);
        }
        $expected = (string) config('services.internal.token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
            return $next($request);
        }

        Log::warning('jdy2.internal_write_guard.denied', [
            'method' => $request->method(),
            'path' => $request->decodedPath(),
            'reason' => $expected === '' ? 'not_configured' : ($given === '' ? 'missing' : 'mismatch'),
            'remote' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 80),
            'mode' => $mode,
        ]);
        if ($mode === 'log') {
            return $next($request);
        }

        return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => 'internal service token required'], 403);
    }

    private static function covers(Request $request): bool
    {
        foreach (self::RULES as [$methods, $pattern]) {
            if (in_array($request->method(), $methods, true) && preg_match($pattern, $request->decodedPath()) === 1) {
                return true;
            }
        }

        return false;
    }
}
