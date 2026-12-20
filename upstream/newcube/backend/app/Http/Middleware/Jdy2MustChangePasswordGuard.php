<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\GatewayIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 强制改密守卫（overlay 新增文件，审计 Z-035）。
 *
 * 管理员代开的账号用的是统一的默认密码，users-service 只给它打了 must_change_password 标记，后端并不拦业务请求，
 * 标记形同虚设。这里在网关补上：/auth/me 说 must_change_password=true 时，除名单里的路径外一律
 * 403 + code=MUST_CHANGE_PASSWORD，前端据此弹改密框。
 *
 * 身份来自 Jdy2AuthenticateWithUsersServiceToken 写的 attribute；没有这个 attribute（公开路由、或鉴权别名被还原成上游类）
 * 就什么都不做——宁可这条守卫暂时失效，也不能把正常用户拦在外面。
 */
class Jdy2MustChangePasswordGuard
{
    public const ERROR_CODE = 'MUST_CHANGE_PASSWORD';

    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('jdy2_guard.must_change_password', 'enforce');
        if ($mode === 'off') {
            return $next($request);
        }
        if (GatewayIdentity::orderBroken($request, 'must_change_password_guard')) {
            return $next($request);
        }
        if ($request->attributes->get(GatewayIdentity::ATTR_MUST_CHANGE_PASSWORD) !== true) {
            return $next($request);
        }
        $path = GatewayIdentity::apiPath($request);
        if ($path === null || GatewayIdentity::pathIn($path, (array) config('jdy2_guard.must_change_password_allow', []))) {
            return $next($request);
        }

        Log::info('jdy2_guard.must_change_password_blocked', [
            'mode' => $mode,
            'user_id' => GatewayIdentity::userId($request),
            'path' => $request->path(),
        ]);
        if ($mode !== 'enforce') {
            return $next($request);
        }

        return response()->json([
            'code' => self::ERROR_CODE,
            'error_code' => self::ERROR_CODE,
            'message' => '当前账号使用的是初始密码，请先修改密码后再继续使用',
        ], 403);
    }
}
