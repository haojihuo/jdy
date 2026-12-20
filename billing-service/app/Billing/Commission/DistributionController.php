<?php

namespace App\Billing\Commission;

use App\Billing\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 官网 Q4 · 商品分销佣金的只读数据口（product/site-handoff/Q4-分销接口.md §4.3）：
 *   GET /api/v1/internal/billing/commission/subjects/{sid}/distribution   partner-service 专用口令（分销中心概览，主体由 partner 从网关上下文推导）
 *   GET /api/v1/billing/admin/commission/distribution?from=&to=          平台「分销」报表的资金部分（含对账恒等式结果）
 * 明细 / 账单复用 V2：items?revenue_type=DISTRIBUTION。
 */
class DistributionController extends Controller
{
    public function __construct(private readonly DistributionService $distribution) {}

    public function subject(int $subjectId): JsonResponse
    {
        return Api::ok($this->distribution->subjectSummary($subjectId));
    }

    public function report(Request $request): JsonResponse
    {
        $in = $request->validate(['from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date']);

        return Api::ok($this->distribution->report($in['from'] ?? null, $in['to'] ?? null));
    }
}
