<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 伙伴端销售订单（脱敏：不给买家企业名 / 联系人，买家企业只给不可逆编号），角色 sales / finance / partner_admin */
final class PartnerSalesController extends Controller
{
    public function index(Request $r): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'sales', 'finance', 'partner_admin');
        $q = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.owner_partner_id', (int) $s['subject_id'])
            ->whereNotIn('o.status', ['PENDING_PAY', 'TRANSFER_REVIEW', 'CLOSED'])->orderByDesc('l.id')
            ->select('l.*', 'o.paid_at');
        $r->filled('status') && $q->where('l.status', $r->query('status'));
        $r->filled('product_id') && $q->where('l.product_id', (int) $r->query('product_id'));

        return Api::ok(Api::page($q, $r, fn ($l) => $this->shape($l)));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        $s = Ctx::requireSeller($r, 'sales', 'finance', 'partner_admin');
        $rows = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.order_no', $no)->where('l.owner_partner_id', (int) $s['subject_id'])
            ->select('l.*', 'o.paid_at')->orderBy('l.line_no')->get();
        if ($rows->isEmpty()) {
            throw MarketException::orderNotFound();
        }

        return Api::ok(['order_no' => $no, 'lines' => $rows->map(fn ($l) => $this->shape($l))->all(),
            'logs' => DB::table('mkt_order_logs')->where('order_no', $no)->whereIn('line_no', $rows->pluck('line_no'))->orderBy('id')->get(['line_no', 'from', 'to', 'reason', 'created_at'])->all()]);
    }

    private function shape(object $l): array
    {
        return ['order_no' => $l->order_no, 'line_no' => (int) $l->line_no, 'buyer_ref' => substr(hash('sha256', 'buyer:'.$l->company_id), 0, 10), 'product_id' => (int) $l->product_id,
            'sku_id' => (int) $l->sku_id, 'title' => $l->title, 'qty' => (int) $l->qty, 'status' => $l->status, 'bundle_group' => $l->bundle_group !== null,
            'settle_base_cents' => \App\Modules\Trade\Services\Settlement::base($l), 'commission_bp' => (int) $l->commission_bp, 'partner_net_cents' => (int) $l->partner_net_cents,
            'refunded_cents' => (int) $l->refunded_cents, 'discount_bearer' => $l->discount_bearer, 'aftersale_open' => (bool) $l->aftersale_open,
            'paid_at' => $l->paid_at, 'delivered_at' => $l->delivered_at, 'completed_at' => $l->completed_at];
    }
}
