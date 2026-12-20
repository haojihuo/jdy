<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay（XL，R18 扫描）：表单导入导出的接口只有网关会调，而它们信任网关算好的 X-Form-Can-* 权限头。
 * 所以这里一律要内部口令，不看 INTERNAL_TOKEN_ENFORCE：口令没配也拒绝。
 * 否则直连本服务端口的人自带权限头，就能建导入任务、写入数据、导出全部数据。
 */
class Jdy2IoGatewayOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jdy2_audit.internal_token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            Log::warning('jdy2.forms_io.direct_call_denied', ['path' => $request->path(), 'configured' => $expected !== '']);

            return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => '请从平台网关访问'], 401);
        }

        return $next($request);
    }
}
