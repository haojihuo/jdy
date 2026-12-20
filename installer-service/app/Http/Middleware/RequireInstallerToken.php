<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部口令：X-Installer-Internal-Token 必须等于 INSTALLER_INTERNAL_TOKEN。
 * 口令没配置时一律拒绝（不是放行）：installer 能写客户的正式租户配置，宁可不可用也不能裸奔。
 */
class RequireInstallerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('installer.internal_token', '');
        $given = (string) $request->headers->get('X-Installer-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => '需要内部口令', 'data' => null], 403);
        }

        return $next($request);
    }
}
