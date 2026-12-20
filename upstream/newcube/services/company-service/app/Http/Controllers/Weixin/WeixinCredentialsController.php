<?php

namespace App\Http\Controllers\Weixin;

use App\Domain\Weixin\WeixinConfigService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal: enterprise OA credentials (Header X-Company-Id).
 *
 * Used by users-service H5 oa OAuth and by this service when calling WeChat APIs.
 */
class WeixinCredentialsController extends Controller
{
    public function __construct(
        private readonly WeixinConfigService $weixinConfig,
    ) {}

    /**
     * GET /api/v1/internal/weixin-credentials
     */
    public function show(Request $request): JsonResponse
    {
        $raw = $request->header('X-Company-Id', $request->query('company_id'));
        $companyId = (int) $raw;
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $payload = $this->weixinConfig->credentialsForCompany($companyId);
        if ($payload === null) {
            return response()->json(['message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json($payload);
    }
}
