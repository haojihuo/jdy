<?php

namespace App\TryRun;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 两把口令都要对：本服务原有的内部口令 X-Internal-Service-Token，和试用专用口令 X-TryRun-Token。
 * 内部口令也在这里自己验，不指望外层的 InternalGuard：它默认只记日志、不拦。哪一把没配，或者两把相同，一律拒。
 */
class RequireTryRunToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $own = (string) (config('jdy2_df.internal_token'));
        $want = (string) config('tryrun.token', '');
        $ok = $own !== '' && $want !== '' && ! hash_equals($own, $want)
            && hash_equals($own, (string) $request->headers->get('X-Internal-Service-Token', ''))
            && hash_equals($want, (string) $request->headers->get('X-TryRun-Token', ''));
        if (! $ok) {
            return response()->json(['code' => 'TRYRUN_FORBIDDEN', 'message' => '只接受试用拆除调用', 'data' => null], 403);
        }

        return $next($request);
    }
}
