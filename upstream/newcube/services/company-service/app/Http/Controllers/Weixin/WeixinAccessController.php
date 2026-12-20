<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Weixin\WeixinAccessService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/weixin/access
 *
 * Any logged-in member may query this. edit shows the avatar item and allows the page.
 */
class WeixinAccessController extends Controller
{
    public function __construct(
        private readonly WeixinAccessService $access,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', $request->query('company_id', 0));
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $userId = (int) $request->header('X-User-Id', 0);
        $access = $userId > 0
            ? $this->access->resolve($companyId, $userId)
            : WeixinAccessService::ACCESS_NONE;

        return response()->json(['access' => $access]);
    }
}
