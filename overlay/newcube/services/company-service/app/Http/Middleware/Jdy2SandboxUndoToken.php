<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（XB2）：company 删表单发布配置撤销口的口令闸（原来沿用 G 包的 Jdy2SandboxInternalToken，认公共口令）。
 *
 * XB2（RB2 P1-2）：沙箱撤销口**只认 installer 专用口令** X-Installer-Undo-Token（.env INSTALLER_UNDO_TOKEN，
 * 只写进 installer / company / forms / print 四方，25-installer-service.sh 生成、apply-overlay 写入并自检一致），
 * 不再认全平台共享的 INTERNAL_SERVICE_TOKEN（网关、ai、docgen、survey、billing、partner、page、hardsys、bridge… 都持有）。
 * 另要求 X-Service-Name = installer-service；口令没配置时整组关掉。每次调用（含被拒）都记一条审计日志（jdy2.audit.sandbox_undo*），不记口令。
 */
class Jdy2SandboxUndoToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jdy2.installer_undo_token', '');
        $given = (string) $request->headers->get('X-Installer-Undo-Token', '');
        $caller = (string) $request->headers->get('X-Service-Name', '');
        $ctx = ['method' => $request->method(), 'path' => $request->path(), 'company_id' => (int) $request->headers->get('X-Company-Id', 0), 'caller' => mb_substr($caller, 0, 64), 'ip' => $request->ip()];
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given) || $caller !== 'installer-service') {
            Log::warning('jdy2.audit.sandbox_undo_denied', $ctx + ['reason' => $expected === '' ? 'not_configured' : ($caller !== 'installer-service' && $given !== '' && hash_equals($expected, $given) ? 'caller' : 'token')]);

            return response()->json(['code' => 'INSTALLER_UNDO_TOKEN_REQUIRED', 'message' => 'installer undo token required', 'data' => null], 403);
        }
        $response = $next($request);
        Log::notice('jdy2.audit.sandbox_undo', $ctx + ['status' => $response->getStatusCode()]);

        return $response;
    }
}
