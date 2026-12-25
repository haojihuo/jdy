<?php

namespace App\Market\Http;

use App\Market\Support\UsageCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /v1/internal/installer/live-usage：billing 来问一家企业的报表、数据流、单据规则现在用了多少（只读）。
 * 认 X-Billing-Internal-Token（两边本来就共用这把）；查不到的项回 null，不回 0。
 */
final class LiveUsageController
{
    public function __invoke(Request $request, UsageCheck $usage): JsonResponse
    {
        $expected = (string) config('installer_market.billing.token', '');
        $given = (string) $request->headers->get('X-Billing-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => '需要内部口令', 'data' => null], 403);
        }
        $company = (int) $request->headers->get('X-Company-Id', '0');
        if ($company <= 0) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => '缺少 X-Company-Id', 'data' => null], 422);
        }
        config(['installer_market.services.timeout' => 1]); // 计费在等，别的服务慢就当查不到

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['used' => $usage->live($company)]]);
    }
}
