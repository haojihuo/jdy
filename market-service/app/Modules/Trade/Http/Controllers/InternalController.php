<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Modules\Trade\Services\Orders;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** billing → market 回调（专用口令 MARKET_BILLING_CALLBACK_TOKEN）：支付以反查 billing 为准；退款结果按 refund_key */
final class InternalController extends Controller
{
    public function billingCallback(Request $r, Orders $orders): JsonResponse
    {
        if (str_starts_with((string) $r->input('market_order_no'), 'MP') && class_exists(\App\Modules\Promotion\Services\Promotions::class)) { // MS2 付费推广（MARKET_PROMO）
            return Api::ok(app(\App\Modules\Promotion\Services\Promotions::class)->onBillingCallback($r->all()));
        }

        return Api::ok($orders->onBillingCallback($r->all()));
    }
}
