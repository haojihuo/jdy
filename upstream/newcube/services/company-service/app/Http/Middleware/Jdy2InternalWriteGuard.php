<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：company-service 的内部写接口必须带服务间口令，全局中间件。
 *
 * 和 Jdy2InternalServiceToken 的区别：那一个管全部接口，开不开由 INTERNAL_TOKEN_ENFORCE 决定，关着时只记日志。
 * 这里只管建企业、开通、平台端改客户、清除企业、绑公众号身份、换头像、认领系统这几类写接口，
 * 不看那个开关，缺口令、口令不对、本服务没配口令都拒绝。读接口不在这里。
 * 合法调用方（网关、users-service、计费、安装服务）现在都带口令，清单见 product/fix-handoff/XC-管理员权限.md。
 *
 * INTERNAL_WRITE_GUARD = enforce（缺省）| log（只记日志，应急用）| off。不认识的值按 enforce。
 */
class Jdy2InternalWriteGuard
{
    /** 方法 => 路径（解码后的，和路由匹配用的是同一个） */
    private const RULES = [
        [['POST'], '#^api/v1/companies$#'],
        [['POST'], '#^api/v1/companies/([^/]+/provision-db|tenant-crud-probe-fixed)$#'],
        [['POST', 'PUT', 'DELETE'], '#^api/v1/platform/customers/[^/]+/#'],
        [['DELETE'], '#^api/v1/internal/companies/#'],
        [['POST'], '#^api/v1/internal/weixin-member-bind/bind$#'],
        [['PATCH'], '#^api/v1/internal/org/avatar$#'],
        [['POST'], '#^api/v1/internal/jdy2/system-apps/[^/]+/claim-build-scope$#'],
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
