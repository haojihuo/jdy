<?php

namespace App\Http\Middleware;

use App\Domain\Weixin\WeixinAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logged-in callers of the WeChat admin APIs must have edit.
 * Requests without X-User-Id keep the previous direct-call behavior.
 * The gateway proxy always forwards the user id.
 */
class EnsureWeixinServiceEdit
{
    public function __construct(
        private readonly WeixinAccessService $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $userId = (int) $request->header('X-User-Id', 0);
        if ($userId <= 0) {
            return $next($request);
        }

        $companyId = (int) $request->header('X-Company-Id', $request->query('company_id', 0));
        if ($companyId <= 0 || ! $this->access->canEdit($companyId, $userId)) {
            return response()->json([
                'message' => "\u{6ca1}\u{6709}\u{5fae}\u{4fe1}\u{670d}\u{52a1}\u{6743}\u{9650}",
            ], 403);
        }

        return $next($request);
    }
}
