<?php

namespace App\Modules\AfterSale\Http\Controllers;

use App\Modules\License\Services\InstallProof;
use App\Modules\Refund\Services\RefundPrep;
use App\Support\Api;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * billing 批准退款时、打款前各来问一次：这笔退款现在还能不能退（billing → market 专用口令）。
 * 按「安装失败」退的（售后 INSTALL_FAILED、48 小时自动退款）、按「商品装不了」退的，重新核对有没有装成功过；其他退款不看安装记录。
 * 商品申请以后又恢复可装的，照退（契约 69 §1），审批页会写明。
 * 要收回授权的，不管哪一类，都得先停用、卸载干净（RefundPrep），没好就回 409 REFUND_PREPARING。
 */
class RefundVerifyController
{
    public function __invoke(Request $request, InstallProof $proof, RefundPrep $prep): JsonResponse
    {
        $in = $request->validate(['refund_key' => 'required|string|max:128', 'amount_cents' => 'required|integer|min:1']);
        $r = DB::table('mkt_refunds')->where('refund_key', $in['refund_key'])->first() ?? throw MarketException::notFound('市场这边没有这笔退款');
        if ((int) $r->amount_cents !== (int) $in['amount_cents']) {
            throw new MarketException('REFUND_MISMATCH', '退款金额和市场这边的记录对不上，不能批准', 409);
        }
        $kind = match ($r->source) {
            'AUTO' => 'INSTALL_FAILED',
            'AFTERSALE' => DB::table('mka_after_sales')->where('id', (int) $r->source_id)->value('kind'),
            default => null,
        };
        $byInstall = in_array($kind, ['INSTALL_FAILED', 'UNAVAILABLE'], true);
        if ($byInstall) {
            $order = DB::table('mkt_orders')->where('order_no', $r->order_no)->first() ?? throw MarketException::orderNotFound();
            $nos = array_values(array_unique(array_map(static fn ($x) => (int) $x['line_no'], Clock::decode($r->lines))));
            $kind === 'UNAVAILABLE' ? $proof->assertUnavailable((int) $order->id, $nos, true) : $proof->assertFailed((int) $order->id, $nos);
        }

        $phase = $prep->assertReady($r); // 授权停用、应用卸载干净了才许动钱

        return Api::ok(['ok' => true, 'checked' => $byInstall, 'phase' => $phase, 'refund_key' => $r->refund_key, 'order_no' => $r->order_no, 'amount_cents' => (int) $r->amount_cents]);
    }
}
