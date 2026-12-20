<?php

namespace App\Modules\MarketFulfil\Http\Controllers;

use App\Modules\MarketFulfil\Services\MarketFulfilment;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** /api/v1/internal/partner/market/fulfil/**（MS2）：只有 market-service 调（partner.internal 口令）；企业 / 伙伴身份由 market 传入 */
final class MarketFulfilController extends Controller
{
    public function __construct(private readonly MarketFulfilment $svc) {}

    public function cooperation(Request $r): JsonResponse
    {
        $in = $r->validate(['company_id' => 'required|integer|min:1', 'subject_id' => 'required|integer|min:1', 'membership_id' => 'nullable|integer|min:1',
            'order_no' => 'required|string|max:32', 'line_no' => 'required|integer|min:1', 'ref' => 'required|string|max:64']);

        return Api::ok($this->svc->cooperation($in));
    }

    public function delegationDraft(Request $r): JsonResponse
    {
        $in = $r->validate(['company_id' => 'required|integer|min:1', 'subject_id' => 'required|integer|min:1', 'membership_id' => 'nullable|integer|min:1',
            'order_no' => 'required|string|max:32', 'line_no' => 'required|integer|min:1', 'order_line_id' => 'required|integer|min:1', 'work_order_no' => 'required|string|max:32',
            'types' => 'required|array|min:1|max:3', 'types.*' => 'string|in:build_new,modify,data', 'title' => 'nullable|string|max:128', 'requirement_md' => 'nullable|string|max:20000']);

        return Api::ok($this->svc->delegationDraft($in));
    }

    public function trialSandbox(Request $r): JsonResponse
    {
        $in = $r->validate(['trial_no' => 'required|string|max:32', 'origin_company_id' => 'required|integer|min:1', 'product_id' => 'nullable|integer|min:1', 'expires_at' => 'nullable|date']);

        return Api::ok($this->svc->trialSandbox($in));
    }

    public function destroyTrial(string $no): JsonResponse
    {
        return Api::ok($this->svc->destroyTrial($no));
    }
}
