<?php

namespace App\Http\Middleware;

use App\Domain\Forms\FormDesignerMaintainAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Designer maintain writes require formDesignerMaintain=edit.
 * Requests without X-User-Id keep the previous missing-user response from the controller.
 * The gateway proxy always forwards the user id.
 */
class EnsureFormDesignerMaintainEdit
{
    public function __construct(
        private readonly FormDesignerMaintainAccessService $access,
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
                'message' => "\u{6CA1}\u{6709}\u{8868}\u{5355}\u{8BBE}\u{8BA1}\u{5668}\u{7EF4}\u{62A4}\u{6743}\u{9650}",
            ], 403);
        }

        return $next($request);
    }
}
