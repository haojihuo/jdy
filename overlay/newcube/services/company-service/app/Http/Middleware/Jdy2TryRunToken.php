<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（AI 换角色试用）：试用专用口令 X-TryRun-Token。挂在 Jdy2SandboxInternalToken 后面，两把都要对。
 * 开关关着、口令没配、口令和平台公共口令相同，一律拒。被拒也记日志，不记口令。
 */
class Jdy2TryRunToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jdy2_tryrun.token', '');
        $given = (string) $request->headers->get('X-TryRun-Token', '');
        $why = match (true) {
            config('jdy2_tryrun.enabled') !== true => 'switched_off',
            $expected === '' => 'not_configured',
            hash_equals((string) config('services.internal.token', ''), $expected) => 'same_as_shared_token',
            $given === '' || ! hash_equals($expected, $given) => 'token_invalid',
            default => null,
        };
        if ($why !== null) {
            Log::warning('jdy2.tryrun.denied', ['why' => $why, 'method' => $request->method(), 'path' => $request->path()]);

            return response()->json(['code' => 'TRYRUN_FORBIDDEN', 'message' => 'try-run token required', 'data' => null], 403);
        }
        $response = $next($request);
        if (! $request->isMethod('GET')) {
            Log::notice('jdy2.tryrun.called', ['method' => $request->method(), 'path' => $request->path(), 'status' => $response->getStatusCode()]);
        }

        return $response;
    }
}
